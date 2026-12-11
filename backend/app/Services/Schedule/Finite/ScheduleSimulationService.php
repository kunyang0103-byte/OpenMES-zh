<?php

namespace App\Services\Schedule\Finite;

use App\Enums\ScheduledOperationStatus;
use App\Extension\Contracts\WorkforceCapacityProvider;
use App\Extension\Contracts\WorkforceRosterAware;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\ScheduledOperation;
use App\Models\ScheduleSimulation;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderPlacement;
use App\Models\Workstation;
use App\Services\Schedule\BoardCells;
use App\Services\Schedule\SchedulePlannerService;
use App\Services\WorkOrder\BatchService;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The what-if workflow around {@see FiniteScheduler}: generate a draft, review
 * it, then apply or discard it.
 *
 * A draft writes nothing but its own rows. Applying goes through the planner's
 * own update path ({@see SchedulePlannerService::updateOrder()}), so the change
 * log, undo, WorkOrderScheduled events and the work-order audit trail all see
 * an applied schedule exactly as they would a drag on the board. Only one draft
 * is kept: generating a new one discards the previous.
 */
class ScheduleSimulationService
{
    public function __construct(
        private readonly FiniteScheduler $scheduler,
        private readonly SchedulePlannerService $planner,
        private readonly BatchService $batches,
    ) {}

    public function currentDraft(): ?ScheduleSimulation
    {
        return ScheduleSimulation::where('status', ScheduleSimulation::STATUS_DRAFT)->latest('id')->first();
    }

    public function generate(SchedulingRequest $request, User $user): ScheduleSimulation
    {
        $result = $this->scheduler->schedule($request);

        return DB::transaction(function () use ($request, $user, $result) {
            $this->acquireTenantLock();

            ScheduleSimulation::where('status', ScheduleSimulation::STATUS_DRAFT)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(fn (ScheduleSimulation $draft) => $this->discardLocked($draft));

            $simulation = ScheduleSimulation::create([
                'status' => ScheduleSimulation::STATUS_DRAFT,
                'horizon_start' => $request->start,
                'horizon_end' => $request->end,
                'parameters' => $request->toArray(),
                'summary' => [
                    'counts' => $result['counts'],
                    'work_orders' => $result['work_orders'],
                    'resources' => $result['resources'],
                    'workforce' => $result['workforce'],
                    'staffing' => $result['staffing'],
                    'inputs_fingerprint' => $result['inputs_fingerprint'],
                    'staffing_fingerprint' => $result['staffing_fingerprint'],
                ],
                'created_by_id' => $user->id,
            ]);

            foreach ($result['operations'] as $operation) {
                $simulation->operations()->create($this->attributes($operation));
            }

            return $simulation;
        });
    }

