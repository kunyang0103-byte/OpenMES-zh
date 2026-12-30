<?php

namespace App\Http\Controllers\Api\Mes\Warehouse;

use App\Enums\ChangeRequestStatus;
use App\Enums\ChangeRequestType;
use App\Enums\WorkOrderStopType;
use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Warehouse\WorkOrderControlRequest;
use App\Models\ProductRevision;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Models\WorkOrderStop;
use App\Scopes\TenantScope;
use App\Services\WorkOrder\ChangeRequestService;
use App\Services\WorkOrder\WorkOrderStopService;
use App\Sync\MesRealtimeBroadcaster;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class WorkOrderControlController
{
    use RespondsWithMesJson;

    public function __construct(
        private WorkOrderStopService $stops,
        private ChangeRequestService $changes,
    ) {}

    public function control(WorkOrderControlRequest $request): JsonResponse
    {
        $order = $request->order();
        $tenant = $request->user()->tenant_id;
        $stops = $order->stops()->where('tenant_id', $tenant)->orderByDesc('id')->get()->map($this->stopRow(...));
        $changes = $order->changeRequests()->where('tenant_id', $tenant)->get();
        $choices = fn (array $cases) => array_map(fn ($case) => ['value' => $case->value, 'label' => $case->label()], $cases);

        return $this->ok([
            'work_order' => $order->only('id', 'order_no', 'status', 'planned_qty', 'produced_qty', 'line_id',
                'product_revision_id', 'due_date', 'snapshot_version', 'execution_release_id'),
            'active_stop' => $stops->firstWhere('resumed_at', null),
            'stops' => $stops,
            'change_requests' => $changes->map(fn ($change) => $this->changeRow($change, $request)),
            'can' => ['edit' => $request->canEdit(), 'approve' => $request->canApprove()],
            'form_options' => [
                'lines' => TenantScope::linesFor($tenant, $request->user())->active()->orderBy('name')->get(['id', 'code', 'name']),
                'product_revisions' => ProductRevision::where('product_type_id', $order->product_type_id)
                    ->whereHas('productType', fn ($q) => $q->where('tenant_id', $tenant))
                    ->selectable()->orderBy('revision_code')->get(['id', 'revision_code']),
                'stop_types' => $choices(WorkOrderStopType::cases()),
                'change_types' => $choices(ChangeRequestType::cases()),
                'statuses' => $choices(ChangeRequestStatus::cases()),
            ],
        ]);
    }

    public function stop(WorkOrderControlRequest $request): JsonResponse
    {
        $stop = $this->perform($request, fn ($order) => $this->stops->stop($order, $request->validated(), $request->user()));
        MesRealtimeBroadcaster::notify($request->user()->tenant_id, ['orders', 'wallboard'], 'order_stopped', $request->order()->id);

        return $this->ok($this->stopRow($stop), '工单已暂停。');
    }

    public function resume(WorkOrderControlRequest $request): JsonResponse
    {
        $stop = $this->perform($request, fn ($order) => $this->stops->resume($order, $request->validated(), $request->user()));
        MesRealtimeBroadcaster::notify($request->user()->tenant_id, ['orders', 'wallboard'], 'order_resumed', $request->order()->id);

        return $this->ok($stop ? $this->stopRow($stop) : null, '已恢复生产。');
    }

    public function changeRequests(WorkOrderControlRequest $request): JsonResponse
    {
        $page = $request->changes()->with('workOrder:id,order_no')
            ->when($request->validated('status'), fn ($query, $status) => $query->where('status', $status))
            ->latest('id')->paginate($request->integer('per_page', 25));

        return $this->page($page, fn ($change) => [
            ...$this->changeRow($change, $request),
            'order_no' => $change->workOrder?->order_no,
        ]);
    }

    public function showChangeRequest(WorkOrderControlRequest $request): JsonResponse
    {
        $change = $request->change();

        return $this->ok([
            ...$this->changeRow($change, $request),
            'work_order' => $request->order()->only('id', 'order_no', 'status', 'planned_qty', 'produced_qty'),
            'previous_values' => $change->previous_values,
            'impact' => $change->impact,
        ]);
    }

    public function storeChangeRequest(WorkOrderControlRequest $request): JsonResponse
    {
        return $this->write($request, fn ($order) => $this->changes->create($order, $request->validated(), $request->user()), '变更单已创建。', 201);
    }

    private function editableChange(WorkOrderControlRequest $request): WorkOrderChangeRequest
    {
        $change = $request->change();
        abort_unless($this->canEditChange($change, $request), 403);

        return $change;
    }

    private function canEditChange(WorkOrderChangeRequest $change, WorkOrderControlRequest $request): bool
    {
        return $request->supervises() || ($request->canEdit() && $change->requested_by_id === $request->user()->id);
    }

    public function updateChangeRequest(WorkOrderControlRequest $request): JsonResponse
    {
        $change = $this->editableChange($request);

        return $this->write($request, fn () => $this->changes->update($change, $request->validated(), $request->user()), '草稿已更新。');
    }

    public function submitChangeRequest(WorkOrderControlRequest $request): JsonResponse
    {
        $change = $this->editableChange($request);

        return $this->write($request, fn () => $this->changes->submit($change, $request->user()), '已提交审批。');
    }

    public function approveChangeRequest(WorkOrderControlRequest $request): JsonResponse
    {
        return $this->write($request, fn () => $this->changes->approve($request->change(), $request->user()), '审批已通过。');
    }

    public function rejectChangeRequest(WorkOrderControlRequest $request): JsonResponse
    {
        return $this->write($request, fn () => $this->changes->reject($request->change(), $request->user(), $request->validated('reason')), '变更单已驳回。');
    }

    public function cancelChangeRequest(WorkOrderControlRequest $request): JsonResponse
    {
        $change = $this->editableChange($request);

        return $this->write($request, fn () => $this->changes->cancel($change, $request->user()), '变更单已撤回。');
    }

    public function applyChangeRequest(WorkOrderControlRequest $request): JsonResponse
    {
        return $this->write($request, fn () => $this->changes->apply($request->change(), $request->user(), $request->validated()), '变更已生效。');
    }

    private function stopRow(WorkOrderStop $stop): array
    {
        return [
            ...$stop->only('id', 'work_order_id', 'type', 'reason', 'requires_change', 'stopped_at', 'resumed_at',
                'resume_notes', 'applied_change_request_id', 'resulting_status', 'produced_qty_at_stop', 'snapshot_version_at_stop'),
            'type_label' => $stop->type->label(),
            'duration_minutes' => $stop->durationMinutes(),
        ];
    }

    private function changeRow(WorkOrderChangeRequest $change, WorkOrderControlRequest $request): array
    {
        return [
            ...$change->only('id', 'code', 'type', 'status', 'work_order_id', 'work_order_stop_id', 'title', 'reason',
                'requested_by_id', 'proposed', 'effective_from', 'submitted_at', 'approved_by_id', 'approved_at',
                'rejected_at', 'rejection_reason', 'applied_at', 'resulting_snapshot_version'),
            'type_label' => $change->type->label(),
            'status_label' => $change->status->label(),
            'is_requester' => (int) $change->requested_by_id === $request->user()->id,
            'can' => ['edit' => $this->canEditChange($change, $request), 'approve' => $request->canApprove()],
        ];
    }

    private function write(WorkOrderControlRequest $request, callable $action, string $message, int $status = 200): JsonResponse
    {
        $change = $this->perform($request, $action);
        MesRealtimeBroadcaster::notify($request->user()->tenant_id, ['orders', 'wallboard'], 'change_request_updated', $change->id);

        return $this->ok($this->changeRow($change, $request), $message, status: $status);
    }

    private function perform(WorkOrderControlRequest $request, callable $action): mixed
    {
        try {
            return DB::transaction(function () use ($request, $action) {
                $user = $request->user();
                $order = WorkOrder::where('tenant_id', $user->tenant_id)->forUser($user)
                    ->lockForUpdate()->findOrFail($request->order()->id);
                $proposed = $request->validated('proposed', []);
                if ($request->route('changeRequest')) {
                    $change = $request->changes()->where('work_order_id', $order->id)
                        ->lockForUpdate()->findOrFail($request->change()->id);
                    if (in_array($request->route()->getActionMethod(), ['approveChangeRequest', 'applyChangeRequest'], true)) {
                        $proposed = $change->proposed ?? [];
                    }
                }
                if (array_key_exists('line_id', $proposed)) {
                    $line = $proposed['line_id'];
                    abort_unless($line === null ? $user->hasAnyRole(['Admin', 'Supervisor'])
                        : TenantScope::linesFor($user->tenant_id, $user)->whereKey($line)->exists(), 403);
                }

                return $action($order);
            }, 3);
        } catch (DomainException|InvalidArgumentException $e) {
            $message = $e->getMessage();
            throw ValidationException::withMessages(['control' => match (true) {
                (bool) preg_match('/\p{Han}/u', $message) => $message,
                str_contains($message, 'Only IN_PROGRESS'), str_contains($message, 'open production stop') => '工单未在生产或已暂停，请刷新状态。',
                str_contains($message, 'can be resumed') => '仅暂停、阻塞或变更冻结的工单可恢复生产。',
                str_contains($message, 'blocking issue') => '请先处理阻塞生产的安灯异常。',
                str_contains($message, 'on change hold'), str_contains($message, 'not been applied') => '工单已变更冻结，请先审批并应用变更单再恢复生产。',
                str_contains($message, 'before this stop') => '该变更早于本次暂停，请选择本次暂停后生效的变更。',
                str_contains($message, 'finished work order') => '已结束的工单不能再发起变更。',
                str_contains($message, 'only be applied') => '请先暂停工单，或在生产开始前应用变更。',
                str_contains($message, 'planned quantity') => '计划数量不能低于已生产数量。',
                str_contains($message, 'IMMEDIATE') => '已有执行记录，请选择从下一批次或剩余数量开始生效。',
                str_contains($message, 'draft') => '只能编辑草稿状态的变更单。',
                default => '当前工单或变更单状态不允许此操作，请刷新后重试。',
            }]);
        }
    }
}
