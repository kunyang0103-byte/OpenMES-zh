<?php

namespace App\Services\Production;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\ProcessTemplate;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use App\Services\Execution\Execution;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\WorkOrderPreparation;
use App\Support\ProductionFlow;
use App\Support\ProductionRules;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The workstation an operator is working at, shared by the Queue and
 * Workstation views so switching between them keeps the selection.
 *
 * Source order: `?workstation=` query param (persisted to the session;
 * `all` or empty clears it), then the session, then — unless the caller opts
 * out with `$fallBackToAccount` — a workstation account's own assigned workstation.
 */
class OperatorWorkstationSelection
{
    private array $graphStations = [];

    /**
     * The line an operator screen works on: `?line=` in the address wins and is
     * kept in the session (only a line the user may work on - an operator's
     * assigned lines, any line for a supervisor or admin), else the session,
     * else a workstation account's own line. Null sends the caller to the line
     * picker. With the address carrying the context, a link to the queue or a
     * station opens on the right line for whoever follows it.
     */
    public function resolveLine(Request $request, bool $allowShiftSupport = false): ?int
    {
        $user = $request->user();
        $raw = $request->query('line');
        if (is_numeric($raw)) {
            $id = (int) $raw;
            $allowed = $this->assignedLine($request, $id);
            $borrowed = ! $allowed && $allowShiftSupport && app(ShiftSupport::class)->allows($user, $id);
            if ($allowed || $borrowed) {
                if ((int) $request->session()->get('selected_line_id') !== $id) {
                    // Another line: the old workstation would not belong to it.
                    $request->session()->forget('selected_workstation_id');
                }
                $request->session()->put('selected_line_id', $id);
                $request->session()->put('selected_shift_support_line_id', $borrowed ? $id : null);

                return $id;
            }
        }

        $id = $request->session()->get('selected_line_id')
            ?? ($user?->account_type === 'workstation' ? $user->workstation?->line_id : null);
        if ($id && (int) $request->session()->get('selected_shift_support_line_id') === (int) $id) {
            if (! $allowShiftSupport) {
                return null;
            }
            if (! app(ShiftSupport::class)->allows($user, (int) $id)) {
                $request->session()->forget(['selected_line_id', 'selected_workstation_id', 'selected_shift_support_line_id']);
                $request->session()->flash('warning', '本班临时支援已结束或已被撤销。');

                return null;
            }
        } elseif ($id && ! $this->assignedLine($request, (int) $id)) {
            $request->session()->forget(['selected_line_id', 'selected_workstation_id', 'selected_shift_support_line_id']);

            return null;
        }
        if ($id) {
            $request->session()->put('selected_line_id', $id);
        }

        return $id ? (int) $id : null;
    }

    /**
     * The bench this session works at, without reading the address: the one
     * picked earlier, else a workstation account's own bench. Null means the
     * whole line (an operator account's assigned bench is not a choice made).
     */
    public function storedWorkstationId(Request $request, bool $fallBackToAccount = true): ?int
    {
        $user = $request->user();
        $id = $request->session()->get('selected_workstation_id')
            ?? ($fallBackToAccount && $user?->account_type === 'workstation' ? $user->workstation_id : null);

        return $id ? (int) $id : null;
    }

    /**
     * May the operator work on this order from where they are? It runs on their
     * selected line, or - with workstation routing on - its routing passes
     * through the workstation they work at, which may sit on another line (a
     * shared packing bench, an insulation shop feeding the winding line). The
     * queue lists such routed orders, so their screens must open them too.
     */
    public function servesWorkOrder(Request $request, WorkOrder $workOrder): bool
    {
        if ($workOrder->tenant_id !== $request->user()?->tenant_id) {
            return false;
        }
        if ($this->onSelectedLine($request, $workOrder)) {
            return true;
        }

        $stationId = $this->routedStationId($request);
        if ($stationId === null) {
            return false;
        }

        $workOrder->loadMissing('batches.steps');

        return collect($workOrder->process_snapshot['steps'] ?? [])
            ->contains(fn ($step) => (int) ($step['workstation_id'] ?? 0) === $stationId)
            || $workOrder->batches->contains(
                fn (Batch $batch) => $batch->steps->contains(fn (BatchStep $step) => (int) $step->workstation_id === $stationId)
            );
    }

