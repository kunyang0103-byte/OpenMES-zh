<?php

namespace App\Services\Traceability;

use App\Enums\ShipmentStatus;
use App\Models\SerialUnit;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\StationActionSequence;
use App\Services\Packaging\LabelGenerator;
use App\Services\Packaging\SerialUnitPdfFontMetrics;
use App\Support\DownloadName;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Dompdf\Adapter\CPDF;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class FactoryTestReportPdf
{
    public function __construct(private LabelGenerator $labels) {}

    public function download(SerialUnit $unit, string $disposition = 'attachment'): Response
    {
        $report = $this->assemble($unit);
        $html = view('execution.pdf.factory-test-report', $report)->render();
        $pdf = Pdf::loadHTML($html)->setPaper('a4', 'portrait');
        $dompdf = $pdf->getDomPDF();
        $metrics = new SerialUnitPdfFontMetrics($dompdf->getCanvas(), $dompdf->getOptions());
        $dompdf->setFontMetrics($metrics);
        $dompdf->getCss()->setFontMetrics($metrics);
        $pdf->render();
        $canvas = $dompdf->getCanvas();
        if ($canvas instanceof CPDF) {
            $date = 'D:'.CarbonImmutable::parse($report['generated_at'], config('app.timezone'))->utc()->format('YmdHis').'Z';
            $canvas->get_cpdf()->addInfo('CreationDate', $date);
            $canvas->get_cpdf()->addInfo('ModDate', $date);
            $canvas->get_cpdf()->fileIdentifier = substr(hash('sha256', $html), 0, 32);
        }
        $bytes = $pdf->output();

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, 'factory-test-report-'.DownloadName::safe($unit->display_id).'.pdf'),
            'X-Content-Type-Options' => 'nosniff',
            'X-Content-SHA256' => hash('sha256', $bytes),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Both callers have already scoped the unit. Only read evidence belonging to that unit and its own order. */
    public function assemble(SerialUnit $unit): array
    {
        $historical = fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id);
        $unit->load([
            'workOrder' => $historical, 'workOrder.productType' => $historical, 'workOrder.line' => $historical,
            'workOrder.productRevision' => fn ($q) => $q->withTrashed()->whereHas('productType', $historical),
            'workOrder.customer' => fn ($q) => $q->withTrashed(),
        ]);
        $order = $unit->workOrder;
        $card = $order ? DB::table('execution_cards')->where('serial_unit_id', $unit->id)
            ->where('work_order_id', $order->id)->first() : null;
        $plan = $card ? DB::table('execution_releases')->where('work_order_id', $order->id)
            ->where('id', $card->release_id)->value('plan') : null;
        $plan = json_decode($plan ?? '{}', true);
        $steps = collect($plan['steps'] ?? [])->keyBy('number');
        $sales = $card ? DB::table('execution_dispatch_units as d')
            ->join('shipments as s', 's.id', '=', 'd.shipment_id')->join('execution_sales_lines as l', 'l.id', '=', 'd.sales_line_id')
            ->where('d.card_id', $card->id)->where('s.tenant_id', $unit->tenant_id)->whereNull('s.deleted_at')
            ->where('s.status', ShipmentStatus::Confirmed->value)->where('l.tenant_key', $unit->tenant_id ?? 0)
            ->first(['l.order_no', 'l.customer_code']) : null;

        $tests = $this->tests($unit, $card);
        [$items, $signatures] = $this->inspections($unit, $card);
        $ipqc = $card ? DB::table('execution_ipqc as i')
            ->leftJoin('execution_passes as p', fn ($join) => $join->on('p.card_id', 'i.card_id')
                ->on('p.step_no', 'i.step_no')->on('p.cycle', 'i.cycle'))
            ->where('i.card_id', $card->id)->whereNull('p.invalidated_at')
            ->orderBy('i.step_no')->orderByDesc('i.cycle')->orderByDesc('i.id')
            ->get(['i.step_no', 'i.cycle', 'i.passed', 'i.inspector_id', 'i.created_at'])->unique('step_no') : collect();
        $holds = $card ? DB::table('execution_holds')->where('batch_id', $card->batch_id)
            ->where(fn ($q) => $q->whereNull('card_id')->orWhere('card_id', $card->id))
            ->whereIn('kind', ['test', 'ipqc', 'fqc', ProcessInspectionService::HOLD_KIND])
            ->where(fn ($q) => $q->whereNull('cleared_at')->orWhere('disposition_type', 'concession'))
            ->orderBy('id')->get(['kind', 'step_no', 'inspection_cycle', 'inspection_failures', 'cleared_at',
                'concession_approved_by', 'concession_ref']) : collect();
        $open = $holds->whereNull('cleared_at');
        $approved = $holds->whereNotNull('cleared_at')->whereNotNull('concession_approved_by')
            ->filter(fn ($hold) => filled($hold->concession_ref));

        $ids = $tests->flatMap(fn ($row) => [$row->tester_id ?? null, $row->operator_id, $row->reviewed_by ?? null, $row->received_by ?? null])
            ->concat($items->pluck('recorded_by'))->concat($signatures->pluck('signer_id'))->concat($ipqc->pluck('inspector_id'))
            ->concat($approved->pluck('concession_approved_by'))->push($card?->fqc_by)->filter()->unique();
        $names = DB::table('users')->where('tenant_id', $unit->tenant_id)->whereIn('id', $ids)->pluck('name', 'id');
        $rows = $tests->flatMap(fn ($test) => $this->measurements($test, $steps->get($test->step_no, []), $names))
            ->concat($items->map(fn ($item) => $this->inspectionRow($item, $names)))
            ->sortBy('step_no')->values()->map(fn ($row) => $row + [
                'step_name' => $steps->get($row['step_no'])['name'] ?? '工序',
            ]);
        $fqc = $open->contains('kind', 'fqc') ? '不合格' : ($card?->fqc_at ? '合格' : '待终检');

        return [
            'report_no' => 'FTR-'.$unit->display_id,
            'serial' => $unit->serial_no, 'psn' => $unit->psn !== $unit->serial_no ? $unit->psn : null,
            'qr' => filled($unit->serial_no) ? $this->labels->qrPng($unit->serial_no) : null,
            'product' => $order?->productType?->name, 'product_code' => $order?->productType?->code,
            'revision' => $this->text($plan['revision']['revision_code'] ?? $plan['revision'] ?? $order?->productRevision?->revision_code
                ?? $order?->process_snapshot['revision']['revision_code'] ?? null),
            'order_no' => $order?->order_no, 'line' => $order?->line?->name, 'erp_project_no' => $order?->erp_project_no,
            'customer_order_no' => $order?->customer_order_no ?? $sales?->order_no,
            'customer' => $order?->customer?->name ?? $order?->customer_name ?? $sales?->customer_code,
            'shipped_at' => $this->time($unit->shipped_at),
            'completed_at' => $this->time($card?->completed_at ?? $unit->produced_at ?? $order?->completed_at),
            'rows' => $rows->all(),
            'operators' => $rows->where('role', '!=', 'IPQC')->flatMap(fn ($row) => $row['people'])->unique()->implode('、'),
            'quality' => $items->where('inspector_role', 'ipqc')->pluck('recorded_by')->concat($ipqc->pluck('inspector_id'))
                ->map(fn ($id) => $names->get($id))->filter()->unique()->implode('、'),
            'signatures' => $signatures->map(fn ($row) => [
                'step_no' => $row->step_no, 'cycle' => $row->cycle, 'role' => $row->role_label,
                'signer' => $names->get($row->signer_id), 'signed_at' => $this->time($row->signed_at),
            ])->values()->all(),
            'ipqc' => $ipqc->map(fn ($row) => [
                'step_no' => $row->step_no, 'verdict' => $row->passed ? '合格' : '不合格',
                'inspector' => $names->get($row->inspector_id), 'time' => $this->time($row->created_at),
            ])->values()->all(),
            'concessions' => $approved->map(fn ($hold) => [
                'step_no' => $hold->step_no, 'reference' => $hold->concession_ref,
                'approver' => $names->get($hold->concession_approved_by), 'time' => $this->time($hold->cleared_at),
            ])->values()->all(),
            'fqc' => ['verdict' => $fqc, 'inspector' => $names->get($card?->fqc_by), 'time' => $this->time($card?->fqc_at)],
            'conclusion' => $this->conclusion($rows, $ipqc, $open, $approved, $fqc, $this->missingChecks($steps, $tests, $items)),
            'generated_at' => now(config('app.timezone'))->toDateTimeString(),
        ];
    }

    private function tests(SerialUnit $unit, ?object $card): Collection
    {
        if (! $card) {
            // Older units only recorded a test event in the unit history.
            return $unit->history()->where('parameters->event', 'test')->reorder()->latest('processed_at')->latest('id')
                ->get()->map(fn ($event) => (object) [
                    'step_no' => $this->text($event->parameters['step_no'] ?? $event->parameters['step'] ?? null) ?: null,
                    'cycle' => (int) ($event->parameters['cycle'] ?? 1), 'verdict' => $event->result,
                    'parameters' => $event->parameters, 'operator_id' => $event->operator_id, 'tested_at' => $event->processed_at,
                ])->sortByDesc('cycle')->unique(fn ($event, $key) => $event->step_no ?? 'event-'.$key);
        }

        return DB::table('execution_tests as t')->join('unit_step_history as h', 'h.id', '=', 't.history_id')
            ->leftJoin('execution_passes as p', fn ($join) => $join->on('p.card_id', 't.card_id')
                ->on('p.step_no', 't.step_no')->on('p.cycle', 't.cycle'))
            ->leftJoin('execution_test_reports as r', 'r.history_id', '=', 'h.id')
            ->leftJoin('execution_test_tasks as task', fn ($join) => $join->on('task.card_id', 't.card_id')
                ->on('task.step_no', 't.step_no')->on('task.cycle', 't.cycle')->where('task.active_slot', 1)
                ->whereNull('task.voided_at'))
            ->where('t.card_id', $card->id)->where('h.serial_unit_id', $unit->id)->whereNull('p.invalidated_at')
            ->where(fn ($q) => $q->whereNull('r.id')->orWhere(fn ($report) => $report
                ->where('r.tenant_key', $unit->tenant_id ?? 0)->where('r.status', 'recorded')->whereColumn('r.task_id', 'task.id')))
            ->orderBy('t.step_no')->orderByDesc('t.cycle')->orderByDesc('t.tested_at')->orderByDesc('t.id')
            ->get(['t.step_no', 't.cycle', 't.verdict', 't.tested_at', 'h.parameters', 'h.operator_id',
                'task.tester_id', 'r.reviewed_by', 'r.received_by', 'r.manual_record'])->unique('step_no');
    }

    private function inspections(SerialUnit $unit, ?object $card): array
    {
        if (! $card) {
            return [collect(), collect()];
        }
        $active = fn ($table) => DB::table($table)->where('tenant_id', $unit->tenant_id)
            ->where('serial_unit_id', $unit->id)->where('card_id', $card->id)->whereNull('invalidated_at')
            ->orderBy('step_no')->orderByDesc('cycle')->orderBy('id');
        // A verified item can have both a self reading and an independent IPQC reading in the final cycle.
        $items = $active(ProcessInspectionService::RESULTS)->get()
            ->groupBy(fn ($row) => $row->step_no.':'.$row->action_id.':'.$row->item_id)
            ->flatMap(fn ($group) => $group->where('cycle', $group->first()->cycle));
        $location = fn ($row) => $row->step_no.':'.$row->cycle.':'.$row->action_id;
        $sheets = $items->keyBy($location);
        $signatures = $active(ProcessInspectionService::SIGNATURES)->get()
            ->filter(fn ($row) => $sheets->has($location($row)));

        return [$items, $signatures];
    }

    private function measurements(object $test, array $step, Collection $names): array
    {
        $parameters = is_array($test->parameters) ? $test->parameters : json_decode($test->parameters ?? '{}', true);
        $manual = json_decode($test->manual_record ?? '{}', true);
        $specs = collect($step['test_report']['measurements'] ?? [])->keyBy('id');
        $readings = [];
        foreach ((array) ($parameters['steps'] ?? []) as $part) {
            foreach ((array) ($part['measurements'] ?? []) as $reading) {
                if (is_array($reading)) {
                    $readings[] = $reading + ['step_verdict' => $part['verdict'] ?? null];
                }
            }
        }
        $readings = $readings ?: ($parameters['measurements'] ?? []);
        $readings = $readings ?: ($manual['measurements'] ?? []);
        $people = collect([$test->tester_id ?? null, $test->operator_id, $test->reviewed_by ?? null, $test->received_by ?? null])
            ->map(fn ($id) => $names->get($id))->filter()->unique()->values()->all();
        $base = [
            'step_no' => $test->step_no, 'cycle' => $test->cycle, 'role' => '测试', 'people' => $people,
            'time' => $this->time($test->tested_at, 'UTC'),
        ];
        $rows = [];
        $overall = $this->verdict($test->verdict);
        foreach ((array) $readings as $reading) {
            if (! is_array($reading)) {
                continue;
            }
            $id = $this->text($reading['id'] ?? $reading['name'] ?? null);
            $spec = $specs->get($id, []);
            $unit = $this->text($reading['unit'] ?? $spec['unit'] ?? null);
            if (filled($spec['unit'] ?? null) && $unit !== $spec['unit']) {
                $spec = [];
            }
            $low = $reading['low'] ?? $reading['min'] ?? $reading['spec_min'] ?? $spec['min'] ?? null;
            $high = $reading['high'] ?? $reading['max'] ?? $reading['spec_max'] ?? $spec['max'] ?? null;
            $value = $reading['value'] ?? null;
            $verdict = $reading['verdict'] ?? $reading['passed'] ?? null;
            if ($verdict === null && is_numeric($value) && (is_numeric($low) || is_numeric($high))) {
                $verdict = (! is_numeric($low) || $value >= $low) && (! is_numeric($high) || $value <= $high);
            }
            $rows[] = $base + [
                'item' => $this->text($reading['name'] ?? $id) ?: '测试项',
                'standard' => $this->range($low, $high, $unit) ?: $this->text($reading['expected'] ?? null),
                'value' => $this->withUnit($value, $unit),
                'verdict' => $this->verdict($verdict ?? $reading['step_verdict'] ?? $test->verdict),
            ];
        }
        if (! $rows || ($overall !== '合格' && ! in_array($overall, array_column($rows, 'verdict'), true))) {
            $rows[] = $base + ['item' => '测试结论', 'standard' => '', 'value' => '', 'verdict' => $overall];
        }

        return $rows;
    }

    private function inspectionRow(object $row, Collection $names): array
    {
        $value = $row->numeric_value_scaled !== null ? InspectionDefinition::formatScaled((int) $row->numeric_value_scaled) : $row->numeric_value;

        return [
            'step_no' => $row->step_no, 'cycle' => $row->cycle, 'role' => $row->inspector_role === 'ipqc' ? 'IPQC' : '自检',
            'action_id' => $row->action_id, 'item_id' => $row->item_id,
            'item' => $row->item_label,
            'standard' => $this->range($row->spec_min, $row->spec_max, $row->unit, $row->spec_min_inclusive, $row->spec_max_inclusive)
                ?: $row->standard_text,
            'value' => $value !== null ? $this->withUnit($value, $row->unit) : $row->text_value,
            'verdict' => $this->verdict($row->verdict), 'time' => $this->time($row->recorded_at),
            'recorded_at_raw' => $row->recorded_at,
            'people' => array_values(array_filter([$names->get($row->recorded_by)])),
        ];
    }

    private function missingChecks(Collection $steps, Collection $tests, Collection $items): bool
    {
        $readings = $items->keyBy(fn ($row) => $row->step_no.':'.$row->action_id.':'.$row->item_id.':'.$row->inspector_role);
        foreach ($steps as $step) {
            if (! empty($step['test']) && ! $tests->contains('step_no', $step['number'])) {
                return true;
            }
            foreach (ProcessInspectionService::sheets(StationActionSequence::actions($step)) as $sheet) {
                foreach ($sheet['parameters']['items'] as $item) {
                    $key = $step['number'].':'.$sheet['id'].':'.$item['id'];
                    if ((! empty($item['required']) && ! $readings->has($key.':self'))
                        || (! empty($item['ipqc_verify']) && ! $readings->has($key.':ipqc'))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function conclusion(Collection $rows, Collection $ipqc, Collection $open, Collection $approved, string $fqc, bool $missing): string
    {
        // Approval covers only its own nonconformance. A later failure must remain visible, even after FQC.
        $zone = config('app.timezone');
        $coveredAt = static function (mixed $clearedAt, mixed $recordedAt) use ($zone): bool {
            if (! filled($clearedAt) || ! filled($recordedAt)) {
                return false;
            }

            return CarbonImmutable::parse($clearedAt, $zone)->gte(CarbonImmutable::parse($recordedAt, $zone));
        };
        $covered = fn ($kind, $step, $cycle, $recordedAt, $item = null) => $approved->contains(fn ($hold) => $hold->kind === $kind
            && $hold->step_no === $step && $hold->inspection_cycle === $cycle && $coveredAt($hold->cleared_at, $recordedAt)
            && (! $item || collect(json_decode($hold->inspection_failures ?? '[]', true))->contains(fn ($ref) => ($ref['action_id'] ?? null) === $item['action_id']
                && ($ref['item_id'] ?? null) === $item['item_id'])));
        $failed = $rows->contains(fn ($row) => $row['verdict'] === '不合格'
            && ($row['role'] !== '自检' || ! $covered(ProcessInspectionService::HOLD_KIND, $row['step_no'], $row['cycle'], $row['recorded_at_raw'] ?? null,
                ['action_id' => $row['action_id'], 'item_id' => $row['item_id']])));
        $failedIpqc = $ipqc->contains(fn ($row) => ! $row->passed && ! $covered('ipqc', $row->step_no, $row->cycle, $row->created_at));

        return match (true) {
            $open->isNotEmpty(), $failed, $failedIpqc => '不合格 NG',
            $approved->isNotEmpty() => '让步放行 CONCESSION',
            $fqc === '合格', ! $missing && ($rows->isNotEmpty() || $ipqc->isNotEmpty()) && ! $rows->contains('verdict', '待判') => '合格 PASS',
            default => '检验中 IN PROGRESS',
        };
    }

    private function verdict(mixed $value): string
    {
        return match (strtolower($this->text($value))) {
            'pass', 'passed', 'ok', 'true', '1', '合格' => '合格',
            'fail', 'failed', 'rework', 'ng', 'false', '0', '不合格' => '不合格',
            default => '待判',
        };
    }

    private function range(mixed $min, mixed $max, ?string $unit, bool $minInclusive = true, bool $maxInclusive = true): string
    {
        $lower = is_numeric($min) ? ($minInclusive ? '≥' : '>').$this->withUnit($min, null) : '';
        $upper = is_numeric($max) ? ($maxInclusive ? '≤' : '<').$this->withUnit($max, null) : '';

        return $this->withUnit(trim($lower.' '.$upper), $unit);
    }

    private function withUnit(mixed $value, ?string $unit): string
    {
        $text = $this->text($value);
        if (is_numeric($text) && str_contains($text, '.') && stripos($text, 'e') === false) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '' ? '' : trim($text.' '.$unit);
    }

    private function text(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? trim((string) $value) : '');
    }

    private function time(mixed $time, ?string $source = null): ?string
    {
        $zone = config('app.timezone');

        return $time ? CarbonImmutable::parse($time, $source ?? $zone)->setTimezone($zone)->toDateTimeString() : null;
    }
}
