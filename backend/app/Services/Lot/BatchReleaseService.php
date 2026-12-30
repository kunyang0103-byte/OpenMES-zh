<?php

namespace App\Services\Lot;

use App\Models\Batch;
use App\Models\BatchStepLotConsumption;
use App\Models\MaterialLot;
use App\Models\QualityControlTask;
use App\Models\User;
use App\Models\WorkOrder;
use App\Scopes\TenantScope;
use App\Services\Execution\Execution;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class BatchReleaseService
{
    public function __construct(private LotService $lotService) {}

    public static function workOrderFor(Batch $batch, ?User $user = null): WorkOrder
    {
        $user ??= auth()->user();
        abort_unless($user instanceof User, 401);
        abort_if($user->isWorkstationAccount() || ! $user->canLoginWorkbench(), 403);
        $order = $batch->workOrder;
        abort_unless($order && $order->tenant_id === $user->tenant_id, 404);

        return $order;
    }

    public static function mayRelease(User $user): bool
    {
        return ! $user->isWorkstationAccount() && ($user->hasAnyRole(['Admin', 'Supervisor'])
            || Execution::can($user, Execution::FINAL));
    }

    /** Did this batch consume any material lot that is currently on hold? */
    private function hasHeldConsumedLot(Batch $batch): bool
    {
        $stepIds = $batch->steps()->pluck('id');

        if ($stepIds->isEmpty()) {
            return false;
        }

        $lotIds = BatchStepLotConsumption::whereIn('batch_step_id', $stepIds)
            ->pluck('material_lot_id')
            ->unique();

        return MaterialLot::whereIn('id', $lotIds)
            ->whereIn('status', [MaterialLot::STATUS_QUARANTINE, MaterialLot::STATUS_REJECTED])
            ->exists();
    }

    /**
     * Release a completed batch for production (semi-finished) or sale (finished goods).
     *
     * @throws \RuntimeException
     */
    public function release(Batch $batch, User $user, string $releaseType): Batch
    {
        if (! in_array($releaseType, [Batch::RELEASE_FOR_PRODUCTION, Batch::RELEASE_FOR_SALE], true)) {
            throw new \RuntimeException("Invalid release type: {$releaseType}");
        }

        return DB::transaction(function () use ($batch, $user, $releaseType) {
            $order = WorkOrder::withoutGlobalScope(TenantScope::class)
                ->whereKey($batch->work_order_id)->lockForUpdate()->first();
            if (! $order || $order->tenant_id !== $user->tenant_id) {
                throw new \RuntimeException('批次所属工单不存在或不可访问。');
            }
            if (! self::mayRelease($user) || ! $user->can('view', $order)) {
                throw new AuthorizationException('无权放行该工单的批次。');
            }

            $locked = Batch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($locked->work_order_id !== $order->id) {
                throw new \RuntimeException('批次所属工单已变更，请刷新后重试。');
            }
            $locked->setRelation('workOrder', $order);

            if (! $locked->canRelease()) {
                if ($locked->isReleased()) {
                    throw new \RuntimeException('Batch is already released.');
                }
                throw new \RuntimeException('Batch must be completed (DONE) before release.');
            }

            // Quality gate: don't release a batch whose work order is blocked by an
            // open non-conformance, or that consumed a held (quarantined/rejected) lot.
            if ($order->isBlocked()) {
                throw new \RuntimeException('Cannot release: the work order is blocked by an open non-conformance.');
            }
            if ($this->hasHeldConsumedLot($locked)) {
                throw new \RuntimeException('Cannot release: a material lot consumed by this batch is on quality hold.');
            }
            if (QualityControlTask::hasOpenBlockingForBatch($locked->id)) {
                throw new \RuntimeException('Cannot release: a required quality control is still outstanding for this batch.');
            }

            // Assign LOT if not yet assigned (semi-finished products get LOT at release)
            if (! $locked->lot_number) {
                $productType = $locked->workOrder->productType;
                $this->lotService->assignLotOnRelease($locked, $productType);
                $locked->refresh();
            }

            $updateData = [
                'released_at' => now(),
                'released_by' => $user->id,
                'release_type' => $releaseType,
            ];

            // Auto-calculate expiry date for finished goods (3 years from production)
            if ($releaseType === Batch::RELEASE_FOR_SALE) {
                $productionDate = $locked->completed_at ?? $locked->started_at ?? now();
                $updateData['expiry_date'] = $productionDate->copy()->addYears(3)->toDateString();
            }

            $locked->update($updateData);
            $batch->refresh();

            // Future: dispatch BatchReleased event for webhook/Subiekt integration

            return $locked->fresh(['workOrder.productType', 'workstation', 'releasedBy']);
        });
    }

    /**
     * Check if a workstation has any active (non-completed) batches.
     * Returns the conflicting batches if any.
     */
    public function checkWorkstationConflicts(int $workstationId, ?int $excludeBatchId = null): array
    {
        $query = Batch::active()
            ->forWorkstation($workstationId)
            ->with('workOrder');

        if ($excludeBatchId) {
            $query->where('id', '!=', $excludeBatchId);
        }

        return $query->get()->map(function (Batch $batch) {
            return [
                'batch_id' => $batch->id,
                'work_order' => $batch->workOrder->order_no ?? null,
                'status' => $batch->status,
            ];
        })->toArray();
    }
}
