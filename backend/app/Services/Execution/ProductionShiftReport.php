<?php

namespace App\Services\Execution;

use App\Models\ExecutionShiftStaffing;
use App\Models\Issue;
use App\Models\Line;
use App\Models\User;
use App\Models\WorkOrder;
use App\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductionShiftReport
{
    public function __construct(private ProductionTimeService $time) {}

    public function forDate(Line $line, User $actor, Carbon $date): array
    {
        return $this->report($line, $date, $this->orders($line)->where('tenant_id', $actor->tenant_id)->forUser($actor));
    }

    /** Tenant-wide read for an already scoped wallboard line. */
    public function forWallboard(Line $line, Carbon $date): array
    {
        return $this->report($line, $date, $this->orders($line), includeCardIds: true);
    }

    private function orders(Line $line): Builder
    {
        return WorkOrder::withoutGlobalScope(TenantScope::class)->where('tenant_id', $line->tenant_id)
            ->where('line_id', $line->id)->whereNotNull('execution_release_id')->select('work_orders.id');
    }

    private function report(Line $line, Carbon $date, Builder $orders, bool $includeCardIds = false): array
    {
        $date = $date->copy()->startOfDay();
        $day = $date->toDateString();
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
                'o.order_no', 'u.serial_no', 'u.psn', 'p.step_no', 'p.cycle',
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
                    ...((array) $row), 'state' => $row->ended_at ? 'closed' : (Carbon::parse($row->shift_ends_at)->lte(now()) ? 'missing_end' : 'active'),
                ])->values(),
            ];
        }

        $dateLimit = $date->copy()->addDays(2)->startOfDay();
        $goodCards = $includeCardIds ? WorkOrderPlanService::goodCompletionCards()
            ->whereIn('c.work_order_id', clone $orders)->where('u.tenant_id', $line->tenant_id)
            ->where('c.completed_at', '>=', $date)->where('c.completed_at', '<', $dateLimit)
            ->pluck('c.id')->flip() : collect();
        $countedUnits = [];
        $finished = (clone $passes)->join('execution_cards as card', 'card.id', '=', 'p.card_id')
            ->where('p.finished_at', '>=', $date)->where('p.finished_at', '<', $dateLimit)->orderByDesc('p.step_no')
            ->get(['p.finished_at', 'p.invalidated_at', 'p.completion_shift', 'card.id as card_id', 'card.completed_at']);
        foreach ($finished as $pass) {
            $snapshot = $pass->completion_shift ? json_decode($pass->completion_shift, true, 512, JSON_THROW_ON_ERROR)
                : $this->time->shiftSnapshot($this->time->window($line->id, Carbon::parse($pass->finished_at)));
            $countsUnit = ! $pass->invalidated_at && $pass->finished_at === $pass->completed_at && ! isset($countedUnits[$pass->card_id]);
            if ($countsUnit) {
                $countedUnits[$pass->card_id] = true;
            }
            if ($snapshot['business_date'] === $day) {
                $key = $this->includeWindow($shifts, $snapshot);
                $shifts[$key]['completed_steps']++;
                $shifts[$key]['completed_units'] += (int) $countsUnit;
                if ($countsUnit && $goodCards->has($pass->card_id)) {
                    $shifts[$key]['completed_card_ids'][] = $pass->card_id;
                }
            }
        }
        $otherCompletions = (clone $cards)->where('c.completed_at', '>=', $date)->where('c.completed_at', '<', $dateLimit)
            ->pluck('c.completed_at', 'c.id');
        foreach ($otherCompletions->except(array_keys($countedUnits)) as $cardId => $at) {
            $snapshot = $this->time->shiftSnapshot($this->time->window($line->id, Carbon::parse($at)));
            if ($snapshot['business_date'] === $day) {
                $key = $this->includeWindow($shifts, $snapshot);
                $shifts[$key]['completed_units']++;
                if ($goodCards->has($cardId)) {
                    $shifts[$key]['completed_card_ids'][] = $cardId;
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
