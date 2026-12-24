<?php

namespace App\Services\Execution;

use App\Http\Controllers\Api\Mes\Execution\OrderTravelerController;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionDefectCode;
use App\Models\ExecutionUnitShortage;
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

    public function desk(Workstation $station, User $actor, ?int $focus = null, ?string $session = null, ?array $operation = null): array
    {
        if (! StationQualifications::canAccessStation($actor, $station, shiftSupport: true)) {
            return ['job' => null, 'waiting' => '当前人员未分配至本工位所属产线，或本工位未启用。', 'queue' => [], 'station_exceptions' => []];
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

        if (($focused['mine'] ?? false) || ($focused['presented'] ?? false)) {
            return $this->deskJob($focused, $station, $actor);
        }

        $runs = DB::table('execution_time_runs as r')->join('execution_passes as p', 'p.id', '=', 'r.pass_id')
            ->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->where('r.workstation_id', $station->id)
            ->whereNull('p.finished_at')->whereNull('p.invalidated_at')
            ->whereIn('c.work_order_id', (clone $orders)->select('id'))
            ->select('c.serial_unit_id', 'p.step_no', 'p.cycle');
        $active = (clone $runs)->where('r.state', 'active')
            ->whereExists(fn ($q) => $q->from('execution_time_segments as s')
                ->whereColumn('s.run_id', 'r.id')->where('s.user_id', $actor->id)->whereNull('s.ended_at')
                ->whereNull('s.superseded_at')->where('s.shift_ends_at', '>', now()))
            ->orderBy('r.id')->get();
        $paused = $runs->where('r.state', 'paused')->where('r.coordinator_id', $actor->id)
            ->where('r.shift_ends_at', '>', now())->orderByDesc('r.id')->get();
        $active = $active->concat($paused);
        if ($session !== null) {
            $owned = DB::table('station_terminal_step_state as s')
                ->join('execution_cards as c', 'c.id', '=', 's.card_id')
                ->where(['s.workstation_id' => $station->id, 's.owner_user_id' => $actor->id, 's.owner_session' => $session])
                ->whereIn('c.work_order_id', (clone $orders)->select('id'))
                ->where(fn ($q) => $q->whereExists(fn ($pass) => $pass->from('execution_passes as p')
                    ->whereColumn('p.card_id', 's.card_id')->whereColumn('p.step_no', 's.step_no')->whereColumn('p.cycle', 's.cycle')
                    ->whereNull('p.finished_at')->whereNull('p.invalidated_at'))
                    // Claiming a rework ticket does not start a production pass.
                    ->orWhereExists(fn ($rw) => $rw->from('execution_reworks as r')
                        ->whereColumn('r.card_id', 's.card_id')->whereColumn('r.target_step', 's.step_no')
                        ->where('r.status', 'claimed')->where('r.claimed_by', $actor->id)->whereNull('r.closed_at')))
                ->orderByDesc('s.scanned_at')->orderByDesc('s.card_id')->get(['c.serial_unit_id', 's.step_no', 's.cycle']);
            $active = $active->concat($owned);
        }
        $units = SerialUnit::with('workOrder.productType')->whereKey($active->pluck('serial_unit_id')->unique()->all())->get()->keyBy('id');
        $pausedJob = null;
        foreach ($active as $run) {
            $unit = $units->get($run->serial_unit_id);
            $job = $unit ? $this->forUnit($unit, $station, $actor, (int) $run->step_no, $session) : null;
            if (! $job || $job['step'] !== (int) $run->step_no || $job['cycle'] !== (int) $run->cycle) {
                continue;
            }
            if ($job['mine']) {
                return $this->deskJob($job, $station, $actor);
            }
            if (($job['time_clock']['state'] ?? null) === 'paused' && $job['time_clock']['can_stop']) {
                $pausedJob ??= $job;
            }
        }

        $focused ??= $pausedJob;

        return $focused !== null ? $this->deskJob($focused, $station, $actor) : [
            'job' => null, 'waiting' => null, 'queue' => [],
            'station_exceptions' => app(StationExceptionService::class)->openForStation($station, $actor->tenant_id),
        ];
    }

    private function deskJob(array $job, Workstation $station, User $actor): array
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

        return [
            'job' => $job, 'waiting' => null, 'queue' => [],
            'station_exceptions' => app(StationExceptionService::class)->openForStation($station, $actor->tenant_id),
        ];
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

        $first = UnitLabelService::labelStep($plan) ?? (Execution::unitSteps($plan)[0] ?? null);
        if ($first === null || ! $this->qualified($order, $first, $station, $actor)) {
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
        $plan = Execution::plan($card->release_id);
        if (in_array($rework?->status, ['open', 'claimed'], true)) {
            $target = Execution::unitStep($plan, $rework->target_step);
            if (($preferred !== null && $target['number'] !== $preferred)
                || $this->reworkBlocker($unit, $card, $rework, $target, $station, $actor) !== null) {
                return null;
            }

            return $this->reworkJob($unit, $card, $plan, $target, $rework, $station, $actor, $session);
        }
        $reinspection = $rework?->status === 'awaiting_retest';
        $semiFinished = ($plan['end_mode'] ?? null) === 'semi_finished' && $card->completed_at && ! $rework;
        if ($semiFinished && (! UnitQualityService::requiresFqc($plan) || $card->fqc_at)) {
            return $this->semiFinishedStock($unit, $card, $plan, $station, $actor, $preferred);
        }
        if ($unit->status === SerialUnit::STATUS_COMPLETED && ! $semiFinished) {
            // FQC can mark the unit complete while the route still requires packing.
            $pack = RouteRequirements::packStep($plan);
            if (! $pack || ! $card->fqc_at || ! Execution::readyStep($card, $plan, $pack['number'])) {
                return null;
            }
        }
        if (! $reinspection && ($unit->status === SerialUnit::STATUS_BLOCKED || Execution::holds($card)->exists() || $rework)) {
            return $this->heldInspection($unit, $card, $plan, $station, $actor, $preferred, $session);
        }
        $needsLabel = UnitLabelService::required($plan);
        $label = $needsLabel ? $this->labels->record($card) : null;
        if ($needsLabel && ! $label?->confirmed_at) {
            $step = UnitLabelService::labelStep($plan);
            if ($label && Execution::can($actor, Execution::OPERATE)
                && ($pending = $this->pendingPreparation($card, $plan, $station, $actor))) {
                return $this->job($order, $step, $unit, $card) + ['mode' => 'preparation_required', 'preparation' => $pending];
            }
            if (! $label
                || ($label->workstation_id !== null && (int) $label->workstation_id !== $station->id)
                || ($label->workstation_id === null && ! in_array($station->id, StationAssignments::stationIds($step), true))
                || ! Execution::can($actor, Execution::OPERATE)
                || ! $this->qualified($order, $step, $station, $actor)) {
                return null;
            }
            $job = $this->job($order, $step, $unit, $card);
            $job['waiting'] = $this->initialBlocker($unit, $card, $plan, $step, $station, $job['shortage_diagnosis']);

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
        $recheck = $reinspection ? $this->recheckDetails($plan, $rework) : [];
        foreach ($steps as $step) {
            if (! Execution::can($actor, Execution::OPERATE)) {
                continue;
            }
            $job = $this->stepJob($unit, $card, $plan, $step, $station, $actor, $session) + $recheck;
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
                $job = $this->stepJob($unit, $card, $plan, $step, $station, $actor, $session) + $recheck;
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

    public function pendingPreparation(object $card, array $plan, Workstation $station, User $actor): ?array
    {
        $current = collect(app(WorkOrderPreparation::class)->forTraveler($card->release_id, $plan))->firstWhere('current', true);
        if (! $current) {
            return null;
        }
        $step = $current['step'];
        $ids = StationAssignments::stationIds($step);
        $names = Workstation::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', $ids)->pluck('name', 'id');

        return ['id' => $current['id'], 'name' => $current['name'], 'text' => $current['text'],
            'step_no' => $step['number'], 'step_name' => $step['name'], 'station_allowed' => in_array($station->id, $ids, true),
            'required_station_names' => array_map(fn ($id) => $names->get($id, '工位 '.$id), $ids)];
    }

    public function diagnoseUnitUnavailable(SerialUnit $unit, Workstation $station, User $actor, ?array &$shortageDiagnosis = null): string
    {
        $shortageDiagnosis = null;
        if ($unit->tenant_id !== $actor->tenant_id) {
            return '未找到匹配的设备。';
        }
        $order = $unit->workOrder;
        if ($order && $order->tenant_id !== $actor->tenant_id) {
            return '未找到匹配的设备。';
        }
        $sn = $unit->serial_no ?? $unit->psn;
        if (! $order?->execution_release_id) {
            return "设备「{$sn}」所属工单尚未下达生效，暂不能进站作业。";
        }
        $orderLine = $order->line()->withTrashed()->value('name') ?? '未命名产线';
        if ((int) $order->line_id !== (int) $station->line_id) {
            $stationLine = $station->line()->withTrashed()->value('name') ?? '未命名产线';

            return "设备「{$sn}」属于产线「{$orderLine}」（工单 {$order->order_no}），不属于本工位所在产线「{$stationLine}」。";
        }
        if (! $this->orders($station, $actor)->whereKey($order->id)->exists()) {
            return "当前工牌没有产线「{$orderLine}」或工单 {$order->order_no} 的作业权限。";
        }
        if ($blocker = Execution::orderBlocker($order)) {
            return $blocker;
        }
        if (MaterialLotStopService::holds($unit)) {
            return MaterialLotStopService::MESSAGE;
        }
        $terminalMessage = match ($unit->status) {
            SerialUnit::STATUS_SHIPPED => "设备「{$sn}」已发运出库，无法再进站作业。",
            SerialUnit::STATUS_SCRAPPED => "设备「{$sn}」已报废，无法继续生产。",
            default => null,
        };
        if ($terminalMessage !== null) {
            return $terminalMessage;
        }
        $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
        $rework = $card ? Execution::openRework($card) : null;
        if ($unit->status === SerialUnit::STATUS_COMPLETED && ! $rework) {
            return "设备「{$sn}」已完工，无需在本工位重复作业。";
        }
        if (! $card) {
            return "设备「{$sn}」尚未生成生产流转卡，请先在后台发号建台。";
        }
        $plan = Execution::plan($card->release_id);
        if (in_array($rework?->status, ['open', 'claimed'], true)) {
            $target = Execution::unitStep($plan, $rework->target_step);

            return $this->reworkBlocker($unit, $card, $rework, $target, $station, $actor)
                ?? "设备「{$sn}」可在本工位办理返工，请扫描实物编号查看返工单。";
        }
        $reinspection = false;
        if ($rework) {
            $targetFinished = Execution::reworkTargetFinished($card, $rework);
            $reinspection = collect(Execution::readySteps($card, $plan))->contains(fn ($step) => ($targetFinished || $step['number'] === (int) $rework->target_step)
                && UnitProductionService::allowsReworkStep($plan, $rework, $step['number'], $actor)
                && in_array($station->id, StationAssignments::stationIds($step), true)
                && in_array($this->assignments->actual($card, $step), [null, $station->id], true));
            if (! $reinspection) {
                $target = collect($plan['steps'])->firstWhere('number', $rework->target_step);
                $targetName = $target['name'] ?? '返工工序';

                if ($steps = Execution::reworkSteps($rework)) {
                    $path = implode(' → ', $this->recheckLabels($plan, $steps));

                    return "设备「{$sn}」正在定向返工，请按顺序完成{$path}，跳过未选的已完工工序。";
                }

                return "设备「{$sn}」当前处于返工流程（目标工序：{$targetName}），请先完成返工修复或复测放行。";
            }
        }
        if (! $reinspection && ($unit->status === SerialUnit::STATUS_BLOCKED || Execution::holds($card)->exists())) {
            return "设备「{$sn}」当前处于质量冻结状态，请先由质量人员处置放行。";
        }
        if (($labelStep = UnitLabelService::labelStep($plan)) && ! ($label = $this->labels->record($card))?->confirmed_at) {
            if ($label?->workstation_id !== null && (int) $label->workstation_id !== $station->id) {
                $wsName = $this->stationNames([(int) $label->workstation_id], $actor);

                return "设备「{$sn}」已在工位「{$wsName}」登记贴码，请到该工位回扫确认。";
            }
            $allowed = StationAssignments::stationIds($labelStep);
            if (! in_array($station->id, $allowed, true)) {
                $allowedNames = $this->stationNames($allowed, $actor);

                return "设备「{$sn}」尚未完成首站贴码确认，请先到「{$labelStep['name']}（{$allowedNames}）」扫码开站。";
            }
            if (! $label) {
                return "设备「{$sn}」缺少首站标签登记，请联系计划员核查 SN。";
            }
            if (Execution::can($actor, Execution::OPERATE) && $this->qualified($order, $labelStep, $station, $actor)) {
                return $this->initialBlocker($unit, $card, $plan, $labelStep, $station, $shortageDiagnosis)
                    ?? "设备「{$sn}」可在本工位办理贴码确认，请回扫实物编号。";
            }

            return "设备「{$sn}」处于「{$labelStep['name']}」，但当前操作员缺少本工位有效资质或工种授权。";
        }

        $passes = DB::table('execution_passes')->where('card_id', $card->id)
            ->whereNotNull('finished_at')->whereNull('invalidated_at')->pluck('step_no')->all();
        $ready = Execution::readyAfter($plan, $passes);
        if ($ready === []) {
            if (! $card->fqc_at && ($fqc = RouteRequirements::inspectionStep($plan))
                && UnitQualityService::requiresFqc($plan) && ! PreassemblyInventory::isBranchOrder($order->id)) {
                $actual = $this->assignments->actual($card, $fqc);
                $fqcWsName = $this->stationNames($actual === null ? StationAssignments::stationIds($fqc) : [$actual], $actor);

                $kind = ($plan['end_mode'] ?? null) === 'semi_finished' ? '半成品' : '成品';

                return "设备「{$sn}」全部生产工序已完成，正在等待 FQC {$kind}终检放行（{$fqcWsName}）。";
            }
            if (($plan['end_mode'] ?? null) === 'semi_finished' && $card->completed_at && ! PreassemblyInventory::isBranchOrder($order->id)) {
                $stock = app(SemiFinishedStockService::class)->canStore($unit, $card, $plan, $order);

                return $stock['reason'] ?? "半成品「{$sn}」已完工，请在末道工位或半成品与预装工作台办理入库。";
            }

            return "设备「{$sn}」在本工单的全部工序均已完成。";
        }
        foreach ($ready as $candidate) {
            if (! in_array($station->id, StationAssignments::stationIds($candidate), true)) {
                continue;
            }
            $actual = $this->assignments->actual($card, $candidate);
            if ($actual !== null && $actual !== $station->id) {
                $actualName = $this->stationNames([$actual], $actor);

                return "设备「{$sn}」的工序「{$candidate['name']}」已由工位「{$actualName}」认领，请到该工位继续或先退回认领。";
            }
            if (! Execution::can($actor, Execution::OPERATE) || ! $this->qualified($order, $candidate, $station, $actor)) {
                return "设备「{$sn}」当前处于工序「{$candidate['name']}」，但当前操作员缺少本工位有效资质或工种授权。";
            }

            return $this->initialBlocker($unit, $card, $plan, $candidate, $station, $shortageDiagnosis)
                ?? "设备「{$sn}」暂不能在本工位办理「{$candidate['name']}」，请核对工序状态和工位占用情况。";
        }

        $ids = collect($ready)->flatMap(StationAssignments::stationIds(...))->unique()->all();
        $names = Workstation::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', $ids)->pluck('name', 'id');
        $currentDesc = collect($ready)->map(function (array $step) use ($names) {
            $wsNames = collect(StationAssignments::stationIds($step))->map(fn (int $id) => $names->get($id, '工位 '.$id))->implode('、');

            return "「{$step['name']}（{$wsNames}）」";
        })->implode('、');
        $atStation = fn (array $step) => in_array($station->id, StationAssignments::stationIds($step), true);
        if (collect(Execution::pendingAfter($plan, $passes))->contains($atStation)) {
            return "设备「{$sn}」尚未流转到本工位，当前应先在{$currentDesc}完成前序工序。";
        }
        $finished = collect(Execution::unitSteps($plan))->filter(fn (array $step) => in_array($step['number'], $passes));
        if ($finished->contains(fn (array $step) => $this->assignments->actual($card, $step) === $station->id)) {
            return "设备「{$sn}」在本工位的工序已完成，当前处于{$currentDesc}，请流转至对应工位。";
        }
        if ($finished->contains($atStation)) {
            return "设备「{$sn}」在本工位所属工序已完成，当前处于{$currentDesc}，请流转至对应工位。";
        }

        return "设备「{$sn}」的工艺路线不包含本工位，当前处于{$currentDesc}。";
    }

    private function stationNames(array $ids, User $actor): string
    {
        $names = Workstation::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', $ids)->pluck('name', 'id');

        return collect($ids)->map(fn (int $id) => $names->get($id, '工位 '.$id))->implode('、');
    }

    private function reworkClaimant(object $rework, User $actor): ?string
    {
        return $rework->claimed_by === null ? null : User::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->whereKey($rework->claimed_by)->value('name');
    }

    private function reworkBlocker(SerialUnit $unit, object $card, object $rework, array $target, Workstation $station, User $actor): ?string
    {
        $description = "设备「{$unit->display_id}」的返工工序「{$target['name']}」";
        $actual = $this->assignments->actual($card, $target);
        if ($actual !== null && $actual !== $station->id) {
            $name = $this->stationNames([$actual], $actor);
            $claimant = $this->reworkClaimant($rework, $actor);
            $owner = $claimant === null ? '尚未签收' : "当前签收人「{$claimant}」";

            return "{$description}已锁定工位「{$name}」，{$owner}，请到该工位办理返工。";
        }
        $allowed = StationAssignments::stationIds($target);
        if (! in_array($station->id, $allowed, true)) {
            return "{$description}尚未签收，请到工位「".$this->stationNames($allowed, $actor).'」扫码签收。';
        }
        if ($rework->status === 'claimed' && ($actual === null || $rework->claimed_by === null)) {
            return "{$description}缺少签收人或实际认领工位，请联系主管核查。";
        }
        if (! Execution::can($actor, Execution::OPERATE) || ! $this->qualified($unit->workOrder, $target, $station, $actor)) {
            return "{$description}要求本工位有效资质及工种授权，请联系主管核查。";
        }

        return null;
    }

    private function recheckLabels(array $plan, array $steps): array
    {
        $labels = [];
        foreach (Execution::unitSteps($plan) as $step) {
            if (in_array($step['number'], $steps, true)) {
                $labels[] = "工序 {$step['number']} · {$step['name']}";
            }
        }

        return $labels;
    }

    private function recheckDetails(array $plan, object $rework): array
    {
        $steps = Execution::reworkSteps($rework);
        $scope = [
            'recheck_scope' => $rework->recheck_scope ?? UnitQualityService::RECHECK_SCOPE_FULL,
            'recheck_steps' => $steps, 'recheck_step_labels' => $steps ? $this->recheckLabels($plan, $steps) : [],
        ];

        return $scope + ['rework' => $scope];
    }

    private function reworkJob(SerialUnit $unit, object $card, array $plan, array $target, object $rework, Workstation $station, User $actor, ?string $session): array
    {
        $job = $this->job($unit->workOrder, $target, $unit, $card);
        $job['active'] = $rework->status === 'claimed';
        $job['mine'] = $job['active'] && (int) $rework->claimed_by === $actor->id;
        $job['mode'] = ! $job['active'] ? 'rework_open' : ($job['mine'] ? 'rework_claimed' : 'rework_handover');
        $state = self::stepState($station, $card, $target)->first();
        $defectId = DB::table('execution_holds')->where('card_id', $card->id)->whereNotNull('defect_code_id')
            ->when($rework->inspection_hold_id, fn ($q, $id) => $q->where('id', $id),
                fn ($q) => $q->where('step_no', $rework->test_step)->whereNull('cleared_at'))
            ->latest('id')->value('defect_code_id')
            ?? ExecutionBadPartCase::where('tenant_id', $actor->tenant_id)->where('card_id', $card->id)
                ->where('rework_id', $rework->id)->whereNotNull('defect_code_id')->latest('id')->value('defect_code_id');
        $defect = $defectId ? ExecutionDefectCode::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->find($defectId, ['id', 'code', 'name', 'category', 'severity']) : null;
        $materials = $this->production->materialProgress($unit, $plan, $target['number'], includeIdentifiers: true);
        $job['next'] = match ($job['mode']) {
            'rework_open' => ['kind' => 'rework_claim', 'name' => '签收返工单'],
            'rework_handover' => ['kind' => 'rework_handover', 'name' => '接手返工单'],
            default => ['kind' => 'rework_repair', 'name' => '登记返工和换件情况'],
        };
        if ($job['mine'] && ($missing = $this->materialAction($materials))) {
            $job['next'] = $missing;
            $job['substitute_approvals'] = $this->substituteApprovals($unit, $card, $target);
        } elseif ($job['mine']) {
            $record = $this->sequence->record($card, $target);
            // PreassemblyInventory::bind verifies a complete set, including retained pieces.
            $feeders = $target['traveler']['stock_feeders'] ?? [];
            if (collect($feeders)->contains(fn ($feeder) => count($record['stock_feeders'][$feeder['key']] ?? []) < (int) $feeder['quantity'])) {
                $job['next'] = ['kind' => 'stock_feeders', 'name' => '扫描预装件', 'feeders' => $feeders];
            }
        }

        return $job + $this->recheckDetails($plan, $rework) + [
            'presented' => $this->presented($station, $card, $target, $actor, $session, $state),
            'rework_id' => $rework->id, 'target_step' => $target['number'], 'target_step_name' => $target['name'],
            'test_step' => $rework->test_step, 'test_step_name' => Execution::step($plan, $rework->test_step)['name'],
            'reason' => $rework->reason, 'defect_code' => $defect?->toArray(), 'claimed_by' => $rework->claimed_by,
            'claimed_by_name' => $this->reworkClaimant($rework, $actor), 'claimed_at' => $rework->claimed_at,
            'material_progress' => $materials,
        ];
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
                    'next' => ['kind' => 'inspection_hold', 'name' => '过程检验冻结'],
                    'presented' => $this->presented($station, $card, $step, $actor, $session, $state),
                    'inspection' => $this->inspectionState($unit, $card, $number, $cycle),
                ];
            }
        }

        return null;
    }

    private function inspectionState(SerialUnit $unit, object $card, int $step, int $cycle): array
    {
        return OrderTravelerController::presentSheetState($unit, $this->inspection->getSheetState($card, $step, $cycle),
            terminal: true, includeRecorders: true);
    }

    private function packStationMatches(object $card, array $pack, int $stationId): bool
    {
        $actual = $this->assignments->actual($card, $pack);

        return $actual !== null
            ? $actual === $stationId
            : in_array($stationId, StationAssignments::stationIds($pack), true);
    }

    private function semiFinishedStock(SerialUnit $unit, object $card, array $plan, Workstation $station, User $actor, ?int $preferred): ?array
    {
        $last = RouteRequirements::packStep($plan) ?? RouteRequirements::inspectionStep($plan);
        if (! $last || $unit->status === SerialUnit::STATUS_BLOCKED || ($preferred !== null && $preferred !== $last['number'])
            || $this->assignments->actual($card, $last) !== $station->id || ! SemiFinishedStockService::authorized($actor)
            || ! $this->qualified($unit->workOrder, $last, $station, $actor) || PreassemblyInventory::isBranchOrder($card->work_order_id)) {
            return null;
        }
        $stock = app(SemiFinishedStockService::class)->canStore($unit, $card, $plan, $unit->workOrder);
        if (! $stock['stored'] && ! $stock['eligible']) {
            return null;
        }

        // The last pass and its labor clock are already closed. A focused SN
        // accepts a bin scan without claiming the completed operation again.
        $job = $this->job($unit->workOrder, $last, $unit, $card);
        $job['end_mode'] = 'semi_finished';
        if ($stock['stored']) {
            return $job + ['mode' => 'stored', 'next' => null, 'semi_finished_stock' => $stock['receipt']];
        }
        $job['mine'] = true;

        return $job + ['mode' => 'store_semi_finished', 'next' => [
            'kind' => 'store_semi_finished', 'name' => '扫描半成品入库库位', 'material' => $stock['material'],
        ]];
    }

    private function finalQuality(SerialUnit $unit, object $card, array $plan, Workstation $station, User $actor, ?string $session): ?array
    {
        if (! $unit->serial_no || $card->fqc_at || (! Execution::can($actor, Execution::FINAL) && ! Execution::can($actor, Execution::OPERATE))
            || ! UnitQualityService::requiresFqc($plan)
            || ! $this->permanent($unit->workOrder, $actor) || PreassemblyInventory::isBranchOrder($unit->work_order_id)) {
            return null;
        }
        $inspection = RouteRequirements::inspectionSteps($plan);
        $last = RouteRequirements::inspectionStep($plan);
        $pack = RouteRequirements::packStep($plan);
        $finished = DB::table('execution_passes')->where('card_id', $card->id)->whereNull('invalidated_at')
            ->whereNotNull('finished_at')->pluck('step_no')->all();
        if (! $last || array_diff(array_column($inspection, 'number'), $finished)) {
            return null;
        }

        $atLast = $this->assignments->actual($card, $last) === $station->id
            && $this->qualityPermit($station, $actor, $last['capability_id'] ?? null);
        // Only FQC-authorized signers may enter standalone FQC mode at the packaging station;
        // OPERATE-only workers at pack_to_stock must continue into stepJob() (`mode='work'`).
        $atPack = ! $atLast && $pack !== null && Execution::can($actor, Execution::FINAL)
            && Execution::readyStep($card, $plan, $pack['number']) !== null
            && $this->packStationMatches($card, $pack, $station->id)
            && $this->qualityPermit($station, $actor, $pack['capability_id'] ?? null);
        if (! $atLast && ! $atPack) {
            return null;
        }
        $target = $atLast ? $last : $pack;
        $state = self::stepState($station, $card, $target)->first();

        return $this->job($unit->workOrder, $target, $unit, $card) + [
            'mode' => 'fqc',
            'end_mode' => $plan['end_mode'] ?? 'standard',
            'checks' => $plan['fqc'] ?? [],
            'can_fqc' => Execution::can($actor, Execution::FINAL),
            'needs_fqc' => true,
            'fqc_status' => 'pending',
            'presented' => $this->presented($station, $card, $target, $actor, $session, $state),
        ];
    }

    public static function usesLaborClock(array $step): bool
    {
        return ($step['timed'] ?? false) || ! ($step['traveler']['pack_to_stock'] ?? false);
    }

    private function stepJob(SerialUnit $unit, object $card, array $plan, array $step, Workstation $station, User $actor, ?string $session): array
    {
        $job = $this->job($unit->workOrder, $step, $unit, $card);
        $job['end_mode'] = $plan['end_mode'] ?? 'standard';
        if (($step['min_operators'] ?? 1) > 1 || $job['crew_checkins']->isNotEmpty()) {
            $job['crew_candidates'] = app(StepCrew::class)->candidates($unit->workOrder, $step, $station, $actor);
        }
        $actual = $this->assignments->actual($card, $step);
        $state = self::stepState($station, $card, $step)->first();
        $usesClock = self::usesLaborClock($step);
        if ($usesClock) {
            $clock = $this->time->status($card, $step['number'], $actor);
            $job['active'] = $clock !== null || ($actual === $station->id && isset($step['stations']));
            $job['mine'] = ($clock['participating'] ?? false) && $clock['state'] === 'active' && (int) $clock['station_id'] === $station->id;
        } else {
            $openPass = $actual !== null && StationActionSequence::pass($card, $step)->whereNull('finished_at')->exists();
            $job['active'] = $openPass || ($actual === $station->id && isset($step['stations']));
            $job['mine'] = $openPass && $actual === $station->id && $session !== null
                && $state?->owner_session === $session && (int) $state->owner_user_id === $actor->id;
        }
        $job['time_clock'] = $usesClock ? $clock : null;
        $job['active_exception'] = collect(app(StationExceptionService::class)->openForStation($station, $unit->tenant_id))
            ->first(fn ($exc) => (int) ($exc['serial_unit_id'] ?? 0) === $unit->id && (int) ($exc['step_no'] ?? 0) === $step['number']);
        $job['waiting'] = $job['active'] ? null : $this->initialBlocker($unit, $card, $plan, $step, $station, $job['shortage_diagnosis']);
        $job['needs_fqc'] = ! $card->fqc_at && ($step['traveler']['pack_to_stock'] ?? false) && UnitQualityService::requiresFqc($plan);
        $job['checks'] = $job['needs_fqc'] ? ($plan['fqc'] ?? []) : [];
        $last = $job['needs_fqc'] ? RouteRequirements::inspectionStep($plan) : null;
        $fqcStationStep = $last !== null && $this->assignments->actual($card, $last) === $station->id
            ? $last
            : ($last !== null && $this->packStationMatches($card, $step, $station->id) ? $step : null);
        $job['can_fqc'] = $fqcStationStep !== null && $unit->serial_no && ! PreassemblyInventory::isBranchOrder($unit->work_order_id)
            && Execution::can($actor, Execution::FINAL)
            && $this->qualityPermit($station, $actor, $fqcStationStep['capability_id'] ?? null)
            && $this->permanent($unit->workOrder, $actor)
            && array_column(Execution::pendingSteps($card, $plan), 'number') === [$step['number']];
        $job['fqc_status'] = $card->fqc_at ? 'released' : ($job['needs_fqc'] ? 'pending' : 'waiting');
        $job['finish_requested'] = $job['mine'] && $session !== null && $state?->finish_session === $session && $state->finish_requested_by === $actor->id;
        $job['presented'] = $job['mine'] || $this->presented($station, $card, $step, $actor, $session, $state);
        $job['inputs'] = $state ? json_decode($state->inputs ?? '{}', true, 512, JSON_THROW_ON_ERROR) : [];
        if (ProcessInspectionService::sheets(StationActionSequence::actions($step)) !== []) {
            $job['inspection'] = $this->inspectionState($unit, $card, $step['number'], $job['cycle']);
            $job['can_ng_hold'] = $this->assignments->actual($card, $step) === $station->id
                && StationQualifications::canAccessStation($actor, $station, shiftSupport: true)
                && ProcessInspectionService::canTriggerNgHold($actor);
        }

        if (! $job['active']) {
            return $job + ['mode' => 'start'];
        }
        $materials = $this->production->materialProgress($unit, $plan, $step['number'], includeIdentifiers: true);
        $job['materials'] = $materials;
        $components = $unit->components()->where('tenant_id', $unit->tenant_id)->installed()
            ->whereRelation('batchStep', 'step_number', $step['number'])->orderBy('id')
            ->with(['material' => fn ($q) => $q->where('tenant_id', $unit->tenant_id)->select('id', 'code'),
                'materialLot' => fn ($q) => $q->where('tenant_id', $unit->tenant_id)->select('id', 'lot_number'),
                'componentUnit' => fn ($q) => $q->where('tenant_id', $unit->tenant_id)
                    ->whereNotIn('id', MaterialLotStopService::heldUnits())->select('id', 'status')])
            ->get(['id', 'identifier', 'quantity', 'material_id', 'material_lot_id', 'component_serial_unit_id']);
        $linked = ExecutionBadPartCase::withTrashed()->where('tenant_id', $unit->tenant_id)->where('serial_unit_id', $unit->id)
            ->get(['removed_component_id', 'replacement_binding_id', 'replacement_binding_ids'])
            ->flatMap(fn ($case) => [$case->removed_component_id, $case->replacement_binding_id, ...($case->replacement_binding_ids ?? [])])->filter()->flip();
        $shortageCredited = $components->isEmpty() ? collect() : ExecutionUnitShortage::where('tenant_id', $unit->tenant_id)
            ->where('card_id', $card->id)->where('status', '!=', ExecutionUnitShortage::STATUS_CANCELLED)
            ->whereNotNull('resolution_binding_ids')->pluck('resolution_binding_ids')->flatten()->map(fn ($id) => (int) $id)->flip();
        $unfinished = $unit->status !== SerialUnit::STATUS_BLOCKED
            && ! StationActionSequence::pass($card, $step)->whereNotNull('finished_at')->exists();
        $job['installed_components'] = $components->map(fn ($component) => [
            ...$component->only(['id', 'identifier', 'quantity', 'material_id']),
            'material_code' => $component->material?->code, 'lot_number' => $component->materialLot?->lot_number,
            'can_undo_mistake' => $unfinished && $component->material_lot_id !== null
                && ! $linked->has($component->id) && ! $shortageCredited->has($component->id)
                && ($component->component_serial_unit_id === null || $component->componentUnit?->status === SerialUnit::STATUS_COMPLETED),
        ]);
        $job['substitute_approvals'] = $this->substituteApprovals($unit, $card, $step);
        $record = $this->sequence->record($card, $step);
        // A partly detached feeder still has a key. Only count complete sets as installed in the action list.
        foreach ($step['traveler']['stock_feeders'] ?? [] as $feeder) {
            if (count($record['stock_feeders'][$feeder['key']] ?? []) < (int) $feeder['quantity']) {
                unset($record['stock_feeders'][$feeder['key']]);
            }
        }
        $rows = $this->sequence->progress($unit, $card, $step, $materials, $record);
        $routeTasks = DB::table('execution_route_tasks')->where(['card_id' => $card->id, 'step_no' => $step['number'],
            'cycle' => Execution::stepCycle($card, $step['number'])])->get();
        $job['actions'] = $rows;
        $job['next'] = $this->nextAction($unit, $card, $step, $job, $rows, $materials, $routeTasks, $station, $actor, $record);
        if (($job['next']['kind'] ?? null) === 'finish') {
            $blockers = $this->production->completionBlockers($unit, $card, $plan, $step, actor: $actor, shiftSupport: true);
            if ($blockers !== []) {
                $job['next'] = ['kind' => 'wait', 'name' => $blockers[0]];
            }
        }

        return $job + ['mode' => 'work'];
    }

    private function substituteApprovals(SerialUnit $unit, object $card, array $step): Collection
    {
        return app(SubstituteApprovals::class)->list($unit->workOrder, $card->release_id)
            ->where('step_no', $step['number'])->values()->map(fn ($approval) => collect($approval)->only([
                'id', 'step_no', 'primary_material_id', 'primary_revision', 'actual_material_id', 'actual_revision',
                'primary_quantity', 'actual_quantity', 'label',
            ])->all());
    }

    private function materialAction(array $materials, bool $allowShortage = false): ?array
    {
        $missing = array_values(array_filter($materials,
            fn (array $material) => $material['invalid'] || round($material['required'] - $material['installed']
                - ($allowShortage ? ($material['authorized_short_qty'] ?? 0) : 0), 4) !== 0.0));
        if (! $missing) {
            return null;
        }
        $allSerial = collect($missing)->every(fn (array $material) => Execution::captureMode($material) === 'serial');
        $anySerial = collect($missing)->contains(fn (array $material) => Execution::captureMode($material) === 'serial');

        return ['kind' => 'material', 'name' => $allSerial ? '扫描核心件 SN' : ($anySerial ? '扫描核心件 SN 或物料批次' : '扫描物料批次'), 'materials' => $missing];
    }

    private function nextAction(SerialUnit $unit, object $card, array $step, array $job, array $rows, array $materials, $tasks, Workstation $station, User $actor, array $record): array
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
            $gate = $job['inspection']['gate'];
            $pendingRoles = collect([...$gate['missing_signatures'], ...$gate['stale_signatures']])
                ->whereStrict('action_id', $row['id'])->pluck('role_type');
            $needsIpqc = collect([...$gate['missing_ipqc_items'], ...$gate['ng_ipqc_items']])->containsStrict('action_id', $row['id']);
            $needsSupervisor = ($sheet['supervisor_sign'] ?? false) && $pendingRoles->contains('supervisor');
            $selfRecorder = $job['inspection']['items']->where('action_id', $row['id'])
                ->where('verdict', '!=', 'pending')->contains('recorded_by', $actor->id);
            $valuesReady = ! collect([...$gate['missing_items'], ...$gate['missing_photos'], ...$gate['invalid_evidence'], ...$gate['ng_items']])
                ->containsStrict('action_id', $row['id']);
            $selfReady = $valuesReady
                && ! (($sheet['self_sign'] ?? in_array('self', InspectionDefinition::roles($sheet), true)) && $pendingRoles->contains('self'));
            $canMutual = $selfReady && ! $selfRecorder && $pendingRoles->contains('mutual') && $this->assignments->actual($card, $step) === $station->id
                && $this->permanent($unit->workOrder, $actor) && $this->qualityPermit($station, $actor, $step['capability_id'] ?? null)
                && $this->qualified($unit->workOrder, $step, $station, $actor, requireCraft: false)
                && (Execution::can($actor, Execution::QUALITY)
                    || Execution::can($actor, Execution::FINAL)
                    || Execution::can($actor, Execution::OPERATE))
                && (! isset($sheet['mutual_craft']) || StationCrafts::permitted($actor, ['craft_id' => $sheet['mutual_craft'], 'capability_id' => $step['capability_id'] ?? null], $station->id));
            $onLine = $this->assignments->actual($card, $step) === $station->id
                && StationQualifications::canAccessStation($actor, $station, shiftSupport: true);
            $canIpqc = $valuesReady && $needsIpqc && $onLine && Execution::can($actor, Execution::QUALITY);
            $canSupervisor = $valuesReady && ! $selfRecorder && $needsSupervisor && $onLine && Execution::can($actor, Execution::SUPERVISE);
            $canNgHold = $onLine && ProcessInspectionService::canTriggerNgHold($actor);

            return ['kind' => InspectionDefinition::KIND, 'name' => $sheet['title'], 'action_id' => $row['id'],
                'mutual_available' => $canMutual, 'independent_available' => $canIpqc || $canSupervisor,
                'can_mutual' => $canMutual, 'can_ipqc' => $canIpqc, 'can_supervisor_sign' => $canSupervisor,
                'can_ng_hold' => $canNgHold,
                'needs_ipqc' => $needsIpqc, 'needs_supervisor_sign' => $needsSupervisor];
        }
        if (($row['kind'] ?? null) === UnitProductionService::BIND_FINAL_SN) {
            return ['kind' => UnitProductionService::BIND_FINAL_SN, 'name' => $row['name'], 'action_id' => $row['id'],
                'rescan' => $row['parameters']['rescan'], 'pending_final_sn' => $record['pending_final_sn'] ?? null];
        }
        if (($rows === [] || ($row['kind'] ?? null) === 'material_bind')
            && ($action = $this->materialAction($materials, allowShortage: ! ($step['traveler']['pack_to_stock'] ?? false)))) {
            return $action;
        }
        $feeders = $step['traveler']['stock_feeders'] ?? [];
        if (($rows === [] || ($row['kind'] ?? null) === 'material_bind')
            && collect($feeders)->contains(fn ($item) => count($record['stock_feeders'][$item['key']] ?? []) < (int) $item['quantity'])) {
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
        if ($reason = IpqcRequirement::check($card, $step, Execution::stepCycle($card, $step['number']))) {
            $canInspect = Execution::can($actor, Execution::QUALITY) && $this->permanent($unit->workOrder, $actor)
                && $this->qualityPermit($station, $actor, $step['capability_id'] ?? null);

            return ['kind' => $canInspect ? 'ipqc' : 'wait', 'name' => '等待质量员完成'.$reason];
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
                ? ($job['finish_requested'] && $job['end_mode'] !== 'semi_finished' ? ['kind' => 'store', 'name' => '扫描成品库位']
                    : ['kind' => 'finish', 'name' => '请回扫本台实物 SN 确认包装完工。'])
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

    private function presented(Workstation $station, object $card, array $step, User $actor, ?string $session, ?object $state): bool
    {
        return $session !== null && (($state?->presented_session === $session && (int) $state->presented_by === $actor->id)
            || DB::table('station_terminal_presentations')->where([
                'workstation_id' => $station->id, 'card_id' => $card->id, 'step_no' => $step['number'],
                'cycle' => Execution::stepCycle($card, $step['number']), 'session_hash' => $session, 'user_id' => $actor->id,
            ])->exists());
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

    private function initialBlocker(SerialUnit $unit, object $card, array $plan, array $step, Workstation $station, ?array &$shortageDiagnosis): ?string
    {
        try {
            app(RouteRequirements::class)->assertFeedersReady($card, $step);
        } catch (ValidationException $exception) {
            return $exception->errors()['execution'][0];
        }

        if (StepMaterials::stepRequiresMaterials($plan, $step['number'])) {
            $inventory = app(StepMaterials::class);
            $shortages = $inventory->shortages($plan, $step['number'], $inventory->forOrder($unit->workOrder), $card->id);

            if ($shortages !== []) {
                $shortageDiagnosis = $inventory->diagnoseStepShortages($unit->workOrder, $plan, $step, $unit);

                return $this->shortageMessage($unit->workOrder, $shortages);
            }
        }

        return $this->capacityBlocker($step, $station, $unit->work_order_id);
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
        $items = array_map(function (array $row): string {
            $short = rtrim(rtrim(number_format((float) $row['short'], 4, '.', ''), '0'), '.');
            $rev = ($row['revision'] ?? null) === null ? '' : '（版本 '.$row['revision'].'）';

            return $row['code'].$rev.' 缺 '.$short;
        }, $shortages);

        return '工单 '.$order->order_no.' 当前工序缺少已签收物料：'.implode('、', $items).'（只需签收本工序当前台所需数量即可开工）。';
    }

    private function job(WorkOrder $order, array $step, ?SerialUnit $unit = null, ?object $card = null): array
    {
        return ['order_id' => $order->id, 'order_no' => $order->order_no, 'release' => (int) ($card->release_id ?? $order->execution_release_id), 'product' => $order->productType?->name,
            'step' => $step['number'], 'step_name' => $step['name'], 'sop' => $step['instruction'] ?? null,
            'unit' => $unit?->id, 'serial' => $unit?->display_id, 'cycle' => $card ? Execution::stepCycle($card, $step['number']) : null,
            'crew_checkins' => $card ? app(StepCrew::class)->active($card->id, $step['number'], Execution::stepCycle($card, $step['number'])) : [],
            'crew_candidates' => [],
            'waiting' => null, 'active' => false, 'mine' => false, 'finish_requested' => false,
            'time_clock' => null, 'active_exception' => null];
    }
}
