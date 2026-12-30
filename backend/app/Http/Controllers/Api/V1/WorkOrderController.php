<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListWorkOrdersRequest;
use App\Http\Requests\Api\V1\StoreWorkOrderRequest;
use App\Http\Requests\Api\V1\UpdateWorkOrderRequest;
use App\Http\Requests\WorkOrder\ResumeWorkOrderRequest;
use App\Models\WorkOrder;
use App\Services\WorkOrder\WorkOrderService;
use App\Services\WorkOrder\WorkOrderStopService;
use Illuminate\Http\JsonResponse;

class WorkOrderController extends Controller
{
    public function __construct(
        protected WorkOrderService $workOrderService
    ) {}

    /**
     * Get list of work orders (filtered by user's assigned lines).
     *
     * Without `page` the response is the legacy one: a bounded list in a
     * bare `data` array. With `page` it is a page of `per_page` orders plus a
     * `meta` block. See ListWorkOrdersRequest for the full query contract.
     */
    public function index(ListWorkOrdersRequest $request): JsonResponse
    {
        // Authorized (viewAny) by ListWorkOrdersRequest, before validation.
        $query = $this->workOrderService->queryWorkOrdersForUser(
            $request->user(),
            $request->filters(),
            $request->relations(),
            $request->columns(),
        );

        if (! $request->wantsPagination()) {
            return response()->json([
                'data' => $query->orderBy('work_orders.id')->limit($request->unpagedLimit())->get(),
            ]);
        }

        // The priority ordering can tie; the id tie-breaker keeps pages stable.
        $page = $query->orderBy('work_orders.id')->paginate($request->perPage());

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * Get a specific work order.
     */
    public function show(WorkOrder $workOrder): JsonResponse
    {
        $this->authorize('view', $workOrder);

        $workOrder->load([
            'line',
            'productType',
            'batches.steps.startedBy',
            'batches.steps.completedBy',
            'issues.issueType',
        ]);

        // ISA-95 L4 standard production target (#52), computed from the snapshot.
        $workOrder->setAttribute('estimated_standard_production_minutes', $workOrder->estimatedStandardProductionMinutes());

        return response()->json([
            'data' => $workOrder,
        ]);
    }

    /**
     * Create a new work order.
     */
    public function store(StoreWorkOrderRequest $request): JsonResponse
    {
        $this->authorize('create', WorkOrder::class);

        $validated = $request->validated();

        $workOrder = $this->workOrderService->createWorkOrder($validated);

        return response()->json([
            'message' => 'Work order created successfully',
            'data' => $workOrder->load(['line', 'productType']),
        ], 201);
    }

    /**
     * Update a work order.
     */
    public function update(UpdateWorkOrderRequest $request, WorkOrder $workOrder): JsonResponse
    {
        $this->authorize('update', $workOrder);

        $validated = $request->validated();

        $workOrder = $this->workOrderService->updateWorkOrder($workOrder, $validated);

        return response()->json([
            'message' => 'Work order updated successfully',
            'data' => $workOrder->load(['line', 'productType']),
        ]);
    }

    /**
     * Delete a work order.
     */
    public function destroy(WorkOrder $workOrder): JsonResponse
    {
        $this->authorize('delete', $workOrder);

        // Only allow deletion of pending work orders
        if ($workOrder->status !== WorkOrder::STATUS_PENDING) {
            return response()->json([
                'message' => 'Only pending work orders can be deleted',
            ], 422);
        }

        $workOrder->delete();

        return response()->json([
            'message' => 'Work order deleted successfully',
        ]);
    }

    // ── Status transitions ──────────────────────────────────────────────────

    public function accept(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, 'accept');
    }

    public function reject(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, 'reject');
    }

    public function cancel(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, 'cancel');
    }

    public function pause(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, 'pause');
    }

    /**
     * Resume production (#182).
     *
     * Delegates to the stop service so a structured stop is closed, its duration
     * recorded and the change-hold gate enforced. An order paused the simple way has
     * no stop record and resumes on an empty body exactly as before.
     */
    public function resume(ResumeWorkOrderRequest $request, WorkOrder $workOrder, WorkOrderStopService $stops): JsonResponse
    {
        $this->authorize('update', $workOrder);

        try {
            $stop = $stops->resume($workOrder, $request->validated(), $request->user());
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Work order status set to '.WorkOrder::STATUS_IN_PROGRESS,
            'data' => $workOrder->fresh(['line', 'productType']),
            'stop' => $stop,
        ]);
    }

    public function reopen(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, 'reopen');
    }

    public function complete(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, 'complete');
    }

    private function transition(WorkOrder $workOrder, string $action): JsonResponse
    {
        $this->authorize('update', $workOrder);

        try {
            $result = WorkOrderService::applyTransition(
                $workOrder,
                $action,
                actor: request()->user(),
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (! $result['ok']) {
            $payload = ['message' => $result['message']];
            if (! empty($result['error_key'])) {
                $payload['errors'] = [$result['error_key'] => [$result['message']]];
            }

            return response()->json($payload, 422);
        }

        $target = WorkOrderService::transition($action)['to'] ?? $workOrder->fresh()?->status;
        $message = $action === 'cancel'
            ? 'Work order cancelled'
            : "Work order status set to {$target}";

        return response()->json([
            'message' => $message,
            'data' => $workOrder->fresh(['line', 'productType']),
        ]);
    }
}
