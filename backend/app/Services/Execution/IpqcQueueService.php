<?php

namespace App\Services\Execution;

use App\Http\Controllers\Api\Mes\Execution\OrderTravelerController;
use App\Models\Issue;
use App\Models\Line;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportPolicy;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\TestLog\TestRun;
use App\Support\UnitSerialisation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use SplPriorityQueue;

class IpqcQueueService
{
    private const ACTIONABLE = ['ready_for_ipqc', 'ipqc_ng'];

    private const PRIORITY = ['ipqc_ng' => 0, 'ready_for_ipqc' => 1, 'waiting_self' => 2, 'held' => 3];

    public function __construct(private ProcessInspectionService $inspections, private StationActionSequence $sequence) {}

    public function summaryCount(User $actor): int
    {
        if (! Execution::can($actor, Execution::QUALITY)) {
            return 0;
        }

        $count = 0;
        $this->queueCards($actor, [])
            ->select(['c.id', 'c.ordinal', 'c.work_order_id', 'c.release_id', 'c.serial_unit_id', 'c.batch_id', 'c.cycle',
                'c.operation_cycles', 'c.fqc_at', 'u.serial_no', 'u.psn', 'u.status as unit_status', 'u.extra_data'])
            ->chunkById(250, function (Collection $cards) use ($actor, &$count) {
                $plans = $this->plans($cards);
                $passes = DB::table('execution_passes')->whereIn('card_id', $cards->pluck('id'))
                    ->whereNull('invalidated_at')->whereNotNull('finished_at')->get(['card_id', 'step_no', 'cycle'])->groupBy('card_id');
                $steps = collect();
                $candidates = $cards->filter(function ($card) use ($plans, $passes, $steps) {
                    $ready = Execution::readyAfter($plans[$card->release_id], $passes->get($card->id, collect())->pluck('step_no')->all());
                    $needed = false;
                    foreach ($ready as $step) {
                        if (! empty($step['ipqc_every']) || ! empty($step['ipqc_daily_first'])
                            || ProcessInspectionService::sheets(StationActionSequence::actions($step)) !== []) {
                            $steps->put($card->release_id.':'.$step['number'], $step);
                            $needed = true;
                        }
                    }

                    return $needed;
                });
                if ($candidates->isEmpty()) {
                    return;
                }
                $data = $this->preload($actor, $candidates, $plans, $steps, $passes);
                foreach ($candidates as $card) {
                    $count += count($this->steps($card, $data, countOnly: true));
                }
            }, 'c.id', 'id');

        return $count;
    }

    public function queue(User $actor, array $filters): array
    {
        Execution::authorize($actor, Execution::QUALITY);
        $states = match ($filters['status'] ?? 'actionable') {
            'ready' => ['ready_for_ipqc'],
            'ng' => ['ipqc_ng'],
            'waiting_self', 'held' => [$filters['status']],
            'all' => array_keys(self::PRIORITY),
            default => self::ACTIONABLE,
        };
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 25);
        [$counts, $rows] = $this->collectQueueEntries($actor, $filters, $states, $page, $perPage);
        $all = array_sum($counts);
        $counts['actionable'] = $counts['ready_for_ipqc'] + $counts['ipqc_ng'];
        $counts['all'] = $all;
        $total = array_sum(array_intersect_key($counts, array_flip($states)));
        $lines = $this->visibleLines($actor);