    /**
     * Commit a draft: every fully feasible order gets its minute plan (and a
     * line, if it had none) through the planner, its batch steps get the
     * stations the scheduler picked, and the operation rows become the
     * committed plan. Orders the scheduler could not place keep their current
     * placement; their infeasible operations are still committed, so the
     * reason stays visible.
     *
     * @return array{applied: int, skipped: int, warnings: list<string>}
     *
     * @throws \DomainException when the draft is no longer a draft, stale, or conflicts with active placements
     */
    public function apply(ScheduleSimulation $simulation, User $user): array
    {
        return DB::transaction(function () use ($simulation, $user) {
            $this->acquireTenantLock($simulation);

            $locked = ScheduleSimulation::whereKey($simulation->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->isDraft()) {
                throw new \DomainException(__('Only a draft schedule can be applied.'));
            }

            $operations = $locked->operations()->orderBy('id')->get()->groupBy('work_order_id');
            $orderIds = $operations->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();

            $orders = $orderIds === []
                ? collect()
                : WorkOrder::with('batches.steps')
                    ->whereIn('id', $orderIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            $stale = $this->staleReasonFor($locked, $operations, $orders);
            if ($stale !== null) {
                throw new \DomainException($stale['message']);
            }

            $this->validateNoApplyConflicts($operations, $orders, $orderIds);

            $applied = 0;
            $skipped = 0;
            $warnings = [];
            $crossLineSteps = 0;

            foreach ($operations as $workOrderId => $rows) {
                $order = $orders->get($workOrderId);
                $feasible = $rows->every(fn (ScheduledOperation $row) => $row->status->isScheduled());

                // Move the order first: moving it drops its old committed
                // operations (ScheduledOperationInvalidationObserver), and the
                // new ones are committed right after.
                if ($feasible) {
                    $result = $this->planner->updateOrder(
                        $order,
                        $this->placementFor($order, $rows),
                        operations: $rows,
                        ignoreOrderIds: $orderIds,
                    );
                    if ($result['conflict'] ?? false) {
                        throw new \DomainException($result['message'] ?? __('This time slot overlaps another work order on the same line.'));
                    }
                    // A routing that crosses lines is what the scheduler just
                    // planned around, so one line per step would only bury the
                    // warnings that need attention. Those are counted instead.
                    $crossLine = $result['cross_line_warnings'] ?? [];
                    $crossLineSteps += count($crossLine);
                    $warnings = [...$warnings, ...array_diff($result['warnings'] ?? [], $crossLine)];
                }

                ScheduledOperation::committed()->where('work_order_id', $workOrderId)->delete();
                $committed = $rows->map(fn (ScheduledOperation $row) => ScheduledOperation::create(
                    ['schedule_simulation_id' => null] + $row->only(array_diff($row->getFillable(), ['schedule_simulation_id']))
                ));

                if (! $feasible) {
                    $skipped++;

                    continue;
                }

                $warnings = [...$warnings, ...$this->assignStations($order->fresh('batches.steps'), $committed, $user)];
                $applied++;
            }

            $locked->update([
                'status' => ScheduleSimulation::STATUS_APPLIED,
                'applied_by_id' => $user->id,
                'applied_at' => now(),
            ]);
            $simulation->setRawAttributes($locked->fresh()->getAttributes(), true);

            if ($crossLineSteps > 0) {
                $warnings[] = __('Steps running on a workstation of another line than their work order: :count.', ['count' => $crossLineSteps]);
            }

            return ['applied' => $applied, 'skipped' => $skipped, 'warnings' => array_values(array_unique($warnings))];
        });
    }

    /**
     * Why a draft can no longer be applied as calculated, or null while it
     * still can. The planner page asks on load, so the warning shows before
     * anyone clicks Apply; apply() refuses for the same reason.
     *
     * @return array{code: 'missing_orders'|'orders'|'inputs'|'staffing', message: string}|null
     */
    public function staleReason(ScheduleSimulation $simulation): ?array
    {
        $operations = $simulation->operations()->get()->groupBy('work_order_id');
        $orders = WorkOrder::with('batches.steps')->whereIn('id', $operations->keys())->get()->keyBy('id');

        return $this->staleReasonFor($simulation, $operations, $orders);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, ScheduledOperation>>  $operations  grouped by work order
     * @param  \Illuminate\Support\Collection<int, WorkOrder>  $orders  keyed by id
     * @return array{code: string, message: string}|null
     */
    private function staleReasonFor(ScheduleSimulation $simulation, $operations, $orders): ?array
    {
        if ($orders->count() !== $operations->count()) {
            return ['code' => 'missing_orders', 'message' => __('Some work orders in this schedule no longer exist. Generate it again.')];
        }
        // Each order must still be exactly what the draft was calculated from.
        // Drafts saved before fingerprints existed fall back to the timestamp.
        $fingerprints = collect($simulation->summary['work_orders'] ?? [])->pluck('fingerprint', 'work_order_id');
        $changed = $orders->filter(fn (WorkOrder $o) => $fingerprints->get($o->id) !== null
            ? $fingerprints->get($o->id) !== $o->schedulingFingerprint()
            : $o->updated_at && $o->updated_at->greaterThan($simulation->created_at));
        if ($changed->isNotEmpty()) {
            return ['code' => 'orders', 'message' => __('Work orders changed after this schedule was generated (:orders). Generate it again.', [
                'orders' => $changed->pluck('order_no')->implode(', '),
            ])];
        }
        // …and so must everything else it read: work planned around, shifts,
        // maintenance, changeover rules, line efficiency, stations, quality holds,
        // material availability and extra-line placements.
        $inputs = $simulation->summary['inputs_fingerprint'] ?? null;
        $respectMaterial = (bool) ($simulation->parameters['respect_material'] ?? true);
        $respectQuality = (bool) ($simulation->parameters['respect_quality'] ?? true);
        if ($inputs !== null
            && $inputs !== $this->scheduler->inputsFingerprint(
                $operations->keys()->all(),
                $simulation->horizon_start,
                $simulation->horizon_end,
                $respectMaterial,
                $respectQuality,
            )) {
            return ['code' => 'inputs', 'message' => __('Planned work, shifts, maintenance or changeover rules changed after this schedule was generated. Generate it again.')];
        }
        // …and the people it counted, when it counted them. Drafts saved before
        // this digest existed, or that ignored people, carry none.
        $staffing = $simulation->summary['staffing_fingerprint'] ?? null;
        if ($staffing !== null
            && ($simulation->parameters['respect_workforce'] ?? true)
            && $staffing !== $this->scheduler->staffingFingerprint($simulation->horizon_start, $simulation->horizon_end)) {
            return ['code' => 'staffing', 'message' => __('Staffing changed since this draft was generated — generate it again.')];
        }

        return null;
    }

    public function discard(ScheduleSimulation $simulation): void
    {
        DB::transaction(function () use ($simulation) {
            $this->acquireTenantLock($simulation);

            $locked = ScheduleSimulation::whereKey($simulation->getKey())->lockForUpdate()->firstOrFail();
            $this->discardLocked($locked);
            $simulation->setRawAttributes($locked->getAttributes(), true);
        });
    }

    private function discardLocked(ScheduleSimulation $simulation): void
    {
        if (! $simulation->isDraft()) {
            throw new \DomainException(__('Only a draft schedule can be discarded.'));
        }

        $simulation->operations()->delete();
        $simulation->update(['status' => ScheduleSimulation::STATUS_DISCARDED, 'discarded_at' => now()]);
    }

    /**
     * A planner overrides the station an operation runs on — in a draft before
     * applying it, or in the committed plan. The time window is kept; the new
     * station must be free for it and staffed for the step's crew and skills.
     * Committed overrides also move the batch step, through the same
     * pool-dispatch path a supervisor uses by hand.
     *
     * @throws ValidationException
     */
    public function overrideWorkstation(ScheduledOperation $operation, Workstation $station, User $user): ScheduledOperation
    {
        return DB::transaction(function () use ($operation, $station, $user) {
            $this->acquireTenantLock(tenantId: $operation->tenant_id ?? $station->tenant_id);

            $simulation = $operation->schedule_simulation_id !== null
                ? ScheduleSimulation::whereKey($operation->schedule_simulation_id)->lockForUpdate()->first()
                : null;
            if ($operation->schedule_simulation_id !== null && (! $simulation || ! $simulation->isDraft())) {
                throw ValidationException::withMessages(['workstation_id' => __('This schedule is no longer a draft.')]);
            }

            $lockedOperation = ScheduledOperation::with('workOrder')
                ->whereKey($operation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOperation->schedule_simulation_id !== null) {
                $simulation ??= ScheduleSimulation::whereKey($lockedOperation->schedule_simulation_id)->lockForUpdate()->first();
                if (! $simulation || ! $simulation->isDraft()) {
                    throw ValidationException::withMessages(['workstation_id' => __('This schedule is no longer a draft.')]);
                }
            }

            if ($lockedOperation->work_order_id !== null) {
                WorkOrder::whereKey($lockedOperation->work_order_id)->lockForUpdate()->first();
            }

            $lockedStation = Workstation::with('line:id,is_active')->whereKey($station->getKey())->lockForUpdate()->firstOrFail();
            if (! $lockedStation->is_active || ! ($lockedStation->line?->is_active ?? false)) {
                throw ValidationException::withMessages(['workstation_id' => __('The selected workstation is not available.')]);
            }
            if ($lockedOperation->workstation_type_id !== null
                && (int) $lockedStation->workstation_type_id !== (int) $lockedOperation->workstation_type_id) {
                throw ValidationException::withMessages(['workstation_id' => __('The selected workstation is not of the required type for this step.')]);
            }

            if (! $lockedOperation->status->isScheduled()
                || $lockedOperation->planned_start_at === null
                || $lockedOperation->planned_end_at === null) {
                throw ValidationException::withMessages(['workstation_id' => __('Only a scheduled operation can be moved to another workstation.')]);
            }

            if ($this->stationBusy($lockedOperation, $lockedStation)) {
                throw ValidationException::withMessages(['workstation_id' => __('The workstation is already booked in this window.')]);
            }

            // The window was fitted to the old station's shifts and maintenance; the
            // new one must offer the same working time in it, or the operation
            // would run through its maintenance or outside its line's shifts.
            $calendar = ResourceCalendar::forHorizon($lockedOperation->planned_start_at, $lockedOperation->planned_end_at);
            $from = ResourceCalendar::toMinutes($lockedOperation->planned_start_at);
            $to = ResourceCalendar::toMinutes($lockedOperation->planned_end_at);
            $needed = $lockedOperation->line_id
                ? ResourceCalendar::workingMinutesBetween($calendar->windows((int) $lockedOperation->line_id, $lockedOperation->workstation_id), $from, $to)
                : 0;
            $offered = ResourceCalendar::workingMinutesBetween($calendar->windows((int) $lockedStation->line_id, $lockedStation->id), $from, $to);
            if ($offered < $needed) {
                throw ValidationException::withMessages(['workstation_id' => __('The workstation is not available for the whole window (shift or maintenance).')]);
            }

            $respectWorkforce = $simulation === null || (bool) ($simulation->parameters['respect_workforce'] ?? true);
            if ($respectWorkforce) {
                $this->assertStaffingAvailable($lockedOperation, $lockedStation, $from, $to);
            }

            $lockedOperation->update([
                'workstation_id' => $lockedStation->id,
                'line_id' => $lockedStation->line_id,
                'resource_source' => ScheduledOperation::SOURCE_MANUAL,
            ]);

            if ($lockedOperation->schedule_simulation_id === null && $lockedOperation->batch_step_id !== null) {
                $step = BatchStep::find($lockedOperation->batch_step_id);
                if ($step && in_array($step->status, [BatchStep::STATUS_PENDING, BatchStep::STATUS_READY], true)) {
                    try {
                        $this->batches->assignWorkstation($step, $lockedStation->id, $user);
                    } catch (\Exception $e) {
                        throw ValidationException::withMessages(['workstation_id' => $e->getMessage()]);
                    }
                }
            }

            $fresh = $lockedOperation->fresh();
            $operation->setRawAttributes($fresh->getAttributes(), true);

            return $fresh;
        });
    }

    /**
     * Validate that applying the draft neither creates intra-draft resource
     * overlaps nor collides with already-committed operations, manual line
     * placements, or extra-line placements outside the draft.
     *
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, ScheduledOperation>>  $operations
     * @param  \Illuminate\Support\Collection<int, WorkOrder>  $orders
     * @param  list<int>  $orderIds
     */
    private function validateNoApplyConflicts($operations, $orders, array $orderIds): void
    {
        $feasibleOps = $operations->flatten(1)
            ->filter(fn (ScheduledOperation $op) => $op->status->isScheduled()
                && $op->planned_start_at !== null
                && $op->planned_end_at !== null
                && $op->planned_end_at->gt($op->planned_start_at))
            ->values();

        if ($feasibleOps->isEmpty()) {
            return;
        }

        $count = $feasibleOps->count();
        for ($i = 0; $i < $count; $i++) {
            $a = $feasibleOps[$i];
            for ($j = $i + 1; $j < $count; $j++) {
                $b = $feasibleOps[$j];
                if ($a->planned_start_at->gte($b->planned_end_at) || $a->planned_end_at->lte($b->planned_start_at)) {
                    continue;
                }

                $sameStation = $a->workstation_id !== null
                    && $b->workstation_id !== null
                    && (int) $a->workstation_id === (int) $b->workstation_id;
                $lineOverlap = ($a->workstation_id === null || $b->workstation_id === null)
                    && $a->line_id !== null
                    && (int) $a->line_id === (int) $b->line_id;

                if ($sameStation || $lineOverlap) {
                    throw new \DomainException(__('This draft contains overlapping operations on the same resource. Generate it again.'));
                }
            }
        }

        $minStart = $feasibleOps->min('planned_start_at');
        $maxEnd = $feasibleOps->max('planned_end_at');
        $placed = [ScheduledOperationStatus::Scheduled->value, ScheduledOperationStatus::ScheduledLate->value];

        // Lock potentially overlapping external committed operations and external active work orders.
        ScheduledOperation::committed()
            ->when($orderIds !== [], fn ($q) => $q->whereNotIn('work_order_id', $orderIds))
            ->whereIn('status', $placed)
            ->whereNotNull('planned_start_at')
            ->whereNotNull('planned_end_at')
            ->where('planned_start_at', '<', $maxEnd)
            ->where('planned_end_at', '>', $minStart)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        WorkOrder::query()
            ->whereIn('status', WorkOrder::ACTIVE_STATUSES)
            ->when($orderIds !== [], fn ($q) => $q->whereNotIn('id', $orderIds))
            ->whereNotNull('line_id')
            ->whereNotNull('planned_start_at')
            ->whereNotNull('planned_end_at')
            ->where('planned_start_at', '<', $maxEnd)
            ->where('planned_end_at', '>', $minStart)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        foreach ($operations as $workOrderId => $rows) {
            $order = $orders->get($workOrderId);
            $feasible = $rows->every(fn (ScheduledOperation $row) => $row->status->isScheduled());
            if (! $order || ! $feasible) {
                continue;
            }

            if ($this->planner->operationConflictExists($order, $rows, $orderIds)) {
                throw new \DomainException(__('This time slot overlaps another work order on the same line.'));
            }
        }
    }

    /**
     * Ensure the target station's line has enough crew and qualified operators
     * during [$from, $to), accounting for concurrent bookings across its shared
     * operator pool via StaffingCounter and SharedOperatorPool.
     *
     * @throws ValidationException
     */
    private function assertStaffingAvailable(ScheduledOperation $operation, Workstation $station, int $from, int $to): void
    {
        $workforce = app(WorkforceCapacityProvider::class);
        $targetLineId = (int) $station->line_id;
        $needed = max(1, (int) $operation->required_operators);
        $skills = $this->stepSkills($operation->workOrder, (int) $operation->step_number);
        $startCarbon = ResourceCalendar::toCarbon($from);
        $endCarbon = ResourceCalendar::toCarbon($to);

        $availableOnTarget = $workforce->availableOperators($targetLineId, $startCarbon, $endCarbon);
        if ($availableOnTarget === null && ($skills === [] || $workforce->qualifiedOperators($targetLineId, $startCarbon, $endCarbon, $skills) === null)) {
            return;
        }

        $activeLineIds = Line::where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (! in_array($targetLineId, $activeLineIds, true)) {
            $activeLineIds[] = $targetLineId;
        }
        $pool = StaffingCounter::poolFor($workforce, $activeLineIds);
        $group = $pool?->groupOf($targetLineId) ?? [$targetLineId];

        $timeline = $this->buildStaffingTimeline($operation, $group, $startCarbon, $endCarbon);
        $counter = new StaffingCounter($workforce, $timeline, $pool);
        $staffing = $counter->count($targetLineId, $from, $to);

        if ($staffing['tracked'] && ((int) $staffing['available'] - (int) $staffing['needed'] < $needed)) {
            throw ValidationException::withMessages([
                'workstation_id' => __('Not enough operators are available on the target workstation’s line during this window.'),
            ]);
        }

        $present = $pool !== null && $workforce instanceof WorkforceRosterAware
            ? $this->presentByLine($workforce, $group, $startCarbon, $endCarbon)
            : null;

        if ($pool !== null && $pool->isShared($targetLineId) && $present !== null) {
            foreach ($timeline->laborSegments($group, $from, $to) as $segment) {
                $result = $pool->spare($targetLineId, $present, $segment['demand'], $needed);
                if ($result['spare'] < $needed) {
                    throw ValidationException::withMessages([
                        'workstation_id' => __('Shared operators are already booked on another line during this window.'),
                    ]);
                }
            }
        }

        if ($skills !== []) {
            $qualified = $workforce->qualifiedOperators($targetLineId, $startCarbon, $endCarbon, $skills);
            if ($qualified !== null) {
                $inUse = $timeline->laborInUse($targetLineId, $from, $to, $skills);
                if ($qualified - $inUse < $needed) {
                    throw ValidationException::withMessages([
                        'workstation_id' => __('Not enough qualified operators are available on the target workstation’s line during this window.'),
                    ]);
                }

                if ($pool !== null && $workforce instanceof WorkforceRosterAware && $present !== null) {
                    $qualifiedKeys = $workforce->qualifiedOperatorKeys($targetLineId, $startCarbon, $endCarbon, $skills);
                    if ($qualifiedKeys !== null) {
                        foreach ($timeline->laborSegments($group, $from, $to) as $segment) {
                            $result = $pool->spare($targetLineId, $present, $segment['demand'], $needed, $qualifiedKeys);
                            if ($result['spare'] < $needed) {
                                throw ValidationException::withMessages([
                                    'workstation_id' => __('Qualified operators are booked on another line during this window.'),
                                ]);
                            }
                        }
                    }
                }
            }
        }

        if ($pool !== null
            && $workforce instanceof WorkforceRosterAware
            && ($skills !== [] || $timeline->hasSkilledLaborBetween($group, $from, $to))
            && $workforce->qualifiedOperatorKeys($targetLineId, $startCarbon, $endCarbon, []) !== null) {
            $eligible = $skills === []
                ? $workforce->presentOperatorKeys($targetLineId, $startCarbon, $endCarbon)
                : $workforce->qualifiedOperatorKeys($targetLineId, $startCarbon, $endCarbon, $skills);

            if ($eligible !== null) {
                $candidates = [];
                foreach ($timeline->skilledLaborSegments($group, $from, $to) as $segment) {
                    foreach (array_keys($segment['demand']) as $kind) {
                        if (! isset($candidates[$kind])) {
                            [$line, $kindSkills] = Timeline::parseSlotKind((string) $kind);
                            $candidates[$kind] = ($kindSkills === [] ? null : $workforce->qualifiedOperatorKeys($line, $startCarbon, $endCarbon, $kindSkills))
                                ?? $workforce->presentOperatorKeys($line, $startCarbon, $endCarbon)
                                ?? [];
                        }
                    }

                    $result = $pool->matchSlots($candidates, $segment['demand'], $eligible, $needed);
                    if ($result['spare'] < $needed) {
                        throw ValidationException::withMessages([
                            'workstation_id' => $skills !== []
                                ? __('Not enough qualified operators are available across concurrent skilled steps during this window.')
                                : __('Not enough operators are available across concurrent skilled steps during this window.'),
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @param  list<int>  $group
     * @return array<int, list<string>>
     */
    private function presentByLine(WorkforceRosterAware $workforce, array $group, Carbon $from, Carbon $to): array
    {
        $present = [];
        foreach ($group as $lineId) {
            $present[$lineId] = $workforce->presentOperatorKeys($lineId, $from, $to) ?? [];
        }

        return $present;
    }

    /**
     * @param  list<int>  $group
     */
    private function buildStaffingTimeline(ScheduledOperation $operation, array $group, Carbon $start, Carbon $end): Timeline
    {
        $timeline = new Timeline;
        $draftId = $operation->schedule_simulation_id;
        $draftOrders = $draftId === null
            ? collect()
            : ScheduledOperation::where('schedule_simulation_id', $draftId)->distinct()->pluck('work_order_id');
        $placed = [ScheduledOperationStatus::Scheduled->value, ScheduledOperationStatus::ScheduledLate->value];

        ScheduledOperation::with('workOrder')
            ->where('id', '!=', $operation->id)
            ->whereIn('line_id', $group)
            ->whereIn('status', $placed)
            ->whereNotNull('planned_start_at')
            ->whereNotNull('planned_end_at')
            ->where('planned_start_at', '<', $end)
            ->where('planned_end_at', '>', $start)
            ->whereHas('workOrder', fn ($q) => $q->whereIn('status', WorkOrder::ACTIVE_STATUSES))
            ->where(fn ($q) => $draftId === null
                ? $q->whereNull('schedule_simulation_id')
                : $q->where('schedule_simulation_id', $draftId)
                    ->orWhere(fn ($c) => $c->whereNull('schedule_simulation_id')->whereNotIn('work_order_id', $draftOrders)))
            ->get()
            ->each(function (ScheduledOperation $op) use ($timeline) {
                $timeline->bookLabor(
                    (int) $op->line_id,
                    ResourceCalendar::toMinutes($op->planned_start_at),
                    ResourceCalendar::toMinutes($op->planned_end_at),
                    max(1, (int) $op->required_operators),
                    $this->stepSkills($op->workOrder, (int) $op->step_number),
                );
            });

        $withOperations = ScheduledOperation::committed()->whereIn('status', $placed)->distinct()->select('work_order_id');
        $columns = null;

        WorkOrder::whereIn('status', WorkOrder::ACTIVE_STATUSES)
            ->whereIn('line_id', $group)
            ->where('id', '!=', $operation->work_order_id)
            ->whereNotIn('id', $draftOrders)
            ->whereNotIn('id', $withOperations)
            ->whereNotNull('planned_start_at')
            ->whereNotNull('planned_end_at')
            ->where('planned_start_at', '<', $end)
            ->where('planned_end_at', '>', $start)
            ->get()
            ->each(function (WorkOrder $wo) use ($timeline, &$columns) {
                $columns ??= BoardCells::columns(Shift::where('is_active', true)->get());
                foreach ($this->planner->orderMinuteWindows($wo, $columns) as [$wStart, $wEnd]) {
                    $timeline->bookLabor(
                        (int) $wo->line_id,
                        ResourceCalendar::toMinutes($wStart),
                        ResourceCalendar::toMinutes($wEnd),
                        max(1, (int) round($wo->operatorFactor())),
                    );
                }
            });

        WorkOrderPlacement::with('workOrder:id,status,shift_number,process_snapshot')
            ->whereIn('line_id', $group)
            ->where('work_order_id', '!=', $operation->work_order_id)
            ->whereNotIn('work_order_id', $draftOrders)
            ->whereHas('workOrder', fn ($q) => $q->whereIn('status', WorkOrder::ACTIVE_STATUSES))
            ->where('due_date', '<=', $end->copy()->endOfDay())
            ->where(fn ($q) => $q
                ->where(fn ($q2) => $q2->whereNull('end_date')->where('due_date', '>=', $start->copy()->subDay()->startOfDay()))
                ->orWhere('end_date', '>=', $start->copy()->subDay()->toDateString()))
            ->get()
            ->each(function (WorkOrderPlacement $placement) use ($timeline, &$columns, $start, $end) {
                $columns ??= BoardCells::columns(Shift::where('is_active', true)->get());
                foreach ($this->planner->placementWindows($placement, $columns) as [$wStart, $wEnd]) {
                    if ($wStart->lt($end) && $wEnd->gt($start)) {
                        $timeline->bookLabor(
                            (int) $placement->line_id,
                            ResourceCalendar::toMinutes($wStart),
                            ResourceCalendar::toMinutes($wEnd),
                            max(1, (int) round($placement->workOrder?->operatorFactor() ?? 1)),
                        );
                    }
                }
            });

        return $timeline;
    }

    /** @return list<int> */
    private function stepSkills(?WorkOrder $order, int $stepNumber): array
    {
        foreach ($order?->process_snapshot['steps'] ?? [] as $step) {
            if ((int) ($step['step_number'] ?? 0) === $stepNumber) {
                return array_values(array_map('intval', $step['required_skill_ids'] ?? []));
            }
        }

        return [];
    }

    /**
     * Whether the station is taken in the operation's window by anything the
     * scheduler itself works around: other operations of the same plan (the
     * draft, or the committed plan), committed operations of orders outside a
     * draft, the whole-line window of an order planned by hand without
     * operations, and extra-line placements. Orders a draft replans do not count
     * with their old plan.
     */
    private function stationBusy(ScheduledOperation $operation, Workstation $station): bool
    {
        $draftId = $operation->schedule_simulation_id;
        $draftOrders = $draftId === null
            ? collect()
            : ScheduledOperation::where('schedule_simulation_id', $draftId)->distinct()->pluck('work_order_id');
        $placed = [ScheduledOperationStatus::Scheduled->value, ScheduledOperationStatus::ScheduledLate->value];
        $overlaps = fn ($q) => $q->where('planned_start_at', '<', $operation->planned_end_at)
            ->where('planned_end_at', '>', $operation->planned_start_at);

        $operationClash = ScheduledOperation::where('id', '!=', $operation->id)
            ->where(fn ($q) => $q
                ->where('workstation_id', $station->id)
                ->orWhere(fn ($lineOp) => $lineOp->whereNull('workstation_id')->where('line_id', $station->line_id)))
            ->whereIn('status', $placed)
            ->where($overlaps)
            ->whereHas('workOrder', fn ($q) => $q->whereIn('status', WorkOrder::ACTIVE_STATUSES))
            ->where(fn ($q) => $draftId === null
                ? $q->whereNull('schedule_simulation_id')
                : $q->where('schedule_simulation_id', $draftId)
                    ->orWhere(fn ($c) => $c->whereNull('schedule_simulation_id')->whereNotIn('work_order_id', $draftOrders)))
            ->orderBy('id')
            ->lockForUpdate()
            ->first(['id']) !== null;
        if ($operationClash) {
            return true;
        }

        $withOperations = ScheduledOperation::committed()->whereIn('status', $placed)->distinct()->select('work_order_id');

        $lineOrderClash = WorkOrder::whereIn('status', WorkOrder::ACTIVE_STATUSES)
            ->where('line_id', $station->line_id)
            ->where('id', '!=', $operation->work_order_id)
            ->whereNotIn('id', $draftOrders)
            ->whereNotIn('id', $withOperations)
            ->whereNotNull('planned_start_at')
            ->whereNotNull('planned_end_at')
            ->where($overlaps)
            ->orderBy('id')
            ->lockForUpdate()
            ->first(['id']) !== null;
        if ($lineOrderClash) {
            return true;
        }

        $placements = WorkOrderPlacement::with('workOrder:id,status,shift_number')
            ->where('line_id', $station->line_id)
            ->where('work_order_id', '!=', $operation->work_order_id)
            ->whereNotIn('work_order_id', $draftOrders)
            ->whereHas('workOrder', fn ($q) => $q->whereIn('status', WorkOrder::ACTIVE_STATUSES))
            ->where('due_date', '<=', $operation->planned_end_at->copy()->endOfDay())
            ->where(fn ($q) => $q
                ->where(fn ($q2) => $q2->whereNull('end_date')->where('due_date', '>=', $operation->planned_start_at->copy()->subDay()->startOfDay()))
                ->orWhere('end_date', '>=', $operation->planned_start_at->copy()->subDay()->toDateString()))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($placements->isNotEmpty()) {
            $columns = BoardCells::columns(Shift::where('is_active', true)->get());
            foreach ($placements as $placement) {
                foreach ($this->planner->placementWindows($placement, $columns) as [$wStart, $wEnd]) {
                    if ($wStart->lt($operation->planned_end_at) && $wEnd->gt($operation->planned_start_at)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function acquireTenantLock(?ScheduleSimulation $simulation = null, ?int $tenantId = null): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $tenant = app(TenantContext::class);
        $resolved = $tenantId
            ?? ($tenant->isEstablished() ? $tenant->id() : null)
            ?? $simulation?->tenant_id
            ?? auth()->user()?->tenant_id
            ?? 0;

        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['finite-schedule:'.(int) $resolved]);
    }

    /**
     * The order's new minute plan: first operation start to last operation end.
     * An order that has started keeps its start — the model refuses to move a
     * started order's start into the future, and it has already begun anyway.
     *
     * @param  \Illuminate\Support\Collection<int, ScheduledOperation>  $rows
     * @return array<string, mixed>
     */
    private function placementFor(WorkOrder $order, $rows): array
    {
        $start = $rows->min('planned_start_at');
        $end = $rows->max('planned_end_at');

        $started = ! in_array($order->status, [WorkOrder::STATUS_PENDING, WorkOrder::STATUS_ACCEPTED], true)
            || (float) $order->produced_qty > 0
            || $order->batches->contains(fn ($b) => $b->steps->contains(fn ($s) => $s->started_at !== null));

        $input = ['planned_end_at' => $end->toDateTimeString()];
        if (! $started) {
            $input['planned_start_at'] = $start->toDateTimeString();
        } elseif ($order->planned_start_at === null) {
            $firstStart = $order->batches->flatMap->steps->pluck('started_at')->filter()->min();
            $input['planned_start_at'] = Carbon::parse($firstStart ?? now()->subMinute())->toDateTimeString();
        }

        if ($order->line_id === null) {
            $input['line_id'] = $this->mainLine($rows);
        }

        // An order placed on the board by shift carries an end date for that
        // span. The minute plan replaces the span, so its end date follows the
        // plan — a stale one before the new start would be refused outright.
        if ($order->end_date !== null) {
            $input['end_date'] = Carbon::parse($input['planned_end_at'])->toDateString();
        }

        // A zero-length plan (everything left is already done) is no plan.
        $from = $input['planned_start_at'] ?? $order->planned_start_at?->toDateTimeString();
        if ($from !== null && Carbon::parse($input['planned_end_at'])->lte(Carbon::parse($from))) {
            $input['planned_end_at'] = Carbon::parse($from)->addMinute()->toDateTimeString();
        }

        return $input;
    }

    /**
     * The line an order without one is placed on: where most of its scheduled
     * time runs, so a routing that crosses lines lands on its main line rather
     * than on wherever the first step happens to be. Ties go to the earlier line.
     *
     * @param  \Illuminate\Support\Collection<int, ScheduledOperation>  $rows
     */
    private function mainLine($rows): ?int
    {
        $minutes = [];
        foreach ($rows->sortBy('planned_start_at') as $row) {
            if ($row->line_id !== null) {
                $minutes[$row->line_id] = ($minutes[$row->line_id] ?? 0)
                    + $row->planned_start_at->diffInMinutes($row->planned_end_at);
            }
        }
        if ($minutes === []) {
            return null;
        }

        return array_search(max($minutes), $minutes, true);
    }

    /**
     * Give batch steps the stations the scheduler picked from their equipment
     * class, and link committed operations to batch steps created on apply.
     *
     * @param  \Illuminate\Support\Collection<int, ScheduledOperation>  $committed
     * @return list<string>
     */
    private function assignStations(WorkOrder $order, $committed, User $user): array
    {
        $warnings = [];
        $byNumber = $order->batches
            ->reject(fn ($b) => $b->status === \App\Models\Batch::STATUS_CANCELLED)
            ->flatMap->steps
            ->groupBy('step_number');

        foreach ($committed as $operation) {
            $steps = $byNumber->get($operation->step_number, collect());
            $open = $steps->first(fn (BatchStep $s) => in_array($s->status, [BatchStep::STATUS_PENDING, BatchStep::STATUS_READY], true));

            if ($operation->batch_step_id === null && $open) {
                $operation->updateQuietly(['batch_step_id' => $open->id]);
            }

            if ($operation->resource_source !== ScheduledOperation::SOURCE_AUTO || ! $operation->workstation_id) {
                continue;
            }

            foreach ($steps as $step) {
                if (! in_array($step->status, [BatchStep::STATUS_PENDING, BatchStep::STATUS_READY], true)
                    || (int) $step->workstation_id === (int) $operation->workstation_id) {
                    continue;
                }
                try {
                    $this->batches->assignWorkstation($step, (int) $operation->workstation_id, $user);
                } catch (\Exception $e) {
                    $warnings[] = __(':order step :step: :message', [
                        'order' => $order->order_no,
                        'step' => $operation->step_number,
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $warnings;
    }

    /**
     * @param  array<string, mixed>  $operation  a FiniteScheduler result row
     * @return array<string, mixed>
     */
    private function attributes(array $operation): array
    {
        return [
            'work_order_id' => $operation['work_order_id'],
            'batch_step_id' => $operation['batch_step_id'],
            'step_number' => $operation['step_number'],
            'step_name' => $operation['step_name'],
            'sequence' => $operation['sequence'],
            'line_id' => $operation['line_id'],
            'workstation_id' => $operation['workstation_id'],
            'workstation_type_id' => $operation['workstation_type_id'],
            'resource_source' => $operation['resource_source'],
            'planned_start_at' => $operation['planned_start_at'],
            'planned_end_at' => $operation['planned_end_at'],
            'duration_minutes' => $operation['duration_minutes'],
            'setup_minutes' => $operation['setup_minutes'],
            'required_operators' => $operation['required_operators'],
            'status' => $operation['status'],
            'reasons' => $operation['reasons'],
        ];
    }
}
