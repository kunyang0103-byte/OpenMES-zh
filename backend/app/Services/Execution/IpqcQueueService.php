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

        return $this->collectQueueEntries($actor)->whereInStrict('queue_state', self::ACTIONABLE)->count();
    }

    public function queue(User $actor, array $filters): array
    {
        Execution::authorize($actor, Execution::QUALITY);
        $entries = $this->collectQueueEntries($actor, $filters);
        $counts = array_replace(array_fill_keys(array_keys(self::PRIORITY), 0), $entries->countBy('queue_state')->all());
        $counts['actionable'] = $counts['ready_for_ipqc'] + $counts['ipqc_ng'];
        $counts['all'] = $entries->count();
        $states = match ($filters['status'] ?? 'actionable') {
            'ready' => ['ready_for_ipqc'],
            'ng' => ['ipqc_ng'],
            'waiting_self', 'held' => [$filters['status']],
            'all' => array_keys(self::PRIORITY),
            default => self::ACTIONABLE,
        };
        $rows = $entries->whereInStrict('queue_state', $states)->sort(fn ($a, $b) => (self::PRIORITY[$a['queue_state']] <=> self::PRIORITY[$b['queue_state']])
            ?: ($b['updated_at'] <=> $a['updated_at']) ?: ($b['card_id'] <=> $a['card_id']) ?: ($a['step_no'] <=> $b['step_no']));
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 25);
        $total = $rows->count();
        $lines = Line::where('tenant_id', $actor->tenant_id)
            ->whereIn('id', WorkOrder::forUser($actor)->where('tenant_id', $actor->tenant_id)
                ->whereNotNull('execution_release_id')->select('line_id'))
            ->orderBy('name')->orderBy('id')->get(['id', 'code', 'name']);

        return [
            'data' => $rows->forPage($page, $perPage)->values()->all(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
            'counts' => $counts, 'lines' => $lines->all(),
        ];
    }

    public function lookupBySerial(User $actor, string $query): array
    {
        Execution::authorize($actor, Execution::QUALITY);
        $query = app(UnitSerialisation::class)->normalize($query);
        abort_if($query === null || $query === '', 404);
        $units = SerialUnit::where('tenant_id', $actor->tenant_id)
            ->whereIn('work_order_id', WorkOrder::forUser($actor)->where('tenant_id', $actor->tenant_id)->select('id'));
        $unit = (clone $units)->where('serial_no', $query)->first() ?? $units->where('psn', $query)->latest('id')->firstOrFail();

        return $this->unitDetail($actor, $unit->id);
    }

    public function unitDetail(User $actor, int $serialUnitId, ?int $stepNo = null, ?int $cycle = null): array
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
        $steps = $this->steps($card, $data, detail: true, available: $available);
        Execution::require($steps !== [], '该整机没有过程检验工序。');
        $priority = ['ipqc_ng' => 0, 'ready_for_ipqc' => 1, 'held' => 2, 'waiting_self' => 3];
        $active = $stepNo === null
            ? collect($steps)->sortBy(fn ($row) => $priority[$row['queue_state']] ?? 4)->first()
            : collect($steps)->firstWhere('step_no', $stepNo);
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
        $state = $this->inspections->getSheetState($card, $active['step_no'], $active['cycle']);
        $active['inspection'] = OrderTravelerController::presentSheetState($unit, $state, includeRecorders: true);

        return [
            'unit_id' => $unit->id, 'step' => $active['step_no'], 'release' => $card->release_id,
            'order_no' => $order->order_no, 'line_name' => $card->line_name, 'product' => $card->product_name,
            'unit' => [...OrderTravelerController::unitData($unit), 'serial' => $unit->display_id],
            'order' => ['id' => $order->id, 'order_no' => $order->order_no, 'line_id' => $order->line_id,
                'line_name' => $card->line_name, 'product_code' => $card->product_code, 'product_name' => $card->product_name],
            'release_id' => $card->release_id, 'steps' => $steps, 'active_step' => $active,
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
            ->select(['c.id', 'c.work_order_id', 'c.release_id', 'c.serial_unit_id', 'c.batch_id', 'c.cycle', 'c.operation_cycles',
                'c.fqc_at', 'c.created_at', 'c.updated_at', 'o.order_no', 'o.line_id', 'l.name as line_name', 'p.code as product_code', 'p.name as product_name',
                'u.serial_no', 'u.psn', 'u.status as unit_status', 'u.extra_data']);
    }

    private function collectQueueEntries(User $actor, array $filters = []): Collection
    {
        // Batch equivalent of Execution::orderBlocker. WorkOrder::isBlocked queries both order and line issues.
        $orders = WorkOrder::forUser($actor)->where('tenant_id', $actor->tenant_id)->whereNotNull('execution_release_id')
            ->whereNotIn('status', [WorkOrder::STATUS_CHANGE_HOLD, WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_REJECTED])
            ->where(fn ($q) => $q->whereNull('planned_start_at')->orWhere('planned_start_at', '<=', now()))
            ->whereDoesntHave('issues', fn ($q) => $q->blocking())
            ->whereNotExists(Issue::blocking()->where('blocks_line', true)
                ->whereHas('productionDowntime', fn ($q) => $q->whereColumn('line_id', 'work_orders.line_id'))->select('id')->toBase());
        $search = trim($filters['q'] ?? '');
        $cards = $this->cards($actor)->whereIn('o.id', $orders->select('id'))
            ->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)->whereNotIn('u.id', MaterialLotStopService::heldUnits())
            ->when($filters['line_id'] ?? null, fn ($q, $line) => $q->where('o.line_id', $line))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereContains('u.serial_no', $search)
                ->orWhereContains('u.psn', $search)->orWhereContains('o.order_no', $search)))->get();
        if ($cards->isEmpty()) {
            return collect();
        }
        $data = $this->preload($actor, $cards);

        return $cards->flatMap(fn ($card) => $this->steps($card, $data));
    }

    private static function key(object $row): string
    {
        return $row->card_id.':'.$row->step_no.':'.$row->cycle;
    }

    private function preload(User $actor, Collection $cards): array
    {
        $ids = $cards->pluck('id');
        $plans = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())
            ->pluck('plan', 'id')->map(fn ($plan) => json_decode($plan, true, flags: JSON_THROW_ON_ERROR));
        $steps = $plans->flatMap(fn ($plan) => $plan['steps']);
        $kinds = $steps->flatMap(fn ($step) => array_column(StationActionSequence::actions($step), 'kind'))->unique();
        $stations = Workstation::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->whereIn('line_id', $cards->pluck('line_id')->unique())
            ->whereIn('id', $steps->flatMap(fn ($step) => $step['stations'] ?? [$step['station'] ?? null])->filter()->unique())
            ->get(['id', 'code', 'name', 'line_id'])->keyBy('id');
        $forCards = fn ($table) => DB::table($table)->whereIn('card_id', $ids);
        $active = fn ($table) => $forCards($table)->whereNull('invalidated_at');
        $passes = $active('execution_passes')->get(['card_id', 'step_no', 'cycle', 'finished_at', 'started_at', 'started_by', 'production_record']);
        $claims = $forCards('execution_station_claims')->where(fn ($q) => $q->whereNull('released_at')->orWhereNotNull('finished_at'))->get();
        $holds = DB::table('execution_holds')->whereNull('cleared_at')
            ->where(fn ($q) => $q->whereIn('card_id', $ids)->orWhere(fn ($q) => $q->whereNull('card_id')
                ->whereIn('batch_id', $cards->pluck('batch_id')->unique())))->latest('id')->get();
        $results = $active(ProcessInspectionService::RESULTS)->orderBy('item_id')->orderBy('inspector_role')
            ->get(['card_id', 'step_no', 'cycle', 'action_id', 'item_id', 'inspector_role', 'numeric_value', 'numeric_value_scaled',
                'text_value', 'note', 'verdict', 'recorded_by', 'recorded_at', 'updated_at']);
        $evidence = $active(ProcessInspectionService::EVIDENCE)->orderBy('item_id')->orderBy('sha256')
            ->get(['card_id', 'step_no', 'cycle', 'action_id', 'item_id', 'sha256', 'uploaded_at']);
        $signatures = $active(ProcessInspectionService::SIGNATURES)->latest('id')
            ->get(['card_id', 'step_no', 'cycle', 'action_id', 'role_type', 'payload_digest', 'signed_at', 'invalidated_at']);
        $users = User::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', $results->pluck('recorded_by')
            ->concat($claims->pluck('claimed_by'))->concat($passes->pluck('started_by'))->filter()->unique())->pluck('name', 'id');
        $concessions = $forCards('execution_holds')->whereNotNull('cleared_at')
            ->where(['kind' => ProcessInspectionService::HOLD_KIND, 'disposition_type' => 'concession'])->latest('id')->get();
        $data = [
            'plans' => $plans, 'stations' => $stations, 'users' => $users,
            'labels' => $forCards('execution_unit_labels')->get(['card_id', 'serial_no', 'confirmed_at'])->keyBy('card_id'),
            'done' => $passes->whereNotNull('finished_at')->groupBy('card_id'),
            'passes' => $passes->keyBy(self::key(...)), 'claims' => $claims->keyBy(self::key(...)),
            'holds' => $holds->whereNotNull('card_id')->groupBy('card_id'),
            'batch_holds' => $holds->whereNull('card_id')->groupBy('batch_id'),
            'reworks' => $forCards('execution_reworks')->whereNull('closed_at')->get()->keyBy('card_id'),
            'concessions' => $concessions->groupBy(fn ($h) => $h->card_id.':'.$h->step_no.':'.$h->inspection_cycle),
            'approvals' => $forCards('execution_signatures')->where('action', 'clear-hold')->whereIn('hold_id', $concessions->pluck('id'))
                ->get(['hold_id', 'card_id', 'user_id', 'payload_digest'])->groupBy('hold_id'),
            'results' => $results->groupBy(self::key(...)), 'evidence' => $evidence->groupBy(self::key(...)),
            'signatures' => $signatures->groupBy(self::key(...)),
            'signers' => $forCards('execution_route_tasks')->where('kind', 'signer')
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
        $lots = MaterialLot::where('tenant_id', $actor->tenant_id)->whereIn('id', $parts->pluck('material_lot_id')->filter()->unique())
            ->whereIn('status', [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED])
            ->whereNotIn('id', MaterialLotStopService::stoppedLots())->get(['id', 'material_id', 'inspection_id', 'extra_data']);
        $revisions = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->whereIn('inspection_id', $lots->pluck('inspection_id')->filter()->unique())
            ->pluck('material_revision', 'inspection_id');

        return [
            'installed' => $parts->groupBy('serial_unit_id'),
            'lotInfo' => $lots->keyBy('id')->map(fn ($lot) => ['qualified' => true, 'key' => json_encode([
                $lot->material_id, $revisions->get($lot->inspection_id) ?? ($lot->extra_data['revision'] ?? null),
            ], JSON_THROW_ON_ERROR)]),
            'approvals' => DB::table('execution_substitute_approvals')->where('tenant_id', $actor->tenant_id)
                ->whereIn('id', $parts->pluck('substitute_approval_id')->filter()->unique())->get()->keyBy('id'),
            'serials' => SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('id', $parts->pluck('component_serial_unit_id')->filter()->unique())
                ->get(['id', 'extra_data'])->keyBy('id'),
        ];
    }

    private function steps(object $card, array $data, bool $detail = false, bool $available = true): array
    {
        $plan = $data['plans'][$card->release_id];
        $label = $data['labels']->get($card->id);
        $confirmed = $label?->confirmed_at && $label->serial_no === $card->serial_no && $card->serial_no === $card->psn;
        $extra = json_decode($card->extra_data ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $holds = $data['holds']->get($card->id, collect())->concat($data['batch_holds']->get($card->batch_id, []));
        $work = $data['reworks']->get($card->id);
        $available = $available && empty($extra['hold']) && (! UnitLabelService::required($plan) || $confirmed);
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
                && Execution::allowsRetestStep($plan, $work, $number);
            $held = $hold !== null && ! $reinspection;
            $blocked = $reinspection
                ? $this->hasUnrelatedHold($holds, $work)
                : ($work || $holds->isNotEmpty() || $card->unit_status === SerialUnit::STATUS_BLOCKED);
            $eligible = $available && ! $blocked && in_array($number, $ready, true);
            if (! $detail && ! $eligible && ! ($held && ! $work)) {
                continue;
            }
            $sheets = ProcessInspectionService::sheets(StationActionSequence::actions($step));
            if ($sheets === []) {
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
            if (! $detail && ! $stats['relevant']) {
                continue;
            }
            $eligible = $eligible && $stats['relevant'];
            $next = $eligible ? $this->nextSheet($card, $plan, $step, $key, $data, $stats['checks'], $confirmed) : null;
            $state = match (true) {
                $stepFinished => 'completed',
                $held => 'held',
                ! $eligible => 'unavailable',
                $stats['ng_count'] > 0 => 'ipqc_ng',
                $stats['pending_ipqc'] === 0 && ! $stats['needs_mutual_sign'] => 'completed',
                $stationId !== null && $next !== null && ($next['actionable_ipqc'] > 0
                    || ($next['needs_mutual_sign'] && ! $next['missing_items'] && ! $next['missing_ipqc'] && ! $next['missing_photos'])) => 'ready_for_ipqc',
                default => 'waiting_self',
            };
            if (! $detail && ! isset(self::PRIORITY[$state])) {
                continue;
            }
            $operator = $stats['recorder'] ?? $pass?->started_by ?? $claim?->claimed_by;
            unset($stats['recorder'], $stats['checks'], $stats['relevant']);
            $row = [
                'card_id' => $card->id, 'unit_id' => $card->serial_unit_id, 'order_id' => $card->work_order_id, 'order_no' => $card->order_no,
                'line_id' => $card->line_id, 'line_name' => $card->line_name, 'product_code' => $card->product_code, 'product_name' => $card->product_name,
                'serial' => $card->serial_no ?? $card->psn, 'sn' => $card->serial_no, 'psn' => $card->psn,
                'step_no' => $number, 'step_name' => $step['name'], 'cycle' => $cycle,
                'station_id' => $stationId, 'station_code' => $station?->code, 'station_name' => $station?->name,
                'reinspection' => $reinspection, 'queue_state' => $state, 'sequence_ready' => $next !== null,
                ...$stats, 'operator_name' => $data['users']->get($operator),
                'updated_at' => max($stats['updated_at'], $hold?->created_at, $pass?->started_at, $claim?->claimed_at, $card->updated_at, $card->created_at),
            ];
            if ($detail) {
                $row['editable'] = ! $held && $eligible && ! $stepFinished && $stationId !== null;
                $row['hold'] = $hold ? ['id' => $hold->id, 'reason' => $hold->reason,
                    'inspection_failures' => json_decode($hold->inspection_failures ?? '[]', true, flags: JSON_THROW_ON_ERROR)] : null;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** Match the exceptions in UnitProductionService::assertAvailable for an authorized retest. */
    private function hasUnrelatedHold(Collection $holds, object $work): bool
    {
        foreach ($holds as $hold) {
            if ($hold->kind === 'test' || $hold->id === $work->inspection_hold_id
                || ($hold->kind === 'fqc' && $hold->card_id === $work->card_id && $hold->step_no === $work->test_step)) {
                continue;
            }
            if ($work->inspection_hold_id && $hold->card_id === $work->card_id
                && $hold->step_no === $work->test_step && $hold->kind === ProcessInspectionService::HOLD_KIND) {
                continue;
            }

            return true;
        }

        return false;
    }

    private function inspectionStats(array $sheets, string $key, array $data): array
    {
        $results = $data['results']->get($key, collect());
        $photos = $data['evidence']->get($key, collect());
        $signatures = $data['signatures']->get($key, collect());
        $self = $results->where('inspector_role', 'self')->where('verdict', '!=', 'pending')->sortByDesc('recorded_at');
        $stats = [
            'total_ipqc' => 0, 'self_recorded_ipqc' => 0, 'completed_ipqc' => 0, 'actionable_ipqc' => 0,
            'ng_self' => 0, 'ng_ipqc' => 0, 'missing_photos' => 0, 'missing_items' => 0,
            'needs_mutual_sign' => false, 'relevant' => false, 'recorder' => $self->first()?->recorded_by,
            'updated_at' => max($results->max('updated_at'), $results->max('recorded_at'), $photos->max('uploaded_at'), $signatures->max('signed_at')),
        ];
        $hold = $data['concessions']->get($key)?->first();
        $checks = $digests = $gates = [];
        foreach ($sheets as $action) {
            $id = $action['id'];
            $sheet = $action['parameters'];
            $values = $results->where('action_id', $id);
            $evidence = $photos->where('action_id', $id);
            $digest = $this->inspections->digestFromRows($values, $evidence);
            if ($hold) {
                $digests[$id] = $this->inspections->digestFromRows($values, $evidence, selfOnly: true);
            }
            $gates[$id] = $this->inspections->sheetChecks($action, $values, $evidence->pluck('item_id')->flip()->all(),
                $signatures->where('action_id', $id), $digest);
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
