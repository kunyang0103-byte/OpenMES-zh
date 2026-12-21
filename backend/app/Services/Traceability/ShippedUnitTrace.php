<?php

namespace App\Services\Traceability;

use App\Enums\ShipmentStatus;
use App\Models\BomItem;
use App\Models\ExecutionMaterialVoucher;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\ShipmentItem;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\StationActionSequence;
use App\Support\UnitSerialisation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ShippedUnitTrace
{
    public const PERMISSION = 'trace.after-sales';

    public const ROLE = 'After Sales';

    public function find(string $serial, User $actor): ?SerialUnit
    {
        Execution::authorize($actor, self::PERMISSION);

        return SerialUnit::where('tenant_id', $actor->tenant_id)
            ->where('serial_no', app(UnitSerialisation::class)->normalize($serial))
            ->whereNotNull('serial_no')->where('status', SerialUnit::STATUS_SHIPPED)
            ->whereNotNull('shipped_at')->first();
    }

    public function details(SerialUnit $unit): array
    {
        $unit->load([
            'workOrder' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
            'workOrder.productType' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
            'workOrder.productRevision' => fn ($q) => $q->withTrashed()->whereHas('productType', fn ($product) => $product->withTrashed()
                ->where('tenant_id', $unit->tenant_id)),
            'carton' => fn ($q) => $q->where('tenant_id', $unit->tenant_id),
            'carton.pallet' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
            'pallet' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
        ]);
        [$card, $plan] = $this->cardAndPlan($unit);
        $revision = $plan['revision'] ?? null;
        [$materials, $tree] = $this->materialsAndTree($unit, plan: $plan);

        return $this->isoTimes([
            'serial' => $unit->serial_no,
            'order' => $unit->workOrder?->order_no,
            'product' => $unit->workOrder?->productType?->name,
            'product_revision' => $revision ?? $unit->workOrder?->process_snapshot['revision']['revision_code']
                ?? $unit->workOrder?->productRevision?->revision_code,
            'materials' => $materials,
            'material_tree' => $tree,
            'order_consumable_batches' => $this->orderConsumableBatches($unit, internal: false),
            'process_inspections' => $this->inspections($unit, $card, $plan),
            'tests' => $this->tests($unit, $card),
            'reworks' => $card ? $this->reworks($unit, $card->id) : [],
            'bad_part_cases' => $card ? $this->unitBadPartCases($unit, $card->id) : [],
            'shipment' => $this->shipment($unit, $card),
            'packing' => ['carton' => $unit->carton?->carton_no, 'pallet' => $unit->pallet?->pallet_no ?? $unit->carton?->pallet?->pallet_no],
            'shipped_at' => $unit->shipped_at->toIso8601String(),
        ]);
    }

    /** Query-builder timestamps otherwise reach the browser as timezone-less SQL values. */
    public function isoTimes(mixed $value, mixed $key = null): mixed
    {
        if (in_array($key, ['measurements', 'parameters', 'checks', 'production_record', 'observations', 'fqc_results'], true)) {
            return $value;
        }
        if ($value instanceof Collection) {
            return $value->map($this->isoTimes(...));
        }
        if (is_array($value) || $value instanceof \stdClass) {
            $result = [];
            foreach ($value as $field => $item) {
                $result[$field] = $this->isoTimes($item, $field);
            }

            return is_array($value) ? $result : (object) $result;
        }
        if (is_string($key) && str_ends_with($key, '_at') && is_string($value)
            && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $value)) {
            // Device runs are explicitly persisted in UTC. Other query-builder dates use plant wall time.
            return CarbonImmutable::parse($value, $key === 'tested_at' ? 'UTC' : config('app.timezone'))->toIso8601String();
        }

        return $value;
    }

    public function qualityHistoryForInternal(SerialUnit $unit, ?object $card = null): array
    {
        $card ??= $this->card($unit);

        return [
            'tests' => $this->tests($unit, $card, internal: true),
            'reworks' => $card ? $this->reworks($unit, $card->id) : [],
            'bad_part_cases' => $card ? $this->unitBadPartCases($unit, $card->id) : [],
        ];
    }

    private function card(SerialUnit $unit): ?object
    {
        return DB::table('execution_cards as c')->join('work_orders as o', 'o.id', '=', 'c.work_order_id')
            ->when($unit->work_order_id !== null, fn ($q) => $q->where('c.work_order_id', $unit->work_order_id))
            ->where('o.tenant_id', $unit->tenant_id)->where('c.serial_unit_id', $unit->id)->first(['c.*']);
    }

    /** The order can move to a newer release after this unit was launched. */
    public function cardAndPlan(SerialUnit $unit): array
    {
        $card = $this->card($unit);
        $releasePlan = $card ? DB::table('execution_releases')->where('id', $card->release_id)
            ->where('work_order_id', $card->work_order_id)->value('plan') : null;

        return [$card, json_decode($releasePlan ?? '{}', true, 512, JSON_THROW_ON_ERROR)];
    }

    public function shipmentForInternal(SerialUnit $unit, ?object $card = null): ?array
    {
        return $this->shipment($unit, $card ?? $this->card($unit), confirmedOnly: false);
    }

    private function shipment(SerialUnit $unit, ?object $card, bool $confirmedOnly = true): ?array
    {
        $pallet = $unit->pallet ?? $unit->carton?->pallet;
        $operator = $confirmedOnly ? '=' : '!=';
        $status = $confirmedOnly ? ShipmentStatus::Confirmed->value : ShipmentStatus::Cancelled->value;
        $manifest = $card ? DB::table('execution_dispatch_units as d')->join('shipments as s', 's.id', '=', 'd.shipment_id')
            ->where('d.card_id', $card->id)->where('s.tenant_id', $unit->tenant_id)->whereNull('s.deleted_at')
            ->where('s.status', $operator, $status)
            ->first(['s.shipment_no', 's.status', 's.erp_reference', 's.erp_outbound_no', 's.transport_mode', 's.carrier',
                's.vehicle_no', 's.driver_name', 's.driver_phone', 's.destination', 's.notes', 's.confirmed_at',
                'd.sales_line_id', 'd.issue_document_id']) : null;
        $sales = $manifest ? DB::table('execution_sales_lines')->where('tenant_key', $unit->tenant_id ?? 0)
            ->where('id', $manifest->sales_line_id)->first(['order_no', 'line_no', 'customer_code']) : null;
        $issueId = $manifest?->issue_document_id;
        if ($manifest) {
            $manifest = (array) $manifest;
            unset($manifest['sales_line_id'], $manifest['issue_document_id']);
        } elseif ($unit->pallet || $unit->carton) {
            $item = ShipmentItem::where('tenant_id', $unit->tenant_id)->whereNotNull('loaded_at')
                ->where(fn ($q) => $q->where('pallet_id', $pallet?->id ?? 0)->orWhere('carton_id', $unit->carton?->id ?? 0))
                ->withWhereHas('shipment', fn ($q) => $q->where('tenant_id', $unit->tenant_id)->where('status', $operator, $status))
                ->latest('loaded_at')->latest('id')->first();
            if ($shipment = $item?->shipment) {
                $manifest = [
                    ...$shipment->only(['shipment_no', 'erp_reference', 'erp_outbound_no', 'transport_mode', 'carrier',
                        'vehicle_no', 'driver_name', 'driver_phone', 'destination', 'notes']),
                    'status' => $shipment->status->value, 'confirmed_at' => $shipment->confirmed_at?->toIso8601String(),
                ];
            }
        }
        if (! $manifest) {
            return null;
        }

        $stock = $card ? DB::table('execution_stock_units as s')->leftJoin('receiving_locations as l', fn ($join) => $join
            ->on('l.id', '=', 's.location_id')->where('l.tenant_id', $unit->tenant_id))
            ->where('s.card_id', $card->id)->first(['s.stock_document_id', 'l.code']) : null;
        $documents = StockDocument::withTrashed()->where('tenant_id', $unit->tenant_id);
        $palletDocuments = $pallet ? (clone $documents)->where('pallet_id', $pallet->id)
            ->whereNotNull('posted_at')->latest('posted_at')->get(['type', 'document_no']) : collect();
        $order = $unit->workOrder;
        $customer = $order?->customer()->withTrashed()->value('name');
        $hasPackingList = $unit->pallet !== null || $unit->carton !== null;

        return [
            ...$manifest,
            'customer_name' => $customer ?? $sales?->customer_code,
            'sales_order_ref' => $sales?->order_no ?? $order?->customer_order_no ?? $manifest['erp_reference'],
            'sales_order_line' => $sales?->line_no,
            'receipt_document_no' => $stock
                ? (clone $documents)->whereKey($stock->stock_document_id)->value('document_no')
                : $palletDocuments->firstWhere('type', StockDocument::TYPE_PRODUCT_RECEIPT)?->document_no,
            'issue_document_no' => $issueId
                ? (clone $documents)->whereKey($issueId)->value('document_no')
                : $palletDocuments->firstWhere('type', StockDocument::TYPE_PRODUCT_ISSUE)?->document_no,
            'fg_bin_code' => $stock?->code,
            'pallet_code' => $pallet?->pallet_no,
            'carton_code' => $unit->carton?->carton_no,
            'packing_list_available' => $hasPackingList,
            'packing_list_url' => $confirmedOnly && $hasPackingList ? route('after-sales.packing-list', ['serial' => $unit->serial_no], false) : null,
        ];
    }

    private function tests(SerialUnit $unit, ?object $card, bool $internal = false): Collection
    {
        $history = $unit->history();
        if (! $card) {
            return $history->get()->filter(fn ($record) => ($record->parameters['event'] ?? '') === 'test')
                ->map(fn ($record) => [
                    'id' => $record->id, 'verdict' => $record->result, 'run_key' => $record->parameters['run_id'] ?? null,
                    'tested_at' => $record->processed_at?->toIso8601String(), 'cycle' => $record->parameters['cycle'] ?? null,
                    'source' => $record->parameters['source'] ?? null, 'sha256' => $record->parameters['sha256'] ?? null,
                    'measurements' => $this->measurements($record->parameters),
                ])->values();
        }

        $runs = $this->testRuns($unit, $card->id)->orderBy('t.tested_at')
            ->get(['t.id', 't.history_id', 't.step_no', 't.cycle', 't.run_key', 't.verdict', 't.tested_at', 't.source', 't.evidence_path', 't.evidence_sha256']);
        $historyIds = $runs->pluck('history_id');
        $records = $history->whereIn('id', $historyIds)->get(['id', 'parameters'])->keyBy('id');
        $reports = $this->recordedTestReports($unit, $card->id)
            ?->get(['r.history_id', 'r.filename', 'r.sha256', 'r.manual_record'])->keyBy('history_id') ?? collect();

        return $runs->map(function ($run) use ($reports, $records, $unit, $internal) {
            $report = $reports->get($run->history_id);
            $sha256 = $report?->sha256 ?? ($run->evidence_path ? $run->evidence_sha256 : null);
            $measurements = $this->measurements($records->get($run->history_id)?->parameters ?? []);
            $manual = json_decode($report?->manual_record ?? '{}', true);
            $metadata = (array) $run;
            unset($metadata['evidence_path']);

            return [
                ...$metadata, 'filename' => $report?->filename, 'evidence_sha256' => $sha256, 'sha256' => $sha256,
                'measurements' => $measurements ?: ($manual['measurements'] ?? []),
                'evidence' => ! $internal && ($report || $sha256) ? route('after-sales.evidence', ['serial' => $unit->serial_no, 'test' => $run->id]) : null,
            ];
        });
    }

    public function testEvidence(SerialUnit $unit, int $testId): ?array
    {
        $card = $this->card($unit);
        $run = $card ? $this->testRuns($unit, $card->id)->where('t.id', $testId)->first(['t.evidence_path', 't.evidence_sha256']) : null;
        if (! $run) {
            return null;
        }

        return [
            'run' => $run,
            'report' => $this->recordedTestReports($unit, $card->id)?->where('t.id', $testId)->first(['r.*']),
        ];
    }

    private function testRuns(SerialUnit $unit, int $cardId): Builder
    {
        return DB::table('execution_tests as t')->join('unit_step_history as h', 'h.id', '=', 't.history_id')
            ->where('h.serial_unit_id', $unit->id)->where('t.card_id', $cardId);
    }

    private function recordedTestReports(SerialUnit $unit, int $cardId): ?Builder
    {
        if (! Schema::hasTable('execution_test_reports') || ! Schema::hasTable('execution_test_tasks')) {
            return null;
        }

        return $this->testRuns($unit, $cardId)->join('execution_test_reports as r', 'r.history_id', '=', 'h.id')
            ->join('execution_test_tasks as task', 'task.id', '=', 'r.task_id')
            ->whereColumn('task.card_id', 't.card_id')->whereColumn('task.step_no', 't.step_no')->whereColumn('task.cycle', 't.cycle')
            ->where('r.tenant_key', $unit->tenant_id ?? 0)->where('r.status', 'recorded');
    }

    private function measurements(array $parameters): array
    {
        return collect($parameters['steps'] ?? [])->flatMap(fn ($step) => $step['measurements'] ?? [])
            ->values()->all() ?: array_values($parameters['measurements'] ?? []);
    }

    public function inspectionsForInternal(SerialUnit $unit, ?object $card = null, ?array $plan = null): array
    {
        if ($plan === null) {
            [$card, $plan] = $this->cardAndPlan($unit);
        }

        return $this->inspections($unit, $card, $plan, internal: true);
    }

    private function inspections(SerialUnit $unit, ?object $card, array $plan, bool $internal = false): array
    {
        $precision = [];
        foreach ($plan['steps'] ?? [] as $step) {
            foreach (ProcessInspectionService::sheets(StationActionSequence::actions($step)) as $sheet) {
                foreach ($sheet['parameters']['items'] as $item) {
                    $precision[$step['number']][$sheet['id']][$item['id']] = $item['precision'] ?? null;
                }
            }
        }
        $actors = $this->actors($unit);
        $passes = $card ? DB::table('execution_passes as p')
            ->leftJoinSub(clone $actors, 'starter', 'starter.id', '=', 'p.started_by')
            ->leftJoinSub(clone $actors, 'finisher', 'finisher.id', '=', 'p.finished_by')
            ->where('p.card_id', $card->id)->orderBy('p.step_no')->orderBy('p.cycle')
            ->get(['p.step_no', 'p.cycle', 'p.started_at', 'p.finished_at', 'p.invalidated_at', 'p.checks', 'p.production_record',
                'starter.name as started_by_name', 'finisher.name as finished_by_name'])
            ->map(function ($pass) {
                $record = json_decode($pass->production_record ?? '{}', true);

                return [...(array) $pass, 'checks' => json_decode($pass->checks ?? '[]', true),
                    'production_record' => $record, 'action_fields' => $record['fields'] ?? [], 'actions' => $record['action_records'] ?? []];
            })->all() : [];
        $ipqc = $card ? DB::table('execution_ipqc as i')->leftJoinSub(clone $actors, 'actor', 'actor.id', '=', 'i.inspector_id')
            ->where('i.card_id', $card->id)->orderBy('i.step_no')->orderBy('i.cycle')->orderBy('i.id')
            ->get(['i.id', 'i.step_no', 'i.cycle', 'i.passed', 'i.observations', 'i.created_at', 'actor.name as inspector_name'])->all() : [];
        $concessions = $card ? DB::table('execution_holds as h')->leftJoinSub(clone $actors, 'approver', 'approver.id', '=', 'h.concession_approved_by')
            ->where('h.batch_id', $card->batch_id)->where(fn ($q) => $q->whereNull('h.card_id')->orWhere('h.card_id', $card->id))
            ->where('h.disposition_type', 'concession')->whereNotNull('h.cleared_at')->orderBy('h.id')
            ->get(['h.id', 'h.kind', 'h.step_no', 'h.inspection_cycle', 'h.disposition_type', 'h.concession_ref',
                'h.concession_approved_by', 'approver.name as approver_name', 'h.cleared_at', 'h.clear_reason'])->all() : [];
        $inspectionResults = $card ? $this->inspectionQuery(ProcessInspectionService::RESULTS, $unit, $card->id)
            ?->leftJoinSub(clone $actors, 'recorder', 'recorder.id', '=', ProcessInspectionService::RESULTS.'.recorded_by')->get([
                ProcessInspectionService::RESULTS.'.id', 'step_no', 'cycle', 'action_id', 'item_id', 'item_label', 'item_type',
                'numeric_value', 'text_value', 'unit', 'inspector_role', 'spec_min', 'spec_max', 'spec_min_inclusive', 'spec_max_inclusive',
                'standard_text', 'method_tool', 'category', 'required', 'verdict', 'note', 'recorded_at', 'invalidated_at', 'recorder.name as recorder_name',
            ])->map(fn ($row) => (object) [...(array) $row, 'precision' => $precision[$row->step_no][$row->action_id][$row->item_id] ?? null]) : null;

        return [
            'passes' => $passes,
            'ipqc' => $ipqc,
            'concessions' => $concessions,
            'fqc_at' => $card?->fqc_at,
            'fqc_by_name' => $card?->fqc_by ? (clone $actors)->where('id', $card->fqc_by)->first()?->name : null,
            'fqc_results' => json_decode($card?->fqc_results ?? '[]', true),
            'inspection_results' => $inspectionResults?->where('inspector_role', 'self')->values()->all() ?? [],
            'ipqc_items' => $inspectionResults?->where('inspector_role', 'ipqc')->values()->all() ?? [],
            'crew_checkins' => $card ? $this->inspectionQuery('execution_step_crew_checkins', $unit, $card->id)?->get()->all() ?? [] : [],
            'inspection_evidences' => $card ? $this->inspectionQuery('execution_inspection_evidences', $unit, $card->id)?->get([
                'id', 'step_no', 'cycle', 'action_id', 'item_id', 'mime_type', 'size_bytes', 'sha256', 'original_name', 'source', 'uploaded_at', 'invalidated_at',
            ])->map(fn ($row) => [...(array) $row, 'download_url' => $internal
                ? route('mes-execution.trace-evidence', ['evidence' => $row->id], false)
                : route('after-sales.inspection-evidence', ['id' => $row->id, 'serial' => $unit->serial_no], false),
            ])->all() ?? [] : [],
            'inspection_signatures' => $card ? $this->inspectionQuery('execution_inspection_signatures', $unit, $card->id)
                ?->leftJoinSub($actors, 'actor', 'actor.id', '=', 'execution_inspection_signatures.signer_id')->get([
                    'execution_inspection_signatures.id', 'step_no', 'cycle', 'action_id', 'role_type', 'role_label', 'station_id',
                    'method', 'payload_digest', 'signed_at', 'invalidated_at', 'actor.name as signer_name',
                ])->all() ?? [] : [],
        ];
    }

    public function inspectionEvidence(SerialUnit $unit, int $id): ?object
    {
        $card = $this->card($unit);

        return $card ? $this->inspectionQuery('execution_inspection_evidences', $unit, $card->id)
            ?->where('id', $id)->first(['disk', 'path', 'sha256']) : null;
    }

    private function inspectionQuery(string $table, SerialUnit $unit, int $cardId): ?Builder
    {
        return Schema::hasTable($table) ? DB::table($table)
            ->where(['tenant_id' => $unit->tenant_id, 'serial_unit_id' => $unit->id, 'card_id' => $cardId])
            ->orderBy('step_no')->orderBy('cycle')->orderBy($table.'.id') : null;
    }

    private function actors(SerialUnit $unit): Builder
    {
        return DB::table('users')->where('tenant_id', $unit->tenant_id)->select('id', 'name');
    }

    private function reworks(SerialUnit $unit, int $cardId): Collection
    {
        $actors = $this->actors($unit);
        $reworks = DB::table('execution_reworks as r')
            ->leftJoinSub(clone $actors, 'opener', 'opener.id', '=', 'r.opened_by')
            ->leftJoinSub($actors, 'claimant', 'claimant.id', '=', 'r.claimed_by')
            ->where('r.card_id', $cardId)->orderBy('r.id')->get(['r.id', 'r.target_step', 'r.test_step', 'r.reason', 'r.repair_notes',
                'r.status', 'r.created_at', 'r.repaired_at', 'r.closed_at', 'opener.name as opened_by_name', 'claimant.name as claimed_by_name']);
        $cases = $this->badPartCases($unit, $cardId, $reworks->pluck('id'));

        return $reworks->map(fn ($row) => [
            ...(array) $row,
            'actor_name' => $row->claimed_by_name ?? $row->opened_by_name,
            'bad_part_case' => $cases->get($row->id)?->first(),
            'bad_part_cases' => $cases->get($row->id)?->all() ?? [],
        ]);
    }

    private function badPartCases(SerialUnit $unit, int $cardId, Collection $reworkIds): Collection
    {
        $results = collect();
        foreach (['execution_bad_part_cases', 'bad_part_cases'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $columns = Schema::getColumnListing($table);
            $fields = ['id', 'case_no', 'status', 'reason', 'defect_reason', 'disposition', 'quarantine_disposition', 'closed_at'];
            if ($table === 'execution_bad_part_cases') {
                $fields[] = 'quarantine_bin_code';
            }
            $fields = array_intersect($fields, $columns);
            $cases = DB::table($table)->orderBy($table.'.id');
            foreach (['tenant_id' => $unit->tenant_id, 'serial_unit_id' => $unit->id, 'card_id' => $cardId, 'deleted_at' => null] as $scope => $value) {
                if (in_array($scope, $columns, true)) {
                    $cases->where($table.'.'.$scope, $value);
                }
            }
            if (in_array('rework_id', $columns, true)) {
                $linked = $cases->whereIn('rework_id', $reworkIds)->get(['rework_id', ...$fields]);
            } elseif (Schema::hasColumn('execution_reworks', 'bad_part_case_id')) {
                $linked = $cases->join('execution_reworks as r', 'r.bad_part_case_id', '=', $table.'.id')->whereIn('r.id', $reworkIds)
                    ->get(['r.id as rework_id', ...array_map(fn ($field) => $table.'.'.$field, $fields)]);
            } else {
                continue;
            }
            $results = $results->concat($table === 'execution_bad_part_cases' ? $linked->map($this->withBadPartDisposition(...)) : $linked);
        }

        return $results->groupBy('rework_id');
    }

    private function unitBadPartCases(SerialUnit $unit, int $cardId): Collection
    {
        $table = 'execution_bad_part_cases';

        return DB::table($table)->where('tenant_id', $unit->tenant_id)
            ->where('serial_unit_id', $unit->id)->where('card_id', $cardId)->whereNull('deleted_at')
            ->orderBy('id')->get(array_intersect(
                ['id', 'case_no', 'status', 'rework_id', 'defect_reason', 'reason', 'disposition', 'quarantine_disposition', 'closed_at', 'quarantine_bin_code'],
                Schema::getColumnListing($table),
            ))->map(fn ($row) => (array) $this->withBadPartDisposition($row) + ['reason' => null]);
    }

    private function withBadPartDisposition(object $case): object
    {
        $bin = trim($case->quarantine_bin_code ?? '');
        unset($case->quarantine_bin_code);
        $case->disposition = match ($case->quarantine_disposition ?? null) {
            'scrapped' => '报废',
            'returned_to_supplier' => '退回供应商',
            'reinspected_ok' => '复检合格回库',
            default => $case->disposition ?? null,
        };
        if (blank($case->disposition)) {
            $case->disposition = match ($case->status ?? null) {
                'closed' => ($bin !== '' ? "隔离区 {$bin} · " : '').'换件复检关闭',
                'retested' => '换件已复检',
                'reinstalled' => '已隔离换件待复检',
                'reissued' => '已补发待换件',
                'reissue_requested' => '已隔离待补发换件',
                'quarantined' => $bin !== '' ? "已入隔离区 {$bin}" : '已入待处理隔离区',
                'cancelled' => '已取消',
                default => '已登记待隔离',
            };
        }

        return $case;
    }

    public function materials(SerialUnit $unit, ?User $actor = null): array
    {
        $orders = $actor ? WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor) : null;

        return $this->materialsAndTree($unit, $orders)[0];
    }

    /** These batches were signed for the order, without a per-unit installation record. */
    public function orderConsumableBatches(SerialUnit $unit, bool $internal = false): array
    {
        if (! $unit->work_order_id) {
            return [];
        }

        return $this->signedConsumables($unit->tenant_id, $internal)
            ->where('t.work_order_id', $unit->work_order_id)
            ->addSelect(['m.id as material_id', 'm.code as material_code', 'm.name as material_name', 'm.unit_of_measure',
                'vl.uom', 'ml.id as lot_id', 'ml.lot_number', 'ml.supplier_lot_no'])
            ->get()->map(function (object $row) use ($internal) {
                $transfer = $this->transferData($row, $internal);

                return $transfer + [
                    'material_id' => $row->material_id, 'material_code' => $row->material_code, 'material_name' => $row->material_name,
                    'uom' => $row->uom ?? $row->unit_of_measure, 'lot_id' => $row->lot_id, 'lot_number' => $row->lot_number,
                    'supplier_lot' => $row->supplier_lot_no,
                    'net_qty' => round(max(0.0, $transfer['qty_received'] - $transfer['qty_returned']), 4),
                ];
            })->all();
    }

    private function signedConsumables(?int $tenantId, bool $internal): Builder
    {
        return $this->postedTransfers($tenantId, $internal)
            ->join('material_lots as ml', 'ml.id', '=', 't.material_lot_id')
            ->join('materials as m', 'm.id', '=', 'ml.material_id')
            ->where('ml.tenant_id', $tenantId)->where('m.tenant_id', $tenantId)
            ->whereNotNull('t.signed_at')
            ->where(fn ($q) => $q->where('vl.supply_mode', BomItem::SUPPLY_FACTORY_CONSUMABLE)->orWhere('vl.is_consumable', true));
    }

    public function lotOrderIssues(MaterialLot $lot, EloquentBuilder $orders): Collection
    {
        $unitCount = SerialUnit::where('tenant_id', $lot->tenant_id)
            ->whereColumn('serial_units.work_order_id', 't.work_order_id')->selectRaw('count(*)');

        return $this->postedTransfers($lot->tenant_id, internal: true)
            ->leftJoin('product_types as p', fn ($join) => $join->on('p.id', '=', 'o.product_type_id')->where('p.tenant_id', $lot->tenant_id))
            ->where('t.material_lot_id', $lot->id)->whereIn('t.work_order_id', (clone $orders)->select('id'))
            ->addSelect(['t.work_order_id', 'o.order_no', 'o.status as order_status', 'p.code as product_code', 'p.name as product_name'])
            ->selectSub($unitCount, 'unit_count')
            ->get()->map(fn (object $row) => $this->transferData($row, internal: true) + [
                'work_order_id' => $row->work_order_id, 'order_no' => $row->order_no, 'order_status' => $row->order_status,
                'product_code' => $row->product_code, 'product_name' => $row->product_name, 'unit_count' => (int) $row->unit_count,
            ]);
    }

    /** Historical transfers survive soft deletion. Only internal queries read staff and voucher identifiers. */
    private function postedTransfers(?int $tenantId, bool $internal): Builder
    {
        $transfers = DB::table('execution_transfers as t')
            ->join('execution_material_voucher_lines as vl', 'vl.id', '=', 't.voucher_line_id')
            ->join('execution_material_vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->join('stock_documents as sd', 'sd.id', '=', 't.stock_document_id')
            ->join('work_orders as o', 'o.id', '=', 't.work_order_id')
            ->whereColumn('v.work_order_id', 't.work_order_id')
            ->where('vl.tenant_id', $tenantId)->where('v.tenant_id', $tenantId)
            ->where('sd.tenant_id', $tenantId)->where('o.tenant_id', $tenantId)
            ->where('v.status', '!=', ExecutionMaterialVoucher::CANCELLED)->where('sd.status', StockDocument::STATUS_POSTED)
            ->orderBy('t.id')->select(['t.id as transfer_id', 'vl.step_no', 'vl.supply_mode', 'vl.is_consumable',
                't.quantity', 't.received_qty', 't.supplemented_qty', 't.returned_qty', 't.signed_at']);
        if ($internal) {
            $transfers->leftJoin('users as issuer', fn ($join) => $join->on('issuer.id', '=', 't.issued_by')->where('issuer.tenant_id', $tenantId))
                ->leftJoin('users as signer', fn ($join) => $join->on('signer.id', '=', 't.signed_by')->where('signer.tenant_id', $tenantId))
                ->addSelect(['v.voucher_no', 'issuer.name as issued_by_name', 'signer.name as signed_by_name']);
        }

        return $transfers;
    }

    private function transferData(object $row, bool $internal): array
    {
        $received = $row->signed_at === null ? 0 : (float) ($row->received_qty ?? $row->quantity) + (float) $row->supplemented_qty;
        $mode = $row->supply_mode;
        if ($row->is_consumable && in_array($mode, [null, '', BomItem::SUPPLY_FACTORY_BIND], true)) {
            $mode = BomItem::SUPPLY_FACTORY_CONSUMABLE;
        }

        return [
            'transfer_id' => $row->transfer_id, 'step_no' => $row->step_no, 'supply_mode' => $mode,
            'qty_issued' => (float) $row->quantity, 'qty_received' => round($received, 4), 'qty_returned' => (float) $row->returned_qty,
            'signed_at' => $row->signed_at === null ? null : CarbonImmutable::parse($row->signed_at)->toAtomString(),
            ...($internal ? [
                'voucher_no' => $row->voucher_no, 'issued_by_name' => $row->issued_by_name, 'signed_by_name' => $row->signed_by_name,
            ] : []),
        ];
    }

    /** Count exactly the same signed rows that opening a child's dossier would show. */
    private function childOrders(?int $tenantId, array $orderIds, EloquentBuilder $visibleOrders): Collection
    {
        if (! $orderIds) {
            return collect();
        }
        $counts = $this->signedConsumables($tenantId, internal: false)
            ->whereIn('t.work_order_id', $orderIds)->reorder()->groupBy('t.work_order_id')
            ->select('t.work_order_id')->selectRaw('count(*) as batch_count');

        return (clone $visibleOrders)->whereIn('work_orders.id', $orderIds)
            ->leftJoinSub($counts, 'batches', 'batches.work_order_id', '=', 'work_orders.id')
            ->get(['work_orders.id', 'work_orders.order_no', 'batches.batch_count'])->keyBy('id');
    }

    private function stepNames(SerialUnit $unit, array $parentIds, Collection $childOrders, ?array $plan): array
    {
        $names = [];
        if ($plan !== null) {
            $names[$unit->id] = array_column($plan['steps'] ?? [], 'name', 'number');
            unset($parentIds[$unit->id]);
        }
        if ($parentIds) {
            $plans = DB::table('execution_cards as c')->join('execution_releases as r', 'r.id', '=', 'c.release_id')
                ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->where('u.tenant_id', $unit->tenant_id)->whereIn('u.id', array_keys($parentIds))
                ->whereIn('c.work_order_id', [$unit->work_order_id, ...$childOrders->keys()])
                ->whereColumn('c.work_order_id', 'u.work_order_id')->whereColumn('r.work_order_id', 'c.work_order_id')
                ->pluck('r.plan', 'u.id');
            foreach ($plans as $parent => $json) {
                $names[$parent] = array_column(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['steps'] ?? [], 'name', 'number');
            }
        }

        return $names;
    }

    /** Keep the legacy breadth-first list and build the nested tree from the same bindings. */
    public function materialsAndTree(SerialUnit $unit, ?EloquentBuilder $visibleOrders = null, ?array $plan = null): array
    {
        // Keep a direct binding visible on its parent, but stop before entering a restricted source order.
        $visibleUnits = $visibleOrders ? SerialUnit::where('tenant_id', $unit->tenant_id)
            ->whereIn('work_order_id', (clone $visibleOrders)->select('id'))->select('id') : null;
        $visibleOrders ??= WorkOrder::withTrashed()->where('tenant_id', $unit->tenant_id);
        $batches = DB::table('batches')->whereIn('work_order_id', (clone $visibleOrders)->select('id'))->select('id');
        $seen = [$unit->id => true];
        $frontier = [$unit->id];
        $allEdges = [];
        $stepParents = [];
        $orderIds = [];
        $hasPreassembly = Schema::hasTable('execution_preassembly_bindings');
        $hasDetach = $hasPreassembly && Schema::hasColumn('execution_preassembly_bindings', 'detached_at');
        while ($frontier !== []) {
            $bindings = SerialUnitComponent::where('tenant_id', $unit->tenant_id)->whereIn('serial_unit_id', $frontier)
                ->when($visibleUnits, fn ($q) => $q->whereIn('serial_unit_id', $visibleUnits))
                ->with([
                    'material' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
                    'materialLot' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
                    'componentUnit' => fn ($q) => $q->where('tenant_id', $unit->tenant_id),
                    'unit' => fn ($q) => $q->where('tenant_id', $unit->tenant_id),
                    'batchStep' => fn ($q) => $q->withTrashed()->whereIn('batch_id', $batches)->select('id', 'step_number', 'name'),
                ])->orderBy('id')->get();
            $edges = [];
            foreach ($bindings as $binding) {
                $child = $binding->componentUnit;
                $edges[] = [$binding->serial_unit_id, $child?->id, $child?->work_order_id, [
                    'id' => $binding->id, 'parent' => $binding->unit?->display_id, 'identifier' => $binding->identifier,
                    'step_no' => $binding->batchStep?->step_number, 'step_name' => $binding->batchStep?->name,
                    'uom' => $binding->material?->unit_of_measure,
                    'component_serial' => $child?->serial_no, 'component_sn' => $child?->display_id, 'material' => $binding->material?->code,
                    'captured_tracking_type' => $binding->captured_tracking_type
                        ?? ($binding->component_serial_unit_id ? 'serial' : ($binding->material_lot_id ? 'batch' : 'none')),
                    'name' => $binding->material?->name, 'lot_number' => $binding->materialLot?->lot_number,
                    'supplier_lot' => $binding->materialLot?->supplier_lot_no, 'quantity' => $binding->quantity,
                    'bound_at' => $binding->bound_at?->toIso8601String(), 'unbound_at' => $binding->unbound_at?->toIso8601String(),
                    'removed' => $binding->unbound_at !== null, 'detached' => false,
                ]];
            }
            if ($hasPreassembly) {
                $modules = DB::table('execution_preassembly_bindings as binding')
                    ->join('execution_preassembly_parts as part', 'part.id', '=', 'binding.preassembly_part_id')
                    ->join('execution_cards as source', 'source.id', '=', 'part.source_card_id')
                    ->join('execution_cards as destination', 'destination.id', '=', 'binding.card_id')
                    ->join('serial_units as child', 'child.id', '=', 'source.serial_unit_id')
                    ->join('serial_units as parent', 'parent.id', '=', 'destination.serial_unit_id')
                    ->where('parent.tenant_id', $unit->tenant_id)->where('child.tenant_id', $unit->tenant_id)
                    ->whereIn('parent.id', $frontier)
                    ->when($visibleUnits, fn ($q) => $q->whereIn('parent.id', $visibleUnits))
                    ->orderBy('binding.id')->get(array_filter([
                        'binding.id', 'binding.bound_at', 'binding.step_no', 'part.code',
                        'child.id as child_id', 'child.serial_no', 'child.psn', 'child.work_order_id',
                        'parent.id as parent_id', 'parent.serial_no as parent_sn', 'parent.psn as parent_psn',
                        $hasDetach ? 'binding.detached_at' : null,
                    ]));
                foreach ($modules as $module) {
                    $detachedAt = $module->detached_at ?? null;
                    $edges[] = [$module->parent_id, $module->child_id, $module->work_order_id, [
                        'id' => 'preassembly-'.$module->id, 'parent' => $module->parent_sn ?? $module->parent_psn,
                        'step_no' => $module->step_no, 'step_name' => null, 'uom' => null,
                        'identifier' => $module->code, 'component_serial' => $module->serial_no, 'component_sn' => $module->serial_no ?? $module->psn,
                        'material' => null, 'name' => "\u{9884}\u{88C5}\u{6A21}\u{7EC4}", 'lot_number' => null, 'supplier_lot' => null, 'quantity' => 1,
                        'bound_at' => $module->bound_at, 'unbound_at' => $detachedAt, 'removed' => false, 'detached' => $detachedAt !== null,
                    ]];
                }
            }

            $frontier = [];
            foreach ($edges as [$parent, $child, $orderId, $row]) {
                $allEdges[] = [$parent, $child, $orderId, $row];
                if ($orderId !== null) {
                    $orderIds[$orderId] = $orderId;
                }
                if ($row['step_no'] !== null) {
                    $stepParents[$parent] = true;
                }
                if ($child && ! $row['unbound_at'] && ! isset($seen[$child])) {
                    $seen[$child] = true;
                    $frontier[] = $child;
                }
            }
        }

        $orders = $this->childOrders($unit->tenant_id, array_values($orderIds), $visibleOrders);
        $names = $this->stepNames($unit, $stepParents, $orders, $plan);
        $rows = [];
        $children = [];
        foreach ($allEdges as [$parent, $child, $orderId, $row]) {
            $order = $orders->get($orderId);
            $row['step_name'] = $names[$parent][$row['step_no']] ?? $row['step_name'];
            $row['is_subassembly'] = $orderId !== null;
            $row['child_order_no'] = $order?->order_no;
            $row['child_consumable_count'] = (int) ($order?->batch_count ?? 0);
            $rows[] = $row;
            $children[$parent][] = [$row, $child];
        }

        return [$rows, $this->materialChildren($children, $unit->id, [])];
    }

    private function materialChildren(array &$children, int $parentId, array $ancestors): array
    {
        $ancestors[$parentId] = true;
        $result = [];
        foreach ($children[$parentId] ?? [] as [$row, $child]) {
            $result[] = [
                ...$row,
                'children' => $child && ! $row['unbound_at'] && ! isset($ancestors[$child])
                    ? $this->materialChildren($children, $child, $ancestors) : [],
            ];
        }

        return $result;
    }
}