    /**
     * May the operator act on this step? Its order runs on their selected line,
     * or - with routing on - the step itself is assigned to their workstation.
     * A bench on another line reaches only its own steps of a routed order.
     */
    public function servesStep(Request $request, BatchStep $step): bool
    {
        $step->loadMissing('batch.workOrder');
        $workOrder = $step->batch?->workOrder;
        if (! $workOrder || $workOrder->tenant_id !== $request->user()?->tenant_id) {
            return false;
        }
        if ($this->onSelectedLine($request, $workOrder)) {
            return true;
        }

        $stationId = $this->routedStationId($request);

        return $stationId !== null && (int) $step->workstation_id === $stationId;
    }

    /**
     * The line whose live nudges this order's page follows: the selected line
     * when the order runs on it, else the line of the workstation it is routed
     * through - which may differ from the selected one. OperatorLineBroadcaster
     * nudges both, and the operator may join either channel.
     */
    public function syncLineId(Request $request, WorkOrder $workOrder): ?int
    {
        if (! $this->onSelectedLine($request, $workOrder) && ($stationId = $this->routedStationId($request))) {
            $lineId = Workstation::whereKey($stationId)->value('line_id');
        }

        return (int) ($lineId ?? $workOrder->line_id) ?: null;
    }

    private function assignedLine(Request $request, int $lineId): bool
    {
        $actor = $request->user();
        if (! $actor) {
            return false;
        }

        if ($actor->isWorkstationAccount()) {
            return $actor->workstation()->where('line_id', $lineId)
                ->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->exists();
        }

        return $actor->hasAnyRole(['Admin', 'Supervisor'])
            ? Line::where('tenant_id', $actor->tenant_id)->whereKey($lineId)->exists()
            : $actor->lines()->where('lines.tenant_id', $actor->tenant_id)->whereKey($lineId)->exists();
    }

    private function onSelectedLine(Request $request, WorkOrder $workOrder): bool
    {
        $user = $request->user();
        $lineId = $request->session()->get('selected_line_id')
            ?? ($user?->account_type === 'workstation' ? $user->workstation?->line_id : null);
        if ($lineId && (int) $request->session()->get('selected_shift_support_line_id') === (int) $lineId) {
            return false;
        }

        return $lineId && (int) $workOrder->line_id === (int) $lineId && $this->assignedLine($request, (int) $lineId);
    }

    /**
     * The workstation that may reach past the selected line, with routing on:
     * the bench this session works at, when the operator may work there - a
     * workstation account's own bench, or one on a line they are assigned to
     * (any bench for Admins and Supervisors). Picking some other line's bench
     * in the station picker therefore never opens that line's orders. An
     * operator with an assigned bench reaches across lines only from that one,
     * the same limit BatchService::guardWorkstationRouting() puts on the work.
     */
    private function routedStationId(Request $request): ?int
    {
        if (! ProductionRules::workstationRoutingEnabled()) {
            return null;
        }

        $user = $request->user();
        $stationId = $this->storedWorkstationId($request);
        if (! $user || ! $stationId) {
            return null;
        }
        if (! Workstation::whereKey($stationId)->whereHas('line', fn ($q) => $q->where('tenant_id', $user->tenant_id))->exists()) {
            return null;
        }
        if ($user->account_type === 'workstation') {
            return (int) $user->workstation_id === $stationId ? $stationId : null;
        }
        if ($user->hasRole('Admin') || $user->hasRole('Supervisor')) {
            return $stationId;
        }
        if ($user->workstation_id && (int) $user->workstation_id !== $stationId) {
            return null;
        }

        $stationLine = Workstation::whereKey($stationId)->value('line_id');

        return $stationLine && $user->lines()->where('lines.id', $stationLine)->exists() ? $stationId : null;
    }

