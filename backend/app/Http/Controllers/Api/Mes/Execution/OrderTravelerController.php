<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Http\Requests\Api\Mes\Execution\SopMediaRequest;
use App\Http\Requests\Execution\InspectionActionRequest;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionUnitShortage;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StationTerminal;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\InspectionPhotoUpload;
use App\Services\Execution\MobilePhotoTokenService;
use App\Services\Execution\OperatorHandoff;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\QualityDispositionService;
use App\Services\Execution\RouteRequirements;
use App\Services\Execution\RouteSopMedia;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationActionSequence;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationExceptionService;
use App\Services\Execution\StepCrew;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\Testing\DeviceTestReport;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Execution\TravelerDownloads;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Execution\UnitShortageService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Execution\WorkOrderPreparation;
use App\Services\Packaging\LabelGenerator;
use App\Services\Production\OperatorWorkstationSelection;
use App\Services\Traceability\SerialTraceService;
use App\Support\UnitSerialisation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class OrderTravelerController
{
    public function __construct(
        private UnitProductionService $production,
        private ProcessInspectionService $sheets,
        private UnitLabelService $labels,
        private TestReportService $reports,
    ) {}

    public function index(ExecutionRequest $request)
    {
        $actor = $request->user();
        abort_unless($actor->can('view work orders') && ($actor->can('viewAny', WorkOrder::class) || Execution::can($actor, Execution::DEVICE)), 403);
        $data = $request->validated();
        $line = $data['line_id'] ?? $data['line'] ?? null;
        $search = $data['search'] ?? $data['q'] ?? null;
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)
            ->with('productType:id,code,name', 'line:id,code,name', 'erpJobs')
            ->when($line, fn ($q) => $q->where('line_id', $line))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($search !== null, fn ($q) => $q->where(fn ($q) => $q->whereLike('order_no', "%$search%")
                ->orWhereLike('customer_order_no', "%$search%")
                ->orWhereHas('productType', fn ($p) => $p->whereLike('code', "%$search%")->orWhereLike('name', "%$search%"))
                ->orWhereHas('serialUnits', fn ($u) => $u->whereLike('serial_no', "%$search%")->orWhereLike('psn', "%$search%"))));

        $page = $orders->latest('id')->paginate($request->perPage(), [
            'id', 'tenant_id', 'order_no', 'line_id', 'product_type_id', 'status', 'planned_qty', 'produced_qty', 'customer_order_no', 'execution_release_id', 'erp_project_no',
        ]);
        $released = $page->getCollection()->whereNotNull('execution_release_id');
        $ids = $released->modelKeys();
        $versions = DB::table('execution_releases')->whereIn('work_order_id', $ids)
            ->whereIn('id', $released->pluck('execution_release_id'))
            ->get(['id', 'version', 'plan->route_version as route_version'])->keyBy('id');
        $held = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', $ids)
            ->where('status', SerialUnit::STATUS_BLOCKED)
            ->whereIn('id', DB::table('execution_cards')->whereIn('work_order_id', $ids)->select('serial_unit_id'))
            ->groupBy('work_order_id')->selectRaw('work_order_id, count(*) as total')->pluck('total', 'work_order_id');
        $shortages = ExecutionUnitShortage::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', $ids)
            ->where('status', ExecutionUnitShortage::STATUS_OPEN)->groupBy('work_order_id')
            ->selectRaw('work_order_id, count(*) as total, count(distinct serial_unit_id) as units')->get()->keyBy('work_order_id');

        return ExecutionJson::page($page->through(function (WorkOrder $order) use ($versions, $held, $shortages) {
            $version = $versions->get($order->execution_release_id);
            $order->route_version = $version?->route_version ?? $version?->version;
            $order->held_qty = (int) $held->get($order->id, 0);
            $order->open_shortages_count = (int) ($shortages->get($order->id)?->total ?? 0);
            $order->open_shortages_units = (int) ($shortages->get($order->id)?->units ?? 0);
            $order->erp_job_nos = $order->erpJobs->pluck('erp_job_no')->all();

            return $order->unsetRelation('erpJobs');
        }));
    }

    public function stationExceptions(ExecutionRequest $request, StationExceptionService $exceptions)
    {
        return ExecutionJson::page($exceptions->listForTenant(
            $request->user(), $request->validated(), $request->perPage(), (int) $request->validated('page', 1),
        ));
    }

    public function semiFinishedStore(ExecutionRequest $request, int $serialUnit, SemiFinishedStockService $stock)
    {
        $actor = $request->user();
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($serialUnit);

        return ExecutionJson::success($stock->store($unit, $request->validated('location_code'), $actor));
    }

    public function traveler(ExecutionRequest $request, int $workOrder)
    {
        $actor = $request->user();
        $order = Execution::order($workOrder, $actor, lock: false);
        abort_unless($actor->can('view', $order), 403);
        abort_unless($order->execution_release_id, 404);
        $query = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $workOrder)
            ->whereIn('id', DB::table('execution_cards')->where('work_order_id', $workOrder)->select('serial_unit_id'))
            ->orderBy('id');
        // A focused unit can be outside the requested page. Apply the same
        // tenant, order and card constraints to both reads.
        $id = $request->validated('unit_id');
        $unit = $id === null ? null : (clone $query)->findOrFail($id);
        abort_if($request->validated('step') && ! $unit, 422, '请先选择整机，再选择工序。');
        $meta = null;
        if ($request->query->has('page') || $request->query->has('per_page')) {
            $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 100)]]);
            $perPage = filter_var($request->query('per_page', 25), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
            if (! $page || ! $perPage) {
                throw ValidationException::withMessages(array_filter([
                    'page' => $page ? null : '页码须为正整数。',
                    'per_page' => $perPage ? null : '每页条数须为 1 至 100 之间的整数。',
                ]));
            }
            $total = (clone $query)->count();
            $query->forPage($page, $perPage);
            $meta = ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))];
        }
        $units = $query->get(['id', 'work_order_id', 'psn', 'serial_no', 'status']);
        $card = $unit ? Execution::card($unit) : null;
        $release = $card?->release_id ?? $order->execution_release_id;
        $plan = Execution::plan($release);
        $semiStock = ($plan['end_mode'] ?? null) === 'semi_finished' ? app(SemiFinishedStockService::class) : null;
        $semiFinished = $unit ? $semiStock?->canStore($unit, $card, $plan, $order) : null;
        $unitIds = collect($units->modelKeys());
        $offPage = $unit && ! $unitIds->contains($unit->id);
        if ($offPage) {
            $unitIds->push($unit->id);
        }
        $chunks = $unitIds->chunk(500);
        $labelMap = $chunks->flatMap(fn ($ids) => DB::table('execution_unit_labels as l')->join('execution_cards as c', 'c.id', '=', 'l.card_id')
            ->where('c.work_order_id', $order->id)->whereIn('c.serial_unit_id', $ids)->get(['l.confirmed_at', 'c.serial_unit_id']))
            ->pluck('confirmed_at', 'serial_unit_id')->map(fn ($confirmedAt) => $confirmedAt !== null);
        $open = $chunks->flatMap(fn ($ids) => ExecutionUnitShortage::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
            ->whereIn('serial_unit_id', $ids)->where('status', ExecutionUnitShortage::STATUS_OPEN)->get())
            ->sortBy('id')->values()->map(UnitShortageService::present(...));
        $byUnit = $open->groupBy('serial_unit_id');
        if ($offPage) {
            $open = $open->where('serial_unit_id', '!=', $unit->id)->values();
        }
        $presentUnit = fn (SerialUnit $u) => self::unitData($u) + [
            'label_confirmed' => $labelMap->get($u->id),
            'open_shortages_count' => $byUnit->get($u->id)?->count() ?? 0,
            'open_shortages' => $byUnit->get($u->id) ?? [],
        ];
        $canManageLabels = UnitLabelService::canBatchManageLabels($actor);
        $stationIds = collect($plan['steps'])->flatMap(fn (array $step) => $step['stations'] ?? (isset($step['station']) ? [$step['station']] : []))
            ->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
        $workstations = $stationIds->chunk(500)->flatMap(fn ($ids) => Workstation::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->whereIn('id', $ids)->with(['line' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name')])
            ->get(['id', 'line_id', 'code', 'name']));
        $media = RouteSopMedia::forRelease($release, $actor->tenant_id, $plan['steps']);
        foreach ($plan['steps'] as &$step) {
            $step['sop_media'] = RouteSopMedia::references($step, $media, fn (int $id) => route('mes-execution.sop-media', [
                'workOrder' => $workOrder, 'media' => $id, 'unit_id' => $unit?->id,
            ], false));
        }
        unset($step);
        $steps = Execution::unitSteps($plan);
        $ready = $card ? Execution::readySteps($card, $plan) : [];
        $number = $request->validated('step') ?? ($ready[0]['number'] ?? null);
        $selected = $number !== null ? collect($steps)->firstWhere('number', $number) : null;
        abort_if($number !== null && ! $selected, 404);
        $passes = $card ? DB::table('execution_passes')->where('card_id', $card->id)->orderBy('id')->get() : collect();
        $runs = $passes->pluck('id')->chunk(500)->flatMap(fn ($ids) => DB::table('execution_time_runs')->whereIn('pass_id', $ids)
            ->orderBy('id')->get(['pass_id', 'state']))->keyBy('pass_id');
        $holds = $card ? DB::table('execution_holds')->where('batch_id', $card->batch_id)
            ->where(fn ($q) => $q->whereNull('card_id')->orWhere('card_id', $card->id))->orderBy('id')->get() : collect();
        $openRework = $card ? Execution::openRework($card) : null;
        $inspections = $testReports = $progress = [];
        $canReadTestDefinitions = $actor->hasRole('Admin')
            || $actor->hasAnyPermission(Execution::DEVICE, Execution::QUALITY, Execution::FINAL, Execution::ENGINEER);
        $assignments = app(StationAssignments::class);
        foreach ($steps as $step) {
            $stepNumber = $step['number'];
            $actions = StationActionSequence::actions($step);
            $cycle = $card ? Execution::stepCycle($card, $stepNumber) : 1;
            if ($card && ProcessInspectionService::sheets($actions)) {
                $inspections[] = ['step' => $stepNumber, ...$this->sheetState($unit, $card, $stepNumber, $cycle, includeRecorders: true)];
            }
            if ($card && ($report = $this->reports->traveler($card, $step, $actor)) !== null) {
                $report['reports']->each(function ($row) use ($canReadTestDefinitions) {
                    if ($row->can_download_original) {
                        $row->original_url = route('mes-execution.test-original', ['report' => $row->id], false);
                    }
                    if (! $canReadTestDefinitions) {
                        unset($row->comparison);
                    }
                });
                $testReports[] = ['step' => $stepNumber, 'cycle' => $cycle, ...$report];
            }
            $pass = $passes->where('step_no', $stepNumber)->where('cycle', $cycle)->whereNull('invalidated_at')->last();
            $claimedStation = $card ? $assignments->actual($card, $step) : null;
            $timed = (bool) ($step['timed'] ?? true);
            $latestRun = $pass ? $runs->get($pass->id) : null;
            $reinspection = $openRework && UnitProductionService::allowsReworkStep($plan, $openRework, $stepNumber, $actor);
            $held = $holds->whereNull('cleared_at')->contains(function ($hold) use ($stepNumber, $cycle, $openRework, $reinspection) {
                $applies = $hold->step_no === null || (int) $hold->step_no === $stepNumber;
                if (! $applies) {
                    return false;
                }
                if ($reinspection && (in_array($hold->kind, ['test', 'fqc'], true)
                    || (int) $hold->id === (int) $openRework->inspection_hold_id
                    || ($hold->kind === 'process_inspection' && (int) ($hold->inspection_cycle ?? 0) < $cycle))) {
                    return false;
                }

                return true;
            });
            $progress[] = [
                'number' => $stepNumber, 'cycle' => $cycle, 'release' => $card?->release_id ?? $order->execution_release_id,
                'reinspection' => $reinspection,
                'time_run_state' => $latestRun?->state,
                'needs_resume' => in_array($latestRun?->state, ['paused', 'handoff', 'interrupted'], true),
                'timed' => $timed,
                'claimed' => $claimedStation !== null,
                'state' => match (true) {
                    $held => 'held',
                    (bool) $pass?->finished_at => 'completed',
                    (bool) $pass?->started_at || (! $timed && isset($step['stations']) && $claimedStation !== null) => 'active',
                    in_array($stepNumber, array_column($ready, 'number'), true) => 'ready',
                    default => 'waiting',
                },
                'station_id' => $claimedStation,
                'station_choices' => StationAssignments::stationIds($step), 'actions' => $actions,
                'crew_checkins' => $card ? app(StepCrew::class)->active($card->id, $stepNumber, $cycle) : [],
                'sop_media' => $step['sop_media'], ...RouteRequirements::stepSop($step),
            ];
        }
        $unitLabel = $unit ? $this->labels->forTraveler($unit, $card, $plan, $selected, $actor, $request->integer('station_id') ?: null) : null;
        $materials = $unit && $selected ? $this->production->materialProgress($unit, $plan, $selected['number']) : [];
        if (! $canReadTestDefinitions) {
            $plan['steps'] = array_map(function (array $step): array {
                unset($step['test_report']['measurements'], $step['measurement_definitions']);

                return $step;
            }, $plan['steps']);
            $selected = $number === null ? null : collect(Execution::unitSteps($plan))->firstWhere('number', $number);
        }

        return ExecutionJson::success([
            'order' => [
                ...$order->load('productType:id,code,name', 'line:id,code,name', 'erpJobs')->only([
                    'id', 'order_no', 'line', 'productType', 'status', 'planned_qty', 'produced_qty', 'customer_order_no', 'execution_release_id', 'erp_project_no',
                ]),
                'erp_job_nos' => $order->erpJobs->pluck('erp_job_no')->all(),
                'is_preassembly_branch' => PreassemblyInventory::isBranchOrder($order->id),
            ],
            'unit' => $unit ? $presentUnit($unit) + [
                'semi_finished_stock' => $semiFinished['receipt'] ?? null,
                'semi_finished_stock_reason' => $semiFinished['reason'] ?? null,
                'can_store_semi_finished' => ($semiFinished['eligible'] ?? false) && ! $semiFinished['stored']
                    && SemiFinishedStockService::authorized($actor),
            ] : null,
            'units' => $units->map($presentUnit),
            'semi_finished_locations' => $semiStock?->locationOptions($actor)->map->only([
                'id', 'code', 'name', 'warehouse_id', 'warehouse_code', 'warehouse_name',
            ]) ?? [],
            'open_shortages_units' => $open->pluck('serial_unit_id')->unique()->count(), 'open_shortages_count' => $open->count(), 'open_shortages' => $open,
            'launch_capacity' => app(WorkOrderPlanService::class)->launchCapacity($order),
            'requires_label' => UnitLabelService::required($plan),
            'preparations' => app(WorkOrderPreparation::class)->forTraveler($release, $plan),
            'can_batch_launch' => $canManageLabels && in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true),
            'can_print_labels' => $canManageLabels,
            'has_label_template' => $this->labels->printTemplate($actor->tenant_id) !== null,
            'tab' => $request->validated('tab', 'steps'), 'route' => $plan,
            'workstations' => $workstations->map(fn (Workstation $station) => [
                ...$station->only('id', 'code', 'name', 'line_id'), 'line' => $station->line?->only('id', 'code', 'name'),
            ]),
            'graph' => ['nodes' => $plan['steps'], 'edges' => Execution::routeEdges($plan)],
            'steps' => $progress, 'passes' => $passes, 'current' => $selected, 'inspections' => $inspections,
            'ipqc_records' => $card ? $this->sheets->ipqcRecords($card, $actor)->all() : [],
            'materials' => $unit ? $this->travelerMaterials($unit, $card, $plan, $actor) : [],
            'remaining_bom' => $materials,
            'substitute_approvals' => $unit && $selected && $materials && Execution::can($actor, Execution::OPERATE)
                ? app(SubstituteApprovals::class)->list($order, $release)->where('step_no', $selected['number'])
                    ->map(fn ($row) => ['id' => $row->id, 'label' => $row->label])->values() : [],
            'preassembly_bindings' => $card ? app(PreassemblyInventory::class)->unitBindings($card->id) : [],
            'test_tasks' => $card ? DB::table('execution_test_tasks')->where('card_id', $card->id)->orderBy('opened_at')->get() : [],
            'test_reports' => $testReports,
            'quality_disposition_offers' => $card && Execution::can($actor, Execution::QUALITY)
                ? QualityDispositionService::offers($card, $plan, $actor) : [],
            'tests' => $card ? DB::table('execution_tests')->where('card_id', $card->id)->orderBy('id')
                ->get(['id', 'step_no', 'cycle', 'run_key', 'source', 'verdict', 'evidence_sha256', 'tested_at', 'reason']) : [],
            'holds' => $holds, 'reworks' => $card ? DB::table('execution_reworks')->where('card_id', $card->id)->orderBy('id')
                ->get()->map(Execution::presentRework(...)) : [],
            ...((Execution::can($actor, Execution::SUPERVISE) || Execution::can($actor, Execution::QUALITY))
                ? ['rework_operators' => QualityController::reworkOperators($actor)] : []),
            'bad_part_cases' => $unit ? ExecutionBadPartCase::where('tenant_id', $actor->tenant_id)->where('serial_unit_id', $unit->id)->orderBy('id')->get() : [],
            'station_exceptions' => $unit ? app(StationExceptionService::class)->forUnit($unit) : [],
            'fqc' => $card ? [
                'passed' => $card->fqc_at !== null,
                'at' => $card->fqc_at,
                'by' => $card->fqc_by,
                'by_name' => $card->fqc_by ? User::where('tenant_id', $actor->tenant_id)->withTrashed()->whereKey($card->fqc_by)->value('name') : null,
                'checks' => json_decode($card->fqc_results ?? '[]', true),
            ] : null,
            'packing' => $unit ? app(FinishedGoodsService::class)->packageStatus($unit) : null,
            'putaway' => $card ? self::putawayState($unit, $card) : null,
            'unit_label' => $unitLabel,
            'reference_url' => Storage::disk('local')->exists(TravelerDownloads::referencePath($workOrder))
                ? route('mes-execution.reference', ['workOrder' => $workOrder], false) : null,
        ], meta: $meta);
    }

    private function travelerMaterials(SerialUnit $unit, object $card, array $plan, User $actor)
    {
        $components = $unit->components()->where('tenant_id', $actor->tenant_id)
            ->with('material:id,code,name', 'batchStep:id,step_number')->orderBy('id')->get();
        $recoveries = $components->pluck('id')->chunk(500)->flatMap(fn ($ids) => DB::table('execution_component_recoveries')
            ->whereIn('binding_id', $ids)->get())->keyBy('binding_id');

        return $components->map(function (SerialUnitComponent $component) use ($unit, $card, $plan, $actor, $recoveries) {
            $component->setRelation('unit', $unit);

            return $component->attributesToArray() + [
                'material' => $component->material,
                'recovery' => $recoveries->get($component->id),
                'removal_station_id' => $this->production->removalStation($component, $card, $plan, $actor),
            ];
        });
    }

    public function reference(Request $request, int $workOrder)
    {
        $order = Execution::order($workOrder, $request->user(), lock: false);

        return app(TravelerDownloads::class)->reference($request->user(), $order->id);
    }

    public function sopMedia(SopMediaRequest $request, int $workOrder, int $media)
    {
        $actor = $request->user();
        $order = Execution::order($workOrder, $actor, lock: false);
        $data = $request->validated();
        $release = $order->execution_release_id;
        if (isset($data['unit_id'])) {
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->findOrFail($data['unit_id']);
            $release = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->value('release_id');
        }
        abort_unless($release, 404);
        $row = RouteSopMedia::forRelease($release, $actor->tenant_id, Execution::plan($release)['steps'])->get($media);
        abort_unless($row, 404);

        return RouteSopMedia::stream($row, $request->boolean('thumb'));
    }

    public static function unitData(SerialUnit $unit): array
    {
        return ['id' => $unit->id, 'order_id' => $unit->work_order_id, 'psn' => $unit->psn, 'sn' => $unit->serial_no,
            'serial_no' => $unit->serial_no, 'status' => $unit->status];
    }

    public static function putawayState(SerialUnit $unit, object $card): ?object
    {
        return DB::table('execution_stock_units as s')->join('stock_documents as d', 'd.id', '=', 's.stock_document_id')
            ->join('receiving_locations as l', 'l.id', '=', 's.location_id')->where('s.card_id', $card->id)
            ->where('d.tenant_id', $unit->tenant_id)->where('l.tenant_id', $unit->tenant_id)
            ->first(['d.id', 'd.document_no', 'd.status', 'd.posted_at', 'l.code as bin_code']);
    }

    public static function unit(User $actor, int $id, bool $lock = false, bool $shiftSupport = false, bool $lockOrder = true): SerialUnit
    {
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($id);
        Execution::order((int) $unit->work_order_id, $actor, lock: $lock && $lockOrder, shiftSupport: $shiftSupport);
        if ($lock && $lockOrder && $unit->batch_id !== null) {
            Execution::lockForNoKeyUpdate(Batch::whereKey($unit->batch_id))->first();
        }

        return $lock ? Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id))->findOrFail($id) : $unit;
    }

    public static function resolveUnit(User $actor, array $data, bool $shiftSupport = false, bool $lockOrder = true): SerialUnit
    {
        if (isset($data['serial'])) {
            $unit = Execution::unit($data['serial'], $actor, shiftSupport: $shiftSupport, lockOrder: $lockOrder);
            abort_if(isset($data['unit_id']) && (int) $data['unit_id'] !== $unit->id, 404);

            return $unit;
        }

        return self::unit($actor, (int) $data['unit_id'], lock: true, shiftSupport: $shiftSupport, lockOrder: $lockOrder);
    }

    public static function checkFocus(object $card, array $data): void
    {
        abort_if((isset($data['release']) && (int) $card->release_id !== (int) $data['release'])
            || (isset($data['step'], $data['cycle']) && Execution::stepCycle($card, (int) $data['step']) !== (int) $data['cycle']),
            409, 'The execution release or cycle has changed.');
    }

    public static function workstation(User $actor, int $id): Workstation
    {
        return Workstation::where('is_active', true)->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->findOrFail($id);
    }

    public static function finishedBin(User $actor, string $code): ReceivingLocation
    {
        return ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('code', $code)->where('is_active', true)
            ->where('is_quarantine', false)
            ->whereHas('warehouse', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true)->forProducts())
            ->firstOrFail(['id']);
    }

    public function launch(ExecutionRequest $request, int $workOrder)
    {
        $actor = $request->user();
        $order = Execution::order($workOrder, $actor, lock: false);
        abort_unless($order->execution_release_id, 404);
        $data = $request->validated();
        $station = $this->selectedStation($request, (int) $data['station_id']);
        $key = $data['request_key'] ?? $request->header('Idempotency-Key');
        $unit = $this->production->launch($order, $data['psn'] ?? '', $actor, $station, $data['sn'] ?? null, $key);

        return ExecutionJson::success(self::unitData($unit), 201);
    }

    public function batchLaunch(ExecutionRequest $request, int $workOrder)
    {
        $actor = $request->user();
        abort_unless(UnitLabelService::canBatchManageLabels($actor), 403);
        $order = Execution::order($workOrder, $actor, lock: false);
        abort_unless($order->execution_release_id, 404);
        $data = $request->validated();
        $station = isset($data['station_id']) ? $this->selectedStation($request, (int) $data['station_id']) : null;
        $key = $data['request_key'] ?? $request->header('Idempotency-Key');
        $units = $this->production->batchLaunch($order, (int) $data['quantity'], $actor, $station, $data['serials'] ?? [], $key);
        $ids = $units->pluck('id')->all();
        $idQuery = '?unit_ids='.implode(',', $ids);
        $capacity = $key !== null ? DB::table('execution_batch_launch_requests')
            ->where('work_order_id', $order->id)->where('request_key', strtolower($key))->value('launch_capacity')
            : app(WorkOrderPlanService::class)->launchCapacity($order->refresh());

        return ExecutionJson::success([
            'order_id' => $order->id,
            'count' => $units->count(),
            'units' => $units->map(self::unitData(...))->values(),
            'unit_ids' => $ids,
            'launch_capacity' => (int) $capacity,
            'label_pdf_url' => route('mes-execution.order-labels', ['workOrder' => $order->id, 'format' => 'pdf'], false).$idQuery,
            'label_zpl_url' => route('mes-execution.order-labels', ['workOrder' => $order->id, 'format' => 'zpl'], false).$idQuery,
        ], 201);
    }

    public function orderLabels(ExecutionRequest $request, int $workOrder, string $format, LabelGenerator $generator)
    {
        $actor = $request->user();
        abort_unless(UnitLabelService::canBatchManageLabels($actor), 403);
        $order = Execution::order($workOrder, $actor, lock: false);
        $data = $request->validated();
        $cards = DB::table('execution_cards as c')->where('c.work_order_id', $order->id)->select('c.serial_unit_id');
        $excludedStatuses = [SerialUnit::STATUS_COMPLETED, ...SerialUnit::TERMINAL_STATUSES];
        $query = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
            ->with('workOrder.productType')->orderBy('id');
        if (isset($data['unit_ids'])) {
            $requested = array_values(array_unique(explode(',', $data['unit_ids'])));
            $ids = array_map(intval(...), $requested);
            abort_unless(array_map(strval(...), $ids) === $requested, 404);
            $units = collect($ids)->chunk(500)->flatMap(fn ($chunk) => (clone $query)->whereIn('id', $chunk)->whereIn('id', $cards)->get())
                ->sortBy('id')->values();
            abort_if($units->count() !== count($ids), 404);
            Execution::require($units->every(fn (SerialUnit $unit) => ! in_array($unit->status, $excludedStatuses, true)),
                '包含已完工、已发运或已报废的设备，无法批量打印生产标签。');
        } else {
            if (($data['scope'] ?? 'all') === 'unconfirmed') {
                $cards->join('execution_unit_labels as l', 'l.card_id', '=', 'c.id')->whereNull('l.confirmed_at');
            }
            $units = $query->whereIn('id', $cards)->whereNotIn('status', $excludedStatuses)->limit(201)->get();
        }

        Execution::require($units->isNotEmpty(), '该工单暂无符合条件的在制设备可打印标签。');
        $template = $this->labels->printTemplate($actor->tenant_id);
        Execution::require($template !== null, '请配置包含条码或二维码的整机标签模板。');
        Execution::require($units->count() <= 200, '单次最多批量打印 200 张标签，请分批勾选。');
        $filename = 'labels-order-'.$order->id;
        if ($format === 'pdf') {
            $response = $generator->pdfForSerialUnits($units, $template)->stream($filename.'.pdf');
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        return response($generator->zplForSerialUnits($units, $template), 200, [
            'Content-Type' => 'application/zpl',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.zpl"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function completePreparation(ExecutionRequest $request, int $workOrder, WorkOrderPreparation $preparation)
    {
        $actor = $request->user();
        $order = Execution::order($workOrder, $actor, lock: false);
        abort_unless($order->execution_release_id, 404);
        $data = $request->validated();
        $station = $this->selectedStation($request, (int) $data['station_id']);
        $release = (int) $data['release_id'];
        $preparation->complete($order, $release, $data['action_id'], $station, $actor);

        return ExecutionJson::success(['preparations' => $preparation->forTraveler($release, Execution::plan($release))]);
    }

    public function cancelLabel(InspectionActionRequest $request, int $serialUnit)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        $data = $request->validated();
        Execution::require($data['kind'] === UnitProductionService::CANCEL_FINAL_SN, '请选择取消待确认 SN 操作。');
        $station = $this->selectedStation($request, (int) $data['station_id']);

        return DB::transaction(function () use ($actor, $serialUnit, $data, $station) {
            $unit = self::unit($actor, $serialUnit, lock: true);
            self::checkFocus(Execution::card($unit), $data);
            $this->production->cancelFinalSn($unit, (int) $data['step'], $station, $actor);

            return ExecutionJson::success(self::unitData($unit));
        });
    }

    public function label(ExecutionRequest $request, int $serialUnit)
    {
        $data = $request->validated();
        $actor = $request->user();
        $station = $this->selectedStation($request, (int) $data['station_id']);

        return DB::transaction(function () use ($request, $serialUnit, $data, $actor, $station) {
            $unit = self::unit($actor, $serialUnit, lock: true);
            if ($request->command() === 'bind-final-sn') {
                $card = Execution::card($unit);
                self::checkFocus($card, $data);
                $step = Execution::unitStep(Execution::plan($card->release_id), (int) $data['step']);
                $action = collect(StationActionSequence::actions($step))->firstWhere('kind', UnitProductionService::BIND_FINAL_SN);
                abort_if(isset($data['action_id']) && ($action['id'] ?? null) !== $data['action_id'], 404);
                if (isset($data['psn'])) {
                    abort_unless(app(UnitSerialisation::class)->normalize($data['psn']) === $unit->psn, 409,
                        'The scanned PSN does not match the selected unit.');
                }
                $binding = $this->production->bindFinalSn($unit, (int) $data['step'], $station, $data['code'], $actor, $data['rescan'] ?? null);

                return ExecutionJson::success(['unit' => self::unitData($unit->refresh()), 'old_psn' => $unit->psn, ...$binding]);
            }
            if ($request->command() === 'label-confirm') {
                $this->labels->confirm($unit, $station, $data['scan'], $actor);

                return ExecutionJson::success(self::unitData($unit->refresh()));
            }

            $receipt = $this->labels->authorizeReprint($unit, $station, $data['mode'], $data['scan'] ?? null,
                $data['reason'], $data['evidence'] ?? null, $data['request_key'], $actor);

            return ExecutionJson::success(['receipt_id' => $receipt, ...TravelerDownloads::labelLinks($unit->id, $receipt, $station, absolute: false)]);
        });
    }

    private function selectedStation(Request $request, int $station): int
    {
        self::workstation($request->user(), $station);
        $selected = app(OperatorWorkstationSelection::class)->storedWorkstationId($request);
        abort_if($selected !== null && $selected !== $station, 403);

        return $station;
    }

    public function execute(ExecutionRequest $request)
    {
        $data = $request->validated();
        $actor = $request->user();

        return DB::transaction(function () use ($request, $data, $actor) {
            $command = $request->command();
            $stationActions = $command === 'station-actions';
            $lockOrder = $command === 'store-product';
            if ($command === 'finish') {
                $peek = isset($data['serial'])
                    ? Execution::lookup($data['serial'], $actor)
                    : SerialUnit::where('tenant_id', $actor->tenant_id)->find((int) ($data['unit_id'] ?? 0));
                $lockOrder = $peek !== null && $this->production->shouldLockOrderForFinish($peek, isset($data['step']) ? (int) $data['step'] : null);
            }
            if (in_array($command, ['bind', 'remove'], true)) {
                // resolveUnit locks the parent immediately, which reverses the order for an older child.
                $parent = isset($data['serial']) ? Execution::lookup($data['serial'], $actor)
                    : SerialUnit::where('tenant_id', $actor->tenant_id)->find($data['unit_id']);
                abort_unless($parent && (! isset($data['unit_id']) || (int) $data['unit_id'] === $parent->id), 404);
                Execution::order((int) $parent->work_order_id, $actor, lock: false);
                $traceLocker = app(SerialTraceService::class);
                $locked = $command === 'bind'
                    ? $traceLocker->lockBindingUnits($parent, $data['lot'], $actor)
                    : $traceLocker->lockUnbindingUnits($parent, (int) $data['component_id'], $actor);
                $unit = $locked->get($parent->id);
                abort_unless($unit->work_order_id === $parent->work_order_id
                    && (! isset($data['serial']) || Execution::lookup($data['serial'], $actor)?->id === $unit->id), 409, '整机已发生变化，请重新扫描。');
            } else {
                $unit = self::resolveUnit($actor, $data, shiftSupport: $stationActions, lockOrder: $lockOrder);
            }
            self::checkFocus(Execution::card($unit), $data);
            if (($data['time_mode'] ?? null) === 'scan') {
                abort_unless(app(UnitSerialisation::class)->normalize($data['serial']) === ($unit->serial_no ?? $unit->psn),
                    409, 'Scan the current physical serial number.');
            }
            $station = $data['station_id'] ?? null;
            if ($station !== null) {
                self::workstation($actor, $station);
            }
            if ($command === 'store-product') {
                self::finishedBin($actor, $data['bin']);
            }
            $number = $data['step'] ?? null;
            if ($stationActions) {
                self::authorizeStationActions($request, $unit, $number, $station);
            }
            $trace = app(SerialTraceService::class);
            $result = match ($command) {
                'start' => $this->production->start($unit, $number, $station, $actor, $data['time_mode'] ?? 'manual'),
                'route-task' => app(RouteRequirements::class)->record($unit, $number, $data['kind'], $data['key'], $station, $data['reference'] ?? null, $data['notes'] ?? null, $actor),
                'finish' => $this->production->finish($unit, $number, $station, $data['checks'], $actor, $data['feeders'] ?? [],
                    $data['records'] ?? [], stockScans: $data['stock_feeders'] ?? []),
                'crew-checkin', 'crew-checkout' => ['crew_checkins' => app(StepCrew::class)->change(
                    $unit, $data, $station, $actor, $command === 'crew-checkin',
                )],
                'station-actions' => $this->production->recordStationActions($unit, $number, $station, $data['checks'],
                    $data['records'] ?? [], $actor, shiftSupport: true),
                'return-station' => $this->production->returnStation($unit, $number, $station, $actor, $data['reason']),
                'store-product' => app(FinishedGoodsService::class)->storePackage($unit, $data['bin'], $actor, $data['checks'] ?? [], $data['records'] ?? [], $data['feeders'] ?? [], $station)->fresh(),
                'bind' => $trace->bindComponent($unit, $data['lot'], $actor, ['workstation_id' => (int) $station, 'step_number' => $number,
                    'quantity' => (float) $data['quantity'], 'substitute_approval_id' => $data['substitute_approval_id'] ?? null]),
                'remove' => $this->remove($unit, $data, $actor, $trace),
            };

            return ExecutionJson::success(['unit' => self::unitData($unit->refresh()), 'result' => $result]);
        }, 3);
    }

    public static function authorizeStationActions(Request $request, SerialUnit $unit, int $step, int $station): void
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        app(ShiftSupport::class)->guardStation($actor, (int) $unit->workOrder->line_id, $station);
        $handoff = app(OperatorHandoff::class);
        $pending = $handoff->context($request);
        if ($pending && $pending['unit_id'] === $unit->id && $pending['step'] === $step) {
            $work = $handoff->step($unit, $pending['station_id'], $step);
            Execution::require(! $work || $work[1]['number'] !== $step, '请先在流转卡扫描当前整机码接手。');
        }
    }

    private function remove(SerialUnit $unit, array $data, User $actor, SerialTraceService $trace)
    {
        $component = $unit->components()->where('tenant_id', $actor->tenant_id)->findOrFail($data['component_id']);
        abort_if(isset($data['step']) && (int) BatchStep::whereKey($component->batch_step_id)->value('step_number') !== (int) $data['step'], 404);

        return $trace->unbindComponent($component, $actor, $data['reason'], (int) $data['station_id'],
            restoreQuota: (bool) ($data['restore_quota'] ?? false));
    }

    public function inspection(ExecutionRequest $request, int $serialUnit)
    {
        $actor = $request->user();
        abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY)
            || Execution::can($actor, Execution::SUPERVISE)
            || (Execution::can($actor, Execution::FINAL) && $actor->can('view work orders')), 403);
        $unit = self::unit($actor, $serialUnit);
        $card = Execution::card($unit);
        $step = (int) $request->validated('step');
        $cycle = (int) $request->validated('cycle', Execution::stepCycle($card, $step));
        abort_if($cycle > Execution::stepCycle($card, $step), 404);

        return ExecutionJson::success($this->sheetState($unit, $card, $step, $cycle, $request->validated('action_id')));
    }

    private function sheetState(SerialUnit $unit, object $card, int $step, int $cycle, ?string $action = null, bool $terminal = false, bool $includeRecorders = false): array
    {
        $state = $this->sheets->getSheetState($card, $step, $cycle);
        if ($action !== null) {
            $state['sheets'] = array_values(array_filter($state['sheets'], fn ($sheet) => $sheet['id'] === $action));
            abort_if($state['sheets'] === [], 404);
            $state['gate'] = $this->sheets->evaluateGate($card, $step, $cycle, $state['sheets']);
        }

        return self::presentSheetState($unit, $state, $action, $terminal, $includeRecorders);
    }

    public static function presentSheetState(SerialUnit $unit, array $state, ?string $action = null, bool $terminal = false, bool $includeRecorders = false): array
    {
        $userIds = collect([$state, ...$state['previous_cycles']])->flatMap(function ($cycle) use ($includeRecorders) {
            $ids = $cycle['signatures']->pluck('signer_id');

            return $includeRecorders ? $ids->concat($cycle['items']->pluck('recorded_by'))->concat($cycle['ipqc_items']->pluck('recorded_by')) : $ids;
        })->filter()->unique()->values();
        $namesById = $userIds->chunk(500)->flatMap(fn ($ids) => User::where('tenant_id', $unit->tenant_id)
            ->withTrashed()->whereIn('id', $ids)->get(['id', 'name']))->pluck('name', 'id');

        $present = function (array $state) use ($unit, $action, $terminal, $namesById, $includeRecorders) {
            foreach (['items', 'ipqc_items', 'signatures', 'evidences'] as $key) {
                $state[$key] = $state[$key]->filter(fn ($row) => $action === null || $row->action_id === $action)->values();
            }
            if ($includeRecorders) {
                foreach (['items', 'ipqc_items'] as $key) {
                    $state[$key] = $state[$key]->map(fn ($row) => (object) [
                        ...(array) $row, 'recorded_by_name' => $namesById->get($row->recorded_by),
                    ]);
                }
            }
            $state['signatures'] = $state['signatures']->map(fn ($row) => (object) [
                ...(array) $row,
                'signer_name' => $namesById->get($row->signer_id),
            ]);
            $state['evidences'] = $state['evidences']->map(fn ($row) => self::photoData($row, $unit->id, $terminal));

            return $state;
        };
        $state['previous_cycles'] = array_map($present, $state['previous_cycles']);

        return $present($state);
    }

    public static function photoData(object $row, int $unit, bool $terminal = false): array
    {
        $url = $terminal
            ? route('mes-inline.evidence', ['evidence' => $row->id], false)
            : route('mes-execution.evidence', ['serialUnit' => $unit, 'evidence' => $row->id], false);

        return [...(array) $row, 'filename' => $row->original_name, 'media_type' => $row->mime_type,
            'bytes' => $row->size_bytes, 'url' => $url];
    }

    public function inspect(ExecutionRequest $request, int $serialUnit, ?int $evidence = null, ?int $boundStation = null)
    {
        $data = $request->validated();
        $actor = $request->user();
        if ($request->command() === 'ng-hold') {
            abort_unless(ProcessInspectionService::canTriggerNgHold($actor), 403, '仅质量员或系统管理员可执行过程检验 NG 冻结。');
        }
        $terminal = $boundStation !== null;
        $station = $boundStation ?? (int) $data['station_id'];
        if (! $terminal) {
            self::workstation($actor, $station);
        }
        $photo = null;
        if ($request->command() === 'evidence-upload') {
            $photo = $request->attributes->get('inspectionPhotoUpload');
            abort_unless($photo instanceof InspectionPhotoUpload, 409, '上传会话已变化，请重新选择照片。');
        }
        $operation = function () use ($request, $serialUnit, $evidence, $data, $actor, $terminal, $station, $photo) {
            $unit = $this->sheets->lockUnit($serialUnit, $actor, shiftSupport: $terminal);
            $card = Execution::card($unit);
            self::checkFocus($card, $data);
            $step = (int) $data['step'];
            $cycle = (int) $data['cycle'];
            $action = $data['action_id'] ?? null;
            $item = $data['item_id'] ?? null;
            if ($evidence !== null) {
                $row = DB::table(ProcessInspectionService::EVIDENCE)->where(['id' => $evidence, 'tenant_id' => $actor->tenant_id,
                    'card_id' => $card->id, 'serial_unit_id' => $unit->id, 'step_no' => $step, 'cycle' => $cycle])->firstOrFail();
                abort_if(($action !== null && $action !== $row->action_id) || ($item !== null && $item !== $row->item_id), 404);
                $this->sheets->invalidateEvidence($unit, $step, $cycle, $row->action_id, $row->item_id, $evidence, $data['reason'], $station, $actor, $terminal);

                return ExecutionJson::success(['id' => $evidence, 'invalidated_at' => DB::table(ProcessInspectionService::EVIDENCE)->where('id', $evidence)->value('invalidated_at')]);
            }
            switch ($request->command()) {
                case 'record':
                    $this->sheets->recordItems($unit, $step, $cycle, $action, $data['items'], $station, $actor, $terminal,
                        $data['inspector_role'] ?? 'self');
                    break;
                case 'evidence-upload':
                    $row = $this->sheets->uploadEvidence($unit, $step, $cycle, $action, $item, $photo, $station, $actor,
                        $terminal ? 'terminal' : 'web', $terminal);

                    return ExecutionJson::success(['evidence' => self::photoData($row, $unit->id, $terminal)], 201);
                case 'mobile-token':
                    $workerSession = $request->attributes->get('stationTerminal')?->session_id;
                    $token = app(MobilePhotoTokenService::class)->issueToken($unit, $step, $cycle, $action, $item, $station, $actor, $terminal,
                        workerSessionHash: $workerSession === null ? null : hash('sha256', $workerSession));
                    $url = '/mes/mobile-upload#token='.$token['token'];

                    return ExecutionJson::success(['id' => $token['id'], 'url' => $url, 'upload_url' => $url,
                        'expires_at' => $token['expires_at'], 'max_uploads' => $token['max_uploads']], 201);
                case 'sign':
                    $this->signSheet($unit, $step, $cycle, $action, $station, $actor, $data, $request->attributes->get('stationTerminal'));
                    break;
                case 'sign-prepare':
                    return ExecutionJson::success($this->sheets->prepareTerminalMutualSignature($unit, $step, $cycle, $action,
                        $request->attributes->get('stationTerminal'), $actor, $data));
                case 'ng-hold':
                    $hold = $this->sheets->triggerNgHold($unit, $step, $cycle, $station, $actor, $terminal,
                        $data['reason'] ?? null, $data['defect_code_id'] ?? null);

                    return ExecutionJson::success(['hold_id' => $hold]);
            }

            return ExecutionJson::success($this->sheetState($unit, $card, $step, $cycle, $action, $terminal));
        };

        return $photo ? $photo->transaction($operation) : DB::transaction($operation);
    }

    private function signSheet(SerialUnit $unit, int $step, int $cycle, string $action, int $station, User $actor, array $data, ?StationTerminal $terminal): void
    {
        $verifier = app(UnitQualitySignature::class);
        $method = $data['quality_method'] ?? (isset($data['badge_code']) ? 'badge' : 'session');
        $data['quality_method'] = $method;
        if ($data['role'] === 'self' && $method !== 'session') {
            $signer = $method === 'badge'
                ? $verifier->verifyBadge($actor, $data['badge_code'])
                : $verifier->verifyInspectionCredential($actor, $actor->id, $method, $data['quality_credential']);
            abort_unless($signer->id === $actor->id, 403);
            $data['quality_method'] = 'session';
            Execution::event($unit, $actor, 'inspection_self_reauthenticated', [
                'step' => $step, 'cycle' => $cycle, 'action_id' => $action, 'method' => $method,
            ], $station);
        } elseif (! $terminal && $data['role'] === 'mutual' && isset($data['badge_code']) && in_array($method, ['pin', 'password'], true)) {
            $signer = $verifier->verifyBadge($actor, $data['badge_code']);
            abort_if(isset($data['signer_id']) && (int) $data['signer_id'] !== $signer->id, 403);
            $data['signer_id'] = $signer->id;
        }
        $this->sheets->signInspection($unit, $step, $cycle, $action, $data['role'], $station, $actor, $data, $terminal !== null, $terminal);
    }

    public function evidence(Request $request, int $serialUnit, int $evidence)
    {
        DB::table(ProcessInspectionService::EVIDENCE)->where(['id' => $evidence, 'serial_unit_id' => $serialUnit,
            'tenant_id' => $request->user()->tenant_id])->firstOrFail(['id']);

        return $this->sheets->streamEvidence($evidence, $request->user());
    }

    public function testing(ExecutionRequest $request, ?string $task = null)
    {
        $data = $request->validated();
        $actor = $request->user();
        $file = $request->file('original');
        if (isset($data['station_id'])) {
            self::workstation($actor, $data['station_id']);
        }
        $result = match ($request->command()) {
            'test-tasks' => $this->reports->open($data['sn'], (int) $data['unit_id'], (int) $data['step'], (int) $data['station_id'], $actor),
            'test-start' => $this->reports->start($task, $actor),
            'test-interrupt' => $this->reports->interrupt($task, $data['reason'], $actor, $file?->get(), $file?->getClientOriginalName()),
            'test-match' => self::reportData($this->reports->matchRun($task, $data['run_key'], $actor)),
            'test-manual' => $this->manualReport($task, $data, $request),
            'test-upload' => $this->uploadReport($request, (int) $data['station_id']),
        };

        return ExecutionJson::success($result, in_array($request->command(), ['test-tasks', 'test-manual', 'test-upload'], true) ? 201 : 200);
    }

    public function uploadReport(ExecutionRequest $request, int $station, ?string $task = null): array
    {
        $actor = $request->user();
        $workstation = self::workstation($actor, $station);
        $file = $request->file('original');
        if ($task !== null) {
            [, $hint] = app(DeviceTestReport::class)->decode($file->get());
            abort_unless($hint === $task, 409, 'The report does not identify the selected task.');
        }
        [$report] = $this->reports->ingest($file->get(), $file->getClientOriginalName(), $workstation, $actor, 'upload');

        return self::reportData($report);
    }

    public function manualReport(string $task, array $data, ExecutionRequest $request): array
    {
        $actor = $request->user();
        $file = $request->file('original');
        $measurements = $data['measurements'] ?? [];
        if ($measurements !== [] && is_array($measurements[0])) {
            $row = DB::table('execution_test_tasks as t')->join('execution_cards as c', 'c.id', '=', 't.card_id')
                ->join('work_orders as o', 'o.id', '=', 'c.work_order_id')->where('t.id', $task)
                ->where('o.tenant_id', $actor->tenant_id)->firstOrFail(['c.release_id', 't.step_no', 'c.work_order_id']);
            Execution::order($row->work_order_id, $actor, lock: false);
            $step = Execution::unitStep(Execution::plan($row->release_id), $row->step_no);
            $byId = collect($measurements)->keyBy('id');
            $expected = collect($step['test_report']['measurements'] ?? [])->pluck('id');
            abort_unless($byId->count() === count($measurements) && $byId->count() === $expected->count()
                && $expected->every(fn ($id) => $byId->has($id)), 422, '请逐项提交全部已配置的测试项，且每项仅提交一次。');
            $measurements = $expected->map(fn ($id) => (string) $byId->get($id)['value'])->all();
        }
        $data['measurements'] = array_map(fn ($value) => (string) $value, $measurements);

        return self::reportData($this->reports->manual($task, $data, $file->get(), $file->getClientOriginalName(), $actor));
    }

    public static function reportData(object $report): array
    {
        return ['id' => $report->id, 'task_id' => $report->task_id, 'run_key' => $report->run_key, 'status' => $report->status,
            'source' => $report->source, 'filename' => $report->filename, 'sha256' => $report->sha256,
            'original_url' => route('mes-execution.test-original', ['report' => $report->id], false),
            'manual_record' => json_decode($report->manual_record ?? 'null', true)];
    }

    public function review(ExecutionRequest $request, int $report)
    {
        return ExecutionJson::success(self::reportData($this->reports->review($report, $request->validated('reason'), $request->user())));
    }

    public function original(Request $request, int $report)
    {
        return app(TravelerDownloads::class)->original($request->user(), $report);
    }
}
