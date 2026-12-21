<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\IssueType;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Services\Execution\Execution;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Quality\ComponentRecoveryService;
use App\Services\Quality\ExecutionIssueRouting;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\LotWhereUsedService;
use App\Services\Traceability\SerialTraceService;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ProductionContainmentController extends Controller
{
    public function index(Request $request, LotWhereUsedService $trace, ShippedUnitTrace $serialTrace, ExecutionIssueRouting $issues)
    {
        $actor = $request->user();
        $quality = Execution::can($actor, Execution::QUALITY);
        $operate = Execution::can($actor, Execution::OPERATE);
        $areas = ExecutionIssueRouting::areas($actor);
        abort_unless($quality || $operate || $areas !== [], 403);

        $query = $request->validate(['lot' => ['nullable', 'string', 'max:100'], 'serial' => ['nullable', 'string', 'max:255']]);
        $lot = $quality && ! empty($query['lot'])
            ? MaterialLot::where('tenant_id', $actor->tenant_id)->where('lot_number', $query['lot'])->first() : null;
        $unit = empty($query['serial']) ? null : Execution::lookup($query['serial'], $actor);
        if ($unit) {
            Execution::order((int) $unit->work_order_id, $actor, false);
        }
        $impact = $lot ? $trace->whereUsed($lot, exactBindings: true) : null;
        $stop = $lot ? MaterialLotStopService::open($lot->id)->first(['id']) : null;
        $stopHistory = $lot ? DB::table('execution_lot_stops')->where('material_lot_id', $lot->id)->latest('id')
            ->get(['id', 'reason', 'stopped_by', 'stopped_at', 'released_by', 'released_at', 'release_reason']) : [];
        $recoveries = $unit ? $unit->components()->leftJoin('execution_component_recoveries as r', 'r.binding_id', '=', 'serial_unit_components.id')
            ->get(['serial_unit_components.id', 'identifier', 'quantity', 'unbound_at', 'r.approved_at', 'r.removed_at', 'r.decision', 'r.recovered_lot_id'])
            : [];
        $records = $corrections = [];
        if ($quality && $unit) {
            $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
            $records = $card ? DB::table('execution_passes')->where('card_id', $card->id)->whereNotNull('finished_at')->orderBy('id')
                ->get(['id', 'step_no', 'cycle', 'production_record'])->map(function ($record) {
                    $record->fields = json_decode($record->production_record ?? '{}', true)['fields'] ?? [];
                    unset($record->production_record);

                    return $record;
                })->filter(fn ($record) => $record->fields !== [])->values() : [];
            $corrections = $card ? DB::table('execution_record_corrections')->whereIn('pass_id', $records->pluck('id'))
                ->orderBy('id')->get() : [];
            foreach ($corrections as $correction) {
                $records->firstWhere('id', $correction->pass_id)->fields[$correction->field_key] = $correction->corrected_value;
            }
        }

        return Inertia::render('trace/Containment', [
            'quality' => $quality, 'operate' => $operate, 'query' => $query, 'impact' => $impact,
            'stop' => $stop, 'stopHistory' => $stopHistory,
            'unit' => $unit?->only('id', 'serial_no', 'psn', 'status'),
            'unitParts' => $quality && $unit ? $serialTrace->materials($unit, $actor) : [],
            'recoveries' => $recoveries, 'workRecords' => $records, 'corrections' => $corrections,
            'issueTypes' => $unit ? IssueType::where('tenant_id', $actor->tenant_id)->active()->orderBy('name')->get(['id', 'name']) : [],
            'queue' => $areas !== [] ? $issues->queue($actor)->withQueryString() : null,
        ]);
    }

    public function stop(Request $request, int $lot, MaterialLotStopService $service)
    {
        Execution::authorize($request->user(), Execution::QUALITY);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        $row = $this->lot($request, $lot);
        $service->stop($row, $reason, $request->user());

        return back();
    }

    public function approval(Request $request, int $binding, ComponentRecoveryService $service)
    {
        Execution::authorize($request->user(), Execution::QUALITY);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        DB::transaction(fn () => $service->approve($this->binding($request, $binding, true), $reason, $request->user()));

        return back();
    }

    public function remove(Request $request, int $binding, SerialTraceService $trace)
    {
        Execution::authorize($request->user(), Execution::OPERATE);
        $data = $request->validate(['part' => ['required', 'string', 'max:255'], 'reason' => ['required', 'string', 'max:1000']]);
        $row = $this->binding($request, $binding);
        Execution::require($row->unit->status === SerialUnit::STATUS_SCRAPPED, '返工拆件须从当前工序执行。');
        $matched = app(\App\Support\UnitSerialisation::class)->normalize($data['part'])
            === app(\App\Support\UnitSerialisation::class)->normalize($row->identifier);
        Execution::require($matched, '扫描部件与质量指定的部件不符。');
        $trace->unbindComponent($row, $request->user(), $data['reason'], approvedScrapRemoval: true);

        return back();
    }

    public function issue(Request $request, int $unit, ExecutionIssueRouting $routing)
    {
        $actor = $request->user();
        abort_unless(Execution::can($actor, Execution::OPERATE) || ExecutionIssueRouting::areas($actor) !== [], 403);
        $data = $request->validate([
            'owner_area' => ['required', Rule::in(ExecutionIssueRouting::CAUSES)],
            'impact' => ['required', Rule::in(ExecutionIssueRouting::IMPACTS)],
            'existing_issue_id' => ['nullable', 'integer', 'min:1'],
            'issue_type_id' => ['required_without:existing_issue_id', 'nullable', 'integer', 'min:1'],
            'title' => ['required_without:existing_issue_id', 'nullable', 'string', 'max:255'],
            'description' => ['required_without:existing_issue_id', 'nullable', 'string', 'max:2000'],
        ]);
        $result = DB::transaction(function () use ($request, $unit, $actor, $routing, $data) {
            $row = $this->unit($request, $unit);
            $order = Execution::order((int) $row->work_order_id, $actor);
            $locked = SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($unit);

            return $routing->route($locked, $order, $data, $actor);
        }, 3);

        return back()->with('success', isset($result['existing_quality_work'])
            ? '已有巡检冻结或返工待办，沿用原记录。'
            : (empty($result['reused']) ? '已归口异常 #' : '沿用异常 #').$result['issue_id']);
    }

    public function signed(Request $request, string $action, int $subject, UnitQualitySignature $signatures)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::QUALITY);
        $data = match ($action) {
            'lot-release', 'stock-preassembly-decide' => $request->validate(['reason' => ['required', 'string', 'max:1000']]),
            'recovery-decide' => $request->validate(['passed' => ['required', 'boolean'], 'location' => ['required_if:passed,true,1', 'nullable', 'string', 'max:100'],
                'reason' => ['required', 'string', 'max:1000']]),
            'record-correct' => $request->validate(['field' => ['required', 'string', 'max:100'], 'value' => ['required', 'string', 'max:250'],
                'previous' => ['required', 'string', 'max:250'],
                'reason' => ['required', 'string', 'max:1000']]),
            default => abort(404),
        };
        $preview = $request->routeIs('containment.challenge');

        return DB::transaction(function () use ($request, $subject, $signatures, $actor, $action, $data, $preview) {
            $target = ['action' => $action, 'subject_id' => $subject];
            if ($action === 'lot-release') {
                $stop = DB::table('execution_lot_stops')->where('id', $subject)->firstOrFail();
                $lot = $this->lot($request, $stop->material_lot_id, true);
                $stop = DB::table('execution_lot_stops')->where('id', $subject)->lockForUpdate()->firstOrFail();
                $target += ['subject_type' => 'material_lot_stop'];
                $apply = fn () => app(MaterialLotStopService::class)->release($lot, $stop, $data['reason'], $actor);
            } elseif ($action === 'recovery-decide') {
                $binding = $this->binding($request, $subject, true);
                $target += ['subject_type' => 'removed_component', 'serial_unit_id' => $binding->serial_unit_id];
                $apply = fn () => app(ComponentRecoveryService::class)->decide($binding, (bool) $data['passed'], $data['location'] ?? null, $data['reason'], $actor);
            } elseif ($action === 'stock-preassembly-decide') {
                abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('execution_preassembly_bindings', 'detached_at'), 404);
                $row = DB::table('execution_preassembly_bindings as b')->join('execution_cards as c', 'c.id', '=', 'b.card_id')
                    ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->where('u.tenant_id', $actor->tenant_id)
                    ->where('b.id', $subject)->whereNotNull('b.detached_at')->firstOrFail(['c.serial_unit_id', 'c.id as card_id', 'c.cycle']);
                $unit = $this->unit($request, $row->serial_unit_id, true);
                $target += ['subject_type' => 'preassembly_binding', 'serial_unit_id' => $unit->id, 'card_id' => $row->card_id, 'cycle' => $row->cycle];
                $apply = fn () => app(ComponentRecoveryService::class)->rejectStockRemoval($subject, $data['reason'], $actor);
            } else {
                $record = DB::table('execution_passes as p')->join('execution_cards as c', 'c.id', '=', 'p.card_id')
                    ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->where('u.tenant_id', $actor->tenant_id)
                    ->where('p.id', $subject)->whereNotNull('p.finished_at')->firstOrFail(['p.*', 'c.serial_unit_id']);
                $unit = $this->unit($request, $record->serial_unit_id, true);
                $target += ['subject_type' => 'completed_pass', 'serial_unit_id' => $unit->id, 'card_id' => $record->card_id, 'cycle' => $record->cycle];
                // Bind the signed correction to the currently effective value.
                $fields = json_decode($record->production_record ?? '{}', true)['fields'] ?? [];
                Execution::require(isset($fields[$data['field']]), '只能更正该完工记录中的原有生产值。');
                $previous = DB::table('execution_record_corrections')->where('pass_id', $subject)->where('field_key', $data['field'])
                    ->latest('id')->value('corrected_value') ?? $fields[$data['field']];
                $apply = function () use ($unit, $subject, $data, $actor, $previous, $record) {
                    Execution::require($data['previous'] === $previous, '该值已被更正，请刷新后重试。');
                    Execution::require($data['previous'] !== $data['value'], '更正值与当前记录相同。');
                    DB::table('execution_record_corrections')->insert([
                        'pass_id' => $subject, 'field_key' => $data['field'], 'original_value' => $data['previous'],
                        'corrected_value' => $data['value'], 'reason' => $data['reason'], 'corrected_by' => $actor->id, 'corrected_at' => now(),
                    ]);
                    Execution::event($unit, $actor, 'completed_record_corrected', ['pass' => $subject,
                        'step' => $record->step_no, 'cycle' => $record->cycle, ...$data]);
                };
            }

            if ($preview) {
                return response()->json($signatures->prepare($request, $actor, $target, $data));
            }
            if ($signatures->record($request, $actor, $target, $data) !== null) {
                $apply();
            }

            return back()->with('success', '本人签署已记录。');
        }, 3);
    }

    private function lot(Request $request, int $id, bool $lock = false): MaterialLot
    {
        return MaterialLot::where('tenant_id', $request->user()->tenant_id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    private function unit(Request $request, int $id, bool $lock = false): SerialUnit
    {
        $actor = $request->user();
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($id);
        Execution::order((int) $unit->work_order_id, $actor, $lock);

        return $lock ? SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($id) : $unit;
    }

    private function binding(Request $request, int $id, bool $lock = false): SerialUnitComponent
    {
        $binding = SerialUnitComponent::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);
        $unit = $this->unit($request, $binding->serial_unit_id, $lock);

        return ($lock ? SerialUnitComponent::where('tenant_id', $unit->tenant_id)->lockForUpdate()->findOrFail($id) : $binding)
            ->setRelation('unit', $unit);
    }
}
