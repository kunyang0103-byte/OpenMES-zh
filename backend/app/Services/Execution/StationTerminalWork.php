<?php

namespace App\Services\Execution;

use App\Models\ProcessTemplatePhoto;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Quality\MaterialLotStopService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StationTerminalWork
{
    public function __construct(
        private StationAssignments $assignments,
        private StationActionSequence $sequence,
        private UnitProductionService $production,
        private ProductionTimeService $time,
        private UnitLabelService $labels,
        private ProcessInspectionService $inspection,
    ) {}

    public function orders(Workstation $station, User $actor): Builder
    {
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->where('line_id', $station->line_id)
            ->whereNotNull('execution_release_id');

        return app(ShiftSupport::class)->constrainOrders($orders, $actor);
    }

    public function desk(Workstation $station, User $actor, ?int $focus = null, ?string $session = null, ?array $operation = null, ?int $selectedOrderId = null): array
    {
        if (! StationQualifications::canAccessStation($actor, $station, shiftSupport: true)) {
            return ['job' => null, 'waiting' => '当前人员未分配至本工位所属产线，或本工位未启用。', 'queue' => []];
        }

        $orders = $this->orders($station, $actor);
        $focused = null;
        if ($focus && ($unit = SerialUnit::whereIn('work_order_id', (clone $orders)->select('id'))->find($focus))) {
            if ($operation !== null) {
                $job = $this->forUnit($unit, $station, $actor, (int) $operation['step'], $session);
                if ($job && $job['step'] === (int) $operation['step'] && $job['cycle'] === (int) $operation['cycle']
                    && $job['release'] === (int) $operation['release']) {
                    $focused = $job;
                }
            }
            $focused ??= $this->forUnit($unit, $station, $actor, session: $session);
        }

        $participants = DB::table('execution_time_segments as s')->selectRaw('count(*)')
            ->whereColumn('s.run_id', 'r.id')->whereNotNull('s.user_id')->whereNull('s.ended_at')
            ->whereNull('s.superseded_at')->where('s.shift_ends_at', '>', now());
        $active = DB::table('execution_time_runs as r')->join('execution_passes as p', 'p.id', '=', 'r.pass_id')
            ->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->where('r.workstation_id', $station->id)->whereIn('r.state', ['active', 'paused', 'handoff'])
            ->whereNull('p.finished_at')->whereNull('p.invalidated_at')
            ->whereIn('c.work_order_id', (clone $orders)->select('id'))
            ->select('c.serial_unit_id', 'p.step_no', 'p.cycle', 'r.state')
            ->selectSub((clone $participants)->where('s.user_id', '!=', $actor->id), 'other_participants')
            ->orderByDesc($participants->where('s.user_id', $actor->id))->orderBy('r.id')->get();
        $occupied = $active->filter(fn ($run) => $run->state === 'active' && $run->other_participants > 0)
            ->keyBy(fn ($run) => $run->serial_unit_id.':'.$run->step_no.':'.$run->cycle);
        if (($focused['mine'] ?? false) || ($focused['presented'] ?? false)) {
            return $this->deskJob($focused, $station, $actor, queue: $this->queueItems($orders, $station, $actor, $session, $occupied, listOnly: true)['items']);
        }
        $units = SerialUnit::with('workOrder.productType')->whereKey($active->pluck('serial_unit_id')->unique()->all())->get()->keyBy('id');
        $fallback = null;
        foreach ($active as $run) {
            $unit = $units->get($run->serial_unit_id);
            if (! $unit || ! ($job = $this->forUnit($unit, $station, $actor, (int) $run->step_no, $session))) {
                continue;
            }
            if ($job['mine']) {
                return $this->deskJob($job, $station, $actor, queue: $this->queueItems($orders, $station, $actor, $session, $occupied, listOnly: true)['items']);
            }
            if (! $occupied->has($run->serial_unit_id.':'.$run->step_no.':'.$run->cycle)) {
                $fallback ??= $job;
            }
        }

        if ($focused || $fallback) {
            return $this->deskJob($focused ?? $fallback, $station, $actor, queue: $this->queueItems($orders, $station, $actor, $session, $occupied, listOnly: true)['items']);
        }

        $collected = $this->queueItems($orders, $station, $actor, $session, $occupied);
        $queue = $collected['items'];
        $waiting = $collected['waiting'];
        $primary = null;
        if ($selectedOrderId !== null) {
            $primary = collect($collected['jobs'])->first(fn (array $candidate) => (int) ($candidate['order_id'] ?? 0) === $selectedOrderId);
        }
        $primary ??= $collected['jobs'][0] ?? null;
        if ($primary !== null) {
            return $this->deskJob($primary, $station, $actor, $waiting, $queue);
        }

        return ['job' => null, 'waiting' => $waiting ?? '当前没有分配到本工位的可执行作业。', 'queue' => $queue];
    }

    /**
     * Collect runnable unit and order jobs at this workstation in priority order.
     *
     * @return array{jobs: array<int, array<string, mixed>>, items: array<int, array<string, mixed>>, waiting: ?string}
     */
    private function queueItems(Builder $orders, Workstation $station, User $actor, ?string $session, Collection $occupied, bool $listOnly = false): array
    {
        $jobs = [];
        $items = [];
        $seen = [];
        $waiting = null;
        foreach ((clone $orders)->whereIn('status', [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS, WorkOrder::STATUS_DONE])
            ->byPriority()->orderBy('id')->with('productType')->lazy() as $order) {
            if (Execution::orderBlocker($order)) {
                continue;
            }
            $push = function (array $candidate) use (&$jobs, &$items, &$seen, &$waiting): void {
                $key = ($candidate['order_id'] ?? 0).':'.($candidate['unit'] ?? 0).':'.($candidate['step'] ?? 0).':'.($candidate['mode'] ?? '');
                if (isset($seen[$key])) {
                    return;
                }
                $seen[$key] = true;
                if (! ($candidate['waiting'] ?? null)) {
                    $jobs[] = $candidate;
                } else {
                    $waiting ??= $candidate['waiting'];
                }
                if (count($items) < 50) {
                    $items[] = [
                        'key' => $key,
                        'mode' => $candidate['mode'] ?? 'work',
                        'order_id' => $candidate['order_id'],
                        'order_no' => $candidate['order_no'],
                        'product' => $candidate['product'] ?? null,
                        'release' => $candidate['release'],
                        'unit' => $candidate['unit'] ?? null,
                        'serial' => $candidate['serial'] ?? null,
                        'step' => $candidate['step'],
                        'step_name' => $candidate['step_name'],
                        'cycle' => $candidate['cycle'] ?? null,
                        'mine' => (bool) ($candidate['mine'] ?? false),
                        'active' => (bool) ($candidate['active'] ?? false),
                        'waiting' => $candidate['waiting'] ?? null,
                    ];
                }
            };

            foreach (SerialUnit::where('work_order_id', $order->id)
                ->whereExists(fn ($query) => $query->from('execution_cards')->whereColumn('serial_unit_id', 'serial_units.id'))
                ->where(fn ($query) => $query->whereNotIn('status', [SerialUnit::STATUS_BLOCKED, ...SerialUnit::TERMINAL_STATUSES])
                    ->orWhere(fn ($retest) => $retest->where('status', SerialUnit::STATUS_BLOCKED)
                        ->whereExists(fn ($rw) => $rw->from('execution_reworks as rw')
                            ->join('execution_cards as ec', 'ec.id', '=', 'rw.card_id')
                            ->whereColumn('ec.serial_unit_id', 'serial_units.id')
                            ->where('rw.status', 'awaiting_retest')
                            ->whereNotNull('rw.inspection_hold_id')
                            ->whereNull('rw.closed_at'))))
                ->orderBy('id')->lazy() as $unit) {
                $unit->setRelation('workOrder', $order);
                $job = $this->forUnit($unit, $station, $actor, session: $session);
                if ($job && ($job['mine'] || ! $occupied->has($unit->id.':'.$job['step'].':'.($job['cycle'] ?? '')))) {
                    $push($job);
                    if ($listOnly && count($items) === 50) {
                        break 2;
                    }
                }
            }
            $orderCandidate = $this->orderJob($order, $station, $actor);
            if ($orderCandidate) {
                $push($orderCandidate);
                if ($listOnly && count($items) === 50) {
                    break;
                }
            }
        }

        return ['jobs' => $jobs, 'items' => $items, 'waiting' => $waiting];
    }

    private function deskJob(array $job, Workstation $station, User $actor, ?string $waiting = null, array $queue = []): array
    {
        $plan = Execution::plan($job['release']);
        $step = Execution::step($plan, $job['step']);
        $job['reference_photos'] = $this->referencePhotos($job, $station, $actor, $step)->map(fn (ProcessTemplatePhoto $photo) => [
            'id' => $photo->id, 'caption' => $photo->caption,
            'url' => route('station-terminal.reference-photo', [
                'order' => $job['order_id'], 'step' => $job['step'], 'photo' => $photo->id, 'unit' => $job['unit'],
            ], false),
        ])->all();
        $job += RouteRequirements::stepSop($step) + RouteRequirements::routeSop($plan);
        $job['sop_media'] = RouteSopMedia::references(
            $step, $this->sopMedia($job, $station, $actor, $step),
            fn (int $id) => route('station-terminal.sop-media', [
                'media' => $id, 'unit' => $job['unit'], 'order' => $job['order_id'], 'step' => $job['step'],
            ], false),
        );

        return compact('job', 'waiting', 'queue');
    }

    public function sopMedia(array $job, Workstation $station, User $actor, ?array $step = null): Collection
    {
        $step ??= Execution::step(Execution::plan($job['release']), $job['step']);
        if (empty($step['sop_media_ids']) || ! $this->canReadReference($job, $step, $station, $actor)) {
            return collect();
        }

        return RouteSopMedia::forRelease($job['release'], $actor->tenant_id, [$step]);
    }

    private function canReadReference(array $job, array $step, Workstation $station, User $actor): bool
    {
        $order = $this->orders($station, $actor)->find($job['order_id']);
        if (! $order || ! $this->qualified($order, $step, $station, $actor)) {
            return false;
        }
        if ($job['unit'] !== null) {
            $card = DB::table('execution_cards')->where('serial_unit_id', $job['unit'])
                ->where('work_order_id', $order->id)->where('release_id', $job['release'])->first();
            if (! $card || (($assigned = $this->assignments->actual($card, $step)) !== null && $assigned !== $station->id)) {
                return false;
            }
        }

        return true;
    }

    public function referencePhotos(array $job, Workstation $station, User $actor, ?array $step = null): Collection
    {
        $step ??= Execution::step(Execution::plan($job['release']), $job['step']);
        if (! $this->canReadReference($job, $step, $station, $actor)) {
            return collect();
        }

        $template = DB::table('execution_releases as r')->join('product_revisions as v', 'v.id', '=', 'r.product_revision_id')
            ->join('work_orders as o', 'o.id', '=', 'r.work_order_id')
            ->join('process_templates as t', 't.id', '=', 'v.process_template_id')
            ->where('r.id', $job['release'])->where('r.work_order_id', $job['order_id'])
            ->where(fn ($query) => $query->whereColumn('t.tenant_id', 'o.tenant_id')
                ->orWhere(fn ($unassigned) => $unassigned->whereNull('t.tenant_id')->whereNull('o.tenant_id')))
            ->whereColumn('t.product_type_id', 'o.product_type_id')->value('t.id');
        if ($template === null) {
            return collect();
        }

        return ProcessTemplatePhoto::where('process_template_id', $template)
            ->whereHas('templateStep', fn ($step) => $step->where('process_template_id', $template)->where('step_number', $job['step']))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    public function orderJob(WorkOrder $order, Workstation $station, User $actor): ?array
    {
        if (! Execution::can($actor, Execution::OPERATE) || ! in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true)
            || Execution::orderBlocker($order)) {
            return null;
        }
        $plan = Execution::plan($order->execution_release_id);
        $preparation = collect(app(WorkOrderPreparation::class)->forTraveler($order->execution_release_id, $plan))->firstWhere('current', true);
        if ($preparation) {
            if (! $this->qualified($order, $preparation['step'], $station, $actor)) {
                return null;
            }

            return $this->job($order, $preparation['step']) + [
                'mode' => 'preparation', 'preparation' => $preparation['id'], 'text' => $preparation['text'], 'name' => $preparation['name'],
            ];
        }
        if (app(WorkOrderPlanService::class)->launchCapacity($order) <= 0) {
            return null;
        }

        $first = UnitLabelService::labelStep($plan) ?? Execution::unitSteps($plan)[0];
        if (! $this->qualified($order, $first, $station, $actor)) {
            return null;
        }
        $job = $this->job($order, $first);
        $shortages = $this->production->launchShortages($order, $plan);
        $job['waiting'] = $shortages === [] ? $this->capacityBlocker($first, $station) : $this->shortageMessage($order, $shortages);

        return $job + ['mode' => UnitLabelService::required($plan) ? 'issue_label' : 'launch_process'];
    }

    public function forUnit(SerialUnit $unit, Workstation $station, User $actor, ?int $preferred = null, ?string $session = null): ?array
    {
        $order = $unit->workOrder;
        if (! $order?->execution_release_id || $unit->tenant_id !== $actor->tenant_id
            || (int) $order->line_id !== (int) $station->line_id || $order->tenant_id !== $actor->tenant_id
            || Execution::orderBlocker($order) || in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)
            || MaterialLotStopService::holds($unit)) {
            return null;
        }
        $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
        if (! $card) {
            return null;
        }
        $rework = Execution::openRework($card);
        $reinspection = $rework?->inspection_hold_id && $rework->status === 'awaiting_retest';
        $plan = Execution::plan($card->release_id);
        if (! $reinspection && ($unit->status === SerialUnit::STATUS_BLOCKED || Execution::holds($card)->exists() || $rework)) {
            return $this->heldInspection($unit, $card, $plan, $station, $actor, $preferred, $session);
        }
        $needsLabel = UnitLabelService::required($plan);
        $label = $needsLabel ? $this->labels->record($card) : null;
        if ($needsLabel && ! $label?->confirmed_at) {
            $step = UnitLabelService::labelStep($plan);
            if (! $label || (int) $label->workstation_id !== $station->id || ! Execution::can($actor, Execution::OPERATE)
                || ! $this->qualified($order, $step, $station, $actor)) {
                return null;
            }
            $job = $this->job($order, $step, $unit, $card);
            $job['waiting'] = $this->initialBlocker($unit, $card, $plan, $step, $station);

            return $job + ['mode' => 'confirm_label', 'can_print' => $this->labels->printTemplate($actor->tenant_id) !== null];
        }

        $steps = $this->assignments->eligibleSteps($unit, $card, $plan, $actor, $station->id, shiftSupport: true);
        $final = $reinspection ? null : $this->finalQuality($unit, $card, $plan, $station, $actor, $session);
        if ($final && (! $preferred || $preferred === $final['step'])) {
            return $final;
        }
        if ($preferred !== null) {
            $steps = array_values(array_filter($steps, fn (array $step) => $step['number'] === $preferred));
        }
        $available = [];
        $waiting = null;
        foreach ($steps as $step) {
            if (! Execution::can($actor, Execution::OPERATE)) {
                continue;
            }
            $job = $this->stepJob($unit, $card, $plan, $step, $station, $actor, $session);
            if ($job['mine']) {
                return $job;
            }
            if ($job['active'] || ! $job['waiting']) {
                $available[] = $job;
            }
            $waiting ??= $job;
        }
        if ($available === [] && $this->permanent($unit->workOrder, $actor)) {
            foreach (Execution::readySteps($card, $plan) as $step) {
                if (($preferred !== null && $step['number'] !== $preferred) || in_array($step['number'], array_column($steps, 'number'), true)
                    || $this->assignments->actual($card, $step) === null) {
                    continue;
                }
                $job = $this->stepJob($unit, $card, $plan, $step, $station, $actor, $session);
                $kind = $job['next']['kind'] ?? null;
                $quality = $this->assignments->actual($card, $step) === $station->id && $this->qualityPermit($station, $actor, $step['capability_id'] ?? null);
                if ($kind === 'sign' || ($kind === InspectionDefinition::KIND
                    && (($job['next']['mutual_available'] ?? false) || ($job['next']['independent_available'] ?? false)))
                    || ($quality && ($kind === 'ipqc' || ($job['next']['review_pending'] ?? false)))) {
                    $available[] = $job;
                }
            }
        }
        if (count($available) > 1) {
            return $available[0] + ['choices' => array_map(fn ($job) => [
                'step' => $job['step'], 'cycle' => $job['cycle'], 'name' => $job['step_name'],
            ], $available)];
        }

        return $available[0] ?? $waiting;
    }

    private function heldInspection(SerialUnit $unit, object $card, array $plan, Workstation $station, User $actor, ?int $preferred, ?string $session): ?array
    {
        if (! Execution::can($actor, Execution::OPERATE)) {
            return null;
        }
        foreach (Execution::readySteps($card, $plan) as $step) {
            $number = $step['number'];
            if (($preferred !== null && $preferred !== $number) || $this->assignments->actual($card, $step) !== $station->id
                || ! $this->qualified($unit->workOrder, $step, $station, $actor)) {
                continue;
            }
            $cycle = Execution::stepCycle($card, $number);
            $hold = ProcessInspectionService::activeHold($card, $number, $cycle);
            if ($hold) {
                $state = self::stepState($station, $card, $step)->first();

                return $this->job($unit->workOrder, $step, $unit, $card) + [
                    'mode' => 'inspection_hold', 'hold_id' => $hold->id,
                    'next' => ['kind' => 'inspection_hold', 'name' => 'Process inspection hold'],
                    'presented' => $session !== null && $state?->presented_session === $session && $state->presented_by === $actor->id,
                    'inspection' => $this->inspection->getSheetState($card, $number, $cycle),
                ];
            }
        }

        return null;
    }

    private function finalQuality(SerialUnit $unit, object $card, array $plan, Workstation $station, User $actor, ?string $session): ?array
    {
        if (! $unit->serial_no || $card->fqc_at || ! Execution::can($actor, Execution::FINAL)
            || (empty($plan['fqc']) && ($plan['end_mode'] ?? null) === 'semi_finished')
            || ! $this->permanent($unit->workOrder, $actor) || PreassemblyInventory::isBranchOrder($unit->work_order_id)) {
            return null;
        }
        $inspection = RouteRequirements::inspectionSteps($plan);
        $last = RouteRequirements::inspectionStep($plan);
        $finished = DB::table('execution_passes')->where('card_id', $card->id)->whereNull('invalidated_at')
            ->whereNotNull('finished_at')->pluck('step_no')->all();
        if (! $last || array_diff(array_column($inspection, 'number'), $finished)
            || $this->assignments->actual($card, $last) !== $station->id || ! $this->qualityPermit($station, $actor, $last['capability_id'] ?? null)) {
            return null;
        }

        $state = self::stepState($station, $card, $last)->first();

        return $this->job($unit->workOrder, $last, $unit, $card) + ['mode' => 'fqc', 'checks' => $plan['fqc'],
            'presented' => $session !== null && $state?->presented_session === $session && $state->presented_by === $actor->id];
    }

    private function stepJob(SerialUnit $unit, object $card, array $plan, array $step, Workstation $station, User $actor, ?string $session): array
    {
        $job = $this->job($unit->workOrder, $step, $unit, $card);
        $clock = $this->time->status($card, $step['number'], $actor);
        $actual = $this->assignments->actual($card, $step);
        $job['active'] = $clock !== null || ($actual === $station->id && isset($step['stations']));
        $job['mine'] = ($clock['participating'] ?? false) && $clock['state'] === 'active' && (int) $clock['station_id'] === $station->id;
        $job['waiting'] = $job['active'] ? null : $this->initialBlocker($unit, $card, $plan, $step, $station);
        $state = self::stepState($station, $card, $step)->first();
        $job['finish_requested'] = $job['mine'] && $session !== null && $state?->finish_session === $session && $state->finish_requested_by === $actor->id;
        $job['presented'] = $job['mine'] || ($session !== null && $state?->presented_session === $session && $state->presented_by === $actor->id);
        $job['inputs'] = $state ? json_decode($state->inputs ?? '{}', true, 512, JSON_THROW_ON_ERROR) : [];
        if (ProcessInspectionService::sheets(StationActionSequence::actions($step)) !== []) {
            $job['inspection'] = $this->inspection->getSheetState($card, $step['number'], $job['cycle']);
        }

        if (! $job['active']) {
            return $job + ['mode' => 'start'];
        }
        $materials = $this->production->materialProgress($unit, $plan, $step['number'], includeIdentifiers: true);
        $job['materials'] = $materials;
        $job['installed_components'] = $unit->components()->where('tenant_id', $unit->tenant_id)->installed()
            ->whereRelation('batchStep', 'step_number', $step['number'])->orderBy('id')
            ->get(['id', 'identifier', 'quantity']);
        $rows = $this->sequence->progress($unit, $card, $step, $materials);
        $routeTasks = DB::table('execution_route_tasks')->where(['card_id' => $card->id, 'step_no' => $step['number'],
            'cycle' => Execution::stepCycle($card, $step['number'])])->get();
        $job['actions'] = $rows;
        $job['next'] = $this->nextAction($unit, $card, $step, $job, $rows, $materials, $routeTasks, $station, $actor);
        if (($job['next']['kind'] ?? null) === 'finish') {
            $blockers = $this->production->completionBlockers($unit, $card, $plan, $step, actor: $actor, shiftSupport: true);
            if ($blockers !== []) {
                $job['next'] = ['kind' => 'wait', 'name' => $blockers[0]];
            }
        }

        return $job + ['mode' => 'work'];
    }

    private function nextAction(SerialUnit $unit, object $card, array $step, array $job, array $rows, array $materials, $tasks, Workstation $station, User $actor): array
    {
        $row = collect($rows)->firstWhere('state', 'ready');
        if ($rows !== [] && ($manual = $this->sequence->manualGroup($rows)) !== []) {
            return ['kind' => 'manual', 'name' => '确认当前作业记录', 'fields' => $manual];
        }
        $pending = $row['pending_signers'] ?? [];
        if ($pending !== [] && ($row['recorded'] || $row['kind'] === 'finish_step')) {
            return $this->signer($step, $pending, $tasks, $station, $actor, $this->assignments->actual($card, $step));
        }
        if (($row['kind'] ?? null) === 'timed_operation') {
            return ['kind' => 'timed', 'name' => $row['name']];
        }
        if (($row['kind'] ?? null) === InspectionDefinition::KIND) {
            $sheet = $row['parameters'];
            $canMutual = $this->assignments->actual($card, $step) === $station->id
                && $this->permanent($unit->workOrder, $actor) && $this->qualityPermit($station, $actor, $step['capability_id'] ?? null)
                && in_array('mutual', InspectionDefinition::roles($sheet), true)
                && (Execution::can($actor, Execution::QUALITY)
                    || Execution::can($actor, Execution::FINAL)
                    || Execution::can($actor, Execution::OPERATE))
                && (! isset($sheet['mutual_craft']) || StationCrafts::permitted($actor, ['craft_id' => $sheet['mutual_craft'], 'capability_id' => $step['capability_id'] ?? null], $station->id));
            $quality = Execution::can($actor, Execution::QUALITY);
            $supervisor = Execution::can($actor, Execution::SUPERVISE);
            $canReview = (($sheet['supervisor_sign'] ?? false) && $supervisor
                    || ($quality && in_array(true, array_column($sheet['items'], 'ipqc_verify'), true)))
                && $this->assignments->actual($card, $step) === $station->id
                && $this->qualified($unit->workOrder, $step, $station, $actor, requireCraft: false);

            return ['kind' => InspectionDefinition::KIND, 'name' => $sheet['title'], 'action_id' => $row['id'],
                'mutual_available' => $canMutual, 'independent_available' => $canReview];
        }
        if (($row['kind'] ?? null) === UnitProductionService::BIND_FINAL_SN) {
            return ['kind' => UnitProductionService::BIND_FINAL_SN, 'name' => $row['name'], 'action_id' => $row['id'],
                'rescan' => $row['parameters']['rescan'], 'pending_final_sn' => $this->sequence->record($card, $step)['pending_final_sn'] ?? null];
        }
        if (($rows === [] || ($row['kind'] ?? null) === 'material_bind') && ($missing = array_values(array_filter($materials,
            fn (array $material) => $material['installed'] !== $material['required'] || $material['invalid'])))) {
            return ['kind' => 'material', 'name' => '扫描物料批次', 'materials' => $missing];
        }
        if (($rows === [] || ($row['kind'] ?? null) === 'material_bind') && ($feeders = array_values(array_filter(
            $step['traveler']['stock_feeders'] ?? [], fn ($item) => ! isset($this->sequence->record($card, $step)['stock_feeders'][$item['key']]))))) {
            return ['kind' => 'stock_feeders', 'name' => '扫描预装件', 'feeders' => $feeders];
        }
        if ($step['test'] && ($rows === [] || ($row['kind'] ?? null) === 'device_test') && ! TestReportService::requirementsMet($card, $step)) {
            $test = $this->permanent($unit->workOrder, $actor) ? app(TestReportService::class)->traveler($card, $step, $actor) : null;
            $reviewPending = ($test['can_review'] ?? false) && (int) $test['station'] === $station->id && $test['task']
                && $test['reports']->contains(fn ($report) => $report->status === 'review' && $report->task_id === $test['task']);

            $policy = $step['test_report'] ?? [];
            $canEnterManually = ($policy['mode'] ?? null) === 'manual' && $job['mine']
                && ($test['can_test'] ?? false) && $test['mine'] && (int) $test['station'] === $station->id
                && $this->qualified($unit->workOrder, $step, $station, $actor, critical: true);

            return ['kind' => 'test', 'name' => '本台设备测试', 'test' => $test, 'review_pending' => $reviewPending,
                'mode' => $policy['mode'] ?? null,
                'measurement_definitions' => $canEnterManually ? $policy['measurements'] : []];
        }
        if ($step['ipqc_every'] > 0 && ($card->ordinal - 1) % $step['ipqc_every'] === 0
            && ! UnitQualityService::ipqcAccepted($card, $step['number'], Execution::stepCycle($card, $step['number']))) {
            $canInspect = Execution::can($actor, Execution::QUALITY) && $this->permanent($unit->workOrder, $actor)
                && $this->qualityPermit($station, $actor, $step['capability_id'] ?? null);

            return ['kind' => $canInspect ? 'ipqc' : 'wait', 'name' => '等待质量员完成本台必检巡检'];
        }
        if ($rows === []) {
            $pending = array_diff(array_column($step['traveler']['signers'] ?? [], 'key'), $tasks->where('kind', 'signer')->pluck('task_key')->all());
            if ($pending !== []) {
                return $this->signer($step, $pending, $tasks, $station, $actor, $this->assignments->actual($card, $step));
            }
        }
        $feeders = array_values(array_filter($step['traveler']['feeders'] ?? [], fn ($item) => ! isset($job['inputs']['feeders'][$item['key']])));
        if ($feeders !== []) {
            return ['kind' => 'legacy_feeders', 'name' => '回扫本台预装件', 'feeders' => $feeders];
        }
        if ($rows === [] && ! isset($job['inputs']['checks']) && ($step['checks'] || $step['sop'] || ! empty($step['traveler']['fields']))) {
            return ['kind' => 'legacy_manual', 'name' => '确认本工序作业记录',
                'checks' => [...$step['checks'], ...($step['sop'] ? ['已阅读作业指导'] : [])], 'fields' => $step['traveler']['fields'] ?? []];
        }
        if ($step['traveler']['pack_to_stock'] ?? false) {
            $packed = app(FinishedGoodsService::class)->packageStatus($unit)['state'] === 'sealed';

            return $packed && $card->fqc_at
                ? ['kind' => 'store', 'name' => '扫描成品库位']
                : ['kind' => 'wait', 'name' => $card->fqc_at ? '等待本台完成包装封装' : '等待本台 FQC 放行'];
        }

        return ['kind' => 'finish', 'name' => $job['mine'] ? '作业完成后，回扫本台实物 SN 登记完工。' : '扫描实物 SN 接手。'];
    }

    private function signer(array $step, array $keys, $tasks, Workstation $station, User $actor, ?int $actual): array
    {
        foreach ($step['traveler']['signers'] ?? [] as $signer) {
            if (! in_array($signer['key'], $keys, true)) {
                continue;
            }
            $pair = StationActionSequence::signerPair($step, $signer['key']);
            $signed = $tasks->where('kind', 'signer')->where('performed_by', $actor->id)
                ->filter(fn ($row) => $pair === [] || in_array($row->task_key, $pair, true))->isNotEmpty();
            $place = (int) $signer['station'];
            if (isset($step['stations']) && in_array($place, StationAssignments::stationIds($step), true)) {
                $place = $actual;
            }
            $critical = $step['critical'] || in_array($signer['class'] ?? '', ['key', 'special'], true);
            $capabilityId = in_array($place, StationAssignments::stationIds($step), true) ? ($step['capability_id'] ?? null) : null;
            if (! $signed && $place === $station->id && StationQualifications::qualifiedForStep($actor, $station, $capabilityId, $critical)) {
                return ['kind' => 'sign', 'name' => $signer['label'], 'key' => $signer['key'], 'role' => $signer['responsible']];
            }
        }

        return ['kind' => 'wait', 'name' => '等待另一位具备工位资质的责任人员签认'];
    }

    public static function stepState(Workstation $station, object $card, array $step): Query
    {
        return DB::table('station_terminal_step_state')->where(['workstation_id' => $station->id, 'card_id' => $card->id,
            'step_no' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number'])]);
    }

    private function qualified(WorkOrder $order, array $step, Workstation $station, User $actor, ?bool $critical = null, bool $requireCraft = true): bool
    {
        try {
            $this->assignments->qualify($order, $step, $station->id, $actor, $critical, shiftSupport: true, requireCraft: $requireCraft);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    private function qualityPermit(Workstation $station, User $actor, ?int $capabilityId = null): bool
    {
        return StationQualifications::qualifiedForStep($actor, $station, $capabilityId, critical: true);
    }

    private function permanent(WorkOrder $order, User $actor): bool
    {
        return app(ShiftSupport::class)->permanent($actor, $order->line_id);
    }

    private function initialBlocker(SerialUnit $unit, object $card, array $plan, array $step, Workstation $station): ?string
    {
        try {
            app(RouteRequirements::class)->assertFeedersReady($card, $step);
        } catch (ValidationException $exception) {
            return $exception->errors()['execution'][0];
        }

        $inventory = app(StepMaterials::class);
        $shortages = $inventory->shortages($plan, $step['number'], $inventory->forOrder($unit->workOrder), $card->id);

        return $shortages === []
            ? $this->capacityBlocker($step, $station, $unit->work_order_id)
            : $this->shortageMessage($unit->workOrder, $shortages);
    }

    private function capacityBlocker(array $step, Workstation $station, ?int $workOrderId = null): ?string
    {
        return isset($step['stations'])
            && $this->assignments->occupied(
                $station->id,
                packToStock: (bool) ($step['traveler']['pack_to_stock'] ?? false),
                workOrderId: $workOrderId,
            ) >= $station->execution_capacity
            ? '本工位正在执行的设备已达到并行容量。' : null;
    }

    private function shortageMessage(WorkOrder $order, array $shortages): string
    {
        return '工单 '.$order->order_no.' 缺少已签收物料 '.implode('、', array_column($shortages, 'code')).'。';
    }

    private function job(WorkOrder $order, array $step, ?SerialUnit $unit = null, ?object $card = null): array
    {
        return ['order_id' => $order->id, 'order_no' => $order->order_no, 'release' => (int) ($card->release_id ?? $order->execution_release_id), 'product' => $order->productType?->name,
            'step' => $step['number'], 'step_name' => $step['name'], 'sop' => $step['instruction'] ?? null,
            'unit' => $unit?->id, 'serial' => $unit?->display_id, 'cycle' => $card ? Execution::stepCycle($card, $step['number']) : null,
            'crew_checkins' => $card ? app(StepCrew::class)->active($card->id, $step['number'], Execution::stepCycle($card, $step['number'])) : [],
            'waiting' => null, 'active' => false, 'mine' => false, 'finish_requested' => false];
    }
}