        return [
            'data' => $rows,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
            'counts' => $counts, 'lines' => $lines->all(),
        ];
    }

    private function visibleLines(User $actor, bool $activeOnly = false): Collection
    {
        return Line::where('tenant_id', $actor->tenant_id)->when($activeOnly, fn ($q) => $q->active())
            ->whereIn('id', WorkOrder::forUser($actor)->where('tenant_id', $actor->tenant_id)
                ->whereNotNull('execution_release_id')->select('line_id'))
            ->orderBy('name')->orderBy('id')->get(['id', 'code', 'name']);
    }

    public function spotUnits(User $actor, array $filters): array
    {
        Execution::authorize($actor, Execution::QUALITY);
        $lines = $this->visibleLines($actor, activeOnly: true);
        if (isset($filters['line_id'])) {
            abort_unless($lines->contains('id', (int) $filters['line_id']), 404);
        }
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 20);
        $cards = $this->candidateCards($actor, $filters)->whereIn('o.line_id', Line::where('tenant_id', $actor->tenant_id)->active()->select('id'));
        $total = (clone $cards)->count();
        $rows = $cards->orderByDesc('u.id')->orderByDesc('c.id')->forPage($page, $perPage)
            ->select(['u.id as unit_id', 'c.id as card_id', 'u.serial_no', 'u.psn', 'u.status as unit_status',
                'o.id as order_id', 'o.order_no', 'o.line_id', 'l.name as line_name', 'p.code as product_code',
                'p.name as product_name', 'c.updated_at'])->get();
        $cardIds = $rows->pluck('card_id');
        $counts = DB::table('execution_ipqc')->whereIn('card_id', $cardIds)->groupBy('card_id')
            ->selectRaw('card_id, count(*) as total')->pluck('total', 'card_id');
        $held = DB::table('execution_holds as h')->join('execution_cards as c', 'c.batch_id', '=', 'h.batch_id')
            ->whereIn('c.id', $cardIds)->whereNull('h.cleared_at')
            ->where(fn ($q) => $q->whereNull('h.card_id')->orWhereColumn('h.card_id', 'c.id'))
            ->distinct()->pluck('c.id')->flip();

        return [
            'data' => $rows->map(fn ($row) => [
                'unit_id' => $row->unit_id, 'card_id' => $row->card_id, 'sn' => $row->serial_no, 'psn' => $row->psn,
                'serial' => $row->serial_no ?? $row->psn, 'unit_status' => $row->unit_status,
                'order_id' => $row->order_id, 'order_no' => $row->order_no, 'line_id' => $row->line_id, 'line_name' => $row->line_name,
                'product_code' => $row->product_code, 'product_name' => $row->product_name,
                'spot_check_count' => (int) $counts->get($row->card_id, 0), 'has_open_hold' => $held->has($row->card_id),
                'updated_at' => $row->updated_at,
            ])->all(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
            'lines' => $lines->all(),
        ];
    }

    public function lookupBySerial(User $actor, string $query, bool $includeAllSteps = false): array
    {
        Execution::authorize($actor, Execution::QUALITY);
        $query = app(UnitSerialisation::class)->normalize($query);
        abort_if($query === null || $query === '', 404);
        $units = SerialUnit::where('tenant_id', $actor->tenant_id)
            ->whereIn('work_order_id', WorkOrder::forUser($actor)->where('tenant_id', $actor->tenant_id)->select('id'));
        $unit = (clone $units)->where('serial_no', $query)->first() ?? $units->where('psn', $query)->latest('id')->firstOrFail();

        return $this->unitDetail($actor, $unit->id, includeAllSteps: $includeAllSteps);
    }

    public function unitDetail(User $actor, int $serialUnitId, ?int $stepNo = null, ?int $cycle = null, bool $includeAllSteps = false): array
    {
        Execution::authorize($actor, Execution::QUALITY);
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($serialUnitId);
        $order = Execution::order($unit->work_order_id, $actor, lock: false);
        Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '该整机已报废或已发运，无法进行过程检验。');
        $card = $this->cards($actor)->where('u.id', $unit->id)->first();
        Execution::require($card !== null, '请先在逐台生产页面给这台设备登记上线。');
        $data = $this->preload($actor, collect([$card]));
        $plan = $data['plans'][$card->release_id];
        $available = Execution::orderBlocker($order) === null && ! MaterialLotStopService::holds($unit);
        $steps = $this->steps($card, $data, detail: true, available: $available, includeAllSteps: $includeAllSteps);
        Execution::require($steps !== [], '该整机没有过程检验工序。');
        $records = $this->inspections->ipqcRecords($card, $actor, newestFirst: true);
        $spotCountByStep = $records->countBy('step_no');
        foreach ($steps as $index => $row) {
            $steps[$index]['spot_check_count'] = $spotCountByStep[(int) $row['step_no']] ?? 0;
        }
        $stepNames = array_column($steps, 'step_name', 'step_no') + array_column($plan['steps'], 'name', 'number');
        $priority = ['ipqc_ng' => 0, 'ready_for_ipqc' => 1, 'held' => 2, 'waiting_self' => 3];
        if ($stepNo !== null) {
            $active = collect($steps)->firstWhere('step_no', $stepNo);
        } elseif ($includeAllSteps) {
            $active = collect($steps)->sortBy(function ($row) use ($priority) {
                $completed = $row['queue_state'] === 'completed';
                $rank = $priority[$row['queue_state']] ?? ($completed ? 5 : ($row['reached'] ? 4 : 6));

                return [$rank, $completed ? -$row['step_no'] : $row['step_no']];
            })->first();
        } else {
            $active = collect($steps)->sortBy(fn ($row) => $priority[$row['queue_state']] ?? 4)->first();
        }
        abort_unless($active, 404);
        abort_if($cycle !== null && $cycle !== $active['cycle'], 409, '检验轮次已变更，请刷新后重试。');
        $step = Execution::unitStep($plan, $active['step_no']);
        $media = RouteSopMedia::forRelease($card->release_id, $actor->tenant_id, [$step]);
        $references = RouteSopMedia::references($step, $media, fn ($id) => route('mes-execution.sop-media',
            ['workOrder' => $order->id, 'media' => $id], false).'?unit_id='.$unit->id);
        $active['sop'] = [
            'instruction' => $step['instruction'] ?? null, 'safety_notes' => $step['safety_notes'] ?? null,
            'ppe' => $step['ppe'] ?? [], 'tools' => $step['tools'] ?? [], 'consumables' => $step['consumables'] ?? [],
            'media' => array_map(fn ($row) => [...$row, 'thumb_url' => $row['url'].'&thumb=1'], $references),
        ];
        if ($active['has_sheets']) {
            $state = $this->inspections->getSheetState($card, $active['step_no'], $active['cycle']);
            $active['inspection'] = OrderTravelerController::presentSheetState($unit, $state, includeRecorders: true);
        } else {
            $active['inspection'] = [
                'sheets' => [], 'items' => [], 'ipqc_items' => [], 'evidences' => [], 'signatures' => [], 'previous_cycles' => [],
                'gate' => [
                    'ready' => true, 'summary' => '', 'missing_items' => [], 'missing_ipqc_items' => [], 'missing_photos' => [],
                    'ng_items' => [], 'ng_ipqc_items' => [], 'missing_signatures' => [], 'stale_signatures' => [], 'invalid_evidence' => [],
                ],
            ];
        }
        $active['spot_checks'] = $records->where('step_no', $active['step_no'])->values()->all();

        return [
            'unit_id' => $unit->id, 'step' => $active['step_no'], 'release' => $card->release_id,
            'order_no' => $order->order_no, 'line_name' => $card->line_name, 'product' => $card->product_name,
            'unit' => [...OrderTravelerController::unitData($unit), 'serial' => $unit->display_id],
            'order' => ['id' => $order->id, 'order_no' => $order->order_no, 'line_id' => $order->line_id,
                'line_name' => $card->line_name, 'product_code' => $card->product_code, 'product_name' => $card->product_name],
            'release_id' => $card->release_id, 'steps' => $steps, 'active_step' => $active,
            'unit_spot_checks' => $records->take(50)->map(fn ($row) => [
                ...$row, 'step_name' => $stepNames[$row['step_no']] ?? null,
            ])->all(),
        ];
    }

    private function cards(User $actor): Builder
    {
        return DB::table('execution_cards as c')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->join('work_orders as o', 'o.id', '=', 'c.work_order_id')
            ->join('execution_releases as r', 'r.id', '=', 'c.release_id')
            ->join('product_revisions as v', 'v.id', '=', 'r.product_revision_id')
            ->join('product_types as p', 'p.id', '=', 'v.product_type_id')
            ->join('lines as l', 'l.id', '=', 'o.line_id')
            ->whereColumn('u.work_order_id', 'o.id')->where('o.tenant_id', $actor->tenant_id)
            ->where('u.tenant_id', $actor->tenant_id)->where('p.tenant_id', $actor->tenant_id)->where('l.tenant_id', $actor->tenant_id)
            ->select(['c.id', 'c.ordinal', 'c.work_order_id', 'c.release_id', 'c.serial_unit_id', 'c.batch_id', 'c.cycle', 'c.operation_cycles',
                'c.fqc_at', 'c.created_at', 'c.updated_at', 'o.order_no', 'o.line_id', 'l.name as line_name', 'p.code as product_code', 'p.name as product_name',
                'u.serial_no', 'u.psn', 'u.status as unit_status', 'u.extra_data']);
    }

    private function candidateCards(User $actor, array $filters): Builder
    {
        // Batch equivalent of Execution::orderBlocker. WorkOrder::isBlocked queries both order and line issues.
        $orders = WorkOrder::forUser($actor)->where('tenant_id', $actor->tenant_id)->whereNotNull('execution_release_id')
            ->whereNotIn('status', [WorkOrder::STATUS_CHANGE_HOLD, WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_REJECTED])
            ->where(fn ($q) => $q->whereNull('planned_start_at')->orWhere('planned_start_at', '<=', now()))
            ->whereDoesntHave('issues', fn ($q) => $q->blocking())
            ->whereNotExists(Issue::blocking()->where('blocks_line', true)
                ->whereHas('productionDowntime', fn ($q) => $q->whereColumn('line_id', 'work_orders.line_id'))->select('id')->toBase());
        $search = trim($filters['q'] ?? '');

        return $this->cards($actor)->whereIn('o.id', $orders->select('id'))
            ->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)->whereNotIn('u.id', MaterialLotStopService::heldUnits())
            ->when($filters['line_id'] ?? null, fn ($q, $line) => $q->where('o.line_id', $line))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereContains('u.serial_no', $search)
                ->orWhereContains('u.psn', $search)->orWhereContains('o.order_no', $search)));
    }

    private function queueCards(User $actor, array $filters): Builder
    {
        // Plain routes are still available for manual spot checks and history.
        // Test the frozen steps once per release, before loading any evidence.
        $steps = DB::getDriverName() === 'pgsql'
            ? "jsonb_array_elements(CASE WHEN jsonb_typeof(plan::jsonb->'steps') = 'array' THEN plan::jsonb->'steps' ELSE '[]'::jsonb END) AS step(value)"
            : "json_each(CASE WHEN json_type(plan, '$.steps') = 'array' THEN plan ELSE '{\"steps\":[]}' END, '$.steps') AS step";
        $releases = DB::table('execution_releases')->select('id')
            ->whereExists(fn ($q) => $q->fromRaw($steps)
                ->whereRaw("CAST(step.value->>'ipqc_every' AS TEXT) NOT IN ('', '0', 'false')")
                ->orWhereRaw("CAST(step.value->>'ipqc_daily_first' AS TEXT) IN ('1', 'true')")
                ->whereJsonTextContains('step.value', InspectionDefinition::KIND, 'or'));

        return $this->candidateCards($actor, $filters)->whereNull('c.completed_at')
            ->where('o.status', '!=', WorkOrder::STATUS_DONE)->whereIn('c.release_id', $releases);
    }

    private function collectQueueEntries(User $actor, array $filters, array $states, int $page, int $perPage): array
    {
        $counts = array_fill_keys(array_keys(self::PRIORITY), 0);
        $limit = $page * $perPage;
        // The heap removes the worst row first, preserving the existing global
        // order across card chunks. On deep pages keep only compact sort keys.
        $ranked = new class extends SplPriorityQueue
        {
            public function compare(mixed $a, mixed $b): int
            {
                return ($a[0] <=> $b[0]) ?: ($b[1] <=> $a[1]) ?: ($b[2] <=> $a[2]) ?: ($a[3] <=> $b[3]);
            }
        };
        $query = $this->queueCards($actor, $filters);
        (clone $query)->chunkById(250, function (Collection $cards) use ($actor, $states, $ranked, $limit, &$counts) {
            $data = $this->preload($actor, $cards);
            foreach ($cards as $card) {
                foreach ($this->steps($card, $data) as $row) {
                    $state = $row['queue_state'];
                    $counts[$state]++;
                    if (! in_array($state, $states, true)) {
                        continue;
                    }
                    $key = [self::PRIORITY[$state], $row['updated_at'], $row['card_id'], $row['step_no']];
                    $ranked->insert($limit <= 500 ? $row : $key, $key);
                    if ($ranked->count() > $limit) {
                        $ranked->extract();
                    }
                }
            }
        }, 'c.id', 'id');

        $rows = [];
        while ($ranked->count() > $limit - $perPage) {
            $rows[] = $ranked->extract();
        }
        $rows = array_reverse($rows);
        if ($limit > 500 && $rows !== []) {
            $cards = $query->whereIn('c.id', array_unique(array_column($rows, 2)))->get();
            $data = $this->preload($actor, $cards);
            $byStep = $cards->flatMap(fn ($card) => $this->steps($card, $data))
                ->whereInStrict('queue_state', $states)->keyBy(fn ($row) => $row['card_id'].':'.$row['step_no']);
            $rows = array_values(array_filter(array_map(fn ($key) => $byStep->get($key[2].':'.$key[3]), $rows)));
        }

        return [$counts, $rows];
    }

    private static function key(object $row): string
    {
        return $row->card_id.':'.$row->step_no.':'.$row->cycle;
    }

    private function plans(Collection $cards): Collection
    {
        return DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())
            ->pluck('plan', 'id')->map(fn ($plan) => json_decode($plan, true, flags: JSON_THROW_ON_ERROR));
    }

    /** Related IDs (materials, inspectors, stations) can outnumber the cards. */
    private function fetchIn(Collection $ids, callable $fetch): Collection
    {
        return $ids->filter()->unique()->chunk(500)->flatMap($fetch);
    }

    /** All callers load at most 250 cards, including both hold scopes together. */
    private function preload(User $actor, Collection $cards, ?Collection $plans = null, ?Collection $steps = null, ?Collection $done = null): array
    {
        $ids = $cards->pluck('id');
        $summary = $done !== null;
        $plans ??= $this->plans($cards);
        $steps ??= $plans->flatMap(fn ($plan) => $plan['steps']);
        $sheets = $steps->filter(fn ($step) => ProcessInspectionService::sheets(StationActionSequence::actions($step)) !== []);
        $kinds = $sheets->flatMap(fn ($step) => array_column(StationActionSequence::actions($step), 'kind'))->unique();
        $stations = $summary ? collect() : $this->fetchIn(
            $steps->flatMap(fn ($step) => $step['stations'] ?? [$step['station'] ?? null]),
            fn ($stationIds) => Workstation::withTrashed()->where('tenant_id', $actor->tenant_id)
                ->whereIn('line_id', $cards->pluck('line_id')->unique())->whereIn('id', $stationIds)
                ->get(['id', 'code', 'name', 'line_id'])
        )->keyBy('id');
        $forCards = fn ($table) => DB::table($table)->whereIn('card_id', $ids);
        $active = fn ($table) => $forCards($table)->whereNull('invalidated_at');
        $inspection = fn ($query, array $columns) => $summary
            ? $this->fetchIn($sheets->pluck('number'), fn ($numbers) => (clone $query)->whereIn('step_no', $numbers)->get($columns))
            : $query->get($columns);
        $passes = $inspection($active('execution_passes')->when($summary, fn ($q) => $q->whereNull('finished_at')),
            ['card_id', 'step_no', 'cycle', 'finished_at', 'started_at', 'started_by', 'production_record']);
        $claims = $summary && ! $steps->contains(fn ($step) => isset($step['stations'])) ? collect()
            : $forCards('execution_station_claims')->where(fn ($q) => $q->whereNull('released_at')->orWhereNotNull('finished_at'))->get();
        $holds = DB::table('execution_holds')->whereNull('cleared_at')
            ->where(fn ($q) => $q->whereIn('card_id', $ids)->orWhere(fn ($q) => $q->whereNull('card_id')
                ->whereIn('batch_id', $cards->pluck('batch_id')->unique())))->latest('id')->get();
        $results = $sheets->isEmpty() ? collect() : $inspection($active(ProcessInspectionService::RESULTS)->orderBy('item_id')->orderBy('inspector_role'),
            ['card_id', 'step_no', 'cycle', 'action_id', 'item_id', 'inspector_role', 'numeric_value', 'numeric_value_scaled',
                'text_value', 'note', 'verdict', 'recorded_by', 'recorded_at', 'updated_at']);
        $evidence = $sheets->isEmpty() ? collect() : $inspection($active(ProcessInspectionService::EVIDENCE)->orderBy('item_id')->orderBy('sha256'),
            ['card_id', 'step_no', 'cycle', 'action_id', 'item_id', 'sha256', 'uploaded_at']);
        $signatures = $sheets->isEmpty() ? collect() : $inspection($active(ProcessInspectionService::SIGNATURES)->latest('id'),
            ['card_id', 'step_no', 'cycle', 'action_id', 'role_type', 'payload_digest', 'signed_at', 'invalidated_at']);
        $users = $summary ? collect() : $this->fetchIn(
            $results->pluck('recorded_by')->concat($claims->pluck('claimed_by'))->concat($passes->pluck('started_by')),
            fn ($userIds) => User::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', $userIds)->get(['id', 'name'])
        )->pluck('name', 'id');
        $concessions = $sheets->isEmpty() ? collect() : $forCards('execution_holds')->whereNotNull('cleared_at')
            ->where(['kind' => ProcessInspectionService::HOLD_KIND, 'disposition_type' => 'concession'])->latest('id')->get();
        $data = [
            'ipqc' => IpqcRequirement::load($cards, $steps),
            'plans' => $plans, 'stations' => $stations, 'users' => $users,
            'labels' => $forCards('execution_unit_labels')->get(['card_id', 'serial_no', 'confirmed_at'])->keyBy('card_id'),
            'done' => $done ?? $passes->whereNotNull('finished_at')->groupBy('card_id'),
            'passes' => $passes->keyBy(self::key(...)), 'claims' => $claims->keyBy(self::key(...)),
            'holds' => $holds->whereNotNull('card_id')->groupBy('card_id'),
            'batch_holds' => $holds->whereNull('card_id')->groupBy('batch_id'),
            'reworks' => $forCards('execution_reworks')->whereNull('closed_at')->get()->keyBy('card_id'),
            'concessions' => $concessions->groupBy(fn ($h) => $h->card_id.':'.$h->step_no.':'.$h->inspection_cycle),
            'approvals' => $this->fetchIn($concessions->pluck('id'), fn ($holdIds) => $forCards('execution_signatures')
                ->where('action', 'clear-hold')->whereIn('hold_id', $holdIds)
                ->get(['hold_id', 'card_id', 'user_id', 'payload_digest']))->groupBy('hold_id'),
            'results' => $results->groupBy(self::key(...)), 'evidence' => $evidence->groupBy(self::key(...)),
            'signatures' => $signatures->groupBy(self::key(...)),
            'signers' => ! $sheets->contains(fn ($step) => ! empty($step['traveler']['signers'])) ? collect() : $forCards('execution_route_tasks')->where('kind', 'signer')
                ->get(['card_id', 'step_no', 'cycle', 'task_key'])->groupBy(self::key(...)),
        ];
        if ($kinds->contains('device_test')) {
            $data['tests'] = $forCards('execution_tests')->latest('tested_at')->latest('id')
                ->get(['card_id', 'step_no', 'cycle', 'source', 'verdict'])->groupBy(self::key(...));
            $data['review'] = DB::table('execution_test_reports as r')->join('execution_test_tasks as t', 't.id', '=', 'r.task_id')
                ->whereIn('t.card_id', $ids)->where('r.status', 'review')->get(['t.card_id', 't.step_no', 't.cycle'])->keyBy(self::key(...));
        }
        if ($kinds->contains('material_bind')) {
            $data['inventory'] = $this->inventory($actor, $cards->pluck('serial_unit_id'));
        }
        if ($kinds->contains('pack_to_stock')) {
            $data['packed'] = SerialUnit::where('tenant_id', $actor->tenant_id)
                ->whereIn('id', $cards->whereNotNull('fqc_at')->pluck('serial_unit_id'))
                ->with(['pallet', 'carton.pallet'])->get()->filter(fn ($unit) => app(FinishedGoodsService::class)->packageStatus($unit)['state'] === 'sealed')
                ->keyBy('id');
        }

        return $data;
    }

    /** The installed-part subset of StepMaterials::forOrder, across all candidate orders. */
    private function inventory(User $actor, Collection $units): array
    {
        $parts = DB::table('serial_unit_components as b')->leftJoin('batch_steps as s', 's.id', '=', 'b.batch_step_id')
            ->whereIn('b.serial_unit_id', $units)->whereNull('b.unbound_at')
            ->get(['b.serial_unit_id', 'b.material_id', 'b.material_lot_id', 'b.component_serial_unit_id', 'b.quantity',
                'b.substitute_approval_id', 'b.actual_revision', 's.step_number']);
        $lots = $this->fetchIn($parts->pluck('material_lot_id'), fn ($ids) => MaterialLot::where('tenant_id', $actor->tenant_id)
            ->whereIn('id', $ids)->whereIn('status', [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED])
            ->whereNotIn('id', MaterialLotStopService::stoppedLots())->get(['id', 'material_id', 'inspection_id', 'extra_data']));
        $revisions = $this->fetchIn($lots->pluck('inspection_id'), fn ($ids) => PurchaseReceipt::where('tenant_id', $actor->tenant_id)
            ->whereIn('inspection_id', $ids)->get(['material_revision', 'inspection_id']))->pluck('material_revision', 'inspection_id');

        return [
            'installed' => $parts->groupBy('serial_unit_id'),
            'lotInfo' => $lots->keyBy('id')->map(fn ($lot) => ['qualified' => true, 'key' => json_encode([
                $lot->material_id, $revisions->get($lot->inspection_id) ?? ($lot->extra_data['revision'] ?? null),
            ], JSON_THROW_ON_ERROR)]),
            'approvals' => $this->fetchIn($parts->pluck('substitute_approval_id'), fn ($ids) => DB::table('execution_substitute_approvals')
                ->where('tenant_id', $actor->tenant_id)->whereIn('id', $ids)->get())->keyBy('id'),
            'serials' => $this->fetchIn($parts->pluck('component_serial_unit_id'), fn ($ids) => SerialUnit::where('tenant_id', $actor->tenant_id)
                ->whereIn('id', $ids)->get(['id', 'extra_data']))->keyBy('id'),
        ];
    }

    private function steps(object $card, array $data, bool $detail = false, bool $available = true, bool $includeAllSteps = false, bool $countOnly = false): array
    {
        $plan = $data['plans'][$card->release_id];
        $label = $data['labels']->get($card->id);
        $confirmed = $label?->confirmed_at && $label->serial_no === $card->serial_no && $card->serial_no === $card->psn;
        $extra = json_decode($card->extra_data ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $holds = $data['holds']->get($card->id, collect())->concat($data['batch_holds']->get($card->batch_id, []));
        $work = $data['reworks']->get($card->id);
        $labelReady = ! UnitLabelService::required($plan) || $confirmed;
        $available = $available && ($work?->status === 'awaiting_retest' || empty($extra['hold'])) && $labelReady;
        if (! $available && ! $detail) {
            return [];
        }
        $finished = $data['done']->get($card->id, collect())->keyBy('step_no');
        $done = $finished->keys()->all();
        $ready = array_column(Execution::readyAfter($plan, $done), 'number');
        $rows = [];
        foreach (Execution::unitSteps($plan) as $step) {
            $number = $step['number'];
            // A later linear rework advances the card cycle but preserves earlier completed passes.
            $stepFinished = $finished->has($number);
            $cycle = $stepFinished ? (int) $finished[$number]->cycle : Execution::stepCycle($card, $number);
            $key = $card->id.':'.$number.':'.$cycle;
            $hold = $holds->first(fn ($h) => $h->card_id === $card->id && $h->kind === ProcessInspectionService::HOLD_KIND
                && (int) $h->step_no === $number && (int) $h->inspection_cycle === $cycle);
            $reinspection = ! $stepFinished && $work && $work->status === 'awaiting_retest'
                && ($number === $work->target_step || $finished->has($work->target_step))
                && Execution::allowsRetestStep($plan, $work, $number);
            $held = $hold !== null && ! $reinspection;
            $blocked = $reinspection
                ? Execution::hasUnrelatedReworkHold($holds, $work, $extra['hold'] ?? null)
                : ($work || $holds->isNotEmpty() || $card->unit_status === SerialUnit::STATUS_BLOCKED);
            $readyStep = in_array($number, $ready, true);
            $eligible = $available && ! $blocked && $readyStep;
            if (! $detail && ! $eligible && ($countOnly || ! ($held && ! $work))) {
                continue;
            }
            $sheets = ProcessInspectionService::sheets(StationActionSequence::actions($step));
            $reason = $eligible ? $data['ipqc']->reason($card, $step, $cycle) : null;
            if ($sheets === [] && $reason === null && ! $includeAllSteps
                && ! ($detail && (! empty($step['ipqc_every']) || ! empty($step['ipqc_daily_first'])))) {
                continue;
            }
            $claim = $data['claims']->get($key);
            $stationId = isset($step['stations']) ? $claim?->workstation_id : (int) $step['station'];
            $station = $data['stations']->get($stationId);
            if ($station && $station->line_id !== $card->line_id) {
                $station = null;
            }
            $pass = $data['passes']->get($key);
            $stats = $this->inspectionStats($sheets, $key, $data);
            if ($reason !== null) {
                $stats['relevant'] = true;
                $stats['total_ipqc']++;
                $stats['pending_ipqc']++;
                $stats['actionable_ipqc'] += (int) ($stationId !== null);
            }
            if (! $detail && ! $stats['relevant']) {
                continue;
            }
            $eligible = $eligible && $stats['relevant'];
            $next = $eligible && $sheets !== [] ? $this->nextSheet($card, $plan, $step, $key, $data, $stats['checks'], $confirmed) : null;
            $state = match (true) {
                $stepFinished => 'completed',
                $held => 'held',
                ! $eligible => 'unavailable',
                $stats['ng_count'] > 0 => 'ipqc_ng',
                $reason !== null && $stationId !== null => 'ready_for_ipqc',
                $stats['pending_ipqc'] === 0 && ! $stats['needs_mutual_sign'] => 'completed',
                $stationId !== null && $next !== null && ($next['actionable_ipqc'] > 0
                    || ($next['needs_mutual_sign'] && ! $next['missing_items'] && ! $next['missing_ipqc'] && ! $next['missing_photos'])) => 'ready_for_ipqc',
                default => 'waiting_self',
            };
            if (! $detail && ! isset(self::PRIORITY[$state])) {
                continue;
            }
            if ($countOnly) {
                if (in_array($state, self::ACTIONABLE, true)) {
                    $rows[] = $number;
                }

                continue;
            }
            $operator = $stats['recorder'] ?? $pass?->started_by ?? $claim?->claimed_by;
            unset($stats['recorder'], $stats['checks'], $stats['relevant']);
            $row = [
                'card_id' => $card->id, 'unit_id' => $card->serial_unit_id, 'order_id' => $card->work_order_id, 'order_no' => $card->order_no,
                'line_id' => $card->line_id, 'line_name' => $card->line_name, 'product_code' => $card->product_code, 'product_name' => $card->product_name,
                'serial' => $card->serial_no ?? $card->psn, 'sn' => $card->serial_no, 'psn' => $card->psn,
                'step_no' => $number, 'step_name' => $step['name'].($reason === null ? '' : ' · '.$reason),
                'ipqc_reason' => $reason, 'cycle' => $cycle,
                'station_id' => $stationId, 'station_code' => $station?->code, 'station_name' => $station?->name,
                'reinspection' => $reinspection, 'queue_state' => $state, 'sequence_ready' => $next !== null || ($reason !== null && $stationId !== null),
                ...$stats, 'operator_name' => $data['users']->get($operator),
                'updated_at' => max($stats['updated_at'], $hold?->created_at, $pass?->started_at, $claim?->claimed_at, $card->updated_at, $card->created_at),
            ];
            if ($detail) {
                $row['has_sheets'] = $sheets !== [];
                $row['reached'] = $stepFinished || $readyStep;
                $row['spot_check_blocker'] = match (true) {
                    ! $labelReady => '整机标签尚未确认，暂不可登记现场抽检。',
                    ! $row['reached'] => '整机还未到达该工序。',
                    $stationId === null => '本工序尚未被操作工认领工位，暂不可登记现场抽检。',
                    default => null,
                };
                $row['can_spot_check'] = $row['spot_check_blocker'] === null;
                $row['editable'] = ! $held && $eligible && ! $stepFinished && $stationId !== null;
                $row['hold'] = $hold ? ['id' => $hold->id, 'reason' => $hold->reason,
                    'inspection_failures' => json_decode($hold->inspection_failures ?? '[]', true, flags: JSON_THROW_ON_ERROR)] : null;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function inspectionStats(array $sheets, string $key, array $data): array
    {
        $stats = [
            'total_ipqc' => 0, 'self_recorded_ipqc' => 0, 'completed_ipqc' => 0, 'actionable_ipqc' => 0,
            'ng_self' => 0, 'ng_ipqc' => 0, 'missing_photos' => 0, 'missing_items' => 0,
            'needs_mutual_sign' => false, 'relevant' => false, 'recorder' => null, 'updated_at' => null,
        ];
        if ($sheets === []) {
            return [...$stats, 'checks' => [], 'pending_ipqc' => 0, 'ng_count' => 0];
        }
        $results = $data['results']->get($key, collect());
        $photos = $data['evidence']->get($key, collect());
        $signatures = $data['signatures']->get($key, collect());
        $self = $results->where('inspector_role', 'self')->where('verdict', '!=', 'pending')->sortByDesc('recorded_at');
        $stats['recorder'] = $self->first()?->recorded_by;
        $stats['updated_at'] = max($results->max('updated_at'), $results->max('recorded_at'), $photos->max('uploaded_at'), $signatures->max('signed_at'));
        $hold = $data['concessions']->get($key)?->first();
        $checks = $digests = $gates = [];
        foreach ($sheets as $action) {
            $id = $action['id'];
            $sheet = $action['parameters'];
            $values = $results->where('action_id', $id);
            $evidence = $photos->where('action_id', $id);
            $signed = $signatures->where('action_id', $id);
            $digest = $signed->isEmpty() ? null : $this->inspections->digestFromRows($values, $evidence);
            if ($hold) {
                $digests[$id] = $this->inspections->digestFromRows($values, $evidence, selfOnly: true);
            }
            $gates[$id] = $this->inspections->sheetChecks($action, $values, $evidence->pluck('item_id')->flip()->all(),
                $signed, $digest);
            $checks[$id] = ['actionable_ipqc' => 0, 'relevant' => in_array('mutual', InspectionDefinition::roles($sheet), true)];
            $recorded = $self->where('action_id', $id)->keyBy('item_id');
            $verified = $values->where('inspector_role', 'ipqc')->where('verdict', '!=', 'pending')->keyBy('item_id');
            foreach ($sheet['items'] as $item) {
                if (($item['ipqc_verify'] ?? false) !== true) {
                    continue;
                }
                $checks[$id]['relevant'] = true;
                $stats['total_ipqc']++;
                $hasSelf = $recorded->has($item['id']);
                $ipqc = $verified->get($item['id']);
                $stats['self_recorded_ipqc'] += (int) $hasSelf;
                $stats['completed_ipqc'] += (int) ($ipqc !== null);
                $checks[$id]['actionable_ipqc'] += (int) ($hasSelf && (! $ipqc || $ipqc->verdict === 'ng'));
            }
        }

        $conceded = [];
        if ($hold) {
            $digest = $this->inspections->concessionDigest($hold, (int) $hold->inspection_cycle, $digests);
            if ($data['approvals']->get($hold->id, collect())->contains(fn ($signature) => $signature->card_id === $hold->card_id
                && $signature->user_id === $hold->concession_approved_by && hash_equals($signature->payload_digest, $digest))) {
                $conceded = json_decode($hold->inspection_failures, true, flags: JSON_THROW_ON_ERROR);
            }
        }
        foreach ($gates as $id => $issues) {
            $issues['ng_items'] = array_filter($issues['ng_items'] ?? [], fn ($item) => ! in_array($item, $conceded, true));
            $missing = [...($issues['missing_signatures'] ?? []), ...($issues['stale_signatures'] ?? [])];
            $checks[$id] += [
                'done' => ! array_filter($issues),
                'missing_items' => count($issues['missing_items'] ?? []),
                'missing_ipqc' => count($issues['missing_ipqc_items'] ?? []),
                'missing_photos' => count($issues['missing_photos'] ?? []),
                'needs_mutual_sign' => in_array('mutual', array_column($missing, 'role_type'), true),
            ];
            $stats['ng_self'] += count($issues['ng_items']);
            $stats['ng_ipqc'] += count($issues['ng_ipqc_items'] ?? []);
            $stats['actionable_ipqc'] += $checks[$id]['actionable_ipqc'];
            $stats['missing_photos'] += $checks[$id]['missing_photos'];
            $stats['missing_items'] += $checks[$id]['missing_items'];
            $stats['needs_mutual_sign'] = $stats['needs_mutual_sign'] || $checks[$id]['needs_mutual_sign'];
            $stats['relevant'] = $stats['relevant'] || $checks[$id]['relevant'];
        }

        return [...$stats, 'checks' => $checks, 'pending_ipqc' => $stats['total_ipqc'] - $stats['completed_ipqc'],
            'ng_count' => $stats['ng_self'] + $stats['ng_ipqc']];
    }

    private function nextSheet(object $card, array $plan, array $step, string $key, array $data, array $checks, bool $confirmed): ?array
    {
        $pass = $data['passes']->get($key);
        $record = json_decode($pass->production_record ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $signers = $data['signers']->get($key, collect())->pluck('task_key')->all();
        $rows = $this->sequence->rows($step, $record, $signers, function ($kind, $action) use ($card, $plan, $step, $key, $data, $checks, $confirmed, $pass, $record) {
            return match ($kind) {
                InspectionDefinition::KIND => $checks[$action['id']]['done'],
                'unit_label_confirm' => $confirmed,
                UnitProductionService::BIND_FINAL_SN => $card->serial_no !== null,
                'timed_operation' => (bool) (array_key_exists('timed_action_at', $record) ? $record['timed_action_at'] : $pass?->started_at),
                'device_test' => $this->testsComplete($step, $key, $data),
                'material_bind' => StationActionSequence::materialComplete($step, $record,
                    app(StepMaterials::class)->progress($plan, $step['number'], $card->serial_unit_id, $data['inventory'])),
                'pack_to_stock' => $data['packed']->has($card->serial_unit_id),
                'finish_step' => (bool) $pass?->finished_at,
                default => false,
            };
        });
        foreach ($rows as $row) {
            if ($row['state'] !== 'done') {
                return $row['kind'] === InspectionDefinition::KIND && ! $row['recorded'] && $checks[$row['id']]['relevant']
                    ? $checks[$row['id']] : null;
            }
        }

        return null;
    }

    private function testsComplete(array $step, string $key, array $data): bool
    {
        $tests = $data['tests']->get($key, collect());
        if (! TestReportPolicy::configured($step)) {
            return $tests->first()?->verdict === TestRun::PASS;
        }
        $needed = $step['test_report']['min_reports'];
        $latest = $tests->take($needed);

        return ! $data['review']->has($key) && $latest->count() === $needed && $latest->pluck('source')->unique()->count() === 1
            && $latest->every(fn ($test) => $test->verdict === TestRun::PASS
                && in_array($test->source, [$step['test_report']['mode'], 'simulation'], true));
    }
}
