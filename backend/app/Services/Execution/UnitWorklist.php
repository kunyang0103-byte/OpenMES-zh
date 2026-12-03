<?php

namespace App\Services\Execution;

use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportService;
use Illuminate\Support\Facades\DB;

class UnitWorklist
{
    /** Read-only projection of the assignments and per-unit records for the selected order. */
    public function forOrder(WorkOrder $order, User $actor): array
    {
        $plan = Execution::plan($order->execution_release_id);
        $orderBlocker = Execution::orderBlocker($order);
        $materials = app(StepMaterials::class);
        $inventory = $materials->forOrder($order);
        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->leftJoin('unit_cartons as box', 'box.id', '=', 'u.carton_id')
            ->leftJoin('pallets as direct', 'direct.id', '=', 'u.pallet_id')
            ->leftJoin('pallets as stacked', 'stacked.id', '=', 'box.pallet_id')
            ->where('c.work_order_id', $order->id)->orderBy('c.ordinal')
            ->get(['c.id', 'c.ordinal', 'c.serial_unit_id', 'c.release_id', 'c.batch_id', 'c.cycle', 'c.fqc_at', 'c.completed_at',
                'u.serial_no', 'u.psn', 'u.packed_at', 'u.status', 'box.status as box_state', 'direct.status as direct_state', 'stacked.status as stacked_state']);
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
        $holds = DB::table('execution_holds')->whereIn('batch_id', $cards->pluck('batch_id')->unique())->whereNull('cleared_at')->get(['card_id', 'batch_id', 'kind'])->groupBy('batch_id');
        $repairs = DB::table('execution_reworks')->whereIn('card_id', $ids)->whereNull('closed_at')->get()->keyBy('card_id');
        $tests = DB::table('execution_tests')->whereIn('card_id', $ids)->orderByDesc('tested_at')->orderByDesc('id')->get(['card_id', 'cycle', 'step_no', 'verdict'])->groupBy('card_id');
        $ipqc = DB::table('execution_ipqc')->whereIn('card_id', $ids)->latest('id')->get(['card_id', 'cycle', 'step_no', 'passed'])->groupBy('card_id');
        $recallHolds = \App\Services\Quality\MaterialLotStopService::heldUnits()->whereIn('u.serial_unit_id', $cards->pluck('serial_unit_id'))
            ->pluck('u.serial_unit_id')->flip();
        $stored = DB::table('execution_stock_units')->whereIn('card_id', $ids)->pluck('card_id')->flip();
        $permissions = DB::table('execution_qualifications')->where('user_id', $actor->id)->whereDate('valid_until', '>=', today())->get()->keyBy('workstation_id');
        $qualified = fn ($station, $critical = false) => ($q = $permissions->get($station)) && (! $critical || $q->approved_by);
        $activeStations = Workstation::active()->where('line_id', $order->line_id)
            ->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->pluck('name', 'id');
        $candidates = fn ($step, $critical = null) => array_values(array_filter(StationAssignments::stationIds($step),
            fn ($id) => (! isset($step['stations']) || $activeStations->has($id)) && $qualified($id, $critical ?? $step['critical'])));
        $operator = Execution::can($actor, Execution::OPERATE);
        $quality = Execution::can($actor, Execution::QUALITY);
        $final = Execution::can($actor, Execution::FINAL);
        $warehouse = Execution::can($actor, \App\Support\InspectionPermissions::RECEIVE);
        $device = Execution::can($actor, Execution::DEVICE);
        $url = '/operator/work-order/'.$order->id.'/traveler';
        $tasks = [];
        $units = [];
        $materialWaits = [];
        $sequence = app(StationActionSequence::class);
        foreach ($cards as $card) {
            $frozenPlan = $plans[$card->release_id];
            $steps = Execution::unitSteps($frozenPlan);
            $records = $passes->get($card->id, collect())->keyBy('step_no');
            $unitClaims = $claims->get($card->id, collect());
            $actual = function (array $step) use ($unitClaims, $card, $records): ?int {
                if (! isset($step['stations'])) {
                    return (int) $step['station'];
                }
                $cycle = $records->get($step['number'])?->cycle ?? $card->cycle;
                $station = $unitClaims->get($step['number'].':'.$cycle)?->workstation_id;

                return $station === null ? null : (int) $station;
            };
            $qualifiedAt = fn ($step, $critical = null) => in_array($actual($step), $candidates($step, $critical), true);
            $step = collect($steps)->first(fn ($s) => ! $records->get($s['number'])?->finished_at);
            $label = $labels->get($card->id);
            $needsLabel = UnitLabelService::required($plans[$card->release_id]) && ! $label?->confirmed_at;
            $href = $url.'?unit='.$card->serial_unit_id;
            $identifier = $card->serial_no ?? $card->psn;
            $units[] = ['id' => $card->serial_unit_id, 'label' => $identifier, 'psn' => $card->psn, 'href' => $href, 'current' => $needsLabel ? '待实物回扫' : ($step['name'] ?? '工序已完成'),
                'status' => $recallHolds->has($card->serial_unit_id) && $card->status !== 'scrapped' ? 'blocked' : $card->status, 'stored' => $stored->has($card->id)];
            $add = function (string $action, string $place, string $node, string $tab = '工艺流程', array $stations = []) use (&$tasks, $card, $identifier, $href) {
                $tasks[] = ['unit' => $card->serial_unit_id, 'identifier' => $identifier, 'action' => $action, 'place' => $place, 'node' => $node, 'tab' => $tab,
                    'stations' => $stations,
                    'href' => $href.'&'.http_build_query(['node' => $node, 'tab' => $tab])];
            };
            if ($orderBlocker || in_array($card->status, ['shipped', 'scrapped'], true)) {
                continue;
            }
            if ($recallHolds->has($card->serial_unit_id)) {
                if ($quality) {
                    $tasks[] = ['unit' => $card->serial_unit_id, 'identifier' => $identifier, 'action' => '处置质量停用',
                        'place' => $step['name'] ?? '质量', 'node' => 'm-'.($step['number'] ?? $steps[0]['number']), 'tab' => '质量与返工',
                        'href' => '/production-containment?'.http_build_query(['serial' => $identifier])];
                }
                continue;
            }
            $rw = $repairs->get($card->id);
            $blocked = $holds->get($card->batch_id, collect())->filter(fn ($h) => ! $h->card_id || $h->card_id === $card->id);
            if ($rw && $rw->status !== 'awaiting_retest') {
                $target = collect($steps)->firstWhere('number', $rw->target_step);
                if ($target && $operator && ($rw->status === 'open' ? $candidates($target) : $qualifiedAt($target) && $rw->claimed_by === $actor->id)) {
                    $add($rw->status === 'open' ? '签收返工' : '处理返工', $target['name'], 'm-'.$target['number'], '质量与返工');
                }

                continue;
            }
            if (($blocked->isNotEmpty() || $card->status === 'blocked') && (! $rw || $blocked->where('kind', '!=', 'test')->isNotEmpty())) {
                if ($quality) {
                    $add('处置异常', $step['name'] ?? '质量', 'm-'.($step['number'] ?? $steps[0]['number']), '质量与返工');
                }

                continue;
            }
            if ($needsLabel) {
                $first = $steps[0];
                if ($label && $operator && $qualified($label->workstation_id, $first['critical'])) {
                    $add('回扫实物 SN', $first['name'], 'm-'.$first['number']);
                }

                continue;
            }
            $last = $steps[array_key_last($steps)];
            $packing = $last['traveler']['pack_to_stock'] ?? false;
            $beforePacking = $packing && $step && $step['number'] === $last['number'];
            $palletState = $card->direct_state ?? $card->stacked_state;
            $sealed = $card->packed_at && ($card->box_state || $palletState)
                && $card->box_state !== 'open' && $palletState !== 'open';
            $completed = $signed->get($card->id, collect())->where('cycle', $card->cycle);
            $ordered = $step && StationActionSequence::actions($step) !== [];
            $upNext = null;
            if ($ordered) {
                $number = $step['number'];
                $pass = $records->get($number);
                $record = json_decode($pass->production_record ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                $passSigners = $completed->where('step_no', $number)->where('kind', 'signer')->pluck('task_key')->all();
                $rows = $sequence->rows($step, $record, $passSigners, fn (string $kind) => match ($kind) {
                    'unit_label_confirm' => (bool) $label?->confirmed_at,
                    'timed_operation' => (bool) $pass?->started_at,
                    'device_test' => TestReportService::requirementsMet($card, $step),
                    'material_bind' => StationActionSequence::materialComplete($step, $record,
                        $materials->progress($frozenPlan, $number, $card->serial_unit_id, $inventory)),
                    'pack_to_stock' => (bool) $card->fqc_at && $sealed,
                    default => false,
                });
                $upNext = collect($rows)->firstWhere('state', 'ready');
            }
            if ($beforePacking || ! $step) {
                $inspection = $packing ? $steps[count($steps) - 2] : $last;
                if ($beforePacking && isset($last['stations']) && $actual($last) === null && ($ordered || $card->fqc_at || ! $card->serial_no)
                    && $operator && ($stations = $candidates($last))) {
                    $add('扫描认领包装工位', $last['name'], 'm-'.$last['number'], '工艺流程', $stations);
                } elseif (! $card->serial_no && $operator && $qualifiedAt($last)) {
                    $add('绑定成品 SN', $last['name'], 'm-'.$last['number']);
                } elseif ($card->serial_no && ! $card->fqc_at && $final && $qualifiedAt($inspection, true)) {
                    $add('签署 FQC 放行', $inspection['name'], 'm-'.$last['number']);
                } elseif ($card->fqc_at && $packing && (! $ordered || (in_array($upNext['kind'] ?? null, [null, 'pack_to_stock', 'finish_step'], true)
                        && (! $sealed || ($upNext['pending_signers'] ?? []) === [])))
                    && $operator && $qualifiedAt($last)) {
                    if (! $sealed || ! $stored->has($card->id)) {
                        $add($sealed ? '确认包装入库' : ($stored->has($card->id) ? '补齐封装' : '包装整机'), $last['name'], 'm-'.$last['number']);
                    }
                } elseif ($card->fqc_at && ! $packing && ! $stored->has($card->id) && $warehouse) {
                    $add('确认入库', $last['name'], 'm-'.$last['number']);
                }

                if (! $ordered || ! $step) {
                    continue;
                }
            }
            $number = $step['number'];
            $node = 'm-'.$number;
            $shortages = [];
            $candidateStations = $actual($step) === null ? $candidates($step) : [];
            if (($operator || $device && $step['test']) && ($qualifiedAt($step) || $candidateStations !== [])) {
                $shortages = $materials->shortages($frozenPlan, $number, $inventory, $card->id);
                if ($shortages !== []) {
                    $materialWaits[] = ['identifier' => $identifier, 'place' => $step['name'], 'shortages' => $shortages,
                        'href' => $href.'&node='.$node];
                }
            }
            if ($quality && ! empty($step['test_report'])
                && DB::table('execution_test_tasks as t')->join('execution_test_reports as r', 'r.task_id', '=', 't.id')
                    ->where(['t.card_id' => $card->id, 't.step_no' => $number, 't.cycle' => $card->cycle, 'r.status' => 'review'])
                    ->whereIn('t.workstation_id', $permissions->filter(fn ($permit) => $permit->approved_by)->keys())->exists()) {
                $add('复核测试报告', $step['name'], $node);
            }
            if ($quality && $step['ipqc_every'] > 0 && ($card->ordinal - 1) % $step['ipqc_every'] === 0
                && ! $ipqc->get($card->id, collect())->first(fn ($q) => $q->step_no === $number && $q->cycle === $card->cycle)?->passed
                && $qualifiedAt($step, true)) {
                $add('登记必检 IPQC', $step['name'], $node, '质量与返工');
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
                    if ($operator && $actual($step) && $qualified($signingStation, $step['critical'])
                        && ! $completed->contains(fn ($t) => $t->step_no === $number && $t->kind === 'signer'
                            && $t->performed_by === $actor->id && ($pair === [] || in_array($t->task_key, $pair, true)))) {
                        $add($signer['label'], $step['name'], $node);
                    }
                }
            }
            foreach ($steps as $stage) {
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
                    if ($operator && $qualified($feeder['station'], $stage['critical'] || in_array($feeder['class'] ?? '', ['key', 'special'], true))) {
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
                } elseif (($operator || ($device && $kind === 'device_test')) && $qualifiedAt($step, $kind === 'device_test' ? true : null)
                    && ! $needsSignature && ! ($beforePacking && in_array($kind, ['pack_to_stock', 'finish_step'], true))
                    && (! in_array($kind, ['material_bind', 'timed_operation'], true) || $supplyReady)) {
                    $add($upNext['name'] ?? '确认本工序完工', $step['name'], $node);
                }

                continue;
            }
            if ($shortages === [] && $feedersReady && $operator && $candidateStations !== []) {
                $add('扫描认领并开工', $step['name'], $node, '工艺流程', $candidateStations);
            } elseif ($shortages === [] && $prerequisites && $qualifiedAt($step) && ($operator || ($device && $step['test']))) {
                $tested = $tests->get($card->id, collect())->first(fn ($r) => $r->step_no === $number && $r->cycle === $card->cycle)?->verdict === 'pass';
                if ($step['test'] && ! empty($step['test_report'])) {
                    $tested = \App\Services\Execution\Testing\TestReportService::requirementsMet($card, $step);
                }
                if (! $operator && ($tested || ($step['timed'] && ! $records->get($number)?->started_at))) {
                    continue;
                }
                $action = ($step['timed'] && ! $records->get($number)?->started_at) ? '登记开工' : ($step['test'] && ! $tested ? '核对测试结果' : '办理工序');
                $add($action, $step['name'], $node);
            }
        }
        $labelStep = UnitLabelService::labelStep($plan);
        $first = $labelStep ?? $plan['steps'][0];
        $open = in_array($order->status, ['ACCEPTED', 'IN_PROGRESS'], true) && ! $orderBlocker;
        $remaining = app(WorkOrderPlanService::class)->launchCapacity($order);
        $preparations = app(WorkOrderPreparation::class)->forTraveler($order->execution_release_id, $plan);
        $pendingPreparation = collect($preparations)->firstWhere('current', true);
        $preparationStations = $open && $operator && $pendingPreparation
            ? array_values(array_filter($candidates($pendingPreparation['step']), fn ($id) => $activeStations->has($id)))
            : [];

        return ['url' => $url, 'tasks' => $tasks, 'units' => $units, 'remaining' => $remaining, 'launched' => $cards->count(),
            'blocker' => $orderBlocker, 'can_launch' => $open && $remaining > 0 && $operator && ! $pendingPreparation && $candidates($first) !== [],
            'materials_link' => $warehouse || $operator || $quality || Execution::can($actor, Execution::ENGINEER),
            'shortages' => $open && $remaining > 0 && ! $pendingPreparation ? app(UnitProductionService::class)->launchShortages($order, $plan, $inventory) : [],
            'material_waits' => $materialWaits,
            'first' => $first, 'first_stations' => $candidates($first), 'requires_unit_label' => $labelStep !== null,
            'preparations' => $preparations, 'pending_preparation' => $pendingPreparation, 'preparation_stations' => $preparationStations,
            'preparation_release_id' => $order->execution_release_id,
            'status' => $order->status, 'order_no' => $order->order_no, 'product' => $order->productType?->name,
            'planned' => (int) $order->planned_qty, 'done' => (int) $order->produced_qty];
    }
}