    public function resolve(Request $request, int $lineId, bool $allowOtherLines = false, bool $fallBackToAccount = true): ?Workstation
    {
        if ($request->has('workstation')) {
            $raw = $request->query('workstation');
            $id = is_numeric($raw) ? (int) $raw : null;
            $request->session()->put('selected_workstation_id', $id);
        } else {
            $id = $this->storedWorkstationId($request, $fallBackToAccount);
        }

        if (! $id) {
            return null;
        }

        // A workstation may belong to another line when routing spans lines.
        $station = Workstation::whereKey($id)
            ->whereHas('line', fn ($line) => $line->where('tenant_id', $request->user()->tenant_id))
            ->when($request->user()->isWorkstationAccount(), fn ($q) => $q->whereKey($request->user()->workstation_id))
            ->when(! $allowOtherLines, fn ($q) => $q->where('line_id', $lineId))
            ->first();
        if ($station && (int) $station->line_id !== $lineId && ! $this->assignedLine($request, $station->line_id)) {
            $request->session()->forget('selected_workstation_id');

            return null;
        }

        return $station;
    }

    /**
     * Work orders with at least one batch whose current step runs on the workstation.
     * With $includeNotStarted, also the orders {@see notStartedAt()} returns,
     * keeping the input order.
     *
     * @param  Collection<int, WorkOrder>  $workOrders
     * @return Collection<int, WorkOrder>
     */
    public function workOrdersAt(Collection $workOrders, Workstation $workstation, bool $includeNotStarted = false): Collection
    {
        $workOrders->loadMissing('batches.steps');

        return $workOrders->filter(fn (WorkOrder $wo) => $this->hasBatchAt($wo, $workstation)
            || ($includeNotStarted && $this->isNotStartedAt($wo, $workstation))
        )->values();
    }

    /**
     * Active orders without a live batch whose routing starts at the workstation,
     * so the operator there can start them.
     *
     * @param  Collection<int, WorkOrder>  $workOrders
     * @return Collection<int, WorkOrder>
     */
    public function notStartedAt(Collection $workOrders, Workstation $workstation): Collection
    {
        $workOrders->loadMissing('batches.steps');

        return $workOrders->filter(fn (WorkOrder $wo) => $this->isNotStartedAt($wo, $workstation))->values();
    }

    private function liveBatches(WorkOrder $wo): Collection
    {
        return $wo->batches->where('status', '!=', Batch::STATUS_CANCELLED);
    }

    private function hasBatchAt(WorkOrder $wo, Workstation $workstation): bool
    {
        if (($stations = $this->serializedStations($wo)) !== null) {
            return in_array($workstation->id, $stations['active'], true);
        }
        $transfer = ProductionFlow::isTransfer();

        foreach ($this->liveBatches($wo) as $batch) {
            // Transfer flow: several stations work on the same batch at once, so
            // the order is "at" every station with a step running or holding
            // pieces (READY means some have arrived), not only the current one.
            if ($transfer) {
                $here = $batch->steps->first(fn ($step) => (int) $step->workstation_id === (int) $workstation->id
                    && in_array($step->status, [BatchStep::STATUS_READY, BatchStep::STATUS_IN_PROGRESS], true));
                if ($here) {
                    return true;
                }

                continue;
            }

            $currentStep = $batch->currentStep();
            if ($currentStep && (int) $currentStep->workstation_id === (int) $workstation->id) {
                return true;
            }
        }

        return false;
    }

    private function isNotStartedAt(WorkOrder $wo, Workstation $workstation): bool
    {
        if (($stations = $this->serializedStations($wo)) !== null) {
            return in_array($workstation->id, $stations['launch'], true);
        }

        return $this->liveBatches($wo)->isEmpty()
            && in_array($wo->status, WorkOrder::ACTIVE_STATUSES, true)
            && $this->routingStartsAt($wo, $workstation);
    }

