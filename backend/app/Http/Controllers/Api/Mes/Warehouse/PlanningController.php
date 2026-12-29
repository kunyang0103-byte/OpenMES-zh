<?php

namespace App\Http\Controllers\Api\Mes\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Warehouse\PlanningRequest;
use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware as Json;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Execution\WorkOrderReadinessPreviewService;
use App\Services\Quality\MaterialLotStopService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanningController extends Controller
{
    public function __construct(private WorkOrderPlanService $planning) {}

    public function options(PlanningRequest $request): JsonResponse
    {
        $actor = $request->user();
        $lines = $this->planning->availableLines($actor)->orderBy('code')->orderBy('id')->get(['id', 'code', 'name']);
        if (! WorkOrderPlanService::canPlan($actor)) {
            return Json::success(['lines' => $lines, 'revisions' => []]);
        }

        return Json::success(['lines' => $lines, 'revisions' => $this->planning->planningOptions($actor, $lines)]);
    }

    public function orderNoPreview(PlanningRequest $request): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $revision = isset($data['revision_id']) ? $this->tenantRevision($actor)->findOrFail($data['revision_id']) : null;

        return Json::success($this->planning->orderNoPreview($actor, $revision, $data['erp_project_no'] ?? null));
    }

    public function readinessPreview(PlanningRequest $request, WorkOrderReadinessPreviewService $preview): JsonResponse
    {
        $data = $request->validated();

        return Json::success($preview->preview($request->user(), (int) $data['revision_id'], (int) $data['quantity'],
            isset($data['line_id']) ? (int) $data['line_id'] : null));
    }

    public function salesLines(PlanningRequest $request): JsonResponse
    {
        $actor = $request->user();
        $revisions = $this->planning->revisions($actor);
        if ($id = $request->validated('revision_id')) {
            $this->tenantRevision($actor)->findOrFail($id);
            $revisions->whereKey($id);
        }

        $sales = DB::table('execution_sales_lines as s')->joinSub(
            $revisions->select('id', 'product_type_id', 'revision_code'), 'r',
            fn ($join) => $join->on('r.product_type_id', '=', 's.product_type_id')->on('r.revision_code', '=', 's.revision'),
        )->where('s.tenant_key', $actor->tenant_id ?? 0)->where('s.active', true)
            ->where('s.order_no', $request->validated('order_no'))->orderBy('s.line_no')->orderBy('s.id')
            ->get(['s.id', 's.order_no', 's.line_no', 's.customer_code', 's.quantity', 's.product_type_id', 'r.id as revision_id']);

        $remaining = $this->planning->remainingBySalesLine($sales);

        return Json::success($sales->map(fn ($line) => [...(array) $line, 'remaining' => $remaining[$line->id]]));
    }

    public function orders(PlanningRequest $request): JsonResponse
    {
        $actor = $request->user();
        $query = $this->visibleOrders($actor);
        $activeOnly = (bool) $request->validated('active_only');
        if ($activeOnly) {
            $query->whereIn('status', [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS]);
        }
        $filters = $request->validated();
        foreach (['line_id' => 'line_id', 'revision_id' => 'product_revision_id', 'sales_line_id' => 'execution_sales_line_id', 'status' => 'status'] as $filter => $field) {
            $query->when(isset($filters[$filter]), fn ($q) => $q->where($field, $filters[$filter]));
        }
        $query->when($filters['q'] ?? null, function ($query, $term) {
            $term = '%'.$term.'%';
            $query->where(fn ($q) => $q->whereLike('order_no', $term)->orWhereLike('customer_order_no', $term)
                ->orWhereLike('erp_project_no', $term)
                ->orWhereHas('erpJobs', fn ($j) => $j->whereLike('erp_job_no', $term))
                ->orWhereHas('productType', fn ($p) => $p->whereLike('code', $term)->orWhereLike('name', $term)));
        });

        $page = $query->latest('id')->paginate($request->perPage(), page: $request->pageNumber());
        $vouchers = $this->releaseVouchers($request->user(), $page->getCollection()->modelKeys());
        $salesLines = $this->salesLineNumbers($page->getCollection());
        $counts = $this->orderCounts($page->getCollection()->modelKeys());

        $issued = $activeOnly ? app(MaterialVoucherService::class)->issuedForOrders($actor, $page->getCollection()) : null;

        return Json::page($page, fn ($order) => $this->present(
            $order,
            $actor,
            $vouchers->get($order->id, collect()),
            $salesLines->get($order->execution_sales_line_id),
            $counts->get($order->id, (object) []),
        ) + ($activeOnly ? ['issued_materials' => $issued->get($order->id, [])] : []));
    }

    public function store(PlanningRequest $request): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();
        $start = isset($input['planned_start_at']) ? Carbon::parse($input['planned_start_at'])->setTimezone(config('app.timezone')) : null;
        $revision = $this->tenantRevision($actor)->findOrFail($input['revision_id']);
        $lineIds = array_column($input['splits'] ?? [['line_id' => $input['line_id']]], 'line_id');

        abort_unless($this->planning->availableLines($actor)->whereKey($lineIds)->count() === count($lineIds), 403);
        if (isset($input['sales_line_id'])) {
            DB::table('execution_sales_lines')->where('tenant_key', $actor->tenant_id ?? 0)->where('id', $input['sales_line_id'])->firstOrFail();
        }

        return DB::transaction(function () use ($actor, $input, $start, $revision) {
            try {
                $result = $this->planning->create($input, $revision, $actor);
            } catch (ValidationException $error) {
                if ($error->status === 409) {
                    return Json::error(409, 'IDEMPOTENCY_MISMATCH', $error->getMessage());
                }
                throw $error;
            }

            $first = $result['order'];
            $created = $first->wasRecentlyCreated;
            $orders = $this->visibleOrders($actor)->where('execution_order_group_id', $first->execution_order_group_id)
                ->orderBy('id')->lockForUpdate()->get();
            if ($created && $start) {
                foreach ($orders as $order) {
                    $order->forceFill(['planned_start_at' => $start])->save();
                }
            } elseif (! $created && ! $result['replayed_by_key']
                && $orders->contains(fn ($order) => $start?->format('Y-m-d H:i:s') !== $order->planned_start_at?->format('Y-m-d H:i:s'))) {
                return Json::error(409, 'IDEMPOTENCY_MISMATCH', '该计划编号对应的计划开始时间与本次提交不一致。');
            }

            $vouchers = $this->releaseVouchers($actor, $orders->modelKeys());
            $salesLines = $this->salesLineNumbers($orders);
            $counts = $this->orderCounts($orders->modelKeys());

            return Json::success([
                'group_id' => $first->execution_order_group_id,
                'orders' => $orders->map(fn ($order) => $this->present(
                    $order,
                    $actor,
                    $vouchers->get($order->id, collect()),
                    $salesLines->get($order->execution_sales_line_id),
                    $counts->get($order->id, (object) []),
                )),
                'warning' => $result['warning'],
                'voucher_ids' => $vouchers->flatten(1)->pluck('id')->values(),
                'vouchers' => $vouchers->flatten(1)->values(),
            ], $created ? 201 : 200);
        }, 3);
    }

    public function updateErpBinding(PlanningRequest $request, string $workOrder): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();

        return DB::transaction(function () use ($workOrder, $input, $actor) {
            $order = Execution::order((int) $workOrder, $actor);
            $updated = $this->planning->updateErpBinding(
                $order,
                array_key_exists('erp_project_no', $input) ? $input['erp_project_no'] : $order->erp_project_no,
                array_key_exists('erp_job_nos', $input) ? ($input['erp_job_nos'] ?? []) : $order->erpJobs()->pluck('erp_job_no')->all(),
                $actor,
            );
            $vouchers = $this->releaseVouchers($actor, [$order->id])->get($order->id, collect());

            return Json::success($this->present($updated, $actor, $vouchers));
        });
    }

    public function reduce(PlanningRequest $request, string $workOrder): JsonResponse
    {
        return $this->adjust($request, $workOrder, false);
    }

    public function cancel(PlanningRequest $request, string $workOrder): JsonResponse
    {
        return $this->adjust($request, $workOrder, true);
    }

    private function adjust(PlanningRequest $request, string $id, bool $cancel): JsonResponse
    {
        $actor = $request->user();
        $order = Execution::order((int) $id, $actor, lock: false);
        $input = $request->validated() + ['cancel_remaining' => $cancel];

        $adjustment = DB::transaction(function () use ($order, $input, $actor) {
            $query = DB::table('execution_plan_adjustments')->where('work_order_id', $order->id)->where('request_key', $input['request_key']);
            try {
                $this->planning->adjust($order, $input, $actor);
            } catch (ValidationException $error) {
                if ($query->exists()) {
                    return null;
                }
                throw $error;
            }

            return $query->firstOrFail();
        });
        if ($adjustment === null) {
            return Json::error(409, 'IDEMPOTENCY_MISMATCH', 'The request key belongs to another plan adjustment.');
        }
        $order->refresh();
        $vouchers = $this->releaseVouchers($actor, [$order->id])->get($order->id, collect());

        return Json::success([
            'order' => $this->present($order, $actor, $vouchers), 'previous_target' => $adjustment->prior_target,
            'new_target' => $adjustment->new_target, 'removed_qty' => $adjustment->prior_target - $adjustment->new_target,
            'request_key' => $adjustment->request_key, 'voucher_ids' => $vouchers->pluck('id'),
        ]);
    }

    private function tenantRevision(User $actor): Builder
    {
        return ProductRevision::whereHas('productType', fn ($q) => $q->where('tenant_id', $actor->tenant_id));
    }

    private function visibleOrders(User $actor): Builder
    {
        return WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->whereNotNull('execution_release_id')
            ->with('line:id,code,name', 'productType:id,code,name', 'productRevision:id,revision_code', 'erpJobs');
    }

    private function releaseVouchers(User $actor, array $orderIds)
    {
        return Voucher::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', $orderIds)
            ->where('voucher_type', Voucher::AUTO_ON_RELEASE)
            ->select('id', 'work_order_id', 'voucher_no', 'voucher_type', 'status', 'priority', 'warehouse_id')
            ->withCount('lines')->orderBy('id')->get()
            ->groupBy('work_order_id');
    }

    private function salesLineNumbers($orders)
    {
        $ids = collect($orders)->pluck('execution_sales_line_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return collect();
        }

        return DB::table('execution_sales_lines')->whereIn('id', $ids)->pluck('line_no', 'id');
    }

    private function orderCounts(array $orderIds)
    {
        $held = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->whereIn('c.work_order_id', $orderIds)->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)
            ->where(fn ($q) => $q->where('u.status', SerialUnit::STATUS_BLOCKED)
                ->orWhereIn('u.id', MaterialLotStopService::heldUnits())
                ->orWhereExists(fn ($h) => $h->from('execution_holds as h')->whereNull('h.cleared_at')->whereColumn('h.batch_id', 'c.batch_id')
                    ->where(fn ($m) => $m->whereNull('h.card_id')->orWhereColumn('h.card_id', 'c.id'))))
            ->select('c.id');

        return DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->leftJoin('execution_scrap_decisions as d', 'd.original_card_id', '=', 'c.id')
            ->leftJoinSub($held, 'held', 'held.id', '=', 'c.id')
            ->whereIn('c.work_order_id', $orderIds)->groupBy('c.work_order_id')
            ->selectRaw('c.work_order_id, count(*) - count(d.replacement_card_id) as launched, count(held.id) as held,
                sum(case when d.replacement_requested_at is not null and d.replacement_card_id is null then 1 else 0 end) as pending,
                sum(case when c.completed_at is not null and u.status <> ? then 1 else 0 end) as completed', [SerialUnit::STATUS_SCRAPPED])
            ->get()->keyBy('work_order_id');
    }

    private function present(WorkOrder $order, User $actor, $vouchers, ?string $salesLineNo = null, ?object $counts = null): array
    {
        $order->loadMissing('line:id,code,name', 'productType:id,code,name', 'productRevision:id,revision_code', 'erpJobs');
        if ($counts === null) {
            $salesLineNo = $this->salesLineNumbers(collect([$order]))->get($order->execution_sales_line_id);
            $counts = $this->orderCounts([$order->id])->get($order->id);
        }
        $launched = (int) ($counts->launched ?? 0);
        $canManageLabels = UnitLabelService::canBatchManageLabels($actor);

        return [
            ...$order->only('id', 'order_no', 'status', 'line_id', 'due_date'),
            'planned_qty' => (int) $order->planned_qty,
            'erp_project_no' => $order->erp_project_no,
            'erp_job_nos' => $order->erpJobs->pluck('erp_job_no')->values()->all(),
            'product' => $order->productType, 'revision' => $order->productRevision,
            'revision_id' => $order->product_revision_id, 'line' => $order->line,
            'release_id' => $order->execution_release_id, 'group_id' => $order->execution_order_group_id,
            'sales_line_id' => $order->execution_sales_line_id, 'sales_line_no' => $salesLineNo, 'sales_order' => $order->customer_order_no,
            'launched_qty' => $launched, 'unlaunched_qty' => max(0, $order->planned_qty - $launched),
            'launch_capacity' => max(0, (int) $order->planned_qty - $launched) + (int) ($counts->pending ?? 0),
            'can_batch_launch' => $canManageLabels && in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true),
            'can_print_labels' => $canManageLabels,
            'completed_qty' => (int) ($counts->completed ?? 0), 'held_qty' => (int) ($counts->held ?? 0),
            'vouchers' => $vouchers, 'planned_start_at' => $order->planned_start_at?->toIso8601String(),
        ];
    }
}
