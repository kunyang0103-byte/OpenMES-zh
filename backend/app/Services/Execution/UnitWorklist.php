<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Quality\MaterialLotStopService;
use App\Support\InspectionPermissions;
use Illuminate\Support\Facades\DB;

class UnitWorklist
{
    /** Read-only projection of the assignments and per-unit records for the selected order. */
    public function forOrder(WorkOrder $order, User $actor, ?int $selectedStation = null, bool $qualityOnly = false, bool $shiftSupport = false): array
    {
        $plan = Execution::plan($order->execution_release_id);
        $orderBlocker = Execution::orderBlocker($order);
        $materials = app(StepMaterials::class);
        // A shared reservation snapshot is needed only on material-bearing steps.
        $snapshot = null;
        $inventory = function () use ($materials, $order, &$snapshot) {
            return $snapshot ??= $materials->forOrder($order);
        };
        $branch = PreassemblyInventory::isBranchOrder($order->id);
        $stations = Workstation::active()->where('line_id', $order->line_id)
            ->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->get(['id', 'workstation_type_id', 'tenant_id', 'line_id']);
        $activeStations = $stations->keyBy('id');
        $qualified = StationQualifications::forStations($actor, $stations, shiftSupport: $shiftSupport && ! $qualityOnly);
        $candidates = fn ($step, $critical = null) => array_values(array_filter(StationAssignments::stationIds($step),
            fn ($id) => (! isset($step['stations']) || $activeStations->has($id)) && $qualified($id, $critical ?? $step['critical'], $step['capability_id'] ?? null)));
        $crafts = StationCrafts::forUser($actor, $stations);
        $operatorCandidates = fn ($step) => array_values(array_filter($candidates($step),
            fn ($station) => StationCrafts::allows($crafts, $step, $station)));
        $operator = ! $qualityOnly && Execution::can($actor, Execution::OPERATE);
        $quality = Execution::can($actor, Execution::QUALITY);
        $final = Execution::can($actor, Execution::FINAL);
        $warehouse = ! $qualityOnly && Execution::can($actor, InspectionPermissions::RECEIVE);
        $device = ! $qualityOnly && Execution::can($actor, Execution::DEVICE);
        $url = '/operator/work-order/'.$order->id.'/traveler';
        $tasks = [];
        $units = [];
        $materialWaits = [];
        $sequence = app(StationActionSequence::class);
        foreach ($this->cardsWithFacts($order) as $card) {
            $frozenPlan = $card->plan;
            $isGraph = Execution::hasGraph($frozenPlan);
            $station = $isGraph ? $selectedStation : null;
            $steps = Execution::unitSteps($frozenPlan);
            $records = $card->passes;
            $finished = $records->filter(fn ($pass) => $pass->finished_at)->keys()->all();
            $ready = Execution::readyAfter($frozenPlan, $finished);
            $pending = Execution::pendingAfter($frozenPlan, $finished);
            $unitClaims = $card->claims;
            $actual = function (array $step) use ($unitClaims, $card, $records): ?int {
                if (! isset($step['stations'])) {
                    return (int) $step['station'];
                }
                $cycle = $records->get($step['number'])?->cycle ?? Execution::stepCycle($card, $step['number']);
                $station = $unitClaims->get($step['number'].':'.$cycle)?->workstation_id;

                return $station === null ? null : (int) $station;
            };
            $qualifiedAt = fn ($step, $critical = null) => in_array($actual($step), $candidates($step, $critical), true);
            $operatorAt = fn ($step) => in_array($actual($step), $operatorCandidates($step), true);
            $step = $ready[0] ?? null;
            $label = $card->label;
            $needsLabel = UnitLabelService::required($card->plan) && ! $label?->confirmed_at;
            $href = $url.'?'.http_build_query(array_filter(['unit' => $card->serial_unit_id, 'workstation' => $station]));
            $identifier = $card->serial_no ?? $card->psn;
            $current = $ready ? implode('、', array_column($ready, 'name')) : ($pending ? '等待前置工序' : '工序已完成');
            $units[] = ['id' => $card->serial_unit_id, 'label' => $identifier, 'psn' => $card->psn, 'href' => $href, 'current' => $needsLabel ? '待实物回扫' : $current,
                'status' => $card->recalled && $card->status !== 'scrapped' ? 'blocked' : $card->status, 'stored' => $card->stored];
            $rw = $card->repair;
            $blocked = $card->holds;
            $extraHold = json_decode($card->extra_data ?? '{}', true, flags: JSON_THROW_ON_ERROR)['hold'] ?? null;
            $unavailable = $rw ? Execution::hasUnrelatedReworkHold($blocked, $rw, $extraHold)
                : ($blocked->isNotEmpty() || $card->status === SerialUnit::STATUS_BLOCKED || ! empty($extraHold));
            $reinspection = ! $unavailable && $rw?->status === 'awaiting_retest';
            $add = function (string $action, string $place, string $node, string $tab = '工艺流程', array $stations = [], ?int $at = null) use (&$tasks, $card, $identifier, $href, $station, $reinspection) {
                if ($station !== null && ($at !== null && $station !== $at || $stations !== [] && ! in_array($station, $stations, true))) {
                    return;
                }
                if ($station !== null && $stations !== []) {
                    $stations = [$station];
                }
                $tasks[] = ['unit' => $card->serial_unit_id, 'identifier' => $identifier, 'action' => $action, 'place' => $place, 'node' => $node, 'tab' => $tab,
                    'stations' => $stations, 'reinspection' => $reinspection,
                    'href' => $href.'&'.http_build_query(['node' => $node, 'tab' => $tab])];
            };
            if ($orderBlocker || in_array($card->status, ['shipped', 'scrapped'], true)) {
                continue;
            }
            if ($card->recalled) {
                if ($quality) {
                    $tasks[] = ['unit' => $card->serial_unit_id, 'identifier' => $identifier, 'action' => '处置质量停用',
                        'place' => $step['name'] ?? '质量', 'node' => 'm-'.($step['number'] ?? $steps[0]['number']), 'tab' => '质量与返工',
                        'href' => '/production-containment?'.http_build_query(['serial' => $identifier])];
                }

                continue;
            }
            if ($rw && $rw->status !== 'awaiting_retest') {
                $target = collect($steps)->firstWhere('number', $rw->target_step);
                if ($target && $operator && ($rw->status === 'open' ? $operatorCandidates($target) : $operatorAt($target) && $rw->claimed_by === $actor->id)) {
                    $add($rw->status === 'open' ? '签收返工' : '处理返工', $target['name'], 'm-'.$target['number'], '质量与返工',
                        $rw->status === 'open' && $isGraph ? $operatorCandidates($target) : [], $actual($target));
                }

                continue;
            }
            if ($unavailable) {
                if ($quality) {
                    $add('处置异常', $step['name'] ?? '质量', 'm-'.($step['number'] ?? $steps[0]['number']), '质量与返工');
                }

                continue;
            }
            if ($needsLabel) {
                $first = $steps[0];
                if ($label && $operator && in_array((int) $label->workstation_id, $operatorCandidates($first), true)) {
                    $add('回扫实物 SN', $first['name'], 'm-'.$first['number'], at: (int) $label->workstation_id);
                }

                continue;
            }
            $last = $steps[array_key_last($steps)];
            $packing = $last['traveler']['pack_to_stock'] ?? false;
            $palletState = $card->direct_state ?? $card->stacked_state;
            $sealed = $card->packed_at && ($card->box_state || $palletState)
                && $card->box_state !== 'open' && $palletState !== 'open';
            $completed = $card->signed->filter(fn ($task) => (int) $task->cycle === Execution::stepCycle($card, $task->step_no));
            $feederSteps = $pending;
            if ($rw) {
                $targetDone = in_array($rw->target_step, $finished, true);
                $canRetest = fn ($stage) => ($targetDone || $stage['number'] === $rw->target_step)
                    && Execution::allowsRetestStep($frozenPlan, $rw, $stage['number']);
                $ready = array_filter($ready, $canRetest);
                $feederSteps = array_filter($pending, $canRetest);
            }
            if ($isGraph) {
                $this->addFeeders($feederSteps, $completed, $operator, $qualified, $add);
            }
            foreach ($pending ? $ready : [null] as $step) {
                $beforePacking = $packing && $step && $step['number'] === $last['number'];
                $ordered = $step && StationActionSequence::actions($step) !== [];
                $upNext = null;
                if ($ordered) {
                    $number = $step['number'];
                    $pass = $records->get($number);
                    $record = json_decode($pass->production_record ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                    $passSigners = $completed->where('step_no', $number)->where('kind', 'signer')->pluck('task_key')->all();
                    $rows = $sequence->rows($step, $record, $passSigners, fn (string $kind) => match ($kind) {
                        'unit_label_confirm' => (bool) $label?->confirmed_at,
                        'timed_operation' => (bool) (array_key_exists('timed_action_at', $record) ? $record['timed_action_at'] : $pass?->started_at),
                        'device_test' => TestReportService::requirementsMet($card, $step),
                        'material_bind' => StationActionSequence::materialComplete($step, $record,
                            StepMaterials::stepRequiresMaterials($frozenPlan, $number)
                                ? $materials->progress($frozenPlan, $number, $card->serial_unit_id, $inventory()) : []),
                        'pack_to_stock' => (bool) $card->fqc_at && $sealed,
                        default => false,
                    });
                    $upNext = collect($rows)->firstWhere('state', 'ready');
                }
                if (($beforePacking || ! $step) && ! $branch) {
                    $semi = ($frozenPlan['end_mode'] ?? null) === 'semi_finished';
                    $inspection = RouteRequirements::inspectionStep($frozenPlan);
                    if ($beforePacking && isset($last['stations']) && $actual($last) === null && ($ordered || $card->fqc_at || ! $card->serial_no)
                        && $operator && ($stations = $operatorCandidates($last))) {
                        $add('扫描认领包装工位', $last['name'], 'm-'.$last['number'], '工艺流程', $stations);
                    } elseif (! $card->serial_no && $operator && $operatorAt($last)) {
                        $add('绑定成品 SN', $last['name'], 'm-'.$last['number'], at: $actual($last));
                    } elseif ($card->serial_no && ! $card->fqc_at && UnitQualityService::requiresFqc($frozenPlan) && $final && $qualifiedAt($inspection, true)) {
                        $add('签署 FQC 放行', $inspection['name'], 'm-'.$last['number'], at: $actual($inspection));
                    } elseif ($semi && ! $step) {
                        if (($warehouse || $operator) && ! $card->stored && $card->serial_no && $card->completed_at
                            && (! UnitQualityService::requiresFqc($frozenPlan) || $card->fqc_at)) {
                            $add('半成品入库', $last['name'], 'm-'.$last['number']);
                        }
                    } elseif ($card->fqc_at && $packing && (! $ordered || (in_array($upNext['kind'] ?? null, [null, 'pack_to_stock', 'finish_step'], true)
                            && (! $sealed || ($upNext['pending_signers'] ?? []) === [])))
                        && $operator && $operatorAt($last)) {
                        if (! $sealed || ! $card->stored) {
                            $add($sealed ? ($semi ? '确认包装完工' : '确认包装入库') : ($card->stored ? '补齐封装' : '包装整机'), $last['name'], 'm-'.$last['number'], at: $actual($last));
                        }
                    } elseif ($card->fqc_at && ! $packing && ! $card->stored && $warehouse) {
                        $add('确认入库', $last['name'], 'm-'.$last['number']);
                    }

                    if (! $ordered || ! $step) {
                        continue;
                    }
                }
                if (! $step) {
                    continue;
                }
                $number = $step['number'];
                $cycle = Execution::stepCycle($card, $number);
                $node = 'm-'.$number;
                $shortages = [];
                $candidateStations = $actual($step) === null && $operator ? $operatorCandidates($step) : [];
                if ($operator && ($operatorAt($step) || $candidateStations !== []) || $device && $step['test'] && $qualifiedAt($step, true)) {
                    $shortages = StepMaterials::stepRequiresMaterials($frozenPlan, $number)
                        ? $materials->shortages($frozenPlan, $number, $inventory(), $card->id) : [];
                    if ($shortages !== [] && ($station === null || $actual($step) === $station || in_array($station, $candidateStations, true))) {
                        $materialWaits[] = ['identifier' => $identifier, 'place' => $step['name'], 'shortages' => $shortages,
                            'href' => $href.'&node='.$node];
                    }
                }
                if ($quality && ! empty($step['test_report'])
                    && DB::table('execution_test_tasks as t')->join('execution_test_reports as r', 'r.task_id', '=', 't.id')
                        ->where(['t.card_id' => $card->id, 't.step_no' => $number, 't.cycle' => $cycle, 'r.status' => 'review'])
                        ->whereIn('t.workstation_id', $candidates($step, true))->exists()) {
                    $add('复核测试报告', $step['name'], $node, at: $actual($step));
                }
                if ($quality && ($reason = $card->ipqc->reason($card, $step, $cycle)) && $qualifiedAt($step, true)) {
                    $add($reason === IpqcRequirement::DAILY ? '登记每日首件必检 IPQC' : '登记必检 IPQC',
                        $step['name'], $node, '质量与返工', at: $actual($step));
                }
                $prerequisites = true;
                $feedersReady = true;
                foreach ($step['traveler']['signers'] ?? [] as $signer) {
                    if (! $completed->contains(fn ($t) => $t->step_no === $number && $t->kind === 'signer' && $t->task_key === $signer['key'])) {
                        $prerequisites = false;
                        if ($ordered && (! in_array($signer['key'], $upNext['pending_signers'] ?? [], true)
                                || (! $upNext['recorded'] && $upNext['kind'] !== 'finish_step'))) {
                            continue;
                        }
                        $pair = StationActionSequence::signerPair($step, $signer['key']);
                        $signingStation = isset($step['stations']) && in_array((int) $signer['station'], StationAssignments::stationIds($step), true)
                            ? $actual($step) : (int) $signer['station'];
                        $capability = $signingStation === $actual($step) ? ($step['capability_id'] ?? null) : null;
                        if ($operator && $actual($step) && $qualified($signingStation, $step['critical'], $capability)
                            && ! $completed->contains(fn ($t) => $t->step_no === $number && $t->kind === 'signer'
                                && $t->performed_by === $actor->id && ($pair === [] || in_array($t->task_key, $pair, true)))) {
                            $add($signer['label'], $step['name'], $node, at: $signingStation);
                        }
                    }
                }
                foreach ($feederSteps as $stage) {
                    if ($stage['number'] < $number) {
                        continue;
                    }
                    foreach ($stage['traveler']['feeders'] ?? [] as $feeder) {
                        if ($completed->contains(fn ($t) => $t->step_no === $stage['number'] && $t->kind === 'feeder' && $t->task_key === $feeder['key'])) {
                            continue;
                        }
                        if ($stage['number'] === $number) {
                            $prerequisites = false;
                            $feedersReady = false;
                        }
                        $capability = (int) $feeder['station'] === (int) $stage['station'] ? ($stage['capability_id'] ?? null) : null;
                        if (! $isGraph && $operator && $qualified($feeder['station'],
                            $stage['critical'] || in_array($feeder['class'] ?? '', ['key', 'special'], true), $capability)) {
                            $add('登记预装', $feeder['label'], 'f-'.$stage['number'].'-'.$feeder['key']);
                        }
                    }
                }
                if ($ordered) {
                    $kind = $upNext['kind'] ?? 'finish_step';
                    $supplyReady = $feedersReady && $shortages === [];
                    $needsSignature = ($upNext['pending_signers'] ?? []) !== [] && ($upNext['recorded'] || $kind === 'finish_step');
                    if ($operator && $candidateStations !== [] && ! $beforePacking && ($kind !== 'timed_operation' || $supplyReady)) {
                        $add($kind === 'timed_operation' ? '扫描认领并开工' : '扫描认领工位', $step['name'], $node, '工艺流程', $candidateStations);
                    } elseif (($kind === 'device_test' && $device && $qualifiedAt($step, true)
                            || $operator && $operatorAt($step) && (! $isGraph || $kind !== 'device_test'))
                        && ! $needsSignature && ! ($beforePacking && in_array($kind, ['pack_to_stock', 'finish_step'], true))
                        && (! in_array($kind, ['material_bind', 'timed_operation'], true) || $supplyReady)) {
                        $add($upNext['name'] ?? '确认本工序完工', $step['name'], $node, at: $actual($step));
                    }

                    continue;
                }
                if ($shortages === [] && $feedersReady && $operator && $candidateStations !== []) {
                    $add('扫描认领并开工', $step['name'], $node, '工艺流程', $candidateStations);
                } elseif ($shortages === [] && $prerequisites && ($operator && $operatorAt($step) || $device && $step['test'] && $qualifiedAt($step, true))) {
                    $tested = $card->tests->first(fn ($r) => $r->step_no === $number && $r->cycle === $cycle)?->verdict === 'pass';
                    if ($step['test'] && ! empty($step['test_report'])) {
                        $tested = TestReportService::requirementsMet($card, $step);
                    }
                    if ((! $operator || ! $operatorAt($step)) && ($tested || ($step['timed'] && ! $records->get($number)?->started_at))) {
                        continue;
                    }
                    $action = ($step['timed'] && ! $records->get($number)?->started_at) ? '登记开工' : ($step['test'] && ! $tested ? '核对测试结果' : '办理工序');
                    $add($action, $step['name'], $node, at: $actual($step));
                }
            }
        }
        $labelStep = UnitLabelService::labelStep($plan);
        $first = $labelStep ?? $plan['steps'][0];
        $open = in_array($order->status, ['ACCEPTED', 'IN_PROGRESS'], true) && ! $orderBlocker;
        $remaining = app(WorkOrderPlanService::class)->launchCapacity($order);
        $preparations = app(WorkOrderPreparation::class)->forTraveler($order->execution_release_id, $plan);
        $pendingPreparation = collect($preparations)->firstWhere('current', true);
        $preparationStations = $open && $operator && $pendingPreparation
            ? array_values(array_filter($operatorCandidates($pendingPreparation['step']), fn ($id) => $activeStations->has($id)))
            : [];
        $firstStations = $operatorCandidates($first);
        if (Execution::hasGraph($plan) && $selectedStation !== null) {
            $firstStations = array_values(array_intersect($firstStations, [$selectedStation]));
            $preparationStations = array_values(array_intersect($preparationStations, [$selectedStation]));
        }

        return ['url' => $url, 'tasks' => $tasks, 'units' => $units, 'remaining' => $remaining, 'launched' => count($units),
            'blocker' => $orderBlocker, 'can_launch' => $open && $remaining > 0 && $operator && ! $pendingPreparation && $firstStations !== [],
            'materials_link' => $warehouse || $operator || $quality || Execution::can($actor, Execution::ENGINEER),
            'shortages' => $open && $remaining > 0 && ! $pendingPreparation && (! Execution::hasGraph($plan) || $selectedStation === null || $firstStations !== [])
                && collect(Execution::readyAfter($plan, []))->contains(fn ($step) => StepMaterials::stepRequiresMaterials($plan, $step['number']))
                ? app(UnitProductionService::class)->launchShortages($order, $plan, $inventory()) : [],
            'material_waits' => $materialWaits,
            'first' => $first, 'first_stations' => $firstStations, 'requires_unit_label' => $labelStep !== null,
            'preparations' => $preparations, 'pending_preparation' => $pendingPreparation, 'preparation_stations' => $preparationStations,
            'preparation_release_id' => $order->execution_release_id,
            'status' => $order->status, 'order_no' => $order->order_no, 'product' => $order->productType?->name,
            'planned' => (int) $order->planned_qty, 'done' => (int) $order->produced_qty];
    }

    /** The ordinal is unique within an order and is also the display order. */
    private function cardsWithFacts(WorkOrder $order): \Generator
    {
        $query = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->leftJoin('unit_cartons as box', 'box.id', '=', 'u.carton_id')
            ->leftJoin('pallets as direct', 'direct.id', '=', 'u.pallet_id')
            ->leftJoin('pallets as stacked', 'stacked.id', '=', 'box.pallet_id')
            ->where('c.work_order_id', $order->id)
            ->select(['c.id', 'c.work_order_id', 'c.ordinal', 'c.serial_unit_id', 'c.release_id', 'c.batch_id', 'c.cycle', 'c.operation_cycles', 'c.fqc_at', 'c.completed_at',
                'u.serial_no', 'u.psn', 'u.packed_at', 'u.status', 'u.extra_data', 'box.status as box_state', 'direct.status as direct_state', 'stacked.status as stacked_state']);
        foreach ($query->lazyById(500, 'c.ordinal', 'ordinal')->chunk(500) as $chunk) {
            $cards = $chunk->collect();
            $ids = $cards->pluck('id');
            $plans = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())->pluck('plan', 'id')
                ->map(fn ($raw) => json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
            $labels = DB::table('execution_unit_labels')->whereIn('card_id', $ids)->get(['card_id', 'workstation_id', 'confirmed_at'])->keyBy('card_id');
            $passes = DB::table('execution_passes')->whereIn('card_id', $ids)->whereNull('invalidated_at')
                ->get(['card_id', 'step_no', 'cycle', 'started_at', 'finished_at', 'production_record'])->groupBy('card_id');
            $claims = DB::table('execution_station_claims')->whereIn('card_id', $ids)
                ->where(fn ($q) => $q->whereNull('released_at')->orWhereNotNull('finished_at'))
                ->get()->groupBy('card_id')->map(fn ($rows) => $rows->keyBy(fn ($row) => $row->step_no.':'.$row->cycle));
            $signed = DB::table('execution_route_tasks')->whereIn('card_id', $ids)->get(['card_id', 'cycle', 'step_no', 'kind', 'task_key', 'performed_by'])->groupBy('card_id');
            $holds = DB::table('execution_holds')->whereNull('cleared_at')->select(['id', 'card_id', 'batch_id', 'kind', 'step_no']);
            $byCard = (clone $holds)->whereIn('card_id', $ids)->get()->groupBy('card_id');
            $byBatch = $holds->whereNull('card_id')->whereIn('batch_id', $cards->pluck('batch_id')->unique())->get()->groupBy('batch_id');
            $repairs = DB::table('execution_reworks')->whereIn('card_id', $ids)->whereNull('closed_at')->get()->keyBy('card_id');
            $tests = DB::table('execution_tests')->whereIn('card_id', $ids)->orderByDesc('tested_at')->orderByDesc('id')->get(['card_id', 'cycle', 'step_no', 'verdict'])->groupBy('card_id');
            $ipqc = IpqcRequirement::load($cards, $plans->flatMap(fn ($plan) => $plan['steps']));
            $recallHolds = MaterialLotStopService::heldUnits()->whereIn('u.serial_unit_id', $cards->pluck('serial_unit_id'))
                ->pluck('u.serial_unit_id')->flip();
            $stored = DB::table('execution_stock_units')->whereIn('card_id', $ids)->pluck('card_id')
                ->concat(DB::table(SemiFinishedStockService::RECEIPTS)->whereIn('card_id', $ids)->pluck('card_id'))->flip();
            foreach ($cards as $card) {
                $card->plan = $plans[$card->release_id];
                $card->label = $labels->get($card->id);
                $card->passes = $passes->get($card->id, collect())->keyBy('step_no');
                $card->claims = $claims->get($card->id, collect());
                $card->signed = $signed->get($card->id, collect());
                $card->holds = $byBatch->get($card->batch_id, collect())->concat($byCard->get($card->id, []))
                    ->where('batch_id', $card->batch_id);
                $card->repair = $repairs->get($card->id);
                $card->tests = $tests->get($card->id, collect());
                $card->ipqc = $ipqc;
                $card->recalled = $recallHolds->has($card->serial_unit_id);
                $card->stored = $stored->has($card->id);
                yield $card;
            }
        }
    }

    private function addFeeders(array $steps, $completed, bool $operator, \Closure $qualified, \Closure $add): void
    {
        if (! $operator) {
            return;
        }
        foreach ($steps as $step) {
            foreach ($step['traveler']['feeders'] ?? [] as $feeder) {
                $capability = (int) $feeder['station'] === (int) $step['station'] ? ($step['capability_id'] ?? null) : null;
                if ($qualified($feeder['station'], $step['critical'] || in_array($feeder['class'] ?? '', ['key', 'special'], true), $capability)
                    && ! $completed->contains(fn ($t) => $t->step_no === $step['number'] && $t->kind === 'feeder' && $t->task_key === $feeder['key'])) {
                    $add('登记预装', $feeder['label'], 'f-'.$step['number'].'-'.$feeder['key'], at: (int) $feeder['station']);
                }
            }
        }
    }
}
