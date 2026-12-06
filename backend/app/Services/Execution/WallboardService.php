<?php

namespace App\Services\Execution;

use App\Models\ExecutionShiftStaffing;
use App\Models\Issue;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WallboardService
{
    private const ALIASES = [
        'template_name' => ['template_name', "\u{6A21}\u{677F}\u{540D}\u{79F0}"],
        'business_date' => ['business_date', 'date', "\u{65E5}\u{671F}"],
        'shift_name' => ['shift', 'shift_name', "\u{73ED}\u{6B21}"],
        'lines' => ['lines', "\u{4EA7}\u{7EBF}\u{5217}\u{8868}"],
        'line_code' => ['line_code', 'line', "\u{4EA7}\u{7EBF}\u{7F16}\u{7801}", "\u{4EA7}\u{7EBF}"],
        'planned_headcount' => ['planned_headcount', "\u{5E94}\u{5230}\u{4EBA}\u{6570}", "\u{8BA1}\u{5212}\u{4EBA}\u{6570}"],
        'actual_headcount' => ['actual_headcount', 'headcount', "\u{5B9E}\u{5230}\u{4EBA}\u{6570}", "\u{51FA}\u{52E4}\u{4EBA}\u{6570}"],
        'crew_multiplier' => ['crew_multiplier', 'multiplier', "\u{5B9A}\u{5C97}\u{4EBA}\u{6570}", "\u{5DE5}\u{65F6}\u{7CFB}\u{6570}"],
        'target_output' => ['target_output', 'target', "\u{8BA1}\u{5212}\u{4EA7}\u{91CF}", "\u{76EE}\u{6807}\u{4EA7}\u{91CF}"],
        'notes' => ['notes', 'remark', "\u{5907}\u{6CE8}"],
    ];

    private const STAFFING_RULES = [
        'planned_headcount' => 'required|integer|min:0|max:2147483647',
        'actual_headcount' => 'required|integer|min:0|max:2147483647',
        'crew_multiplier' => 'required|numeric|between:0.1,50',
        'target_output' => 'nullable|integer|min:0|max:2147483647',
        'notes' => 'nullable|string',
    ];

    public function __construct(private ProductionShiftReport $report, private ProductionTimeService $time) {}

    public function snapshot(int $tenantId, ?string $businessDate = null, ?string $shiftName = null, ?int $lineId = null): array
    {
        $day = Carbon::parse($businessDate ?? today()->toDateString())->startOfDay();
        $lines = $this->lines($tenantId)->get();
        $staffing = $this->staffing($tenantId)->where('business_date', $day->toDateString())
            ->whereIn('line_id', $lines->modelKeys())->get()->groupBy('line_id');
        $stations = Workstation::active()->whereIn('line_id', $lines->modelKeys())->get(['id', 'line_id'])->groupBy('line_id');
        $orders = WorkOrder::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId)
            ->whereIn('line_id', $lines->modelKeys())->get(['id', 'line_id', 'order_no', 'status', 'planned_qty']);
        $orderLines = $orders->pluck('line_id', 'id');
        $holds = DB::table('execution_holds as h')->join('batches as b', 'b.id', '=', 'h.batch_id')
            ->whereNull('b.deleted_at')->whereIn('b.work_order_id', $orders->modelKeys())->whereNull('h.cleared_at')
            ->latest('h.created_at')->get(['h.id', 'b.work_order_id', 'h.batch_id', 'h.card_id', 'h.step_no', 'h.kind', 'h.reason', 'h.created_at'])
            ->map(fn ($hold) => [...(array) $hold, 'line_id' => $orderLines[$hold->work_order_id]]);
        $alerts = Issue::open()->whereIn('work_order_id', $orders->modelKeys())->with('issueType:id,severity')
            ->latest('reported_at')->get(['id', 'work_order_id', 'issue_type_id', 'title', 'status', 'blocks_line', 'reported_at'])
            ->map(fn (Issue $issue) => [
                ...$issue->only(['id', 'work_order_id', 'title', 'status', 'blocks_line', 'reported_at']),
                'line_id' => $orderLines[$issue->work_order_id],
                'severity' => $issue->issueType?->severity,
            ]);
        $holdsByLine = $holds->groupBy('line_id');
        $alertsByLine = $alerts->groupBy('line_id');
        $ordersByLine = $orders->groupBy('line_id');

        $metrics = $lines->map(fn (Line $line) => $this->lineMetrics(
            $line, $day, $shiftName, $staffing->get($line->id, collect()),
            $stations->get($line->id, collect()), $ordersByLine->get($line->id, collect()),
            $holdsByLine->get($line->id, collect()), $alertsByLine->get($line->id, collect()),
        ));
        $summary = ['line_count' => $lines->count(), 'active_holds_count' => $holds->count(), 'active_alerts_count' => $alerts->count()];
        foreach (['planned_output', 'good_output_today', 'ng_or_held_count', 'wip_units_count', 'planned_headcount', 'actual_headcount',
            'active_stations_count', 'total_stations_count'] as $key) {
            $summary[$key] = $metrics->sum($key);
        }
        foreach (['recorded_man_hours', 'crew_adjusted_man_hours'] as $key) {
            $summary[$key] = round($metrics->sum($key), 2);
        }
        $summary['first_pass_yield_pct'] = $this->yield($metrics->sum('first_pass_units'), $metrics->sum('evaluated_units'));

        return [
            'business_date' => $day->toDateString(),
            'shift_name' => $shiftName,
            'lines' => $metrics->when($lineId !== null, fn (Collection $rows) => $rows->where('line_id', $lineId))->values()->all(),
            'summary' => $summary,
            'holds' => $holds->all(),
            'alerts' => $alerts->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function lineMetrics(Line $line, Carbon $day, ?string $shiftName, Collection $staffing, Collection $stations, Collection $orders, Collection $holds, Collection $alerts): array
    {
        $activeOrders = $orders->whereIn('status', [...WorkOrder::ACTIVE_STATUSES, ...WorkOrder::HELD_STATUSES])->values();
        $current = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->join('execution_releases as r', 'r.id', '=', 'c.release_id')
            ->where('u.tenant_id', $line->tenant_id)->whereIn('c.work_order_id', $activeOrders->pluck('id'));
        $wip = (clone $current)->whereNull('c.completed_at')
            ->whereIn('u.status', [SerialUnit::STATUS_IN_PRODUCTION, SerialUnit::STATUS_BLOCKED])
            ->get(['c.id', 'c.batch_id', 'c.work_order_id', 'c.created_at', 'c.cycle', 'c.operation_cycles', 'u.status', 'r.plan']);
        $cardHolds = $holds->whereNotNull('card_id')->groupBy('card_id');
        $batchHolds = $holds->whereNull('card_id')->groupBy('batch_id');
        $heldCards = (clone $current)->where(function ($q) use ($cardHolds, $batchHolds) {
            $q->where('u.status', SerialUnit::STATUS_BLOCKED)->orWhereIn('c.id', $cardHolds->keys())
                ->orWhereIn('c.batch_id', $batchHolds->keys());
        })->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)->pluck('c.id');
        $claimed = DB::table('execution_station_claims')->whereIn('card_id', $wip->pluck('id'))
            ->whereNull('released_at')->pluck('workstation_id');
        $timed = DB::table('execution_time_runs as r')->join('execution_passes as p', 'p.id', '=', 'r.pass_id')
            ->whereIn('p.card_id', $wip->pluck('id'))->whereNull('p.invalidated_at')->where('r.state', 'active')
            ->where('r.shift_ends_at', '>', now())->pluck('r.workstation_id');
        $activeStations = $stations->whereIn('id', $claimed->merge($timed))->count();

        $shifts = collect($this->report->forWallboard($line, $day)['shifts'])
            ->when($shiftName !== null, fn (Collection $rows) => $rows->where('name', $shiftName));
        $selectedStaff = $staffing->when($shiftName !== null, fn (Collection $rows) => $rows->where('shift_name', $shiftName));
        $seconds = $shifts->sum(fn ($shift) => collect($shift['workers'])->sum('seconds'));
        $adjustedSeconds = $shifts->sum(fn ($shift) => collect($shift['workers'])->sum('seconds') * $shift['crew_multiplier']);
        // A whole-day view weights each shift's multiplier by its recorded worker time.
        $multiplier = $seconds > 0 ? $adjustedSeconds / $seconds : (float) ($selectedStaff->first()?->crew_multiplier ?? 1);
        $recordedHours = round($seconds / 3600, 2);
        $completed = $shifts->flatMap(fn ($shift) => $shift['completed_card_ids'] ?? [])->unique();
        [$periodFailures, $previousFailures] = $this->qualityFailures($line, $day, $shiftName, $orders->pluck('id'), $completed);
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
            'planned_output' => $targets->isNotEmpty() ? $targets->sum('target_output') : $activeOrders->sum('planned_qty'),
            'good_output_today' => $shifts->sum('completed_units'),
            'ng_or_held_count' => $heldCards->merge($periodFailures)->unique()->count(),
            'wip_units_count' => $wip->count(),
            'first_pass_units' => $firstPass,
            'evaluated_units' => $evaluated,
            'first_pass_yield_pct' => $this->yield($firstPass, $evaluated),
            'planned_headcount' => $selectedStaff->sum('planned_headcount'),
            'actual_headcount' => $selectedStaff->sum('actual_headcount'),
            'crew_multiplier' => $multiplier,
            'recorded_man_hours' => $recordedHours,
            'crew_adjusted_man_hours' => round($recordedHours * $multiplier, 2),
            'active_stations_count' => $activeStations,
            'total_stations_count' => $stations->count(),
            'bottlenecks' => $this->bottlenecks($wip, $cardHolds, $batchHolds),
        ];
    }

    private function qualityFailures(Line $line, Carbon $day, ?string $shiftName, Collection $orderIds, Collection $completed): array
    {
        $failures = collect();
        $prior = collect();
        $sources = [
            ['execution_tests', 'tested_at', 'verdict', '!=', 'pass'],
            ['execution_ipqc', 'created_at', 'passed', '=', false],
        ];
        if (Schema::hasTable('execution_inspection_results')) {
            $sources[] = ['execution_inspection_results', 'recorded_at', 'verdict', '=', 'ng'];
        }
        foreach ($sources as [$table, $timestamp, $result, $operator, $value]) {
            $query = DB::table($table.' as q')->join('execution_cards as c', 'c.id', '=', 'q.card_id')
                ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->where('u.tenant_id', $line->tenant_id)
                ->whereIn('c.work_order_id', $orderIds)->where('q.'.$result, $operator, $value);
            if ($table === 'execution_inspection_results') {
                $query->where('q.tenant_id', $line->tenant_id)->whereColumn('q.serial_unit_id', 'u.id');
            }
            $events = (clone $query)->where('q.'.$timestamp, '>=', $day)->where('q.'.$timestamp, '<', $day->copy()->addDays(2))
                ->get(['q.card_id', 'q.'.$timestamp.' as occurred_at']);
            foreach ($events as $event) {
                $window = $this->time->shiftSnapshot($this->time->window($line->id, Carbon::parse($event->occurred_at)));
                if ($window['business_date'] === $day->toDateString() && ($shiftName === null || $shiftName === $window['name'])) {
                    $failures->push($event->card_id);
                }
            }
            $prior = $prior->merge($query->whereIn('q.card_id', $completed)->whereColumn('q.'.$timestamp, '<=', 'c.completed_at')
                ->distinct()->pluck('q.card_id'));
        }

        return [$failures, $prior];
    }

    private function yield(int $firstPass, int $evaluated): ?float
    {
        return $evaluated > 0 ? round(100 * $firstPass / $evaluated, 2) : null;
    }

    private function bottlenecks(Collection $wip, Collection $cardHolds, Collection $batchHolds): array
    {
        $passes = DB::table('execution_passes')->whereIn('card_id', $wip->pluck('id'))->whereNull('invalidated_at')
            ->get(['card_id', 'step_no', 'cycle', 'started_at', 'finished_at'])->groupBy('card_id');
        $clock = now();
        $steps = [];
        foreach ($wip as $card) {
            $plan = json_decode($card->plan, true, flags: JSON_THROW_ON_ERROR);
            if (empty($plan['steps'])) {
                continue;
            }
            $history = $passes->get($card->id, collect());
            $completed = $history->whereNotNull('finished_at');
            $ready = Execution::readyAfter($plan, $completed->pluck('step_no')->all());
            $holds = $cardHolds->get($card->id, collect())->merge($batchHolds->get($card->batch_id, collect()));
            foreach ($ready as $step) {
                $number = $step['number'];
                $key = $card->work_order_id.':'.$number;
                $pass = $history->where('step_no', $number)->firstWhere('cycle', Execution::stepCycle($card, $number));
                $since = $pass?->started_at ?? $completed->max('finished_at') ?? $card->created_at;
                $age = $since ? (int) max(0, Carbon::parse($since)->diffInSeconds($clock, false)) : 0;
                $steps[$key] ??= [
                    'work_order_id' => $card->work_order_id, 'step_no' => $number, 'name' => $step['name'] ?? null,
                    'open_units' => 0, 'waiting_units' => 0, 'held_units' => 0, 'longest_elapsed_seconds' => 0,
                ];
                $steps[$key][$pass?->started_at ? 'open_units' : 'waiting_units']++;
                $steps[$key]['held_units'] += (int) ($holds->isNotEmpty() || $card->status === SerialUnit::STATUS_BLOCKED);
                $steps[$key]['longest_elapsed_seconds'] = max($steps[$key]['longest_elapsed_seconds'], $age);
            }
        }

        return collect($steps)->sortByDesc(fn ($step) => [
            $step['open_units'] + $step['waiting_units'] + $step['held_units'], $step['longest_elapsed_seconds'],
        ])->take(5)->values()->all();
    }

    public function upsertStaffing(int $tenantId, array $data, User $actor): ExecutionShiftStaffing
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
                $shift = Shift::where('is_active', true)->find($data['shift_id']);
                if (! $shift || (isset($data['shift_name']) && $shift->name !== $data['shift_name']) || ! $shift->runsOnLine($line->id)) {
                    throw ValidationException::withMessages(['shift_id' => __('The selected shift is invalid.')]);
                }
            }
            $data['shift_name'] ??= $shift?->name ?? ExecutionShiftStaffing::DEFAULT_SHIFT;

            return $this->saveStaffing($tenantId, $data, $actor, 'manual');
        }, 3);
    }

    public function previewJsonImport(int $tenantId, array $payload): array
    {
        $header = [
            'template_name' => $this->readAlias($payload, 'template_name'),
            'business_date' => $this->readAlias($payload, 'business_date'),
            'shift_name' => $this->readAlias($payload, 'shift_name') ?? ExecutionShiftStaffing::DEFAULT_SHIFT,
            'lines' => $this->readAlias($payload, 'lines'),
        ];
        $validator = Validator::make($header, [
            'template_name' => 'nullable|string|max:128', 'business_date' => 'required|date_format:Y-m-d',
            'shift_name' => 'required|string|max:64', 'lines' => 'required|array|list',
        ]);
        $errors = $validator->errors()->toArray();
        $lines = $this->lines($tenantId)->get(['id', 'code', 'name']);
        $rows = [];
        foreach (is_array($header['lines']) ? $header['lines'] : [] as $index => $row) {
            $input = is_array($row) ? $row : [];
            $lineCode = $this->readAlias($input, 'line_code');
            $data = $this->defaults();
            foreach (array_keys(self::STAFFING_RULES) as $key) {
                $data[$key] = $this->readAlias($input, $key) ?? $data[$key];
            }
            $rowErrors = Validator::make(['line_code' => $lineCode, ...$data], [
                'line_code' => 'required|string', ...self::STAFFING_RULES,
            ])->errors()->toArray();
            $line = is_string($lineCode) ? $lines->firstWhere('code', trim($lineCode)) : null;
            $warnings = [];
            if (! $line && is_string($lineCode)) {
                $matches = $lines->where('name', trim($lineCode));
                if ($matches->count() === 1) {
                    $line = $matches->first();
                    $warnings[] = 'Resolved the line by name. Use the line code in future imports.';
                }
            }
            if (! $line && ! isset($rowErrors['line_code'])) {
                $rowErrors['line_code'][] = 'No active line matches this code.';
            }
            $rows[] = ['index' => $index, 'line_code' => $lineCode, 'line' => $line?->only(['id', 'code', 'name']),
                'data' => $data, 'warnings' => $warnings, 'errors' => $rowErrors];
        }

        $duplicates = collect($rows)->pluck('line.id')->filter()->duplicates();
        foreach ($rows as &$row) {
            if ($row['line'] && $duplicates->contains($row['line']['id'])) {
                $row['errors']['line_code'][] = 'This line appears more than once.';
            }
        }
        unset($row);
        $invalidRows = collect($rows)->where('errors', '!=', [])->count();

        return [
            'template_name' => $header['template_name'], 'business_date' => $header['business_date'], 'shift_name' => $header['shift_name'],
            'rows' => $rows, 'errors' => $errors, 'valid_count' => $errors ? 0 : count($rows) - $invalidRows,
            'error_count' => $errors ? max(1, count($rows)) : $invalidRows,
        ];
    }

    public function commitJsonImport(int $tenantId, array $payload, User $actor): array
    {
        abort_unless($actor->tenant_id === $tenantId, 403);

        return DB::transaction(function () use ($tenantId, $payload, $actor) {
            $preview = $this->previewJsonImport($tenantId, $payload);
            if ($preview['error_count']) {
                $errors = $preview['errors'];
                foreach ($preview['rows'] as $row) {
                    foreach ($row['errors'] as $field => $messages) {
                        $errors['lines.'.$row['index'].'.'.$field] = $messages;
                    }
                }

                throw ValidationException::withMessages($errors);
            }
            $ids = collect($preview['rows'])->pluck('line.id');
            $locked = $this->lines($tenantId)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $results = [];
            foreach ($preview['rows'] as $row) {
                $lineId = $row['line']['id'];
                if ($locked->get($lineId)?->code !== $row['line']['code']) {
                    throw ValidationException::withMessages(['lines.'.$row['index'].'.line_code' => 'The resolved line changed. Preview the import again.']);
                }
                $results[] = $this->saveStaffing($tenantId, [
                    ...$row['data'], 'line_id' => $lineId, 'business_date' => $preview['business_date'],
                    'shift_name' => $preview['shift_name'], 'template_name' => $preview['template_name'],
                    'raw_payload' => ['header' => collect($payload)->except(self::ALIASES['lines'])->all(),
                        'line' => $this->readAlias($payload, 'lines')[$row['index']]],
                ], $actor, 'json_import');
            }

            return [...$preview, 'imported_count' => count($results), 'staffing' => $results];
        }, 3);
    }

    public function exportTemplate(int $tenantId, ?string $businessDate = null): array
    {
        $day = $businessDate ?? today()->toDateString();
        Validator::make(['business_date' => $day], ['business_date' => 'required|date_format:Y-m-d'])->validate();
        $lines = $this->lines($tenantId)->get(['id', 'code']);
        $records = $this->staffing($tenantId)->whereIn('line_id', $lines->modelKeys())->where('business_date', '<=', $day)
            ->latest('business_date')->latest('updated_at')->latest('id')->get();
        $shift = $records->first()?->shift_name ?? ExecutionShiftStaffing::DEFAULT_SHIFT;
        $latest = $records->where('shift_name', $shift)->groupBy('line_id')->map->first();

        return [
            'template_name' => $records->first()?->template_name ?? 'Shift staffing',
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

    private function readAlias(array $input, string $field): mixed
    {
        foreach (self::ALIASES[$field] as $key) {
            if (array_key_exists($key, $input)) {
                return $input[$key];
            }
        }

        return null;
    }

    private function lines(int $tenantId): Builder
    {
        return Line::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId)->active()->orderBy('code');
    }

    private function staffing(int $tenantId): Builder
    {
        return ExecutionShiftStaffing::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId);
    }

    private function saveStaffing(int $tenantId, array $data, User $actor, string $source): ExecutionShiftStaffing
    {
        return $this->staffing($tenantId)->updateOrCreate([
            'tenant_id' => $tenantId, 'business_date' => $data['business_date'], 'line_id' => $data['line_id'], 'shift_name' => $data['shift_name'],
        ], [
            ...$data, 'source' => $source, 'updated_by' => $actor->id, 'shift_id' => $data['shift_id'] ?? null,
            'template_name' => $data['template_name'] ?? null, 'raw_payload' => $data['raw_payload'] ?? null,
        ]);
    }
}