    private function serializedStations(WorkOrder $order): ?array
    {
        if (! $order->execution_release_id) {
            return null;
        }
        if (array_key_exists($order->id, $this->graphStations)) {
            return $this->graphStations[$order->id];
        }
        $plan = Execution::plan($order->execution_release_id);
        if (! Execution::hasGraph($plan)) {
            return $this->graphStations[$order->id] = null;
        }
        $active = [];
        $launch = [];
        $hasCards = false;
        $query = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.work_order_id', $order->id)->whereNotIn('u.status', ['shipped', 'scrapped', 'consumed'])
            ->select(['c.id', 'c.release_id', 'c.ordinal', 'c.cycle', 'c.operation_cycles']);
        foreach ($query->lazyById(500, 'c.ordinal', 'ordinal')->chunk(500) as $chunk) {
            $hasCards = true;
            $cards = $chunk->collect();
            $releases = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())->pluck('plan', 'id')
                ->map(fn ($raw) => json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
            $finished = DB::table('execution_passes')->whereIn('card_id', $cards->pluck('id'))
                ->whereNotNull('finished_at')->whereNull('invalidated_at')->get(['card_id', 'step_no'])->groupBy('card_id');
            $claims = DB::table('execution_station_claims')->whereIn('card_id', $cards->pluck('id'))->whereNull('released_at')
                ->get(['card_id', 'step_no', 'cycle', 'workstation_id'])->groupBy('card_id');
            foreach ($cards as $card) {
                $locked = $releases[$card->release_id];
                foreach (Execution::readyAfter($locked, $finished->get($card->id, collect())->pluck('step_no')->all()) as $step) {
                    $claim = $claims->get($card->id, collect())->first(fn ($row) => $row->step_no === $step['number']
                        && $row->cycle === Execution::stepCycle($card, $step['number']));
                    foreach ($claim ? [(int) $claim->workstation_id] : StationAssignments::stationIds($step) as $id) {
                        $active[$id] = $id;
                    }
                }
            }
        }
        if (! $hasCards && $this->liveBatches($order)->isEmpty() && in_array($order->status, WorkOrder::ACTIVE_STATUSES, true)) {
            $preparation = collect(app(WorkOrderPreparation::class)->forTraveler($order->execution_release_id, $plan))->firstWhere('current', true);
            $launch = StationAssignments::stationIds($preparation['step'] ?? UnitLabelService::labelStep($plan) ?? $plan['steps'][0]);
        }

        return $this->graphStations[$order->id] = ['active' => array_values($active), 'launch' => $launch];
    }

    /**
     * Whether the first step of the order's process snapshot runs on the
     * workstation. When the first step is a variant group, any of its
     * alternatives counts — the operator picks one on start.
     */
    private function routingStartsAt(WorkOrder $wo, Workstation $workstation): bool
    {
        $steps = collect($wo->process_snapshot['steps'] ?? [])->sortBy('step_number')->values();
        $first = $steps->first();
        if (! $first) {
            return false;
        }

        $group = $first['variant_group'] ?? null;
        $firstSteps = $group === null
            ? collect([$first])
            : $steps->where('variant_group', $group);

        return $firstSteps->contains(fn ($s) => (int) ($s['workstation_id'] ?? 0) === (int) $workstation->id);
    }

    public static function mayViewTemplate(User $user, ProcessTemplate $template): bool
    {
        if ($user->isWorkstationAccount() || $template->tenant_id !== $user->tenant_id
            || ! $template->productType()->where('tenant_id', $user->tenant_id)->exists()) {
            return false;
        }

        return $user->hasAnyRole(['Admin', 'Supervisor']) || $user->can('manage process templates')
            || ! $template->productType->lines()->exists()
            || $template->productType->lines()->whereIn('lines.id', TenantScope::linesFor($user->tenant_id, $user)->select('id'))->exists()
            || WorkOrder::forUser($user)->where('tenant_id', $user->tenant_id)
                ->where('product_type_id', $template->product_type_id)->where('process_snapshot->template_id', $template->id)->exists();
    }
}
