<?php

namespace App\Services\Execution;

use App\Models\Batch;
use App\Models\ExecutionShiftStaffing;
use App\Models\Issue;
use App\Models\Line;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderOutputEntry;
use App\Scopes\TenantScope;
use App\Support\ShiftWindow;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductionShiftReport
{
    public function __construct(private ProductionTimeService $time) {}

    /** @return Collection<string, int|float> */
    public function dailyOutput(User $actor, ?int $lineId, Carbon $from, Carbon $through): Collection
    {
        $orders = $this->ordersForActor($actor, $lineId);
        $shifts = Shift::forActiveTenantLines($actor->tenant_id);
        $schedules = [];
        $businessDate = function (?int $lineId, string|Carbon $at, ?string $snapshot = null) use ($shifts, &$schedules): string {
            $schedule = $schedules[$lineId ?? 0] ??= Shift::runningOn($lineId,
                $lineId === null ? $shifts->filter(fn (Shift $shift) => $shift->lineIds() === null) : $shifts);

            return $this->completionSnapshot($snapshot, $at, $schedule)['business_date'];
        };
        $days = collect();
        foreach ($this->serialCompletions($orders)->whereBetween('c.completed_at', [$from, $through])->cursor() as $card) {
            $day = $businessDate($card->line_id, $card->completed_at, $card->completion_shift);
            $days[$day] = $days->get($day, 0) + 1;
        }

        $ledger = WorkOrderOutputEntry::query()->where('tenant_id', $actor->tenant_id)->whereIn('work_order_id',
            $this->ordersForActor($actor, null)->whereNull('execution_release_id')->select('work_orders.id'));
        foreach ((clone $ledger)->when($lineId !== null, fn (Builder $query) => $query->where('line_id', $lineId))
            ->whereBetween('recorded_at', [$from, $through])->select('recorded_at', 'line_id', 'delta')->cursor() as $entry) {
            $day = $businessDate($entry->line_id, $entry->recorded_at);
            $days[$day] = $days->get($day, 0) + (float) $entry->delta;
        }

        // Entries cover transfer flow before batch closure as well as batch-close output.
        // A historical batch is the fallback only when the order has no ledger history.
        $batchOrders = $orders->whereNull('execution_release_id')->select('work_orders.id', 'work_orders.line_id');
        foreach (Batch::query()->joinSub($batchOrders, 'o', 'o.id', '=', 'batches.work_order_id')
            ->whereNotExists($ledger->select('id')->whereColumn('work_order_id', 'batches.work_order_id')->toBase())
            ->where('batches.status', Batch::STATUS_DONE)->where('batches.produced_qty', '>', 0)
            ->whereBetween('batches.completed_at', [$from, $through])
            ->select('batches.completed_at', 'batches.produced_qty', 'o.line_id')->cursor() as $batch) {
            $day = $businessDate($batch->line_id, $batch->completed_at);
            $days[$day] = $days->get($day, 0) + (float) $batch->produced_qty;
        }

        return $days->filter(fn ($quantity, string $date) => $date >= $from->toDateString())->sortKeys();
    }

    public function forDate(Line $line, User $actor, Carbon $date): array
    {
        return $this->report($line, $date, $this->ordersForLine($line)->where('tenant_id', $actor->tenant_id)->forUser($actor));
    }

    /** Tenant-wide read for an already scoped wallboard line. */
    public function forWallboard(Line $line, Carbon $date): array
    {
        return $this->report($line, $date, $this->ordersForLine($line), includeCardIds: true);
    }

    private function ordersForLine(Line $line): Builder
    {
        return WorkOrder::withoutGlobalScope(TenantScope::class)->where('tenant_id', $line->tenant_id)
            ->where('line_id', $line->id)->whereNotNull('execution_release_id')->select('work_orders.id');
    }

    private function report(Line $line, Carbon $date, Builder $orders, bool $includeCardIds = false): array
    {
        $date = $date->copy()->startOfDay();
        $day = $date->toDateString();
        $schedule = Shift::runningOn($line->id, Shift::forActiveTenantLines($line->tenant_id));
        $cards = DB::table('execution_cards as c')->join('serial_units as unit', 'unit.id', '=', 'c.serial_unit_id')
            ->where('unit.tenant_id', $line->tenant_id)->whereIn('c.work_order_id', clone $orders);
        $passes = DB::table('execution_passes as p')->whereIn('p.card_id', (clone $cards)->select('c.id'));
        $rows = DB::table('execution_time_segments as s')->join('execution_time_runs as r', 'r.id', '=', 's.run_id')
            ->join('execution_passes as p', 'p.id', '=', 'r.pass_id')->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->join('work_orders as o', 'o.id', '=', 'c.work_order_id')
            ->join('workstations as w', 'w.id', '=', 'r.workstation_id')->leftJoin('users as a', 'a.id', '=', 's.user_id')
            ->whereIn('p.id', (clone $passes)->select('p.id'))->where('s.business_date', $day)->whereNull('s.superseded_at')
            ->when($includeCardIds, fn ($query) => $query->where('w.line_id', $line->id)->where('w.is_active', true)->whereNull('w.deleted_at'))
            ->orderBy('s.started_at')->orderBy('s.id')->get([
                's.id', 's.user_id', 'a.name as person', 'r.workstation_id', 'w.code as station_code', 'w.name as station',
                's.started_at', 's.ended_at', 's.shift_started_at', 's.shift_ends_at', 's.shift_name', 's.source', 's.end_reason',
                'o.order_no', 'u.serial_no', 'u.psn', 'p.id as pass_id', 'p.step_no', 'p.cycle',
            ]);

        $shifts = [];
        foreach ($rows->groupBy('shift_started_at') as $start => $segments) {
            $first = $segments->first();
            $shifts[$start] = [
                'name' => $first->shift_name, 'start' => $start, 'end' => $first->shift_ends_at,
                'completed_steps' => 0, 'completed_units' => 0, 'pending' => $segments->whereNull('ended_at')->count(),
                'workers' => $this->totals($segments->whereNotNull('user_id'), 'user_id', 'person'),
                'equipment' => $this->totals($segments->whereNull('user_id'), 'workstation_id', 'station'),
                'segments' => $segments->map(fn ($row) => [
                    ...((array) $row), 'pass_id' => (int) $row->pass_id,
                    'state' => $row->ended_at ? 'closed' : (Carbon::parse($row->shift_ends_at)->lte(now()) ? 'missing_end' : 'active'),
                ])->values(),
            ];
        }

        $dateLimit = $date->copy()->addDays(2)->startOfDay();
        $finished = (clone $passes)->where('p.finished_at', '>=', $date)->where('p.finished_at', '<', $dateLimit)
            ->get(['p.finished_at', 'p.completion_shift']);
        foreach ($finished as $pass) {
            $snapshot = $this->completionSnapshot($pass->completion_shift, $pass->finished_at, $schedule);
            if ($snapshot['business_date'] === $day) {
                $key = $this->includeWindow($shifts, $snapshot);
                $shifts[$key]['completed_steps']++;
            }
        }
        $goodCards = $includeCardIds ? WorkOrderPlanService::completedCards()
            ->whereIn('c.work_order_id', clone $orders)->where('u.tenant_id', $line->tenant_id)
            ->where('c.completed_at', '>=', $date)->where('c.completed_at', '<', $dateLimit)
            ->pluck('c.id')->flip() : collect();
        $completions = $this->withCompletionShift((clone $cards)->select('c.id', 'c.completed_at'))
            ->where('c.completed_at', '>=', $date)->where('c.completed_at', '<', $dateLimit);
        foreach ($completions->cursor() as $card) {
            $snapshot = $this->completionSnapshot($card->completion_shift, $card->completed_at, $schedule);
            if ($snapshot['business_date'] === $day) {
                $key = $this->includeWindow($shifts, $snapshot);
                // The production-time report counts all completed work. The wallboard uses good card IDs.
                $shifts[$key]['completed_units']++;
                if ($goodCards->has($card->id)) {
                    $shifts[$key]['completed_card_ids'][] = $card->id;
                }
            }
        }
        ksort($shifts);
        $multipliers = ExecutionShiftStaffing::withoutGlobalScope(TenantScope::class)
            ->where(['tenant_id' => $line->tenant_id, 'line_id' => $line->id, 'business_date' => $day])
            ->pluck('crew_multiplier', 'shift_name');
        foreach ($shifts as &$shift) {
            $seconds = collect($shift['workers'])->sum('seconds');
            $shift['crew_multiplier'] = (float) ($multipliers[$shift['name']] ?? 1);
            $shift['recorded_man_seconds'] = $seconds;
            $shift['crew_adjusted_man_seconds'] = $seconds * $shift['crew_multiplier'];
            $shift['recorded_man_hours'] = round($seconds / 3600, 2);
            $shift['crew_adjusted_man_hours'] = round($shift['crew_adjusted_man_seconds'] / 3600, 2);
        }
        unset($shift);
        $end = $shifts ? Carbon::parse(max(array_column($shifts, 'end'))) : $date->copy()->endOfDay();
        $start = $shifts ? Carbon::parse(array_key_first($shifts)) : $date;
        $issues = Issue::query()->whereIn('work_order_id', clone $orders)->where('reported_at', '<', $end)
            ->where(fn ($query) => $query->whereNull('resolved_at')->orWhere('resolved_at', '>', $start))
            ->with('workOrder:id,order_no')->latest('reported_at')->get()->map(fn ($issue) => [
                'id' => $issue->id, 'order' => $issue->workOrder?->order_no, 'reason' => $issue->title, 'state' => $issue->status,
                'started_at' => $issue->reported_at?->toDateTimeString(), 'ended_at' => $issue->resolved_at?->toDateTimeString(),
            ]);
        $holds = self::holdsForTenant($line->tenant_id)->whereIn('w.id', clone $orders)
            ->where('h.created_at', '<', $end)->where(fn ($query) => $query->whereNull('h.cleared_at')->orWhere('h.cleared_at', '>', $start))
            ->latest('h.created_at')->get(['h.id', 'w.order_no as order', 'h.reason', 'h.kind as state', 'h.created_at as started_at', 'h.cleared_at as ended_at']);

        return ['shifts' => array_values($shifts), 'issues' => $issues, 'holds' => $holds];
    }

    private function ordersForActor(User $actor, ?int $lineId): Builder
    {
        return WorkOrder::query()->where('work_orders.tenant_id', $actor->tenant_id)->forUser($actor)
            ->when($lineId !== null, fn (Builder $query) => $query->where('work_orders.line_id', $lineId));
    }

    private function serialCompletions(Builder $orders): QueryBuilder
    {
        $serialOrders = (clone $orders)->whereNotNull('execution_release_id')->select('work_orders.id', 'work_orders.line_id');

        return $this->withCompletionShift(WorkOrderPlanService::completedCards()
            ->joinSub($serialOrders, 'o', 'o.id', '=', 'c.work_order_id')->select('c.completed_at', 'o.line_id'));
    }

    private function withCompletionShift(QueryBuilder $cards): QueryBuilder
    {
        return $cards->addSelect(['completion_shift' => DB::table('execution_passes as p')->select('p.completion_shift')
            ->whereColumn('p.card_id', 'c.id')->whereColumn('p.finished_at', 'c.completed_at')->whereNull('p.invalidated_at')
            ->orderByDesc('p.step_no')->orderByDesc('p.id')->limit(1)]);
    }

    private function completionSnapshot(?string $snapshot, string|Carbon $completedAt, Collection $schedule): array
    {
        if ($snapshot !== null) {
            return json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        }

        $at = Carbon::parse($completedAt);

        return $this->time->shiftSnapshot(ShiftWindow::atFromSchedule($schedule, $at) ?? ShiftWindow::fallbackAround($at));
    }

    public static function holdsForTenant(?int $tenantId): QueryBuilder
    {
        return DB::table('execution_holds as h')->join('batches as b', 'b.id', '=', 'h.batch_id')
            ->join('work_orders as w', 'w.id', '=', 'b.work_order_id')
            ->where('w.tenant_id', $tenantId)->whereNull('b.deleted_at')->whereNull('w.deleted_at')
            ->where(fn (QueryBuilder $holds) => $holds->whereNull('h.card_id')->orWhereExists(
                fn (QueryBuilder $cards) => $cards->from('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                    ->whereColumn('c.id', 'h.card_id')->whereColumn('c.batch_id', 'b.id')->whereColumn('c.work_order_id', 'w.id')
                    ->whereColumn('u.batch_id', 'b.id')->whereColumn('u.work_order_id', 'w.id')->where('u.tenant_id', $tenantId)
            ));
    }

    private function includeWindow(array &$shifts, array $snapshot): string
    {
        $start = $snapshot['start'];
        $shifts[$start] ??= ['name' => $snapshot['name'], 'start' => $start, 'end' => $snapshot['end'], 'completed_steps' => 0,
            'completed_units' => 0, 'pending' => 0, 'workers' => [], 'equipment' => [], 'segments' => []];

        return $start;
    }

    private function totals(Collection $segments, string $key, string $label): Collection
    {
        return $segments->groupBy($key)->map(function (Collection $rows, $id) use ($label) {
            $seconds = 0;
            $cursor = 0;
            foreach ($rows->whereNotNull('ended_at') as $row) {
                $from = Carbon::parse($row->started_at)->timestamp;
                $until = Carbon::parse($row->ended_at)->min(Carbon::parse($row->shift_ends_at))->timestamp;
                $seconds += max(0, $until - max($from, $cursor));
                $cursor = max($until, $cursor);
            }

            return ['id' => (int) $id, 'label' => $rows->first()->$label, 'seconds' => $seconds];
        })->values();
    }
}
