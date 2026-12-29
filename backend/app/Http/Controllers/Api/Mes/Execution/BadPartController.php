<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionDefectCode;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationActionSequence;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\Testing\TestReportPolicy;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Traceability\TestLog\TestRun;
use App\Support\InspectionPermissions;
use App\Support\UnitSerialisation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BadPartController
{
    public function __construct(private BadPartWorkflowService $workflow) {}

    public static function visible(User $actor)
    {
        return ExecutionBadPartCase::where('tenant_id', $actor->tenant_id)->whereIn(
            'work_order_id', app(ShiftSupport::class)->constrainOrders(WorkOrder::where('tenant_id', $actor->tenant_id), $actor)->select('id'),
        );
    }

    private function authorizeRead(User $actor): void
    {
        abort_unless(BadPartWorkflowService::canCancel($actor) || Execution::can($actor, InspectionPermissions::RECEIVE), 403);
    }

    public function index(ExecutionRequest $request): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRead($actor);
        $data = $request->validated();
        $query = self::visible($actor)->when($data['work_order_id'] ?? null, fn ($q, $id) => $q->where('work_order_id', $id))
            ->when($data['unit_id'] ?? null, fn ($q, $id) => $q->where('serial_unit_id', $id))
            ->when($data['q'] ?? null, fn ($q, $text) => $q->where(fn ($q) => $q->whereLike('case_no', "%$text%")
                ->orWhereLike('defective_identifier', "%$text%")));
        $counts = (clone $query)->pluck('status')->countBy();
        $page = $query->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(['defectCode:id,code,name,category,severity', 'workOrder:id,order_no', 'serialUnit:id,serial_no,psn'])
            ->withCount('evidences')
            ->latest('id')->paginate($request->perPage());
        foreach ($page as $case) {
            $case->order_no = $case->workOrder?->order_no;
            $case->serial_no = $case->serialUnit?->serial_no;
            $case->psn = $case->serialUnit?->psn;
            $case->unsetRelation('workOrder')->unsetRelation('serialUnit');
        }
        $this->enrich($page->getCollection(), $actor);

        return ExecutionJson::success($page->items(), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
            'last_page' => $page->lastPage(), 'counts' => (object) $counts->all(),
            'quarantine_bins' => $this->quarantineBins($actor),
        ]);
    }

    private function quarantineBins(User $actor): Collection
    {
        return ReceivingLocation::where('tenant_id', $actor->tenant_id)
            ->where('is_active', true)
            ->where('is_quarantine', true)
            ->whereHas('warehouse', fn ($q) => $q->where('tenant_id', $actor->tenant_id)
                ->where('is_active', true)
                ->whereIn('kind', [Warehouse::KIND_RAW_MATERIAL, Warehouse::KIND_MIXED]))
            ->with('warehouse:id,code,name')
            ->orderBy('code')
            ->get(['id', 'warehouse_id', 'code', 'name'])
            ->map(fn (ReceivingLocation $bin) => [
                'id' => $bin->id,
                'code' => $bin->code,
                'name' => $bin->name,
                'warehouse_code' => $bin->warehouse?->code,
                'warehouse_name' => $bin->warehouse?->name,
            ])
            ->values();
    }

    public function options(ExecutionRequest $request): JsonResponse
    {
        $actor = $request->user();
        $terminal = $request->attributes->get('stationTerminal');
        if ($terminal) {
            Execution::authorize($actor, Execution::OPERATE);
        } else {
            $this->authorizeRead($actor);
        }
        $data = $request->validated();
        $orderFields = ['id', 'order_no', 'line_id', 'status', 'execution_release_id'];
        $orders = app(ShiftSupport::class)->constrainOrders(WorkOrder::where('tenant_id', $actor->tenant_id), $actor)
            ->when($terminal, fn ($q) => $q->where('line_id', $terminal->workstation->line_id))
            ->whereIn('status', [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS])->whereNotNull('execution_release_id')
            ->orderByDesc('id')->get([...$orderFields, 'tenant_id']);
        $units = $components = $lots = collect();
        if (isset($data['work_order_id'])) {
            $order = $orders->find((int) $data['work_order_id']);
            abort_unless($order, 404);
            $units = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
                ->whereNotIn('status', SerialUnit::TERMINAL_STATUSES)->whereNull('packed_at')
                ->whereIn('id', DB::table('execution_cards')->where('work_order_id', $order->id)->select('serial_unit_id'))
                ->orderBy('id')->get(['id', 'work_order_id', 'serial_no', 'psn', 'status']);
            abort_if(isset($data['unit_id']) && ! $units->find((int) $data['unit_id']), 404);
            $components = SerialUnitComponent::where('serial_unit_components.tenant_id', $actor->tenant_id)->installed()
                ->whereIn('serial_unit_components.serial_unit_id', isset($data['unit_id']) ? [$data['unit_id']] : $units->modelKeys())
                ->leftJoin('batch_steps as s', 's.id', '=', 'serial_unit_components.batch_step_id')
                ->whereNull('s.deleted_at')
                ->when($data['step'] ?? null, fn ($q, $step) => $q->where('s.step_number', $step))
                ->with(['material' => fn ($q) => $q->where('tenant_id', $actor->tenant_id)->select('id', 'code', 'name')])
                ->orderBy('serial_unit_components.id')->get([
                    'serial_unit_components.id', 'serial_unit_components.serial_unit_id', 'serial_unit_components.identifier',
                    'serial_unit_components.quantity', 'serial_unit_components.material_id', 'serial_unit_components.material_lot_id',
                    'serial_unit_components.actual_revision as material_revision', 'serial_unit_components.substitute_approval_id',
                    's.step_number as step_no',
                ]);
            $lots = $this->workflow->signedLots($order);
        }

        return ExecutionJson::success([
            'work_orders' => $orders->map(fn (WorkOrder $order) => $order->only($orderFields)),
            'quarantine_bins' => $this->quarantineBins($actor),
            'defect_codes' => ExecutionDefectCode::where('tenant_id', $actor->tenant_id)->where('is_active', true)
                ->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name', 'category', 'severity']),
            'units' => $units, 'installed_components' => $components, 'signed_lots' => $lots,
        ]);
    }

    public function show(Request $request, int $case): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRead($actor);
        $row = self::visible($actor)->with('defectCode:id,code,name,category,severity')->withCount('evidences')->findOrFail($case);

        $this->enrich(collect([$row]), $actor);

        return ExecutionJson::success($row->load([
            'emergencyVoucher' => fn ($q) => $q->where('tenant_id', $actor->tenant_id),
            'removedComponent' => fn ($q) => $q->where('tenant_id', $actor->tenant_id),
            'replacementBinding' => fn ($q) => $q->where('tenant_id', $actor->tenant_id),
        ]));
    }

    private function enrich(Collection $cases, User $actor): void
    {
        foreach ($cases as $case) {
            $case->close_ipqc_step_no = null;
        }
        $active = $cases->whereNotNull('serial_unit_id')->whereIn('status', [
            ExecutionBadPartCase::QUARANTINED, ExecutionBadPartCase::REISSUE_REQUESTED, ExecutionBadPartCase::REISSUED, ExecutionBadPartCase::REINSTALLED,
        ]);
        if ($active->isEmpty()) {
            return;
        }
        $units = $active->pluck('serial_unit_id')->unique();
        $installed = SerialUnitComponent::where('serial_unit_components.tenant_id', $actor->tenant_id)
            ->installed()->whereIn('serial_unit_id', $units)
            ->join('batch_steps as s', 's.id', '=', 'serial_unit_components.batch_step_id')->whereNull('s.deleted_at')
            ->orderBy('serial_unit_components.id')->get(['serial_unit_components.*', 's.step_number'])->groupBy('serial_unit_id');
        $reissued = $active->where('status', '!=', ExecutionBadPartCase::REINSTALLED);
        if ($reissued->isNotEmpty()) {
            $linked = ExecutionBadPartCase::withTrashed()->where('tenant_id', $actor->tenant_id)
                ->whereIn('serial_unit_id', $reissued->pluck('serial_unit_id'))
                ->get(['replacement_binding_id', 'replacement_binding_ids'])
                ->flatMap(fn ($case) => $case->installedReplacementIds())->flip();
            foreach ($reissued as $case) {
                $case->candidate_replacement_bindings = $installed->get($case->serial_unit_id, collect())
                    ->filter(fn ($row) => $row->id > $case->replacement_binding_after_id && $row->step_number === $case->step_no
                        && ! $linked->has($row->id))
                    ->map(fn ($row) => $row->only('id', 'identifier', 'quantity', 'material_lot_id', 'substitute_approval_id', 'bound_at'))
                    ->values()->all();
            }
        }

        $reinstalled = $active->where('status', ExecutionBadPartCase::REINSTALLED);
        if ($reinstalled->isEmpty()) {
            return;
        }
        $this->addCloseEvidences($reinstalled, $installed);
    }

    private function addCloseEvidences(Collection $reinstalled, Collection $installed): void
    {
        $units = $reinstalled->pluck('serial_unit_id');
        $cards = DB::table('execution_cards')->whereIn('id', $reinstalled->pluck('card_id'))
            ->whereIn('work_order_id', $reinstalled->pluck('work_order_id'))->whereIn('serial_unit_id', $units)->get()->keyBy('id');
        $plans = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id'))->pluck('plan', 'id')
            ->map(fn ($plan) => json_decode($plan, true, 512, JSON_THROW_ON_ERROR));
        $forCards = fn ($table) => DB::table($table)->whereIn('card_id', $cards->keys());
        $reworks = $forCards('execution_reworks')->whereIn('id', $reinstalled->pluck('rework_id')->filter())->get()->keyBy('id');
        $holds = $forCards('execution_holds')->whereIn('id', $reworks->pluck('inspection_hold_id')->filter())
            ->whereIn('kind', [ProcessInspectionService::HOLD_KIND, 'ipqc'])->whereNull('disposition_type')->whereNotNull('cleared_at')->get()->keyBy('id');
        $tests = $forCards('execution_tests')->orderByDesc('tested_at')->latest('id')
            ->get(['card_id', 'id', 'step_no', 'cycle', 'verdict', 'tested_at'])->groupBy('card_id');
        $inspections = $forCards('execution_ipqc')->latest('id')
            ->get(['card_id', 'id', 'step_no', 'cycle', 'passed', 'created_at'])->groupBy('card_id');
        $passes = $forCards('execution_passes')->whereNull('invalidated_at')->whereNotNull('finished_at')
            ->get(['card_id', 'id', 'step_no', 'cycle', 'finished_at'])->groupBy('card_id');
        $gateReady = $reportsReady = [];
        foreach ($reinstalled as $case) {
            $case->eligible_close_evidences = [];
            $card = $cards->get($case->card_id);
            $ids = $case->installedReplacementIds();
            if (! $card || $card->serial_unit_id !== $case->serial_unit_id || $card->work_order_id !== $case->work_order_id
                || ! $case->reinstalled_at || ! $case->step_no || ! $ids
                || array_diff($ids, $installed->get($case->serial_unit_id, collect())->pluck('id')->all())) {
                continue;
            }
            $rework = $reworks->get($case->rework_id);
            if ($case->rework_id && (! $rework || $rework->card_id !== $card->id || $rework->status !== 'closed'
                || ! $rework->closed_at || Carbon::parse($rework->closed_at)->lt($case->reinstalled_at))) {
                continue;
            }
            $plan = $plans->get($card->release_id);
            $number = $rework?->test_step ?? $case->step_no;
            $step = Execution::unitStep($plan, $number);
            $hold = $holds->get($rework?->inspection_hold_id);
            $ipqc = $hold?->kind === 'ipqc' && $hold->card_id === $card->id && $hold->step_no === $number;
            $case->close_ipqc_step_no = (! $rework || (($ipqc || ! $rework->inspection_hold_id) && ! $step['test'])) ? (int) $number : null;
            $cycle = Execution::stepCycle($card, $number);
            $options = [];
            $add = function (string $type, object $row, string $label) use (&$options) {
                $options[] = ['type' => $type, 'id' => $row->id, 'label' => "工序 {$row->step_no} · {$label} #{$row->id}"];
            };
            $allowed = $rework ? [$number] : Execution::downstreamNumbers($plan, $case->step_no);
            $latest = $tests->get($card->id, collect())->whereIn('step_no', $allowed)
                ->filter(fn ($row) => $row->cycle === Execution::stepCycle($card, $row->step_no))->unique('step_no');
            foreach ($latest as $test) {
                $testStep = Execution::unitStep($plan, $test->step_no);
                if ($testStep['test'] && $test->verdict === TestRun::PASS && $test->id > $case->retest_after_id
                    && Carbon::parse($test->tested_at, 'UTC')->gte($case->reinstalled_at)
                    && ($reportsReady[$test->id] ??= ! TestReportPolicy::configured($testStep) || TestReportService::requirementsMet($card, $testStep))) {
                    $add('retest_id', $test, '复测通过');
                }
            }
            $inspection = $inspections->get($card->id, collect())->where('step_no', $number)->firstWhere('cycle', $cycle);
            if ($case->close_ipqc_step_no !== null && $inspection?->passed
                && $inspection->id > $case->reinspection_after_id && Carbon::parse($inspection->created_at)->gte($case->reinstalled_at)) {
                $add('reinspection_id', $inspection, '巡检通过');
            }
            if ($hold?->kind === ProcessInspectionService::HOLD_KIND && $hold->card_id === $card->id && $hold->step_no === $number && ! $step['test']
                && $hold->inspection_cycle !== null && $cycle > $hold->inspection_cycle && Carbon::parse($hold->cleared_at)->gte($case->reinstalled_at)) {
                $add('structured_reinspection_hold_id', $hold, '复检放行');
            }
            $pass = $passes->get($card->id, collect())->where('step_no', $number)->firstWhere('cycle', $cycle);
            if ($pass && (! $rework?->inspection_hold_id || $ipqc) && Carbon::parse($pass->finished_at)->gte($case->reinstalled_at)
                && ($gateReady[$pass->id] ??= app(ProcessInspectionService::class)
                    ->evaluateGate($card, $number, $cycle, StationActionSequence::actions($step))['ready'])) {
                $add('verified_pass_id', $pass, '工序完工');
            }
            $case->eligible_close_evidences = $options;
        }
    }

    public function register(ExecutionRequest $request, ?Workstation $terminal = null): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();

        return DB::transaction(function () use ($actor, $data, $terminal) {
            $unit = isset($data['unit_id']) ? OrderTravelerController::unit($actor, $data['unit_id'], lock: true, shiftSupport: true) : null;
            if ($unit) {
                $card = Execution::card($unit);
                OrderTravelerController::checkFocus($card, $data);
            }
            if (isset($data['station_id'])) {
                OrderTravelerController::workstation($actor, $data['station_id']);
            }
            if ($terminal) {
                Execution::authorize($actor, Execution::OPERATE);
                abort_if(isset($data['station_id']) && (int) $data['station_id'] !== $terminal->id, 403);
                $order = $unit ? $unit->workOrder : Execution::order((int) $data['work_order_id'], $actor, shiftSupport: true);
                abort_unless((int) $order->line_id === (int) $terminal->line_id, 404);
            }
            if ($terminal && $unit) {
                abort_unless(isset($data['step']), 422, '请选择受影响工序。');
                $step = Execution::unitStep(Execution::plan($card->release_id), (int) $data['step']);
                app(StationAssignments::class)->at($unit, $card, $step, $actor, $terminal->id, shiftSupport: true);
                // Explicit lot selection reports an unmounted part, even when an installed part shares its lot number.
                if (! isset($data['component_id']) && ! isset($data['material_lot_id']) && filled($data['defective_identifier'] ?? null)) {
                    $identifier = app(UnitSerialisation::class)->normalize($data['defective_identifier']);
                    $bindings = $unit->components()->where('tenant_id', $actor->tenant_id)->installed()
                        ->whereRelation('batchStep', 'step_number', $step['number'])->where('identifier', $identifier)
                        ->limit(2)->pluck('id');
                    Execution::require($bindings->count() < 2, '该条码对应多个在装件，请选择原装件绑定。');
                    $data['component_id'] = $bindings->first();
                }
            }
            $case = $this->workflow->register([
                ...$data, 'serial_unit_id' => $unit?->id, 'step_no' => $data['step'] ?? null,
                'station_id' => $terminal?->id ?? ($data['station_id'] ?? null),
                'defect_reason' => $data['defect_reason'] ?? $data['reason'],
                'defect_category' => $data['defect_category'] ?? $data['defect_code'] ?? null,
            ], $actor);
            $this->enrich(collect([$case]), $actor);

            return ExecutionJson::success($case, 201);
        });
    }

    public function update(ExecutionRequest $request, int $case): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $command = $request->command();
        abort_unless(match ($command) {
            'quarantine-scan' => BadPartWorkflowService::canQuarantine($actor),
            'bad-part-dispose' => BadPartWorkflowService::canDispose($actor),
            'bad-part-cancel' => BadPartWorkflowService::canCancel($actor),
            'bad-part-close' => Execution::can($actor, Execution::QUALITY),
            default => Execution::can($actor, Execution::OPERATE),
        }, 403);
        $row = self::visible($actor)->findOrFail($case);
        $allowed = match ($command) {
            'quarantine-scan' => $row->quarantine_scanned_at || $row->status === ExecutionBadPartCase::REGISTERED,
            'bad-part-dispose' => $row->quarantine_scanned_at && $row->quarantine_disposition === null && $row->status !== ExecutionBadPartCase::CANCELLED,
            'emergency-reissue' => BadPartWorkflowService::canRequestEmergencyReissue($row),
            'reinstall' => $row->serial_unit_id && in_array($row->status, [ExecutionBadPartCase::QUARANTINED, ExecutionBadPartCase::REISSUE_REQUESTED,
                ExecutionBadPartCase::REISSUED, ExecutionBadPartCase::REINSTALLED, ExecutionBadPartCase::CLOSED], true),
            'bad-part-cancel' => in_array($row->status, [ExecutionBadPartCase::REGISTERED, ExecutionBadPartCase::QUARANTINED,
                ExecutionBadPartCase::REISSUE_REQUESTED, ExecutionBadPartCase::CANCELLED], true),
            'bad-part-close' => $row->serial_unit_id && in_array($row->status, [ExecutionBadPartCase::REINSTALLED, ExecutionBadPartCase::CLOSED], true),
        };
        abort_unless($allowed, 409, '坏件单当前状态不允许该操作。');
        if ($command === 'quarantine-scan' && isset($data['code'])) {
            $normalize = app(UnitSerialisation::class);
            abort_unless($row->defective_identifier && $normalize->normalize($data['code']) === $normalize->normalize($row->defective_identifier), 409);
        }
        if ($command === 'emergency-reissue') {
            $voucher = $this->workflow->requestEmergencyReissue($row, $actor, $data['notes'] ?? $data['reason'] ?? null);
            $this->enrich(collect([$row->refresh()]), $actor);

            return ExecutionJson::success(['case' => $row, 'voucher' => $voucher->load('lines')], 201);
        }
        if (isset($data['replacement_code'])) {
            $data['replacement_identifier'] = $data['replacement_code'];
        }
        if (isset($data['station_id'])) {
            OrderTravelerController::workstation($actor, $data['station_id']);
        }
        $result = match ($command) {
            'quarantine-scan' => $this->workflow->scanToQuarantine($row, $data['bin_code'] ?? $data['bin'], $actor),
            'bad-part-dispose' => $this->workflow->disposeQuarantined($row, $data['disposition'], $actor, $data['notes'] ?? null, $data['reference'] ?? null),
            'reinstall' => $this->workflow->recordReinstall($row, $data, $actor),
            'bad-part-cancel' => $this->workflow->cancel($row, $data['reason'], $actor),
            'bad-part-close' => $this->workflow->recordRetestAndClose($row, $data, $actor),
        };
        $this->enrich(collect([$result]), $actor);

        return ExecutionJson::success($result->withoutRelations());
    }
}
