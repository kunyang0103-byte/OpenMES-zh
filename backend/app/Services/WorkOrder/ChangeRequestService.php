<?php

namespace App\Services\WorkOrder;

use App\Enums\ChangeEffectivePoint;
use App\Enums\ChangeRequestStatus;
use App\Enums\ChangeRequestType;
use App\Models\ApiKey;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ProductRevision;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Scopes\TenantScope;
use App\Services\Execution\EngineeringChangeService;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Material\MaterialAllocationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The controlled change workflow (#182).
 *
 * A structural change to a running order — revision, quantity, line, BOM, schedule —
 * goes through a request that is reviewed and approved before it touches anything.
 * Applying it appends a new configuration version rather than editing the old one, so
 * what the shop floor was building before the change stays exactly as recorded.
 *
 * Everything already executed is off limits by construction: this service writes to
 * the work order and to not-yet-started steps, and never to completed batch steps,
 * consumed material, quality results or produced quantities.
 */
class ChangeRequestService
{
    /**
     * Statuses a change may be applied to.
     *
     * The stopped states are the point of the workflow. PENDING and ACCEPTED are here
     * because a change can legitimately be raised on an order that has not started
     * yet — there is no execution to protect, and without them such a request would
     * be approved and then permanently un-appliable (nothing can move a PENDING order
     * into a stopped state).
     */
    private const APPLICABLE_STATUSES = [
        WorkOrder::STATUS_PAUSED,
        WorkOrder::STATUS_BLOCKED,
        WorkOrder::STATUS_CHANGE_HOLD,
        WorkOrder::STATUS_PENDING,
        WorkOrder::STATUS_ACCEPTED,
    ];

    public function __construct(
        protected WorkOrderService $workOrders,
        protected WorkOrderSnapshotService $snapshots,
    ) {}

    /**
     * Raise a draft change request against an order.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws \DomainException When the request proposes nothing, or the order is terminal.
     */
    public function create(WorkOrder $workOrder, array $data, User $user): WorkOrderChangeRequest
    {
        if (in_array($workOrder->status, WorkOrder::TERMINAL_STATUSES, true)) {
            throw new \DomainException('Change requests cannot be raised against a finished work order.');
        }

        $proposed = $this->sanitizeProposed($data['proposed'] ?? []);

        if ($proposed === []) {
            throw new \DomainException('A change request must propose at least one change.');
        }

        return $this->insertWithRetry($workOrder, $data, $proposed, [
            'requested_by_id' => $user->id,
        ]);
    }

    /**
     * Raise a request on behalf of an integration (the ERP), identified by its API key.
     *
     * Goes straight to SUBMITTED: there is no person behind it to finish a draft, and
     * the point is that a manager sees it and decides. A CANCEL request proposes no
     * fields — the cancellation is the change.
     *
     * @param  array{title: string, reason: string, proposed?: array<string, mixed>}  $data
     *
     * @throws \DomainException When the order is terminal, or a CHANGE proposes nothing.
     */
    public function createFromIntegration(
        WorkOrder $workOrder,
        array $data,
        ApiKey $apiKey,
        ChangeRequestType $type = ChangeRequestType::Change,
    ): WorkOrderChangeRequest {
        if (in_array($workOrder->status, WorkOrder::TERMINAL_STATUSES, true)) {
            throw new \DomainException('Change requests cannot be raised against a finished work order.');
        }

        $proposed = $type === ChangeRequestType::Cancellation
            ? []
            : $this->sanitizeProposed($data['proposed'] ?? []);

        if ($type === ChangeRequestType::Change && $proposed === []) {
            throw new \DomainException('A change request must propose at least one change.');
        }

        return $this->insertWithRetry($workOrder, $data, $proposed, [
            'type' => $type,
            'status' => ChangeRequestStatus::Submitted,
            'submitted_at' => now(),
            'requested_by_id' => null,
            'requested_by_api_key_id' => $apiKey->id,
        ]);
    }

    /**
     * Replace what an open integration request proposes with the integration's latest
     * desired state.
     *
     * The ERP sends the whole order every time, so its newest payload supersedes the
     * previous one rather than adding to it. A request that was already APPROVED goes
     * back to SUBMITTED: the manager approved different content, and that approval
     * must not carry over to values nobody has looked at.
     *
     * @param  array<string, mixed>  $proposed
     *
     * @throws \DomainException When the request is no longer open, or nothing is proposed.
     */
    public function reviseFromIntegration(WorkOrderChangeRequest $changeRequest, array $proposed, ?string $reason = null): WorkOrderChangeRequest
    {
        return DB::transaction(function () use ($changeRequest, $proposed, $reason) {
            // Lock work order before change request to stay consistent with apply() and ERP cancel.
            WorkOrder::whereKey($changeRequest->work_order_id)->lockForUpdate()->first();
            $locked = WorkOrderChangeRequest::whereKey($changeRequest->getKey())->lockForUpdate()->first();

            if ($locked === null || ! in_array($locked->status, [
                ChangeRequestStatus::Draft, ChangeRequestStatus::Submitted, ChangeRequestStatus::Approved,
            ], true)) {
                throw new \DomainException('Only an open change request can be revised.');
            }

            $proposed = $this->sanitizeProposed($proposed);

            if ($proposed === []) {
                throw new \DomainException('A change request must propose at least one change.');
            }

            $this->assertReleasedFields($this->workOrderOf($locked), $proposed);
            $attributes = [
                'proposed' => $proposed,
                'impact' => $this->analyzeImpact($this->workOrderOf($locked), $proposed),
                'status' => ChangeRequestStatus::Submitted,
                'submitted_at' => now(),
                // Deliberately not a status transition: an approval of other content
                // is void, not "rejected" — the request simply needs a fresh decision.
                'approved_by_id' => null,
                'approved_at' => null,
            ];

            if ($reason !== null) {
                $attributes['reason'] = $reason;
            }

            $locked->update($attributes);

            return $locked->fresh();
        });
    }

    /**
     * Withdraw a request on behalf of the integration that raised it — used when the
     * ERP's desired state matches the order again, so nothing is left to decide.
     */
    public function withdrawFromIntegration(WorkOrderChangeRequest $changeRequest): WorkOrderChangeRequest
    {
        return DB::transaction(function () use ($changeRequest) {
            WorkOrder::whereKey($changeRequest->work_order_id)->lockForUpdate()->first();
            $locked = WorkOrderChangeRequest::whereKey($changeRequest->getKey())->lockForUpdate()->firstOrFail();

            $this->assertTransition($locked, ChangeRequestStatus::Cancelled);

            $locked->update(['status' => ChangeRequestStatus::Cancelled]);

            return $locked->fresh();
        });
    }

    /**
     * Two creates racing for the same sequence number: the unique index rejects the
     * loser, and it simply takes the next one. Bounded, because a persistent failure
     * is a real error and must not spin.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $proposed
     * @param  array<string, mixed>  $requester
     */
    private function insertWithRetry(WorkOrder $workOrder, array $data, array $proposed, array $requester): WorkOrderChangeRequest
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->insert($workOrder, $data, $proposed, $requester);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3 || ! $this->isDuplicateCode($e)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $proposed
     * @param  array<string, mixed>  $requester  who asked (a user or an API key), plus
     *                                           the type and status overrides an
     *                                           integration request starts with
     */
    private function insert(WorkOrder $workOrder, array $data, array $proposed, array $requester): WorkOrderChangeRequest
    {
        return DB::transaction(function () use ($workOrder, $data, $proposed, $requester) {
            if (($requester['status'] ?? null) === ChangeRequestStatus::Submitted) {
                $this->assertReleasedFields($workOrder, $proposed);
            }
            $changeRequest = new WorkOrderChangeRequest([
                'code' => $this->generateCode($workOrder),
                'work_order_id' => $workOrder->id,
                'work_order_stop_id' => $data['work_order_stop_id'] ?? $workOrder->openStop()?->id,
                'title' => $data['title'],
                'reason' => $data['reason'],
                'status' => ChangeRequestStatus::Draft,
                'proposed' => $proposed,
                'impact' => $this->analyzeImpact($workOrder, $proposed),
                'effective_from' => $data['effective_from'] ?? ChangeEffectivePoint::NextBatch->value,
                'effective_from_batch_id' => $data['effective_from_batch_id'] ?? null,
                'produced_disposition' => $data['produced_disposition'] ?? null,
                'material_disposition' => $data['material_disposition'] ?? null,
                'tenant_id' => $workOrder->tenant_id,
                ...$requester,
            ]);

            $changeRequest->save();

            return $changeRequest->fresh();
        });
    }

    /**
     * Edit a draft. The impact is recomputed here because it is what the approver
     * will read, and a stale one would describe a change nobody is proposing.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws \DomainException When the request is no longer a draft.
     */
    public function update(WorkOrderChangeRequest $changeRequest, array $data, User $user): WorkOrderChangeRequest
    {
        return DB::transaction(function () use ($changeRequest, $data) {
            $workOrder = WorkOrder::whereKey($changeRequest->work_order_id)->lockForUpdate()->first();
            $locked = WorkOrderChangeRequest::whereKey($changeRequest->getKey())->lockForUpdate()->firstOrFail();
            $this->assertEditable($locked);

            $attributes = array_intersect_key($data, array_flip([
                'title', 'reason', 'effective_from', 'effective_from_batch_id',
                'produced_disposition', 'material_disposition',
            ]));

            if (array_key_exists('proposed', $data)) {
                $proposed = $this->sanitizeProposed($data['proposed']);

                if ($proposed === []) {
                    throw new \DomainException('A change request must propose at least one change.');
                }

                if ($workOrder === null) {
                    throw new \DomainException('The work order this change belongs to no longer exists.');
                }

                $attributes['proposed'] = $proposed;
                $attributes['impact'] = $this->analyzeImpact($workOrder, $proposed);
            }

            $locked->update($attributes);

            return $locked->fresh();
        });
    }

    /** Hand the request to a reviewer. */
    public function submit(WorkOrderChangeRequest $changeRequest, User $user): WorkOrderChangeRequest
    {
        return DB::transaction(function () use ($changeRequest) {
            $workOrder = WorkOrder::whereKey($changeRequest->work_order_id)->lockForUpdate()->first();
            $locked = WorkOrderChangeRequest::whereKey($changeRequest->getKey())->lockForUpdate()->firstOrFail();

            $this->assertTransition($locked, ChangeRequestStatus::Submitted);

            if (! $locked->hasProposedChanges()) {
                throw new \DomainException('A change request must propose at least one change.');
            }

            if ($workOrder === null) {
                throw new \DomainException('The work order this change belongs to no longer exists.');
            }

            if ($workOrder->execution_release_id && ! EngineeringChangeService::isSerialChange($locked)) {
                $this->assertReleasedFields($workOrder, $locked->proposedChanges());
            }

            // Refresh the impact at submission: batches ran and material moved while the
            // draft sat there, and the approver must review the current picture.
            $locked->update([
                'status' => ChangeRequestStatus::Submitted,
                'impact' => $this->analyzeImpact($workOrder, $locked->proposedChanges()),
                'submitted_at' => now(),
            ]);

            return $locked->fresh();
        });
    }

    public function approve(WorkOrderChangeRequest $changeRequest, User $user): WorkOrderChangeRequest
    {
        return DB::transaction(function () use ($changeRequest, $user) {
            if (EngineeringChangeService::isSerialChange($changeRequest)) {
                Execution::order($changeRequest->work_order_id, $user);
                $locked = WorkOrderChangeRequest::lockForUpdate()->findOrFail($changeRequest->id);
                abort_unless($user->can('approve', $locked), 403);

                return $this->markApproved($locked, $user);
            }

            WorkOrder::whereKey($changeRequest->work_order_id)->lockForUpdate()->first();
            $locked = WorkOrderChangeRequest::whereKey($changeRequest->getKey())->lockForUpdate()->firstOrFail();

            return $this->markApproved($locked, $user);
        });
    }

    private function markApproved(WorkOrderChangeRequest $changeRequest, User $user): WorkOrderChangeRequest
    {
        $this->assertTransition($changeRequest, ChangeRequestStatus::Approved);

        $changeRequest->update([
            'status' => ChangeRequestStatus::Approved,
            'approved_by_id' => $user->id,
            'approved_at' => now(),
        ]);

        return $changeRequest->fresh();
    }

    public function reject(WorkOrderChangeRequest $changeRequest, User $user, string $reason): WorkOrderChangeRequest
    {
        if (EngineeringChangeService::isSerialChange($changeRequest)) {
            return app(EngineeringChangeService::class)->withdraw($changeRequest, $user, $reason);
        }

        return DB::transaction(function () use ($changeRequest, $user, $reason) {
            WorkOrder::whereKey($changeRequest->work_order_id)->lockForUpdate()->first();
            $locked = WorkOrderChangeRequest::whereKey($changeRequest->getKey())->lockForUpdate()->firstOrFail();

            $this->assertTransition($locked, ChangeRequestStatus::Rejected);

            $locked->update([
                'status' => ChangeRequestStatus::Rejected,
                'rejected_by_id' => $user->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            return $locked->fresh();
        });
    }

    public function cancel(WorkOrderChangeRequest $changeRequest, User $user): WorkOrderChangeRequest
    {
        if (EngineeringChangeService::isSerialChange($changeRequest)) {
            return app(EngineeringChangeService::class)->withdraw($changeRequest, $user);
        }

        return DB::transaction(function () use ($changeRequest) {
            WorkOrder::whereKey($changeRequest->work_order_id)->lockForUpdate()->first();
            $locked = WorkOrderChangeRequest::whereKey($changeRequest->getKey())->lockForUpdate()->firstOrFail();

            $this->assertTransition($locked, ChangeRequestStatus::Cancelled);

            $locked->update(['status' => ChangeRequestStatus::Cancelled]);

            return $locked->fresh();
        });
    }

    /**
     * Apply an approved change: freeze the before-state, rebuild the configuration,
     * append it as a new version and move the order onto it.
     *
     * The order must be stopped. Applying a structural change to an order that is
     * actively running would hand the shop floor a new configuration mid-step, which
     * is the failure mode this whole workflow exists to prevent.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws \DomainException
     */
    public function apply(WorkOrderChangeRequest $changeRequest, User $user, array $data = []): WorkOrderChangeRequest
    {
        return DB::transaction(function () use ($changeRequest, $user, $data) {
            // The order is locked before the request — the order every other writer
            // uses (the ERP import and cancel lock the order, then revise its request).
            // The opposite order here would deadlock against a sync of the same order.
            // work_order_id never changes, so reading it before the lock is safe.
            $workOrder = WorkOrder::whereKey($changeRequest->work_order_id)->lockForUpdate()->first();

            // Re-read the request under a row lock and check the transition again. The
            // assertion above is outside the transaction, so two concurrent applies on
            // the same APPROVED request would both pass it; the work-order lock above
            // only serializes them, it does not stop the second one from appending a
            // second snapshot version and regenerating the same steps again.
            $locked = WorkOrderChangeRequest::whereKey($changeRequest->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                throw new \DomainException('The change request no longer exists.');
            }

            $changeRequest->setRawAttributes($locked->getAttributes(), true);
            $this->assertTransition($changeRequest, ChangeRequestStatus::Applied);

            // Null when the order was deleted while the request sat in review. Refuse
            // as a domain rule, or the refresh() below would be a fatal error the
            // controllers cannot turn into a 422.
            if ($workOrder === null) {
                throw new \DomainException('The work order this change belongs to no longer exists.');
            }

            $workOrder->refresh();

            if (EngineeringChangeService::isSerialChange($changeRequest)) {
                return app(EngineeringChangeService::class)->applyLocked($changeRequest, $workOrder, $user, $data);
            }
            if ($changeRequest->isCancellation()) {
                return $this->applyCancellation($changeRequest, $workOrder, $user, $data);
            }

            if (! in_array($workOrder->status, self::APPLICABLE_STATUSES, true)) {
                throw new \DomainException(
                    'A change can only be applied to a stopped work order, or to one that has not started production.'
                );
            }

            $changes = $changeRequest->proposedChanges();
            $this->assertReleasedFields($workOrder, $changes);
            // The effective point may be confirmed or overridden at apply time;
            // without an override the request's own choice stands.
            $chosen = $data['effective_from'] ?? $changeRequest->effective_from;
            $effectiveFrom = $chosen instanceof ChangeEffectivePoint
                ? $chosen
                : ChangeEffectivePoint::from($chosen);

            $this->assertEffectivePointAllowed($workOrder, $effectiveFrom);
            $this->assertQuantityNotBelowProduced($workOrder, $changes);

            // The before-state, captured now rather than reconstructed later: this is
            // what makes the request readable as a diff for the rest of its life.
            // Point the request at the row we hold the lock on, so the before-state is
            // read from the same instance the change is about to be written to.
            $changeRequest->setRelation('workOrder', $workOrder);
            $previous = $this->capturePrevious($changeRequest, $changes);

            $snapshot = $this->buildSnapshot($workOrder, $changes);

            $reducesPlan = $workOrder->execution_release_id !== null && isset($changes['planned_qty'])
                && (int) $changes['planned_qty'] < (int) ($previous['planned_qty'] ?? $workOrder->planned_qty);
            $this->applyToWorkOrder($workOrder, $reducesPlan ? array_diff_key($changes, ['planned_qty' => true]) : $changes);
            if ($reducesPlan) {
                // Released orders reject direct quantity edits. The planner checks launched slots,
                // adjusts the batches and cancels or rescales the release vouchers under this lock.
                $reducedTarget = (int) $changes['planned_qty'];
                if (! is_numeric($changes['planned_qty']) || (float) $changes['planned_qty'] !== (float) $reducedTarget) {
                    throw new \DomainException('逐台工单的计划台数必须为整数。');
                }
                try {
                    app(WorkOrderPlanService::class)->applyTargetReductionLocked(
                        $workOrder,
                        [
                            'new_target' => $reducedTarget,
                            'request_key' => 'change-request-'.$changeRequest->id,
                            'reason' => $changeRequest->reason ?: 'Quantity change request',
                        ],
                        $user,
                        allowChangeHold: true,
                        returnCancelledAllocations: true,
                        changeRequestId: $changeRequest->id,
                    );
                } catch (ValidationException $exception) {
                    throw new \DomainException($exception->getMessage(), previous: $exception);
                }
                $workOrder->refresh();
            }

            $version = $this->snapshots->createVersion(
                $workOrder,
                $snapshot,
                $effectiveFrom,
                $changeRequest,
                $user,
                $data['effective_from_batch_id'] ?? $changeRequest->effective_from_batch_id,
            );

            // Not-yet-started work is the only execution data a change may touch.
            $this->regenerateNotStartedSteps($workOrder, $effectiveFrom, $version->version);

            $changeRequest->update([
                'status' => ChangeRequestStatus::Applied,
                'previous_values' => $previous,
                'effective_from' => $effectiveFrom,
                'implementation_notes' => $data['implementation_notes'] ?? $changeRequest->implementation_notes,
                'applied_by_id' => $user->id,
                'applied_at' => now(),
                'resulting_snapshot_version' => $version->version,
                // Freeze what the remaining production now needs, so "requirements
                // recalculated" is an answer on the record rather than a recomputation
                // that would give a different number tomorrow.
                'impact' => array_merge($changeRequest->impact ?? [], [
                    'remaining_requirements' => $this->snapshots->remainingRequirements($workOrder, $snapshot),
                ]),
            ]);

            return $changeRequest->fresh();
        });
    }

    /**
     * Apply an approved cancellation: cancel the order through the same transition the
     * UI's Cancel button uses, so the status rules and the audit trail are identical.
     * No configuration version is written — nothing about the process changes.
     *
     * Runs inside apply()'s transaction, with the order already locked.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws \DomainException When the order cannot be cancelled in its current status.
     */
    protected function applyCancellation(
        WorkOrderChangeRequest $changeRequest,
        WorkOrder $workOrder,
        User $user,
        array $data,
    ): WorkOrderChangeRequest {
        if ($workOrder->execution_release_id === null) {
            $previous = ['status' => $workOrder->status];

            $result = WorkOrderService::applyTransition(
                $workOrder,
                'cancel',
                allowChangeHold: true,
                actor: $user,
                changeRequestId: $changeRequest->id,
            );

            if (! $result['ok']) {
                throw new \DomainException($result['message']);
            }

            $changeRequest->update([
                'status' => ChangeRequestStatus::Applied,
                'previous_values' => $previous,
                'implementation_notes' => $data['implementation_notes'] ?? $changeRequest->implementation_notes,
                'applied_by_id' => $user->id,
                'applied_at' => now(),
            ]);

            return $changeRequest->fresh();
        }

        if (in_array($workOrder->status, WorkOrder::TERMINAL_STATUSES, true)) {
            throw new \DomainException('Cannot cancel a work order that is already in a terminal state.');
        }

        $previous = [
            'status' => $workOrder->status,
            'planned_qty' => (float) $workOrder->planned_qty,
        ];

        $planService = app(WorkOrderPlanService::class);
        $allocations = app(MaterialAllocationService::class);
        $launched = $planService->launchedSlots($workOrder);

        try {
            $planService->assertCancellable($workOrder, $launched);
        } catch (ValidationException $exception) {
            throw new \DomainException($exception->getMessage(), previous: $exception);
        }

        if ($launched === 0) {
            foreach ($workOrder->batches()->orderBy('id')->lockForUpdate()->get() as $batch) {
                if ($batch->status !== Batch::STATUS_DONE) {
                    $allocations->returnForBatch($batch);
                    if ($batch->status !== Batch::STATUS_CANCELLED) {
                        $batch->update(['status' => Batch::STATUS_CANCELLED]);
                    }
                }
            }

            WorkOrderService::closeOpenStopsLocked(
                $workOrder,
                WorkOrder::STATUS_CANCELLED,
                $user,
                $changeRequest->id,
                '工单已取消',
            );

            app(MaterialVoucherService::class)->cancelUnissuedReleaseVouchers(
                $workOrder,
                $changeRequest->reason ?: 'Cancellation change request',
            );

            $workOrder->applyExecutionPlanTarget(0, WorkOrder::STATUS_CANCELLED);
            $workOrder->update(['status_before_block' => null]);

            $cancelAllSiblings = true;
        } else {
            $priorTarget = (int) $workOrder->planned_qty;
            $target = min($priorTarget, $launched);
            $remaining = max(0, $priorTarget - $target);

            foreach ($workOrder->batches()->whereNotIn('status', [Batch::STATUS_DONE, Batch::STATUS_CANCELLED])->orderByDesc('id')->lockForUpdate()->get() as $batch) {
                $issued = DB::table('execution_cards')->where('batch_id', $batch->id)->count();
                $cut = min($remaining, max(0, (int) $batch->target_qty - $issued));
                if ($cut === 0) {
                    continue;
                }

                $batchTarget = (int) $batch->target_qty - $cut;
                $nextBatchStatus = match (true) {
                    $batchTarget === 0 => Batch::STATUS_CANCELLED,
                    $batchTarget === $issued && $planService->settledBatchCards($batch) >= $batchTarget => Batch::STATUS_DONE,
                    default => $batch->status,
                };

                $batch->update(['target_qty' => $batchTarget, 'status' => $nextBatchStatus]);
                if ($nextBatchStatus === Batch::STATUS_CANCELLED) {
                    $allocations->returnForBatch($batch);
                }
                $remaining -= $cut;
            }

            $completed = WorkOrderPlanService::completedCards($workOrder)->count();
            $hasPendingEngineeringChange = app(EngineeringChangeService::class)->hasPending($workOrder);

            $nextStatus = match (true) {
                $completed >= $target => WorkOrder::STATUS_DONE,
                $workOrder->status === WorkOrder::STATUS_CHANGE_HOLD && ! $hasPendingEngineeringChange => WorkOrder::STATUS_IN_PROGRESS,
                default => $workOrder->status,
            };

            if ($nextStatus !== WorkOrder::STATUS_CHANGE_HOLD) {
                WorkOrderService::closeOpenStopsLocked(
                    $workOrder,
                    $nextStatus,
                    $user,
                    $changeRequest->id,
                    '取消未上线范围并解除冻结',
                );
            }

            $workOrder->applyExecutionPlanTarget($target, $nextStatus);
            if ($target < $priorTarget) {
                app(MaterialVoucherService::class)->adjustUnissuedReleaseVouchers(
                    $workOrder,
                    $target,
                    $changeRequest->reason ?: 'Cancellation change request',
                );
            }
            if ($nextStatus === WorkOrder::STATUS_DONE && $workOrder->completed_at === null) {
                $workOrder->update(['completed_at' => now()]);
            }

            $cancelAllSiblings = $nextStatus === WorkOrder::STATUS_DONE;
        }

        $changeRequest->update([
            'status' => ChangeRequestStatus::Applied,
            'previous_values' => $previous,
            'implementation_notes' => $data['implementation_notes'] ?? $changeRequest->implementation_notes,
            'applied_by_id' => $user->id,
            'applied_at' => now(),
        ]);

        // Cancel open sibling change requests that are now superseded by this cancellation.
        WorkOrderChangeRequest::where('work_order_id', $workOrder->id)
            ->whereKeyNot($changeRequest->getKey())
            ->when(! $cancelAllSiblings, fn ($q) => $q->where('type', ChangeRequestType::Cancellation->value))
            ->open()
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(fn (WorkOrderChangeRequest $sibling) => $sibling->update(['status' => ChangeRequestStatus::Cancelled]));

        return $changeRequest->fresh();
    }

    /**
     * The live impact of a request as it stands, refusing as a domain rule when the
     * order behind it has been deleted — so the callers turn it into a 422 rather
     * than handing a null to analyzeImpact() as a TypeError.
     *
     * @return array<string, mixed>
     *
     * @throws \DomainException
     */
    public function impactFor(WorkOrderChangeRequest $changeRequest): array
    {
        return $this->analyzeImpact(
            $this->workOrderOf($changeRequest),
            $changeRequest->proposedChanges(),
        );
    }

    /**
     * What applying this request would mean for work already done — the analysis the
     * approver sees before deciding.
     *
     * @param  array<string, mixed>  $proposed
     * @return array<string, mixed>
     */
    public function analyzeImpact(WorkOrder $workOrder, array $proposed): array
    {
        $batches = $workOrder->batches()->get();
        $batchIds = $batches->pluck('id');

        $stepCounts = BatchStep::whereIn('batch_id', $batchIds)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $consumed = (float) $workOrder->materialAllocations()->sum('consumed_qty');
        $allocated = (float) $workOrder->materialAllocations()->sum('allocated_qty');

        $produced = (float) $workOrder->produced_qty;
        $planned = (float) $workOrder->planned_qty;

        return [
            'produced_qty' => $produced,
            'planned_qty' => $planned,
            'remaining_qty' => max(0.0, $planned - $produced),
            'batches' => [
                'completed' => $batches->where('status', Batch::STATUS_DONE)->count(),
                'active' => $batches->where('status', Batch::STATUS_IN_PROGRESS)->count(),
                'pending' => $batches->where('status', Batch::STATUS_PENDING)->count(),
            ],
            'steps' => [
                'completed' => (int) ($stepCounts[BatchStep::STATUS_DONE] ?? 0),
                'in_progress' => (int) ($stepCounts[BatchStep::STATUS_IN_PROGRESS] ?? 0),
                // Everything still ahead — the work a change is actually allowed to alter.
                'not_started' => (int) ($stepCounts[BatchStep::STATUS_PENDING] ?? 0)
                    + (int) ($stepCounts[BatchStep::STATUS_READY] ?? 0),
            ],
            'materials' => [
                'allocated_qty' => $allocated,
                'consumed_qty' => $consumed,
            ],
            'revision' => $this->revisionImpact($workOrder, $proposed),
            'documents' => $this->documentImpact($workOrder, $proposed),
            'warnings' => $this->warnings($workOrder, $proposed, $batches, $consumed),
        ];
    }

    /**
     * Conflicts between what is proposed and what has already happened. These do not
     * block on their own — some are legitimate and the approver decides — except
     * where apply() enforces them as hard rules.
     *
     * @param  array<string, mixed>  $proposed
     * @param  Collection<int, Batch>  $batches
     * @return array<int, string>
     */
    protected function warnings(WorkOrder $workOrder, array $proposed, $batches, float $consumed): array
    {
        $warnings = [];
        $produced = (float) $workOrder->produced_qty;

        if (array_key_exists('planned_qty', $proposed) && (float) $proposed['planned_qty'] < $produced) {
            $warnings[] = __('The proposed quantity is below the quantity already produced (:produced).', [
                'produced' => $produced,
            ]);
        }

        if (array_key_exists('product_revision_id', $proposed) && $produced > 0) {
            $warnings[] = __(':produced units were already produced under the current revision and keep it.', [
                'produced' => $produced,
            ]);
        }

        if ($batches->where('status', Batch::STATUS_IN_PROGRESS)->isNotEmpty()) {
            $warnings[] = __('A batch is still in progress and will finish on its current configuration.');
        }

        if (array_key_exists('bom_template_ids', $proposed) && $consumed > 0) {
            $warnings[] = __('Material has already been consumed; existing consumption is not recalculated.');
        }

        if (array_key_exists('line_id', $proposed) && $batches->where('status', Batch::STATUS_IN_PROGRESS)->isNotEmpty()) {
            $warnings[] = __('Moving the line while a batch is running may strand its workstation assignments.');
        }

        return $warnings;
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @return array<string, mixed>|null
     */
    protected function revisionImpact(WorkOrder $workOrder, array $proposed): ?array
    {
        if (! array_key_exists('product_revision_id', $proposed)) {
            return null;
        }

        $from = $workOrder->product_revision_id ? ProductRevision::find($workOrder->product_revision_id) : null;
        $to = $proposed['product_revision_id'] ? ProductRevision::find($proposed['product_revision_id']) : null;

        return [
            'from' => $from?->revision_code,
            'to' => $to?->revision_code,
            'from_id' => $from?->id,
            'to_id' => $to?->id,
        ];
    }

    /**
     * Which frozen engineering documents (#179) the new configuration would replace.
     *
     * @param  array<string, mixed>  $proposed
     * @return array<int, array<string, mixed>>
     */
    protected function documentImpact(WorkOrder $workOrder, array $proposed): array
    {
        if (! array_key_exists('product_revision_id', $proposed) && ! array_key_exists('bom_template_ids', $proposed)) {
            return [];
        }

        $current = collect($workOrder->process_snapshot['engineering_documents'] ?? [])->keyBy('document_id');
        $next = collect($this->buildSnapshot($workOrder, $proposed)['engineering_documents'] ?? [])->keyBy('document_id');

        return $current->keys()->merge($next->keys())->unique()
            ->map(fn ($id) => [
                'document_id' => $id,
                'from_revision' => $current->get($id)['revision'] ?? null,
                'to_revision' => $next->get($id)['revision'] ?? null,
            ])
            ->filter(fn (array $row) => $row['from_revision'] !== $row['to_revision'])
            ->values()
            ->all();
    }

    /**
     * Rebuild the frozen configuration the way release does, so a changed order ends
     * up with exactly the snapshot shape it would have had if it had been released
     * this way in the first place.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    protected function buildSnapshot(WorkOrder $workOrder, array $changes): array
    {
        $revisionId = array_key_exists('product_revision_id', $changes)
            ? $changes['product_revision_id']
            : $workOrder->product_revision_id;

        $templateIds = array_key_exists('bom_template_ids', $changes)
            ? (array) $changes['bom_template_ids']
            : $workOrder->bomTemplates()->pluck('process_templates.id')->all();

        // Nothing structural changed — carry the current configuration forward so the
        // new version still records the full picture (a snapshot is never a delta).
        if (! array_key_exists('product_revision_id', $changes) && ! array_key_exists('bom_template_ids', $changes)) {
            return $workOrder->process_snapshot ?? [];
        }

        $snapshot = $this->workOrders->rebuildProcessSnapshot(
            $workOrder->product_type_id,
            $templateIds,
            $revisionId,
        );

        return $snapshot ?? ($workOrder->process_snapshot ?? []);
    }

    /**
     * Write the approved fields onto the order. Only the fields a request may touch
     * reach this point — sanitizeProposed() dropped the rest.
     *
     * @param  array<string, mixed>  $changes
     */
    protected function applyToWorkOrder(WorkOrder $workOrder, array $changes): void
    {
        $attributes = array_intersect_key($changes, array_flip([
            'product_revision_id', 'planned_qty', 'line_id', 'due_date', 'description',
        ]));

        // The order has no production_notes column; notes live in extra_data so the
        // field the issue asks for is still changeable under control.
        if (array_key_exists('production_notes', $changes)) {
            $attributes['extra_data'] = array_merge(
                $workOrder->extra_data ?? [],
                ['production_notes' => $changes['production_notes']],
            );
        }

        if ($attributes !== []) {
            $workOrder->update($attributes);
        }

        if (array_key_exists('bom_template_ids', $changes)) {
            $this->workOrders->syncBomSelection($workOrder, (array) $changes['bom_template_ids']);
        }

        $workOrder->refresh();
    }

    /**
     * Rebuild the steps of batches that have not started, from the new configuration.
     *
     * Batches with any executed step are left alone entirely: rewriting them is the
     * one thing a change request may never do. IMMEDIATE is only reachable when no
     * batch has started at all (see assertEffectivePointAllowed), so under every
     * effective point this only ever touches untouched work.
     */
    protected function regenerateNotStartedSteps(WorkOrder $workOrder, ChangeEffectivePoint $effectiveFrom, int $version): void
    {
        if ($effectiveFrom === ChangeEffectivePoint::NextBatch) {
            // Only batches created from now on carry the new configuration; the ones
            // already queued keep the version they were generated from.
            return;
        }

        $batches = $workOrder->batches()
            ->where('status', Batch::STATUS_PENDING)
            ->get()
            ->filter(fn (Batch $batch) => ! $this->hasExecution($batch));

        foreach ($batches as $batch) {
            // Per-model delete, not a builder mass-delete: BatchStep soft-deletes with
            // audit, and both the `deleted_by_id` stamp and the cascade to its
            // documents run in the model's deleted event, which a bulk UPDATE skips.
            foreach ($batch->steps as $step) {
                $step->delete();
            }

            $this->workOrders->regenerateBatchSteps($batch, $workOrder->process_snapshot ?? []);
            $batch->update(['snapshot_version' => $version]);
        }
    }

    /**
     * Whether anything on this batch has been executed, and is therefore untouchable.
     *
     * A step SKIPPED *by somebody* counts as executed: skipping records who, when and
     * why, and choosing a variant skips its siblings the same way — operator decisions
     * with their own audit trail. Such a batch can still sit at PENDING, so checking
     * the batch status alone would let regeneration erase them.
     *
     * Variant siblings skipped at generation time are NOT execution: they have no
     * `completed_by_id`, and treating them as executed would freeze every batch with a
     * variant group against any change.
     */
    protected function hasExecution(Batch $batch): bool
    {
        return (float) $batch->produced_qty > 0
            || $batch->steps()
                ->where(fn ($q) => $q
                    ->whereIn('status', [BatchStep::STATUS_IN_PROGRESS, BatchStep::STATUS_DONE])
                    ->orWhere(fn ($qq) => $qq
                        ->where('status', BatchStep::STATUS_SKIPPED)
                        ->whereNotNull('completed_by_id')
                    )
                )
                ->exists();
    }

    /**
     * IMMEDIATE rewrites the steps of open batches, so it is only allowed while
     * nothing has been executed. Anything else would hand the shop floor a
     * configuration that contradicts what it has already built.
     *
     * @throws \DomainException
     */
    protected function assertEffectivePointAllowed(WorkOrder $workOrder, ChangeEffectivePoint $effectiveFrom): void
    {
        if (! $effectiveFrom->touchesOpenBatches()) {
            return;
        }

        $executed = $workOrder->batches()
            ->whereIn('status', [Batch::STATUS_PENDING, Batch::STATUS_IN_PROGRESS])
            ->get()
            ->contains(fn (Batch $batch) => $this->hasExecution($batch));

        if ($executed) {
            throw new \DomainException(
                'IMMEDIATE is not allowed: production has already been executed under the current configuration. '
                .'Use NEXT_BATCH or REMAINING_QUANTITY.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     *
     * @throws \DomainException
     */
    protected function assertQuantityNotBelowProduced(WorkOrder $workOrder, array $changes): void
    {
        if (! array_key_exists('planned_qty', $changes)) {
            return;
        }

        if ((float) $changes['planned_qty'] < (float) $workOrder->produced_qty) {
            throw new \DomainException(
                'The planned quantity cannot be set below the quantity already produced.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    protected function capturePrevious(WorkOrderChangeRequest $changeRequest, array $changes): array
    {
        $previous = [];

        // Reads through the request so the frozen before-state and the live diff can
        // never disagree about what a field's current value is.
        foreach (array_keys($changes) as $field) {
            $previous[$field] = $changeRequest->currentValueOf($field);
        }

        return $previous;
    }

    /**
     * Drop anything the request is not allowed to propose. Silent by design: the
     * allowlist is the contract, and an unknown key is a caller bug, not a change.
     *
     * @param  array<string, mixed>  $proposed
     * @return array<string, mixed>
     */
    protected function sanitizeProposed(array $proposed): array
    {
        return array_intersect_key($proposed, array_flip(WorkOrderChangeRequest::CHANGEABLE_FIELDS));
    }

    private function assertReleasedFields(WorkOrder $order, array $changes): void
    {
        if (! $order->execution_release_id) {
            return;
        }
        if (array_intersect(['line_id', 'product_revision_id', 'bom_template_ids'], array_keys($changes))) {
            throw new \DomainException('逐台工单已锁版，不能直接修改产线、产品版本或物料清单，请走工程变更流程。');
        }
        if (array_key_exists('planned_qty', $changes)) {
            $quantity = $changes['planned_qty'];
            if (! is_numeric($quantity) || (float) $quantity !== (float) (int) $quantity || $quantity < 0 || $quantity > $order->planned_qty) {
                throw new \DomainException('逐台工单只允许减量，计划台数必须为非负整数。');
            }
        }
    }

    /**
     * Whether a failed insert was the change-request code colliding, and nothing else.
     *
     * Matches on the index name rather than a driver error code, so an unrelated
     * unique conflict is never silently retried as if it were a code clash.
     */
    private function isDuplicateCode(UniqueConstraintViolationException $e): bool
    {
        return str_contains($e->getMessage(), 'work_order_change_requests_code_unique');
    }

    /**
     * The order a request belongs to, refusing as a domain rule when it has been
     * deleted — otherwise a null would reach analyzeImpact() as a TypeError, which the
     * controllers cannot turn into a 422.
     *
     * @throws \DomainException
     */
    protected function workOrderOf(WorkOrderChangeRequest $changeRequest): WorkOrder
    {
        $workOrder = $changeRequest->workOrder;

        if ($workOrder === null) {
            throw new \DomainException('The work order this change belongs to no longer exists.');
        }

        return $workOrder;
    }

    /** @throws \DomainException */
    protected function assertEditable(WorkOrderChangeRequest $changeRequest): void
    {
        if (! $changeRequest->isEditable()) {
            throw new \DomainException('Only a draft change request can be edited.');
        }
    }

    /** @throws \DomainException */
    protected function assertTransition(WorkOrderChangeRequest $changeRequest, ChangeRequestStatus $next): void
    {
        if (! $changeRequest->status->canTransitionTo($next)) {
            throw new \DomainException(
                "A {$changeRequest->status->value} change request cannot become {$next->value}."
            );
        }
    }

    /**
     * The unique index spans all tenants, so CR/{year}/{sequence} is global.
     *
     * The sequence is derived from the highest EXISTING NUMBER, not from the highest
     * string: codes sort lexicographically, so `CR/2026/10000` sorts below
     * `CR/2026/9999` and an ordered-by-code lookup would hand out 10000 forever once
     * a plant passes four digits.
     *
     * A counter table is deliberately not used — it would serialise every change
     * request in the plant behind one row. The unique index is the real guard, and a
     * create that loses a concurrent race retries with the next number.
     */
    protected function generateCode(WorkOrder $workOrder): string
    {
        $year = now()->year;
        $prefix = "CR/{$year}/";

        $start = strlen($prefix) + 1;
        $numeric = DB::getDriverName() === 'pgsql'
            ? "substr(code, ?) ~ '^[0-9]+$'"
            : "substr(code, ?) NOT GLOB '*[^0-9]*'";
        $highest = WorkOrderChangeRequest::withoutGlobalScope(TenantScope::class)
            ->where('code', 'like', $prefix.'%')
            ->whereRaw($numeric, [$start])
            ->selectRaw('MAX(CAST(substr(code, ?) AS NUMERIC)) AS highest', [$start])
            ->first()->highest ?? 0;

        // Four digits is the shape a plant expects; longer sequences simply grow, and
        // stay correctly ordered because the number, not the string, is authoritative.
        return $prefix.str_pad((string) ($highest + 1), 4, '0', STR_PAD_LEFT);
    }
}
