<?php

namespace App\Services\Execution;

use App\Models\ExecutionShiftStaffing;
use App\Models\ExecutionUnitShortage;
use App\Models\Issue;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use App\Support\ShiftWindow;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WallboardService
{
    private const ALIASES = [
        'template' => ['template', "\u{6A21}\u{677F}"],
        'version' => ['version', "\u{7248}\u{672C}"],
        'template_name' => ['template_name', "\u{6A21}\u{677F}\u{540D}\u{79F0}"],
        'business_date' => ['business_date', 'business date', 'date', "\u{65E5}\u{671F}", "\u{751F}\u{4EA7}\u{65E5}\u{671F}"],
        'shift_name' => ['shift', 'shift_name', "\u{73ED}\u{6B21}"],
        'shift_code' => ['shift_code', 'shift code', "\u{73ED}\u{6B21}\u{7F16}\u{7801}"],
        'lines' => ['lines', "\u{4EA7}\u{7EBF}\u{5217}\u{8868}"],
        'rows' => ['rows', "\u{884C}"],
        'line_code' => ['line_code', 'line code', 'line', "\u{4EA7}\u{7EBF}\u{7F16}\u{7801}", "\u{4EA7}\u{7EBF}"],
        'planned_headcount' => ['planned_headcount', "\u{5E94}\u{5230}\u{4EBA}\u{6570}", "\u{8BA1}\u{5212}\u{4EBA}\u{6570}"],
        'actual_headcount' => ['actual_headcount', 'headcount', "\u{5B9E}\u{5230}\u{4EBA}\u{6570}", "\u{51FA}\u{52E4}\u{4EBA}\u{6570}", "\u{73ED}\u{7EC4}\u{4EBA}\u{6570}"],
        'crew_multiplier' => ['crew_multiplier', 'crew multiplier', 'multiplier', "\u{5B9A}\u{5C97}\u{4EBA}\u{6570}", "\u{5DE5}\u{65F6}\u{7CFB}\u{6570}", "\u{73ED}\u{7EC4}\u{7CFB}\u{6570}"],
        'target_output' => ['target_output', 'target', "\u{8BA1}\u{5212}\u{4EA7}\u{91CF}", "\u{76EE}\u{6807}\u{4EA7}\u{91CF}"],
        'notes' => ['notes', 'remark', "\u{5907}\u{6CE8}"],
    ];

    private const STAFFING_RULES = [
        'planned_headcount' => 'required|integer|min:0|max:2147483647',
        'actual_headcount' => 'required|integer|min:0|max:2147483647',
        'crew_multiplier' => 'required|numeric|decimal:0,3|between:0.001,100',
        'target_output' => 'nullable|integer|min:0|max:2147483647',
        'notes' => 'nullable|string',
    ];

    private const HEADER_FIELDS = ['template', 'version', 'template_name', 'business_date', 'shift_name', 'shift_code', 'rows', 'lines'];

    private const OCCURRENCE_RULES = [
        'business_date' => 'required|date_format:Y-m-d',
        'shift_name' => 'nullable|string|max:64',
        'shift_code' => 'nullable|string|max:50',
    ];

    public function __construct(private ProductionTimeService $time) {}

    public function snapshot(?int $tenantId, ?string $businessDate = null, ?string $shiftName = null, ?int $lineId = null, array $lineShifts = []): array
    {
        $day = Carbon::parse($businessDate ?? today()->toDateString(), config('app.timezone'))->startOfDay();
        $lines = $this->lines($tenantId)->get();
        $staffing = $this->staffing($tenantId)->where('business_date', $day->toDateString())
            ->whereIntegerInRaw('line_id', $lines->modelKeys())->get()->groupBy('line_id');
        $stations = Workstation::active()->whereIntegerInRaw('line_id', $lines->modelKeys())->get(['id', 'line_id'])->groupBy('line_id');
        $lineIds = $lines->modelKeys();
        $schedule = Shift::forActiveTenantLines($tenantId);
        $schedules = $lines->mapWithKeys(fn ($line) => [$line->id => Shift::runningOn($line->id, $schedule)]);
        $inPeriod = function (int $id, Carbon $at, ?string $saved = null) use ($day, $schedules, $shiftName, $lineShifts): bool {
            $snapshot = $saved !== null ? json_decode($saved, true, flags: JSON_THROW_ON_ERROR)
                : $this->time->shiftSnapshot(ShiftWindow::atFromSchedule($schedules[$id], $at) ?? ShiftWindow::fallbackAround($at));
            $name = $lineShifts[$id] ?? $shiftName;

            return $snapshot['business_date'] === $day->toDateString() && ($name === null || $snapshot['name'] === $name);
        };

        // Keep historical orders in SQL. Only live orders are part of the response.
        $base = WorkOrder::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId)
            ->whereIntegerInRaw('line_id', $lineIds);
        $ordersByLine = (clone $base)->whereIn('status', [...WorkOrder::ACTIVE_STATUSES, ...WorkOrder::HELD_STATUSES])
            ->get(['id', 'line_id', 'order_no', 'status', 'planned_qty'])->groupBy('line_id');
        $holds = ProductionShiftReport::holdsForTenant($tenantId)
            ->whereIntegerInRaw('w.line_id', $lineIds)->whereNull('h.cleared_at')
            ->latest('h.created_at')->get(['h.id', 'w.line_id', 'b.work_order_id', 'h.batch_id', 'h.card_id', 'h.step_no', 'h.kind', 'h.reason', 'h.created_at'])
            ->map(fn ($hold) => (array) $hold);
        $alerts = Issue::open()->whereIn('work_order_id', (clone $base)->select('id'))
            ->with(['issueType:id,severity', 'workOrder:id,line_id'])
            ->latest('reported_at')->get(['id', 'work_order_id', 'issue_type_id', 'title', 'status', 'blocks_line', 'reported_at'])
            ->map(fn (Issue $issue) => [
                ...$issue->only(['id', 'work_order_id', 'title', 'status', 'blocks_line', 'reported_at']),
                'line_id' => $issue->workOrder?->line_id,
                'severity' => $issue->issueType?->severity,
            ]);
        $holdsByLine = $holds->groupBy('line_id');
        $alertsByLine = $alerts->groupBy('line_id');
        $shortages = ExecutionUnitShortage::withoutGlobalScope(TenantScope::class)
            ->join('work_orders as o', 'o.id', '=', 'execution_unit_shortages.work_order_id')
            ->join('serial_units as u', 'u.id', '=', 'execution_unit_shortages.serial_unit_id')
            ->where('u.tenant_id', $tenantId)->where('u.status', '!=', SerialUnit::STATUS_SCRAPPED)
            ->where('execution_unit_shortages.tenant_id', $tenantId)->where('o.tenant_id', $tenantId)
            ->whereNull('o.deleted_at')->whereIntegerInRaw('o.line_id', $lineIds)
            ->where('execution_unit_shortages.status', ExecutionUnitShortage::STATUS_OPEN)
            ->groupBy('o.line_id')->selectRaw('o.line_id, count(distinct execution_unit_shortages.serial_unit_id) as units, count(*) as total')
            ->toBase()->get()->keyBy('line_id');

        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->joinSub((clone $base)->select('id', 'line_id', 'status', 'planned_qty'), 'o', 'o.id', '=', 'c.work_order_id')
            ->where('u.tenant_id', $tenantId);
        $output = $this->periodOutput(clone $cards, $day, $inPeriod);
        $seconds = $this->workerSeconds(clone $cards, $day);
        [$failures, $prior] = $this->qualityFailures(clone $cards, $tenantId, $day, $inPeriod);
        $live = $this->liveCards($cards, $holds);

        $metrics = $lines->map(fn (Line $line) => $this->lineMetrics(
            $line, $lineShifts[$line->id] ?? $shiftName, $staffing->get($line->id, collect()),
            $stations->get($line->id, collect()), $ordersByLine->get($line->id, collect()),
            $holdsByLine->get($line->id, collect()), $alertsByLine->get($line->id, collect()),
            $live[$line->id] ?? [], $output[$line->id] ?? [], $seconds[$line->id] ?? [],
            $failures[$line->id] ?? [], $prior[$line->id] ?? [],
        ) + [
            'open_shortages_units' => (int) ($shortages->get($line->id)?->units ?? 0),
            'open_shortages_count' => (int) ($shortages->get($line->id)?->total ?? 0),
        ]);
        $summary = ['line_count' => $lines->count(), 'active_holds_count' => $holds->count(), 'active_alerts_count' => $alerts->count()];
        foreach (['planned_output', 'good_output_today', 'ng_or_held_count', 'wip_units_count', 'planned_headcount', 'actual_headcount',
            'active_stations_count', 'total_stations_count', 'open_shortages_units', 'open_shortages_count'] as $key) {
            $summary[$key] = $metrics->sum($key);
        }
        foreach (['recorded', 'crew_adjusted'] as $kind) {
            $summary[$kind.'_man_hours'] = round($metrics->sum($kind.'_man_seconds') / 3600, 2);
        }
        $summary['first_pass_yield_pct'] = $this->yield($metrics->sum('first_pass_units'), $metrics->sum('evaluated_units'));

        // The summary always describes the factory. Only the detail panels follow the selected line.
        if ($lineId !== null) {
            $metrics = $metrics->where('line_id', $lineId);
            $holds = $holds->where('line_id', $lineId)->values();
            $alerts = $alerts->where('line_id', $lineId)->values();
        }

        return [
            'business_date' => $day->toDateString(),
            'shift_name' => $shiftName,
            'lines' => $metrics->values()->all(),
            'summary' => $summary,
            'holds' => $holds->all(),
            'alerts' => $alerts->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function lineMetrics(
        Line $line, ?string $shiftName, Collection $staffing, Collection $stations, Collection $activeOrders,
        Collection $holds, Collection $alerts, array $live, array $output, array $workerSeconds, array $failures, array $prior,
    ): array {
        $heldCards = collect(array_keys($live['held'] ?? []));
        $activeStations = $stations->filter(fn ($station) => isset($live['stations'][$station->id]))->count();
        $selectedStaff = $staffing->when($shiftName !== null, fn (Collection $rows) => $rows->where('shift_name', $shiftName));
        $multipliers = $selectedStaff->pluck('crew_multiplier', 'shift_name');
        $seconds = $adjustedSeconds = 0;
        foreach ($workerSeconds as $name => $duration) {
            if ($shiftName === null || $name === $shiftName) {
                $seconds += $duration;
                $adjustedSeconds += $duration * ($multipliers[$name] ?? 1);
            }
        }
        $multiplier = $seconds > 0 ? $adjustedSeconds / $seconds : (float) ($selectedStaff->first()?->crew_multiplier ?? 1);
        $completed = collect(array_keys($output['cards'] ?? []));
        $planned = $activeOrders->pluck('planned_qty', 'id')->union($output['orders'] ?? [])->sum();
        $periodFailures = collect(array_keys($failures));
        $previousFailures = collect(array_keys($prior));
        $defects = $periodFailures->merge($previousFailures)->unique();
        $firstPass = $completed->diff($defects)->count();
        $evaluated = $completed->merge($periodFailures)->unique()->count();
        $targets = $selectedStaff->whereNotNull('target_output');
        $stopped = $alerts->contains('blocks_line', true)
            || ($activeOrders->isNotEmpty() && $activeOrders->every(fn ($order) => in_array($order->status, WorkOrder::HELD_STATUSES, true)));

        return [
            'line_id' => $line->id,
            'code' => $line->code,
            'name' => $line->name,
            'status' => match (true) {
                $stopped => 'stopped',
                $holds->isNotEmpty(), $alerts->isNotEmpty(), $heldCards->isNotEmpty() => 'attention',
                $activeStations > 0, $activeOrders->contains('status', WorkOrder::STATUS_IN_PROGRESS) => 'running',
                default => 'idle',
            },
            'active_work_orders' => $activeOrders->all(),
            'planned_output' => $targets->isNotEmpty() ? $targets->sum('target_output') : $planned,
            'good_output_today' => $completed->count(),
            'ng_or_held_count' => $heldCards->merge($periodFailures)->unique()->count(),
            'wip_units_count' => $live['count'] ?? 0,
            'first_pass_units' => $firstPass,
            'evaluated_units' => $evaluated,
            'first_pass_yield_pct' => $this->yield($firstPass, $evaluated),
            'planned_headcount' => $selectedStaff->sum('planned_headcount'),
            'actual_headcount' => $selectedStaff->sum('actual_headcount'),
            'crew_multiplier' => $multiplier,
            'recorded_man_seconds' => $seconds,
            'crew_adjusted_man_seconds' => $adjustedSeconds,
            'recorded_man_hours' => round($seconds / 3600, 2),
            'crew_adjusted_man_hours' => round($adjustedSeconds / 3600, 2),
            'active_stations_count' => $activeStations,
            'total_stations_count' => $stations->count(),
            'bottlenecks' => $this->bottlenecks($live['steps'] ?? []),
        ];
    }

    private function periodOutput(QueryBuilder $cards, Carbon $day, callable $inPeriod): array
    {
        $output = [];
        $completions = $cards->where('u.status', '!=', SerialUnit::STATUS_SCRAPPED)
            ->where('c.completed_at', '>=', $day)->where('c.completed_at', '<', $day->copy()->addDays(2))
            ->select('c.id', 'c.completed_at', 'c.work_order_id', 'o.line_id', 'o.planned_qty')
            ->addSelect(['completion_shift' => DB::table('execution_passes as p')->select('p.completion_shift')
                ->whereColumn('p.card_id', 'c.id')->whereColumn('p.finished_at', 'c.completed_at')->whereNull('p.invalidated_at')
                ->orderByDesc('p.step_no')->orderByDesc('p.id')->limit(1)]);
        foreach ($completions->cursor() as $card) {
            if ($inPeriod($card->line_id, Carbon::parse($card->completed_at), $card->completion_shift)) {
                $output[$card->line_id]['cards'][$card->id] = true;
                $output[$card->line_id]['orders'][$card->work_order_id] = $card->planned_qty;
            }
        }

        return $output;
    }

    // Merge overlapping intervals per person and shift exactly as the detailed shift report does.
    private function workerSeconds(QueryBuilder $cards, Carbon $day): array
    {
        $segments = $cards->join('execution_passes as p', 'p.card_id', '=', 'c.id')
            ->join('execution_time_runs as r', 'r.pass_id', '=', 'p.id')
            ->join('execution_time_segments as s', 's.run_id', '=', 'r.id')
            ->join('workstations as w', 'w.id', '=', 'r.workstation_id')
            ->whereColumn('w.line_id', 'o.line_id')->where('w.is_active', true)->whereNull('w.deleted_at')
            ->where('s.business_date', $day->toDateString())->whereNull('s.superseded_at')
            ->whereNotNull('s.ended_at')->whereNotNull('s.user_id')->orderBy('s.started_at')->orderBy('s.id')
            ->select('o.line_id', 's.shift_name', 's.shift_started_at', 's.shift_ends_at', 's.user_id', 's.started_at', 's.ended_at');
        $seconds = $ends = [];
        foreach ($segments->cursor() as $row) {
            $key = $row->line_id.':'.$row->shift_started_at.':'.$row->user_id;
            $start = Carbon::parse($row->started_at)->timestamp;
            $end = min(Carbon::parse($row->ended_at)->timestamp, Carbon::parse($row->shift_ends_at)->timestamp);
            $overlap = max(0, $end - max($start, $ends[$key] ?? 0));
            $ends[$key] = max($end, $ends[$key] ?? 0);
            $seconds[$row->line_id][$row->shift_name] = ($seconds[$row->line_id][$row->shift_name] ?? 0) + $overlap;
        }

        return $seconds;
    }

    private function qualityFailures(QueryBuilder $cards, ?int $tenantId, Carbon $day, callable $inPeriod): array
    {
        $failures = $prior = [];
        $sources = [
            ['execution_tests', 'tested_at', 'verdict', '!=', 'pass'],
            ['execution_ipqc', 'created_at', 'passed', '=', false],
            ['execution_inspection_results', 'recorded_at', 'verdict', '=', 'ng'],
        ];
        foreach ($sources as [$table, $timestamp, $result, $operator, $value]) {
            $query = (clone $cards)->join($table.' as q', 'q.card_id', '=', 'c.id')
                ->where('q.'.$result, $operator, $value);
            if ($table === 'execution_inspection_results') {
                $query->where('q.tenant_id', $tenantId)->whereColumn('q.serial_unit_id', 'u.id');
            }
            $timezone = $table === 'execution_tests' ? 'UTC' : config('app.timezone');
            $until = $day->copy()->addDays(2);
            $events = (clone $query)->where('q.'.$timestamp, '>=', $day->copy()->setTimezone($timezone))
                ->where('q.'.$timestamp, '<', $until->copy()->setTimezone($timezone))
                ->select('o.line_id', 'q.card_id', 'q.'.$timestamp.' as occurred_at');
            foreach ($events->cursor() as $event) {
                $at = Carbon::parse($event->occurred_at, $timezone)->setTimezone(config('app.timezone'));
                if ($inPeriod($event->line_id, $at)) {
                    $failures[$event->line_id][$event->card_id] = true;
                }
            }
            $earliest = $query->where('c.completed_at', '>=', $day)->where('c.completed_at', '<', $until)
                ->groupBy('o.line_id', 'q.card_id', 'c.completed_at')
                ->selectRaw("o.line_id, q.card_id, c.completed_at, min(q.$timestamp) as first_failure");
            foreach ($earliest->cursor() as $event) {
                if (Carbon::parse($event->first_failure, $timezone)->lte(Carbon::parse($event->completed_at))) {
                    $prior[$event->line_id][$event->card_id] = true;
                }
            }
        }

        return [$failures, $prior];
    }

    private function yield(int $firstPass, int $evaluated): ?float
    {
        return $evaluated > 0 ? round(100 * $firstPass / $evaluated, 2) : null;
    }

    private function liveCards(QueryBuilder $cards, Collection $holds): array
    {
        $cardHolds = $holds->whereNotNull('card_id')->groupBy('card_id');
        $batchHolds = $holds->whereNull('card_id')->groupBy('batch_id');
        $live = [];
        $clock = now();
        $cards->whereIn('o.status', [...WorkOrder::ACTIVE_STATUSES, ...WorkOrder::HELD_STATUSES])
            ->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)
            ->where(fn ($q) => $q->whereNull('c.completed_at')->orWhere('u.status', SerialUnit::STATUS_BLOCKED)
                ->whereIntegerInRaw('c.id', $cardHolds->keys(), 'or')->whereIntegerInRaw('c.batch_id', $batchHolds->keys(), 'or'))
            ->select('o.line_id', 'c.id', 'c.batch_id', 'c.work_order_id', 'c.release_id', 'c.completed_at',
                'c.created_at', 'c.cycle', 'c.operation_cycles', 'u.status')
            ->chunkById(500, function ($rows) use (&$live, $cardHolds, $batchHolds, $clock) {
                $wip = $rows->filter(function ($card) use (&$live, $cardHolds, $batchHolds) {
                    if ($card->status === SerialUnit::STATUS_BLOCKED || $cardHolds->has($card->id) || $batchHolds->has($card->batch_id)) {
                        $live[$card->line_id]['held'][$card->id] = true;
                    }

                    return ! $card->completed_at && in_array($card->status, [SerialUnit::STATUS_IN_PRODUCTION, SerialUnit::STATUS_BLOCKED], true);
                });
                if ($wip->isEmpty()) {
                    return;
                }
                $ids = $wip->pluck('id');
                $claims = DB::table('execution_station_claims')->whereIn('card_id', $ids)->whereNull('released_at')
                    ->select('card_id', 'workstation_id');
                $active = DB::table('execution_time_runs as r')->join('execution_passes as p', 'p.id', '=', 'r.pass_id')
                    ->whereIn('p.card_id', $ids)->whereNull('p.invalidated_at')->where('r.state', 'active')
                    ->where('r.shift_ends_at', '>', $clock)->select('p.card_id', 'r.workstation_id')
                    ->unionAll($claims)->get()->groupBy('card_id');
                $plans = DB::table('execution_releases')->whereIn('id', $wip->pluck('release_id')->unique())
                    ->pluck('plan', 'id')->map(fn ($plan) => json_decode($plan, true, flags: JSON_THROW_ON_ERROR));
                $passes = DB::table('execution_passes')->whereIn('card_id', $ids)->whereNull('invalidated_at')
                    ->get(['card_id', 'step_no', 'cycle', 'started_at', 'finished_at'])->groupBy('card_id');
                foreach ($wip as $card) {
                    $line = $card->line_id;
                    $live[$line]['count'] = ($live[$line]['count'] ?? 0) + 1;
                    foreach ($active->get($card->id, []) as $station) {
                        $live[$line]['stations'][$station->workstation_id] = true;
                    }
                    $plan = $plans[$card->release_id];
                    if (empty($plan['steps'])) {
                        continue;
                    }
                    $history = $passes->get($card->id, collect());
                    $completed = $history->whereNotNull('finished_at');
                    $ready = Execution::readyAfter($plan, $completed->pluck('step_no')->all());
                    foreach ($ready as $step) {
                        $number = $step['number'];
                        $key = $card->work_order_id.':'.$number;
                        $pass = $history->where('step_no', $number)->firstWhere('cycle', Execution::stepCycle($card, $number));
                        $since = $pass?->started_at ?? $completed->max('finished_at') ?? $card->created_at;
                        $age = $since ? (int) max(0, Carbon::parse($since)->diffInSeconds($clock, false)) : 0;
                        $live[$line]['steps'][$key] ??= [
                            'work_order_id' => $card->work_order_id, 'step_no' => $number, 'name' => $step['name'] ?? null,
                            'open_units' => 0, 'waiting_units' => 0, 'held_units' => 0, 'longest_elapsed_seconds' => 0,
                        ];
                        $live[$line]['steps'][$key][$pass?->started_at ? 'open_units' : 'waiting_units']++;
                        if ($cardHolds->has($card->id) || $batchHolds->has($card->batch_id) || $card->status === SerialUnit::STATUS_BLOCKED) {
                            $live[$line]['steps'][$key]['held_units']++;
                        }
                        $live[$line]['steps'][$key]['longest_elapsed_seconds'] = max($live[$line]['steps'][$key]['longest_elapsed_seconds'], $age);
                    }
                }
            }, 'c.id', 'id');

        return $live;
    }

    private function bottlenecks(array $steps): array
    {
        return collect($steps)->sortByDesc(fn ($step) => [
            $step['open_units'] + $step['waiting_units'] + $step['held_units'], $step['longest_elapsed_seconds'],
        ])->take(5)->values()->all();
    }

    public function upsertStaffing(?int $tenantId, array $data, User $actor): ExecutionShiftStaffing
    {
        abort_unless($actor->tenant_id === $tenantId, 403);
        $data = Validator::make(
            [...$this->defaults(), ...$data],
            [...self::STAFFING_RULES, 'business_date' => 'required|date_format:Y-m-d', 'shift_name' => 'nullable|string|max:64',
                'line_id' => 'required|integer|min:1', 'shift_id' => 'nullable|integer|min:1'],
        )->validate();

        return DB::transaction(function () use ($tenantId, $data, $actor) {
            $line = $this->lines($tenantId)->whereKey($data['line_id'])->lockForUpdate()->first();
            if (! $line) {
                throw ValidationException::withMessages(['line_id' => __('The selected line is invalid.')]);
            }
            $shift = null;
            if (isset($data['shift_id'])) {
                $shift = Shift::forActiveTenantLines($tenantId)->firstWhere('id', (int) $data['shift_id']);
                if (! $shift || (isset($data['shift_name']) && $shift->name !== $data['shift_name']) || ! $shift->runsOnLine($line->id)) {
                    throw ValidationException::withMessages(['shift_id' => __('The selected shift is invalid.')]);
                }
            }
            $data['shift_name'] ??= $shift?->name ?? ExecutionShiftStaffing::DEFAULT_SHIFT;

            return $this->saveStaffing($tenantId, $data, $actor, 'manual');
        }, 3);
    }

    public function previewJsonImport(?int $tenantId, array $payload): array
    {
        [$header, $errors] = $this->normalizeImportKeys($payload, self::HEADER_FIELDS);
        $listKey = array_key_exists('rows', $header) ? 'rows' : 'lines';
        $errors = array_merge_recursive($errors, Validator::make($header, [
            'template' => 'sometimes|required|in:execution_shift_staffing', 'version' => 'sometimes|required|integer|in:1',
            'template_name' => 'nullable|string|max:128', 'business_date' => 'nullable|date_format:Y-m-d',
            'shift_name' => 'nullable|string|max:64|prohibits:shift_code', 'shift_code' => 'nullable|string|max:50',
            $listKey => 'required|array|list|max:1000',
        ])->errors()->toArray());
        if (array_key_exists('rows', $header) && array_key_exists('lines', $header)) {
            $errors['rows'][] = '请只提供一份出勤记录列表，不能同时提交“行”和“产线列表”。';
        }
        $lines = $this->lines($tenantId)->get(['id', 'code', 'name']);
        $shifts = Shift::forActiveTenantLines($tenantId);
        $rows = [];
        $inputRows = $header[$listKey] ?? [];
        foreach (is_array($inputRows) ? array_slice($inputRows, 0, 1000, true) : [] as $index => $row) {
            [$input, $rowErrors, $keys] = $this->normalizeImportKeys(is_array($row) ? $row : [], [
                'line_code', ...array_keys(self::OCCURRENCE_RULES), ...array_keys(self::STAFFING_RULES),
            ]);
            $occurrence = array_intersect_key($header, self::OCCURRENCE_RULES);
            if (isset($input['shift_code']) || isset($input['shift_name'])) {
                unset($occurrence['shift_code'], $occurrence['shift_name']);
            }
            $defaults = $this->defaults();
            if ($listKey === 'rows') {
                unset($defaults['crew_multiplier']);
            }
            $data = [...$defaults, ...$occurrence, ...$input];
            $rowErrors = array_merge_recursive($rowErrors, Validator::make($data, [
                'line_code' => 'required|string|max:50',
                ...self::OCCURRENCE_RULES, 'shift_name' => self::OCCURRENCE_RULES['shift_name'].'|prohibits:shift_code',
                'shift_code' => self::OCCURRENCE_RULES['shift_code'].($listKey === 'rows' ? '|required_without:shift_name' : ''),
                ...self::STAFFING_RULES,
            ], [
                'required' => '请填写:attribute。',
                'required_without' => '请填写:attribute或:values。',
                'date_format' => ':attribute须为 YYYY-MM-DD 格式的有效日期。',
                'integer' => ':attribute须为整数。',
                'numeric' => ':attribute须为数字。',
                'string' => ':attribute须为文本。',
                'prohibits' => ':attribute和:other只能填写一项。',
                'min' => ':attribute不能小于 :min。',
                'max' => ':attribute不能超过 :max。',
                'decimal' => ':attribute最多保留 :max 位小数。',
                'between' => ':attribute须在 :min 至 :max 之间。',
            ], [
                'business_date' => '生产日期', 'line_code' => '产线编码', 'shift_code' => '班次编码', 'shift_name' => '班次',
                'planned_headcount' => '应到人数', 'actual_headcount' => '实到人数', 'crew_multiplier' => '工时系数',
                'target_output' => '目标产量', 'notes' => '备注',
            ])->errors()->toArray());
            $lineCode = $data['line_code'] ?? null;
            $matches = is_string($lineCode) ? $lines->filter(fn (Line $line) => $line->code === $lineCode) : collect();
            $warnings = [];
            if ($matches->isEmpty() && is_string($lineCode) && in_array($keys['line_code'], ['line', "\u{4EA7}\u{7EBF}"], true)) {
                $matches = $lines->filter(fn (Line $line) => $line->name === $lineCode);
                if ($matches->count() === 1) {
                    $warnings[] = 'Resolved the line by name. Use the line code in future imports.';
                }
            }
            $line = $matches->count() === 1 ? $matches->first() : null;
            if (! $line && ! isset($rowErrors['line_code'])) {
                $rowErrors['line_code'][] = $matches->isEmpty() ? '该编码没有对应的启用产线。' : '该编码对应多个产线。';
            }
            if ($line && ! array_intersect_key($rowErrors, self::OCCURRENCE_RULES)) {
                try {
                    $data = [...$data, ...$this->importShift($line, $data, $shifts)];
                } catch (ValidationException $exception) {
                    $rowErrors = array_merge_recursive($rowErrors, $exception->errors());
                }
            }
            $rows[$index] = ['index' => $index, 'line_code' => $lineCode, 'line' => $line?->only(['id', 'code', 'name']),
                'data' => array_intersect_key($data, [...self::STAFFING_RULES, ...self::OCCURRENCE_RULES, 'shift_id' => true]),
                'warnings' => $warnings, 'errors' => $rowErrors];
        }

        $occurrences = collect($rows)->filter(fn (array $row) => array_key_exists('shift_id', $row['data']))
            ->groupBy(fn (array $row) => json_encode([$row['line']['id'], $row['data']['business_date'], $row['data']['shift_name']], JSON_THROW_ON_ERROR));
        foreach ($occurrences->filter(fn (Collection $group) => $group->count() > 1) as $group) {
            foreach ($group as $row) {
                $rows[$row['index']]['errors']['line_code'][] = '同一产线、生产日期和班次重复出现。';
            }
        }
        $invalidRows = collect($rows)->where('errors', '!=', [])->count();

        return [
            'template_name' => $header['template_name'] ?? null, 'business_date' => $header['business_date'] ?? null,
            'shift_name' => $header['shift_name'] ?? ExecutionShiftStaffing::DEFAULT_SHIFT, 'shift_code' => $header['shift_code'] ?? null,
            'rows' => array_values($rows), 'errors' => $errors, 'valid_count' => $errors ? 0 : count($rows) - $invalidRows,
            'error_count' => $errors ? max(1, count($rows)) : $invalidRows,
        ];
    }

    public function commitJsonImport(?int $tenantId, array $payload, User $actor): array
    {
        abort_unless($actor->tenant_id === $tenantId, 403);

        return DB::transaction(function () use ($tenantId, $payload, $actor) {
            [$header] = $this->normalizeImportKeys($payload, self::HEADER_FIELDS);
            $listKey = array_key_exists('rows', $header) ? 'rows' : 'lines';
            $preview = $this->previewJsonImport($tenantId, $payload);
            if ($preview['error_count']) {
                $errors = $preview['errors'];
                foreach ($preview['rows'] as $row) {
                    foreach ($row['errors'] as $field => $messages) {
                        $errors[$listKey.'.'.$row['index'].'.'.$field] = $messages;
                    }
                }

                throw ValidationException::withMessages($errors);
            }
            $ids = collect($preview['rows'])->pluck('line.id');
            $locked = $this->lines($tenantId)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $results = [];
            $rawHeader = collect($payload)->reject(fn ($value, $key) => in_array(mb_strtolower(trim((string) $key)), self::ALIASES[$listKey], true))->all();
            foreach ($preview['rows'] as $row) {
                $lineId = $row['line']['id'];
                if ($locked->get($lineId)?->code !== $row['line']['code']) {
                    throw ValidationException::withMessages([$listKey.'.'.$row['index'].'.line_code' => 'The resolved line changed. Preview the import again.']);
                }
                $results[] = $this->saveStaffing($tenantId, [
                    ...array_diff_key($row['data'], ['shift_code' => true]), 'line_id' => $lineId, 'template_name' => $preview['template_name'],
                    'raw_payload' => ['header' => $rawHeader, 'line' => $header[$listKey][$row['index']]],
                ], $actor, 'json_import');
            }

            return [...$preview, 'imported_count' => count($results), 'staffing' => $results];
        }, 3);
    }

    public function exportTemplate(?int $tenantId, ?string $businessDate = null): array
    {
        $day = $businessDate ?? today()->toDateString();
        Validator::make(['business_date' => $day], ['business_date' => 'required|date_format:Y-m-d'])->validate();
        $history = $this->staffing($tenantId)->where('business_date', '<=', $day)
            ->latest('business_date')->latest('updated_at')->latest('id');
        $header = (clone $history)->whereIn('line_id', $this->lines($tenantId)->reorder()->select('id'))
            ->first(['shift_name', 'template_name']);
        $shift = $header?->shift_name ?? ExecutionShiftStaffing::DEFAULT_SHIFT;

        // Keep a single shift across the template. Seek its last record per active line.
        $lines = $this->lines($tenantId)->select('id', 'code')
            ->addSelect(['staffing_id' => $history->select('id')->where('shift_name', $shift)
                ->whereColumn('line_id', 'lines.id')->limit(1)])->get();
        $latest = $this->staffing($tenantId)->whereIntegerInRaw('id', $lines->pluck('staffing_id')->filter())
            ->get(['line_id', ...array_keys(self::STAFFING_RULES)])->keyBy('line_id');

        return [
            'template_name' => $header?->template_name ?? 'Shift staffing',
            'business_date' => $day,
            'shift' => $shift,
            'lines' => $lines->map(fn (Line $line) => [
                'line_code' => $line->code,
                ...($latest->get($line->id)?->only(array_keys(self::STAFFING_RULES)) ?? $this->defaults()),
            ])->all(),
        ];
    }

    private function defaults(): array
    {
        return ['planned_headcount' => 0, 'actual_headcount' => 0, 'crew_multiplier' => 1.0, 'target_output' => null, 'notes' => null];
    }

    private function normalizeImportKeys(array $input, array $fields): array
    {
        $aliases = [];
        foreach ($fields as $field) {
            foreach (self::ALIASES[$field] as $alias) {
                $aliases[$alias] = $field;
            }
        }
        $data = [];
        $errors = [];
        $keys = [];
        foreach ($input as $key => $value) {
            $alias = mb_strtolower(trim((string) $key));
            $field = $aliases[$alias] ?? null;
            if ($field === null) {
                $errors['unknown'][] = '无法识别字段「'.$key.'」。';
            } elseif (array_key_exists($field, $data)) {
                $errors[$field][] = '字段「'.$key.'」与「'.$keys[$field].'」重复。';
            } else {
                $data[$field] = is_string($value) && $field !== 'notes' ? trim($value) : $value;
                $keys[$field] = $alias;
            }
        }

        return [$data, $errors, $keys];
    }

    private function importShift(Line $line, array $data, Collection $shifts): array
    {
        $day = Carbon::parse($data['business_date'])->startOfDay();
        $eligible = Shift::effectiveOn($line->id, $shifts, isoDow: $day->isoWeekday());
        $field = isset($data['shift_code']) ? 'shift_code' : 'shift_name';
        $identifier = $data[$field] ?? ExecutionShiftStaffing::DEFAULT_SHIFT;
        $matches = $eligible->filter(fn (Shift $shift) => ($field === 'shift_code' ? $shift->code : $shift->name) === $identifier);
        if ($matches->count() === 1) {
            $shift = $matches->first();
            if ($eligible->filter(fn (Shift $candidate) => $candidate->name === $shift->name)->count() === 1) {
                return ['shift_id' => $shift->id, 'shift_name' => $shift->name, 'shift_code' => $shift->code];
            }
        }
        if ($field === 'shift_name' && $matches->isEmpty()) {
            foreach ([6, 18] as $hour) {
                $window = $this->time->window($line->id, $day->copy()->setHour($hour));
                if (! $window->shift && $this->time->shiftSnapshot($window)['name'] === $identifier) {
                    return ['shift_id' => null, 'shift_name' => $identifier, 'shift_code' => null];
                }
            }
        }

        throw ValidationException::withMessages([$field => '无法根据该产线和生产日期唯一确定班次。']);
    }

    private function lines(?int $tenantId): Builder
    {
        return Line::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId)->active()->orderBy('code');
    }

    private function staffing(?int $tenantId): Builder
    {
        return ExecutionShiftStaffing::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId);
    }

    private function saveStaffing(?int $tenantId, array $data, User $actor, string $source): ExecutionShiftStaffing
    {
        $identity = [
            'tenant_id' => $tenantId, 'business_date' => $data['business_date'], 'line_id' => $data['line_id'], 'shift_name' => $data['shift_name'],
        ];
        $row = $this->staffing($tenantId)->lockForUpdate()->firstOrNew($identity);
        $row->fill([
            ...$data, 'source' => $source, 'updated_by' => $actor->id, 'shift_id' => $data['shift_id'] ?? null,
            'template_name' => $data['template_name'] ?? null, 'raw_payload' => $data['raw_payload'] ?? null,
        ]);
        $row->version = 1 + (int) $this->staffing($tenantId)->withTrashed()->where($identity)->max('version');
        $row->save();

        return $row;
    }
}
