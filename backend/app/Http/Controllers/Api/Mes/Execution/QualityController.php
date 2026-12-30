<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionDefectCode;
use App\Models\ExecutionUnitShortage;
use App\Models\Inspection;
use App\Models\InspectionPlan;
use App\Models\InspectionResult;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\IpqcQueueService;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\QualityDispositionService;
use App\Services\Execution\ReceivingResolutionService;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StationActionSequence;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Execution\UnitShortageService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Quality\ComponentRecoveryService;
use App\Services\Quality\DispositionService;
use App\Services\Quality\InboundInspectionService;
use App\Services\Quality\InspectionPlanVersionService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Quality\ReceivingSamplingService;
use App\Services\Traceability\LotWhereUsedService;
use App\Services\Traceability\SerialTraceService;
use App\Support\UnitSerialisation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class QualityController
{
    private const IQC_RELATIONS = ['results', 'material:id,code,name', 'plan', 'inspector:id,name'];

    public function __construct(
        private UnitQualityService $quality,
        private InboundInspectionService $iqcService,
        private ReceivingSamplingService $sampling,
        private IpqcQueueService $ipqcQueueService,
    ) {}

    private function orders(User $actor)
    {
        return WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor);
    }

    private function cards(User $actor)
    {
        return DB::table('execution_cards')->whereIn('execution_cards.work_order_id', $this->orders($actor)->select('id'));
    }

    private function holdRows(User $actor)
    {
        return DB::table('execution_holds')->whereIn('execution_holds.batch_id', DB::table('batches')
            ->whereIn('work_order_id', $this->orders($actor)->select('id'))->select('id'));
    }

    private function fqcBase(User $actor): Builder
    {
        // Mirror requiresFqc: standard main routes require a signature even
        // with zero checklist items. A DONE order can still await that signature.
        $releases = DB::table('execution_releases as fr')->select('fr.id')
            ->where(fn ($q) => $q->where(fn ($semi) => $semi->where('fr.plan->end_mode', 'semi_finished')
                ->whereNotNull('fr.plan->fqc[0]'))
                ->orWhere(fn ($main) => $main->where(fn ($mode) => $mode->whereNull('fr.plan->end_mode')
                    ->orWhere('fr.plan->end_mode', '!=', 'semi_finished'))
                    ->where(fn ($type) => $type->whereNull('fr.plan->route_type')->orWhere('fr.plan->route_type', '!=', 'semi_finished'))));

        return DB::table('execution_cards as c')
            ->whereNull('c.fqc_at')->whereIn('c.release_id', $releases)
            ->where(fn ($q) => $q->whereNotNull('c.completed_at')->orWhereIn('c.release_id',
                DB::table('execution_releases')->whereJsonTextContains('plan', 'pack_to_stock')->select('id')))
            ->joinSub($this->orders($actor)
                ->whereNotIn('status', [WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_REJECTED, ...WorkOrder::HELD_STATUSES])
                ->whereNotExists(fn ($q) => $q->from(PreassemblyInventory::BATCHES.' as b')->whereColumn('b.work_order_id', 'work_orders.id'))
                ->select(['id', 'status', 'order_no', 'product_type_id']), 'w', 'w.id', '=', 'c.work_order_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->whereColumn('u.work_order_id', 'c.work_order_id')->where('u.tenant_id', $actor->tenant_id)
            // Finishing the route only sets produced_at. Exclude historical
            // completions only when both records are closed. A packed unit can
            // lose its signature after a hold and still require reinspection.
            ->where(fn ($q) => $q->where('w.status', '!=', WorkOrder::STATUS_DONE)
                ->orWhere('u.status', '!=', SerialUnit::STATUS_COMPLETED)
                ->orWhereNotNull('u.packed_at')->orWhereNull('c.completed_at'))
            ->whereNotNull('u.serial_no')->whereNotIn('u.status', [SerialUnit::STATUS_BLOCKED, ...SerialUnit::TERMINAL_STATUSES])
            ->whereNotIn('u.id', MaterialLotStopService::heldUnits())
            ->whereNotExists(fn ($q) => $q->from('execution_bad_part_cases as d')->whereColumn('d.serial_unit_id', 'c.serial_unit_id')
                ->whereNull('d.deleted_at')->whereNotIn('d.status', ['closed', 'cancelled']))
            ->whereNotExists(fn ($q) => $q->from('execution_reworks as r')->whereColumn('r.card_id', 'c.id')->whereNull('r.closed_at'))
            ->whereNotExists(fn ($q) => $q->from('execution_holds as h')->whereColumn('h.batch_id', 'c.batch_id')
                ->where(fn ($q) => $q->whereNull('h.card_id')->orWhereColumn('h.card_id', 'c.id'))->whereNull('h.cleared_at'))
            ->whereExists(fn ($q) => $q->from('execution_passes as p')->whereColumn('p.card_id', 'c.id')
                ->whereNull('p.invalidated_at')->whereNotNull('p.finished_at'));
    }

    private function focusedFqc(User $actor, int $unitId): ?object
    {
        $card = $this->fqcBase($actor)->where('c.serial_unit_id', $unitId)->first(['c.*']);

        return $card && UnitQualityService::routeReadyForFqc($card, Execution::plan($card->release_id)) ? $card : null;
    }

    /**
     * Scan eligible cards once in display order. Keep only the requested page,
     * so summary and queue use the same readiness and shortage semantics.
     */
    private function scanFqc(User $actor, Builder $query, string $scope = 'all', int $offset = 0, int $limit = 0): array
    {
        $counts = ['ready' => 0, 'shortage_blocked' => 0, 'all' => 0];
        $page = collect();
        $query->addSelect(['c.id', 'c.serial_unit_id', 'c.release_id', 'c.completed_at', 'c.fqc_at']);
        foreach ($query->orderBy('c.id')->cursor()->chunk(500) as $chunk) {
            $cards = $chunk->collect();
            $plans = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())
                ->pluck('plan', 'id')->map(fn ($raw) => json_decode($raw, true, flags: JSON_THROW_ON_ERROR));
            $passes = DB::table('execution_passes')->whereIn('card_id', $cards->pluck('id'))
                ->whereNull('invalidated_at')->whereNotNull('finished_at')->get(['card_id', 'step_no'])->groupBy('card_id');
            $blocked = ExecutionUnitShortage::where('tenant_id', $actor->tenant_id)->where('status', ExecutionUnitShortage::STATUS_OPEN)
                ->whereIn('serial_unit_id', $cards->pluck('serial_unit_id'))->distinct()->pluck('serial_unit_id')->flip();
            foreach ($cards as $card) {
                $plan = $plans[$card->release_id];
                $finished = $passes->get($card->id, collect())->pluck('step_no')->all();
                if (! UnitQualityService::routeReadyForFqc($card, $plan, $finished)) {
                    continue;
                }
                $status = $blocked->has($card->serial_unit_id) ? 'shortage_blocked' : 'ready';
                $counts[$status]++;
                $counts['all']++;
                if (! $limit || ($scope !== 'all' && $scope !== $status) || $counts[$scope] <= $offset || $page->count() >= $limit) {
                    continue;
                }
                $steps = array_column(Execution::unitSteps($plan), 'number');
                $page->push([
                    'card_id' => $card->id, 'unit_id' => $card->serial_unit_id, 'sn' => $card->sn, 'psn' => $card->psn,
                    'work_order_id' => $card->work_order_id, 'release_id' => $card->release_id, 'order_no' => $card->order_no,
                    'product_code' => $card->product_code, 'product_name' => $card->product_name,
                    'revision' => $plan['revision'] ?? null, 'total_steps' => count($steps), 'end_mode' => $plan['end_mode'] ?? 'standard',
                    'completed_steps' => count(array_intersect($steps, $finished)),
                ]);
            }
        }

        return [$counts, $page];
    }

    public function canViewFqcEvidence(User $actor, int $unitId, int $cardId): bool
    {
        return Execution::can($actor, Execution::FINAL) && $this->focusedFqc($actor, $unitId)?->id === $cardId;
    }

    private function routeApprovals(User $actor): int
    {
        return app(RouteDesignService::class)->countPendingApprovals($actor);
    }

    public function summary(Request $request)
    {
        $actor = $request->user();
        abort_unless(Execution::can($actor, Execution::QUALITY) || Execution::can($actor, Execution::FINAL), 403);
        $cards = $this->cards($actor)->select('id');
        [$counts] = $this->scanFqc($actor, $this->fqcBase($actor));

        return ExecutionJson::success([
            'pending_iqc' => Inspection::where('tenant_id', $actor->tenant_id)->where('status', Inspection::STATUS_PENDING)->count(),
            'route_approvals' => $this->routeApprovals($actor),
            'open_holds' => $this->holdRows($actor)->whereNull('cleared_at')->count(),
            'active_bad_parts' => BadPartController::visible($actor)->whereNotIn('status', ['closed', 'cancelled'])->count(),
            'pending_ipqc' => Execution::can($actor, Execution::QUALITY) ? $this->ipqcQueueService->summaryCount($actor) : 0,
            'pending_fqc' => $counts['ready'],
            'shortage_blocked_fqc' => $counts['shortage_blocked'],
            'rework_queue' => DB::table('execution_reworks')->whereIn('card_id', $cards)->whereNull('closed_at')->count(),
        ]);
    }

    public function recordIpqc(ExecutionRequest $request)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::QUALITY);
        $data = $request->validated();

        return DB::transaction(function () use ($actor, $data) {
            $batchScope = (bool) ($data['batch_scope'] ?? false);
            if ($batchScope) {
                // Lock batch work orders and serial units in ascending ID order before locking the scanned unit.
                $peek = isset($data['serial']) ? Execution::lookup($data['serial'], $actor)
                    : SerialUnit::where('tenant_id', $actor->tenant_id)->find((int) ($data['unit_id'] ?? 0));
                abort_unless($peek && (! isset($data['unit_id']) || (int) $data['unit_id'] === $peek->id), 404);
                Execution::order((int) $peek->work_order_id, $actor, lock: false);
                $unit = $this->quality->lockBatchUnits($peek, $actor);
                abort_unless($unit->work_order_id === $peek->work_order_id && $unit->batch_id === $peek->batch_id
                    && (! isset($data['serial']) || Execution::lookup($data['serial'], $actor)?->id === $unit->id), 409, '整机已发生变化，请重新扫描。');
            } else {
                $unit = OrderTravelerController::resolveUnit($actor, $data, lockOrder: false);
            }
            $this->quality->ipqc($unit, $data['step'], $data['passed'], $batchScope,
                $data['notes'], $actor, $data['station_id'] ?? null, defectCodeId: $data['defect_code_id'] ?? null);
            $record = DB::table('execution_ipqc')->where(['card_id' => Execution::card($unit)->id, 'step_no' => $data['step']])
                ->latest('id')->firstOrFail();

            return ExecutionJson::success($record, 201);
        }, 3);
    }

    public function rejectFqc(ExecutionRequest $request)
    {
        $actor = $request->user();
        abort_unless(Execution::can($actor, Execution::FINAL) || Execution::can($actor, Execution::QUALITY), 403);
        $data = $request->validated();
        $unit = OrderTravelerController::unit($actor, $data['unit_id']);

        return ExecutionJson::success($this->quality->rejectFqc($unit, $data['target_step'], $data['reason'], $actor,
            $data['retest_step'] ?? null, $data['max_rework_override_reason'] ?? null,
            recheckScope: $data['recheck_scope'] ?? null, recheckSteps: $data['recheck_steps'] ?? null), 201);
    }

    public function ipqcQueue(ExecutionRequest $request)
    {
        return response()->json(['ok' => true, ...$this->ipqcQueueService->queue($request->user(), $request->validated())]);
    }

    public function ipqcSpotUnits(ExecutionRequest $request)
    {
        return response()->json(['ok' => true, ...$this->ipqcQueueService->spotUnits($request->user(), $request->validated())]);
    }

    public function ipqcLookup(ExecutionRequest $request)
    {
        $detail = $this->ipqcQueueService->lookupBySerial($request->user(), $request->validated('q'), $request->boolean('all_steps'));

        return $this->ipqcDetail($request->user(), $detail);
    }

    public function ipqcUnit(ExecutionRequest $request, int $serialUnit)
    {
        $detail = $this->ipqcQueueService->unitDetail($request->user(), $serialUnit,
            $request->integer('step') ?: null, $request->integer('cycle') ?: null, $request->boolean('all_steps'));

        return $this->ipqcDetail($request->user(), $detail);
    }

    private function ipqcDetail(User $actor, array $detail)
    {
        $detail['mutual_reauth_methods'] = array_values(array_filter([
            filled($actor->pin) ? 'pin' : null,
            $actor->canLoginWorkbench() && ! $actor->isAdUser() && ! $actor->ad_disabled ? 'password' : null,
        ]));

        return ExecutionJson::success($detail);
    }

    public function iqc(ExecutionRequest $request)
    {
        if (! Execution::can($request->user(), Execution::QUALITY)) {
            Gate::authorize('viewAny', Inspection::class);
        }
        $data = $request->validated();
        $page = Inspection::where('tenant_id', $request->user()->tenant_id)->with('material:id,code,name', 'inspector:id,name')
            ->when($data['material_id'] ?? null, fn ($q, $id) => $q->where('material_id', $id))
            ->when($data['lot_number'] ?? null, fn ($q, $lot) => $q->where('lot_number', $lot))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['date_from'] ?? null, fn ($q, $date) => $q->whereDate('started_at', '>=', $date))
            ->when($data['date_to'] ?? null, fn ($q, $date) => $q->whereDate('started_at', '<=', $date))
            ->when($data['q'] ?? null, fn ($q, $text) => $q->whereLike('lot_number', "%$text%"))
            ->latest('started_at')->latest('id')->paginate($request->perPage());

        return ExecutionJson::page($page);
    }

    public function inspection(Request $request, int $inspection)
    {
        $row = $this->inspectionRow($request, $inspection);
        $this->authorizeInspectionRead($request->user(), $row);

        return ExecutionJson::success($this->inspectionData($row));
    }

    public function inspect(ExecutionRequest $request, int $inspection, ?int $result = null)
    {
        $row = $this->inspectionRow($request, $inspection);
        $actor = $request->user();
        $data = $request->validated();
        switch ($request->command()) {
            case 'iqc-result':
                Gate::authorize('recordResult', $row);
                $criterion = $row->results()->findOrFail($result);
                $key = $criterion->criterion_type === InspectionResult::TYPE_MEASUREMENT ? 'value_numeric' : 'value_boolean';
                if (! isset($data[$key])) {
                    throw ValidationException::withMessages([$key => 'Enter the value required by this inspection criterion.']);
                }

                return ExecutionJson::success($this->iqcService->recordResult($criterion, $data));
            case 'iqc-complete':
                Gate::authorize('complete', $row);
                $row = $this->iqcService->complete($row, $data['notes'] ?? null, $actor);
                break;
            case 'iqc-disposition':
                Gate::authorize('disposition', $row);
                $row = app(DispositionService::class)->apply($row, $data['disposition'], $data['notes'] ?? null, $actor);
                break;
            case 'iqc-sampling':
                Gate::authorize('recordResult', $row);
                $this->sampling->record($row, $data, $request->file('photo'), $actor);

                return ExecutionJson::success($this->sampleData($row->id), 201);
        }

        return ExecutionJson::success($this->inspectionData($row));
    }

    private function inspectionRow(Request $request, int $id): Inspection
    {
        return Inspection::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);
    }

    private function inspectionData(Inspection $row): array
    {
        return [...$row->load(self::IQC_RELATIONS)->toArray(), 'sample' => $this->sampleData($row->id)];
    }

    private function sampleData(int $id): ?array
    {
        $sample = $this->sampling->sample($id);
        if (! $sample) {
            return null;
        }
        $photo = $sample->evidence_path ? ['sha256' => $sample->evidence_sha256,
            'url' => route('mes-execution.iqc-photo', ['inspection' => $id], false)] : null;
        unset($sample->evidence_path);

        return [...(array) $sample, 'photo' => $photo];
    }

    public function samplingPhoto(Request $request, int $inspection)
    {
        $this->authorizeInspectionRead($request->user(), $this->inspectionRow($request, $inspection));
        $sample = $this->sampling->sample($inspection);
        abort_unless($sample?->evidence_path && Storage::disk('local')->exists($sample->evidence_path), 404);
        $bytes = Storage::disk('local')->get($sample->evidence_path);
        abort_unless(is_string($bytes) && hash_equals($sample->evidence_sha256, hash('sha256', $bytes)), 409);
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        abort_unless(in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true), 409);

        return response($bytes, 200, ['Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    private function authorizeInspectionRead(User $actor, Inspection $inspection): void
    {
        if (! Execution::can($actor, Execution::QUALITY)) {
            Gate::authorize('view', $inspection);
        }
    }

    public function plans(ExecutionRequest $request)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::QUALITY);
        $query = InspectionPlan::where('tenant_id', $actor->tenant_id)
            ->when($request->validated('material_id'), fn ($q, $id) => $q->where('material_id', $id))
            ->when($request->validated('q'), fn ($q, $text) => $q->whereLike('name', "%$text%"));
        match ($request->validated('status')) {
            'draft' => $query->whereNull('published_at'), 'published' => $query->whereNotNull('published_at')->where('is_active', true),
            'superseded' => $query->whereNotNull('published_at')->where('is_active', false), default => null,
        };

        return ExecutionJson::page($query->latest('id')->paginate($request->perPage()));
    }

    public function plan(ExecutionRequest $request, ?int $plan = null)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::QUALITY);
        $data = $request->validated();
        unset($data['operation'], $data['focus']);
        if (isset($data['material_id'])) {
            Material::where('tenant_id', $actor->tenant_id)->active()->findOrFail($data['material_id']);
        }
        if (isset($data['material_type_id'])) {
            MaterialType::where('tenant_id', $actor->tenant_id)->findOrFail($data['material_type_id']);
        }
        if ($plan === null) {
            return ExecutionJson::success(InspectionPlan::create([...$data, 'tenant_id' => $actor->tenant_id,
                'version' => 1, 'is_active' => false]), 201);
        }
        $row = DB::transaction(function () use ($actor, $data, $plan, $request) {
            $query = InspectionPlan::where('tenant_id', $actor->tenant_id);
            $row = (clone $query)->findOrFail($plan);
            (clone $query)->lockForUpdate()->findOrFail($row->rootId());
            $row = $query->lockForUpdate()->findOrFail($plan);
            $versions = app(InspectionPlanVersionService::class);
            if ($request->command() === 'plan-publish') {
                if (! collect(InspectionPlan::normalizeCriteria($row->criteria))->contains(fn ($criterion) => $criterion['required'] ?? true)) {
                    throw ValidationException::withMessages(['criteria' => 'A published plan must have a required criterion.']);
                }

                return $versions->publish($row);
            }
            foreach (['material_id', 'material_type_id'] as $field) {
                abort_if(array_key_exists($field, $data) && (int) $data[$field] !== (int) $row->$field, 409,
                    'Keep the material scope associated with this plan.');
                $data[$field] = $row->$field;
            }
            if ($row->isPublished()) {
                return $versions->createNewVersion($row, $data);
            }
            $row->update($data);

            return $row;
        }, 3);

        return ExecutionJson::success($row);
    }

    public function receiving(ExecutionRequest $request, ReceivingResolutionService $service)
    {
        $actor = $request->user();
        $data = $request->validated();

        return DB::transaction(function () use ($actor, $data, $request, $service) {
            $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($data['receipt_id']);
            match ($request->command()) {
                'resolution' => $service->propose($receipt, isset($data['quantity']) ? (float) $data['quantity'] : null, (bool) $data['deviation'],
                    $data['reason'], $actor, $data['batches'] ?? null),
                'approve-resolution' => $service->approve($receipt, $data['side'], $actor),
                'allow-return' => $service->allowReturn($receipt, $actor),
                'supplier-return' => $service->returnToSupplier($receipt, $data['reference'], (float) $data['quantity'], $data['reason'],
                    $actor, $data['supplier_batch'] ?? null),
            };

            return ExecutionJson::success(['receipt_id' => $receipt->id, 'resolution' => $receipt->resolution()]);
        }, 3);
    }

    public function holds(ExecutionRequest $request)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::QUALITY);
        $data = $request->validated();
        $query = $this->holdRows($actor)
            ->join('batches as b', 'b.id', '=', 'execution_holds.batch_id')
            ->join('work_orders as o', 'o.id', '=', 'b.work_order_id')
            ->when($data['batch_id'] ?? null, fn ($q, $id) => $q->where('execution_holds.batch_id', $id))
            ->when($data['unit_id'] ?? null, function ($q, $id) use ($actor) {
                $card = Execution::card(OrderTravelerController::unit($actor, $id));

                return $q->where('execution_holds.batch_id', $card->batch_id)->where(fn ($q) => $q->whereNull('card_id')->orWhere('card_id', $card->id));
            });
        if (isset($data['severity'])) {
            $severity = $data['severity'] === 'severe' ? ['major', 'critical'] : [$data['severity']];
            $query->whereIn('execution_holds.defect_code_id', ExecutionDefectCode::withTrashed()
                ->where('tenant_id', $actor->tenant_id)->whereIn('severity', $severity)->select('id'));
        }
        if (isset($data['active'])) {
            $data['active'] ? $query->whereNull('cleared_at') : $query->whereNotNull('cleared_at');
        }

        $page = $query->latest('execution_holds.id')->paginate($request->perPage(), ['execution_holds.*', 'o.id as order_id', 'o.order_no']);
        $bins = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('is_active', true)->where('is_quarantine', false)
            ->whereHas('warehouse', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true)->forMaterials())
            ->with('warehouse:id,code,name')->orderBy('code')->get(['id', 'warehouse_id', 'code', 'name'])
            ->map(fn (ReceivingLocation $bin) => [
                'id' => $bin->id, 'code' => $bin->code, 'name' => $bin->name,
                'warehouse_code' => $bin->warehouse?->code, 'warehouse_name' => $bin->warehouse?->name,
            ]);

        return ExecutionJson::success($this->enrichHolds($page->getCollection(), $actor), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
            'last_page' => $page->lastPage(), 'recovery_bins' => $bins, 'rework_operators' => self::reworkOperators($actor),
            'pending_recoveries' => $this->pendingRecoveries($actor, $data),
        ]);
    }

    public static function reworkOperators(User $actor): Collection
    {
        return User::where('tenant_id', $actor->tenant_id)->where('account_type', 'user')->where('force_password_change', false)
            ->where('ad_disabled', false)
            ->where(fn ($q) => $q->whereNull('worker_id')->orWhereHas('worker', fn ($worker) => $worker
                ->where('tenant_id', $actor->tenant_id)->where('is_active', true)))
            ->with(['roles', 'permissions'])->orderBy('name')->orderBy('id')->get(['id', 'name', 'username', 'account_type'])
            ->filter(fn (User $user) => Execution::can($user, Execution::OPERATE))
            ->map(fn (User $user) => $user->only('id', 'name', 'username'))->values();
    }

    /** A removed component can outlive its hold and its rework ticket. */
    private function pendingRecoveries(User $actor, array $filters): Collection
    {
        return DB::table('execution_component_recoveries as r')
            ->leftJoin('serial_unit_components as b', 'b.id', '=', 'r.binding_id')
            ->leftJoin(PreassemblyInventory::BINDINGS.' as p', 'p.id', '=', 'r.preassembly_binding_id')
            ->leftJoin(PreassemblyInventory::PARTS.' as part', 'part.id', '=', 'p.preassembly_part_id')
            ->leftJoin(PreassemblyInventory::BATCHES.' as source', 'source.id', '=', 'part.preassembly_batch_id')
            ->leftJoin('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->join('serial_units as u', 'u.id', '=', DB::raw('COALESCE(b.serial_unit_id, c.serial_unit_id)'))
            ->join('work_orders as o', 'o.id', '=', 'u.work_order_id')
            ->whereIn('o.id', $this->orders($actor)->select('id'))->where('u.tenant_id', $actor->tenant_id)
            ->where(fn ($q) => $q->whereNull('r.binding_id')->orWhere('b.tenant_id', $actor->tenant_id))
            ->where(fn ($q) => $q->whereNull('r.preassembly_binding_id')->orWhere(fn ($q) => $q
                ->where('source.tenant_key', $actor->tenant_id ?? 0)->whereColumn('c.work_order_id', 'o.id')))
            ->whereNull('r.decision')
            ->when($filters['unit_id'] ?? null, fn ($q, $id) => $q->where('u.id', $id))
            ->when($filters['batch_id'] ?? null, fn ($q, $id) => $q->where('u.batch_id', $id))
            ->orderBy('r.id')->get([
                'r.*', 'u.id as unit_id', 'u.id as serial_unit_id', 'u.psn', 'u.serial_no', 'u.status as unit_status',
                'o.id as work_order_id', 'o.order_no', 'b.material_id', 'b.material_lot_id', 'b.quantity', 'b.unbound_at',
                DB::raw('COALESCE(b.identifier, part.code) as identifier'),
            ]);
    }

    private function enrichHolds(Collection $holds, User $actor): Collection
    {
        if ($holds->isEmpty()) {
            return $holds;
        }
        // Only batch holds need the other cards in the batch, including terminal cards for routing policy.
        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('u.tenant_id', $actor->tenant_id)->whereColumn('u.work_order_id', 'c.work_order_id')
            ->whereIn('c.work_order_id', $holds->pluck('order_id')->unique())
            ->where(fn ($q) => $q->whereIn('c.id', $holds->pluck('card_id')->filter())
                ->orWhereIn('c.batch_id', $holds->whereNull('card_id')->pluck('batch_id')))
            ->orderBy('c.id')->get(['c.id', 'c.batch_id', 'c.work_order_id', 'c.serial_unit_id', 'c.release_id',
                'c.cycle', 'c.operation_cycles', 'u.serial_no', 'u.psn', 'u.status as unit_status'])->keyBy('id');
        $reworks = DB::table('execution_reworks')->whereIntegerInRaw('card_id', $cards->keys())->whereNull('closed_at')
            ->get(['id', 'card_id', 'inspection_hold_id', 'status', 'target_step', 'test_step', 'recheck_scope', 'recheck_steps', 'reason', 'claimed_by', 'claimed_at', 'repaired_at',
                'handover_count', 'last_handover_from', 'last_handover_at', 'reassigned_by', 'reassigned_at', 'max_rework_override_by', 'max_rework_override_reason'])
            ->keyBy('card_id');
        $userIds = $reworks->flatMap(fn ($work) => [$work->claimed_by, $work->last_handover_from, $work->reassigned_by])->filter()->unique();
        $userNames = User::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', $userIds)->pluck('name', 'id');
        $codes = ExecutionDefectCode::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->whereIn('id', $holds->pluck('defect_code_id')->filter()->unique())
            ->get(['id', 'code', 'name', 'category', 'severity'])->keyBy('id');
        $reports = DB::table('execution_test_reports as r')->join('execution_test_tasks as t', 't.id', '=', 'r.task_id')
            ->join('execution_holds as h', 'h.id', '=', 'r.failure_hold_id')
            ->where('r.tenant_key', $actor->tenant_id ?? 0)->whereNull('r.reviewed_at')
            ->whereIn('r.failure_hold_id', $holds->where('kind', 'test')->pluck('id'))
            ->whereColumn('t.card_id', 'h.card_id')->whereColumn('t.step_no', 'h.step_no')
            ->orderBy('r.id')->get(['r.id', 'r.failure_hold_id', 't.step_no as step', 'r.received_at as created_at'])
            ->keyBy('failure_hold_id');
        $guidance = $this->quality->holdGuidance($holds, $actor, $cards, $reworks, $reports);

        return $holds->map(function ($hold) use ($cards, $reworks, $userNames, $codes, $reports, $guidance) {
            $card = $cards->get($hold->card_id);
            $work = $reworks->get($hold->card_id);
            $report = $reports->get($hold->id);
            $details = $guidance->get($hold->id);
            $names = array_column($details['route_steps'], 'name', 'number');

            return [
                ...(array) $hold, 'unit_id' => $card?->serial_unit_id, 'serial' => $card?->serial_no ?? $card?->psn,
                ...$details,
                'defect_code' => $codes->get($hold->defect_code_id),
                'rework' => $work ? [
                    'id' => $work->id, 'status' => $work->status, 'reason' => $work->reason,
                    'recheck_scope' => $work->recheck_scope ?? UnitQualityService::RECHECK_SCOPE_FULL, 'recheck_steps' => Execution::reworkSteps($work),
                    'target_step' => $work->target_step, 'target_step_name' => $names[$work->target_step] ?? null,
                    'test_step' => $work->test_step, 'test_step_name' => $names[$work->test_step] ?? null,
                    'claimed_by' => $work->claimed_by, 'claimed_by_name' => $userNames->get($work->claimed_by),
                    'claimed_at' => $work->claimed_at, 'repaired_at' => $work->repaired_at,
                    'handover_count' => $work->handover_count, 'last_handover_from' => $work->last_handover_from,
                    'last_handover_from_name' => $userNames->get($work->last_handover_from), 'last_handover_at' => $work->last_handover_at,
                    'reassigned_by' => $work->reassigned_by, 'reassigned_by_name' => $userNames->get($work->reassigned_by),
                    'reassigned_at' => $work->reassigned_at,
                    'max_rework_override_by' => $work->max_rework_override_by, 'max_rework_override_reason' => $work->max_rework_override_reason,
                ] : null,
                'failed_report' => $report ? [
                    'id' => $report->id, 'step' => $report->step, 'step_name' => $names[$report->step] ?? null,
                    'created_at' => $report->created_at,
                ] : null,
            ];
        });
    }

    public function lotStop(ExecutionRequest $request, MaterialLotStopService $service)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::QUALITY);
        $lot = MaterialLot::where('tenant_id', $actor->tenant_id)->findOrFail($request->validated('lot_id'));
        $id = $service->stop($lot, $request->validated('reason'), $actor);

        return ExecutionJson::success(DB::table('execution_lot_stops')->where('id', $id)->firstOrFail(), 201);
    }

    public function holdImpact(ExecutionRequest $request, LotWhereUsedService $trace)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::QUALITY);
        $lots = MaterialLot::where('tenant_id', $actor->tenant_id);
        if ($request->filled('q')) {
            $term = trim($request->validated('q'));
            $matches = $lots->where(fn ($query) => $query->whereContains('lot_number', $term)
                ->orWhereContains('supplier_lot_no', $term)
                ->orWhereHas('material', fn ($material) => $material->withTrashed()->where('tenant_id', $actor->tenant_id)
                    ->where(fn ($q) => $q->whereContains('code', $term)->orWhereContains('name', $term))))
                ->with(['material' => fn ($q) => $q->withTrashed()->where('tenant_id', $actor->tenant_id)->select('id', 'code', 'name')])
                ->orderBy('lot_number')->orderBy('id')->limit(20)
                ->get(['id', 'lot_number', 'supplier_lot_no', 'status', 'material_id']);
            $stopped = DB::table('execution_lot_stops')->whereIn('material_lot_id', $matches->modelKeys())
                ->whereNull('released_at')->pluck('material_lot_id')->flip();

            return ExecutionJson::success(['lots' => $matches->map(fn (MaterialLot $lot) => [
                ...$lot->only('id', 'lot_number', 'supplier_lot_no', 'status'),
                'material' => $lot->material?->only('id', 'code', 'name'),
                'is_stopped' => $stopped->has($lot->id),
            ])]);
        }
        if ($request->filled('lot_number')) {
            $term = trim($request->validated('lot_number'));
            $lot = (clone $lots)->where('lot_number', $term)->first()
                ?? $lots->whereRaw('lower(lot_number) = ?', [mb_strtolower($term)])->orderBy('id')->firstOrFail();
        } else {
            $lot = $lots->findOrFail($request->validated('lot_id'));
        }
        $impact = $trace->whereUsed($lot, exactBindings: true);
        $ids = collect([...$impact['direct_units'], ...$impact['parent_units']])->pluck('id');
        $units = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', $this->orders($actor)->select('id'))
            ->whereIn('id', $ids)->with('workOrder:id,order_no')->orderBy('id')->get()
            ->map(fn (SerialUnit $unit) => OrderTravelerController::unitData($unit) + ['order_no' => $unit->workOrder?->order_no]);

        return ExecutionJson::success(['lot' => $lot, 'affected_units' => $units, 'truncated' => $impact['truncated'],
            'active_stop' => MaterialLotStopService::open($lot->id)->first(),
            'history' => DB::table('execution_lot_stops')->where('material_lot_id', $lot->id)->latest('id')->get()]);
    }

    public function signature(ExecutionRequest $request)
    {
        $actor = $request->user();
        $data = $request->validated();
        $action = str($request->command())->before('-prepare')->toString();
        $prepare = str_ends_with($request->command(), '-prepare');
        Execution::authorize($actor, $action === 'fqc' ? Execution::FINAL : Execution::QUALITY);
        if (isset($data['station_id'])) {
            OrderTravelerController::workstation($actor, $data['station_id']);
        }

        return DB::transaction(function () use ($actor, $action, $prepare, $request, $data) {
            if (isset($data['stop_id'])) {
                return $this->releaseLot($request, $data, $prepare);
            }
            $unit = OrderTravelerController::resolveUnit($actor, $data);
            $challenge = $action === 'authorize-retest'
                ? app(QualityDispositionService::class)->finishSignature($request, $unit, [...$data, 'number' => $data['step']], $actor, $prepare,
                    maxReworkOverrideReason: $data['max_rework_override_reason'] ?? null)
                : $this->quality->finishSignature($request, $action, $unit, $data, $actor, $prepare);
            if ($prepare) {
                return ExecutionJson::success($challenge);
            }
            $card = Execution::card($unit);
            if ($action === 'fqc') {
                $signature = DB::table('execution_signatures')->where(['action' => 'fqc', 'card_id' => $card->id, 'user_id' => $actor->id])
                    ->latest('verified_at')->first(['id', 'method', 'verified_at']);
                abort_unless($signature && $card->fqc_at, 409);

                return ExecutionJson::success(['unit' => OrderTravelerController::unitData($unit->refresh()),
                    'signature' => $signature, 'receipt' => ['verified' => true, 'id' => $signature->id, 'verified_at' => $signature->verified_at]]);
            }

            return ExecutionJson::success(['unit' => OrderTravelerController::unitData($unit->refresh()),
                'hold' => isset($data['hold_id']) ? $this->holdRows($actor)->find($data['hold_id']) : null, 'rework' => Execution::presentRework(Execution::openRework($card))]);
        }, 3);
    }

    private function releaseLot(ExecutionRequest $request, array $data, bool $prepare)
    {
        $actor = $request->user();
        $query = DB::table('execution_lot_stops')->whereIn('material_lot_id',
            MaterialLot::where('tenant_id', $actor->tenant_id)->select('id'));
        $stop = (clone $query)->find($data['stop_id']);
        abort_unless($stop, 404);
        $lot = MaterialLot::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($stop->material_lot_id);
        $stop = $query->lockForUpdate()->find($stop->id);
        $signatures = app(UnitQualitySignature::class);
        $subject = ['action' => 'lot-release', 'subject_type' => 'material_lot_stop', 'subject_id' => $stop->id];
        $payload = ['reason' => $data['reason']];
        if ($prepare) {
            abort_if($stop->released_at, 409);

            return ExecutionJson::success($signatures->prepare($request, $actor, $subject, $payload));
        }
        if ($signatures->record($request, $actor, $subject, $payload, allowNew: ! $stop->released_at) !== null) {
            app(MaterialLotStopService::class)->release($lot, $stop, $data['reason'], $actor);
        }

        return ExecutionJson::success($query->find($stop->id));
    }

    public function rework(ExecutionRequest $request)
    {
        $actor = $request->user();
        $data = $request->validated();
        $command = $request->command();

        return DB::transaction(function () use ($actor, $data, $command) {
            $unit = OrderTravelerController::resolveUnit($actor, $data, shiftSupport: false);
            if ($command === 'rework') {
                $this->quality->openRework($unit, $data['step'], $data['test_step'], $data['reason'], $actor,
                    maxReworkOverrideReason: $data['max_rework_override_reason'] ?? null,
                    recheckScope: $data['recheck_scope'] ?? null, recheckSteps: $data['recheck_steps'] ?? null);
            } else {
                self::reworkFocus($unit, Execution::card($unit), $data);
                $station = $data['station_id'] ?? null;
                $reason = $data['reason'] ?? null;
                match ($command) {
                    'handover' => $this->quality->handoverRework($unit, $actor, $station, $reason, shiftSupport: false),
                    'release-claim' => $this->quality->releaseReworkClaim($unit, $actor, $station, $reason, shiftSupport: false),
                    'reassign' => $this->quality->reassignRework($unit, $data['target_user_id'], $actor, $station, $reason, shiftSupport: false),
                    'claim' => $this->quality->claimRework($unit, $actor, $station, $data['scanned_unit'] ?? null, shiftSupport: false),
                    'repair' => $this->quality->repair($unit, $command, $reason, $actor, $station, shiftSupport: false),
                };
            }

            return ExecutionJson::success(Execution::presentRework(Execution::openRework(Execution::card($unit))), $command === 'rework' ? 201 : 200);
        }, 3);
    }

    public static function reworkFocus(SerialUnit $unit, object $card, array $data): object
    {
        $work = Execution::openRework($card);
        Execution::require($work !== null, '没有可处理的单台返工单。');
        abort_if((isset($data['rework_id']) && (int) $data['rework_id'] !== $work->id)
            || (isset($data['step']) && (int) $data['step'] !== $work->target_step)
            || (isset($data['cycle']) && (int) $data['cycle'] !== Execution::stepCycle($card, $work->target_step))
            || (isset($data['release']) && (int) $data['release'] !== $card->release_id), 409, '返工单或工艺版本已变化，请刷新后重试。');
        if (isset($data['scanned_unit'])) {
            $scan = app(UnitSerialisation::class)->normalize($data['scanned_unit']);
            Execution::require(filled($scan) && in_array($scan, [$unit->psn, $unit->serial_no], true), '请扫描本台整机条码。');
        }

        return $work;
    }

    public function scrap(ExecutionRequest $request, WorkOrderPlanService $planning)
    {
        $data = $request->validated();
        $actor = $request->user();

        return DB::transaction(function () use ($request, $planning, $data, $actor) {
            $orderId = $data['order_id'] ?? null;
            if ($orderId === null) {
                // Read without a unit lock so the order is always locked first.
                $unit = isset($data['serial']) ? Execution::lookup($data['serial'], $actor)
                    : SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($data['unit_id']);
                abort_unless($unit?->work_order_id, 404);
                $orderId = $unit->work_order_id;
            }
            $order = Execution::order($orderId, $actor);
            $unit = OrderTravelerController::resolveUnit($actor, $data);
            abort_unless($unit->work_order_id === $order->id, 404);
            if ($request->command() === 'scrap') {
                $planning->recordScrap($order, $unit, $data, $actor);
            } else {
                $planning->requestReplacement($order, $unit, $actor);
            }

            return ExecutionJson::success(['unit' => OrderTravelerController::unitData($unit->refresh()), 'order_id' => $order->id], 201);
        }, 3);
    }

    public function salvage(ExecutionRequest $request, ?int $binding = null)
    {
        $actor = $request->user();
        $data = $request->validated();
        $binding ??= $data['binding_id'];
        $command = $request->command();
        $removing = $command === 'salvage' && isset($data['part']);
        Execution::authorize($actor, $removing ? Execution::OPERATE : Execution::QUALITY);

        return DB::transaction(function () use ($actor, $data, $binding, $command, $removing, $request) {
            $row = SerialUnitComponent::where('tenant_id', $actor->tenant_id)->findOrFail($binding);
            $unit = OrderTravelerController::unit($actor, $row->serial_unit_id, lock: true);
            $row = SerialUnitComponent::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($binding)->setRelation('unit', $unit);
            $recovery = app(ComponentRecoveryService::class);
            if ($removing) {
                abort_unless($unit->status === SerialUnit::STATUS_SCRAPPED && app(UnitSerialisation::class)->normalize($data['part'])
                    === app(UnitSerialisation::class)->normalize($row->identifier), 409);
                app(SerialTraceService::class)->unbindComponent($row, $actor, $data['reason'], approvedScrapRemoval: true);
            } elseif ($command === 'salvage') {
                $recovery->approve($row, $data['reason'], $actor);
            } else {
                $passes = str_starts_with($command, 'salvage-release');
                Execution::require(! ExecutionBadPartCase::where('tenant_id', $actor->tenant_id)->where('removed_component_id', $row->id)
                    ->where('status', '!=', ExecutionBadPartCase::CANCELLED)->exists(), '该拆回件已登记坏件单，请在坏件隔离处置中判定。');
                $signatures = app(UnitQualitySignature::class);
                $subject = ['action' => 'recovery-decide', 'subject_type' => 'removed_component', 'subject_id' => $row->id, 'serial_unit_id' => $unit->id];
                $payload = ['passed' => $passes, 'reason' => $data['reason'], 'location' => $data['location'] ?? null];
                if (str_ends_with($command, '-prepare')) {
                    return ExecutionJson::success($signatures->prepare($request, $actor, $subject, $payload));
                }
                if ($signatures->record($request, $actor, $subject, $payload) !== null) {
                    $recovery->decide($row, $passes, $payload['location'], $payload['reason'], $actor);
                }
            }

            return ExecutionJson::success(DB::table('execution_component_recoveries')->where('binding_id', $row->id)->first());
        }, 3);
    }

    public function fqcQueue(ExecutionRequest $request)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::FINAL);
        // A focused request returns only the inspection evidence for a still-eligible card.
        if ($request->query->has('unit_id')) {
            $id = filter_var($request->query('unit_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! $id) {
                throw ValidationException::withMessages(['unit_id' => '请选择有效的终检整机。']);
            }

            $card = $this->focusedFqc($actor, $id);
            abort_unless($card, 404);

            return ExecutionJson::success($this->fqcDetail($actor, $card));
        }

        $query = $this->fqcBase($actor)
            ->join('product_types as p', 'p.id', '=', 'w.product_type_id')->where('p.tenant_id', $actor->tenant_id)
            ->select(['u.serial_no as sn', 'u.psn', 'u.work_order_id', 'w.order_no', 'p.code as product_code', 'p.name as product_name'])
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($match) => $match
                ->whereLike('u.serial_no', '%'.$request->validated('q').'%')
                ->orWhereLike('u.psn', '%'.$request->validated('q').'%')
                ->orWhereLike('w.order_no', '%'.$request->validated('q').'%')));
        $scope = $request->validated('status', 'ready');
        $page = (int) $request->validated('page', 1);
        $perPage = $request->perPage();
        $offset = min($page - 1, intdiv(PHP_INT_MAX, $perPage)) * $perPage;
        [$counts, $rows] = $this->scanFqc($actor, $query, $scope, $offset, $perPage);
        $shortages = ExecutionUnitShortage::where('tenant_id', $actor->tenant_id)->whereIn('serial_unit_id', $rows->pluck('unit_id'))
            ->whereIn('status', [ExecutionUnitShortage::STATUS_OPEN, ExecutionUnitShortage::STATUS_RESOLVED])
            ->orderBy('id')->get(['id', 'serial_unit_id', 'step_no', 'material_code', 'kind', 'qty_short', 'qty_resolved', 'status'])->groupBy('serial_unit_id');
        $rows = $rows->map(function ($row) use ($shortages) {
            $history = $shortages->get($row['unit_id'], collect());
            $open = $history->where('status', ExecutionUnitShortage::STATUS_OPEN);

            return [...$row,
                'fqc_blocked_by_shortage' => $open->isNotEmpty(), 'open_shortages_count' => $open->count(),
                'open_shortages_summary' => $open->map(fn ($item) => [
                    ...$item->only('id', 'step_no', 'material_code', 'kind'), 'remaining_qty' => UnitShortageService::remaining($item),
                ])->values(),
                'historical_shortages_count' => $history->where('status', ExecutionUnitShortage::STATUS_RESOLVED)->count()];
        });

        return ExecutionJson::success($rows, meta: [
            'page' => $page, 'per_page' => $perPage, 'total' => $counts[$scope],
            'last_page' => max(1, (int) ceil($counts[$scope] / $perPage)), 'counts' => $counts,
        ]);
    }

    private function fqcShortages(SerialUnit $unit, array $plan): Collection
    {
        $rows = ExecutionUnitShortage::where('tenant_id', $unit->tenant_id)->where('serial_unit_id', $unit->id)
            ->where('work_order_id', $unit->work_order_id)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return collect();
        }
        $steps = array_column($plan['steps'], 'name', 'number');
        $materials = Material::withTrashed()->where('tenant_id', $unit->tenant_id)
            ->whereIn('id', $rows->pluck('material_id')->unique())->pluck('name', 'id');
        $roles = ['authorized_by', 'requested_by', 'resolved_by', 'cancelled_by', 'rejected_by'];
        $people = User::withTrashed()->where('tenant_id', $unit->tenant_id)
            ->whereIn('id', $rows->flatMap(fn ($row) => array_values($row->only($roles)))->filter()->unique())->pluck('name', 'id');

        return $rows->map(function ($row) use ($steps, $materials, $roles, $people) {
            $item = [...UnitShortageService::present($row), 'step_name' => $steps[$row->step_no] ?? null,
                'material_name' => $materials->get($row->material_id)];
            foreach ($roles as $role) {
                $item[$role.'_name'] = $people->get($row->$role);
            }

            return $item;
        });
    }

    private function fqcDetail(User $actor, object $card): array
    {
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $card->work_order_id)->findOrFail($card->serial_unit_id);
        $plan = Execution::plan($card->release_id);
        $sheets = app(ProcessInspectionService::class);
        $completed = DB::table('execution_passes')->where('card_id', $card->id)->whereNull('invalidated_at')
            ->whereNotNull('finished_at')->pluck('step_no');
        $steps = $inspections = [];
        foreach (Execution::unitSteps($plan) as $step) {
            $number = $step['number'];
            $cycle = Execution::stepCycle($card, $number);
            $actions = StationActionSequence::actions($step);
            $steps[] = ['number' => $number, 'name' => $step['name'] ?? null, 'cycle' => $cycle,
                'state' => $completed->contains($number) ? 'completed' : 'waiting',
                'completed' => $completed->contains($number), 'is_packing' => (bool) ($step['traveler']['pack_to_stock'] ?? false),
                'station_choices' => isset($step['stations']) || isset($step['station']) ? StationAssignments::stationIds($step) : [],
                'traveler' => ['pack_to_stock' => $step['traveler']['pack_to_stock'] ?? false],
                'actions' => array_map(fn ($action) => ['kind' => $action['kind']], $actions)];
            if (ProcessInspectionService::sheets($actions)) {
                $state = OrderTravelerController::presentSheetState($unit, $sheets->getSheetState($card, $number, $cycle), includeRecorders: true);
                $photo = fn ($row) => [...$row, 'url' => route('mes-execution.trace-evidence', ['evidence' => $row['id'], 'fqc' => 1], false)];
                $state['evidences'] = $state['evidences']->map($photo);
                foreach ($state['previous_cycles'] as $i => $history) {
                    $state['previous_cycles'][$i]['evidences'] = $history['evidences']->map($photo);
                }
                $inspections[] = ['step' => $number, ...$state];
            }
        }

        $shortages = $this->fqcShortages($unit, $plan);
        $open = $shortages->where('status', ExecutionUnitShortage::STATUS_OPEN)->count();

        return [
            'shortages' => $shortages, 'open_shortages_count' => $open, 'fqc_blocked_by_shortage' => $open > 0,
            'order' => $unit->workOrder->only('id', 'order_no'), 'steps' => $steps,
            'route' => ['steps' => $steps, 'edges' => Execution::routeEdges($plan), 'fqc' => $plan['fqc'] ?? [], 'end_mode' => $plan['end_mode'] ?? 'standard'],
            'workstations' => Workstation::withTrashed()->where('tenant_id', $actor->tenant_id)
                ->whereIn('id', collect($steps)->pluck('station_choices')->flatten()->unique())->get(['id', 'code', 'name']),
            'inspections' => $inspections, 'ipqc_records' => $sheets->ipqcRecords($card, $actor),
            'materials' => $unit->components()->where('tenant_id', $actor->tenant_id)->with('material:id,code,name')
                ->get(['id', 'material_id', 'identifier', 'quantity', 'bound_at', 'unbound_at']),
            'tests' => DB::table('execution_tests')->where('card_id', $card->id)->orderBy('id')
                ->get(['id', 'step_no', 'cycle', 'run_key', 'source', 'verdict', 'tested_at', 'reason'])
                ->each(function ($test) {
                    $test->tested_at = $test->tested_at ? CarbonImmutable::parse($test->tested_at, 'UTC')->toIso8601String() : null;
                }),
            'holds' => DB::table('execution_holds')->where('batch_id', $card->batch_id)
                ->where(fn ($q) => $q->whereNull('card_id')->orWhere('card_id', $card->id))
                ->get(['id', 'kind', 'step_no', 'reason', 'disposition_type', 'concession_ref', 'cleared_at', 'clear_reason']),
            'reworks' => DB::table('execution_reworks')->where('card_id', $card->id)
                ->get(['id', 'target_step', 'test_step', 'recheck_scope', 'recheck_steps', 'status', 'reason', 'repair_notes'])
                ->map(Execution::presentRework(...)),
            'bad_part_cases' => ExecutionBadPartCase::where('tenant_id', $actor->tenant_id)->where('serial_unit_id', $unit->id)
                ->get(['id', 'case_no', 'status', 'defect_reason', 'quarantine_disposition']),
        ];
    }
}
