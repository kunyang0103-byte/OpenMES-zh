<?php

namespace App\Services\Execution;

use App\Models\User;
use App\Models\WorkOrder;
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
        $passes = DB::table('execution_passes')->whereIn('card_id', $ids)->whereNull('invalidated_at')->get(['card_id', 'step_no', 'started_at', 'finished_at'])->groupBy('card_id');
        $labels = DB::table('execution_unit_labels')->whereIn('card_id', $ids)->get(['card_id', 'workstation_id', 'confirmed_at'])->keyBy('card_id');
        $signed = DB::table('execution_route_tasks')->whereIn('card_id', $ids)->get(['card_id', 'cycle', 'step_no', 'kind', 'task_key', 'performed_by'])->groupBy('card_id');
        $holds = DB::table('execution_holds')->whereIn('batch_id', $cards->pluck('batch_id')->unique())->whereNull('cleared_at')->get(['card_id', 'batch_id', 'kind'])->groupBy('batch_id');
        $repairs = DB::table('execution_reworks')->whereIn('card_id', $ids)->whereNull('closed_at')->get()->keyBy('card_id');
        $tests = DB::table('execution_tests')->whereIn('card_id', $ids)->orderByDesc('tested_at')->orderByDesc('id')->get(['card_id', 'cycle', 'step_no', 'verdict'])->groupBy('card_id');
        $ipqc = DB::table('execution_ipqc')->whereIn('card_id', $ids)->latest('id')->get(['card_id', 'cycle', 'step_no', 'passed'])->groupBy('card_id');
        $stored = DB::table('execution_stock_units')->whereIn('card_id', $ids)->pluck('card_id')->flip();
        $permissions = DB::table('execution_qualifications')->where('user_id', $actor->id)->whereDate('valid_until', '>=', today())->get()->keyBy('workstation_id');
        $qualified = fn ($station, $critical = false) => ($q = $permissions->get($station)) && (! $critical || $q->approved_by);
        $operator = Execution::can($actor, Execution::OPERATE);
        $quality = Execution::can($actor, Execution::QUALITY);
        $final = Execution::can($actor, Execution::FINAL);
        $warehouse = Execution::can($actor, \App\Support\InspectionPermissions::RECEIVE);
        $device = Execution::can($actor, Execution::DEVICE);
        $url = '/operator/work-order/'.$order->id.'/traveler';
        $tasks = [];
        $units = [];
        $materialWaits = [];
        foreach ($cards as $card) {
            $frozenPlan = $plans[$card->release_id];
            $steps = $frozenPlan['steps'];
            $records = $passes->get($card->id, collect())->keyBy('step_no');
            $step = collect($steps)->first(fn ($s) => ! $records->get($s['number'])?->finished_at);
            $label = $labels->get($card->id);
            $needsLabel = UnitLabelService::required($plans[$card->release_id]) && ! $label?->confirmed_at;
            $href = $url.'?unit='.$card->serial_unit_id;
            $identifier = $card->serial_no ?? $card->psn;
            $units[] = ['id' => $card->serial_unit_id, 'label' => $identifier, 'psn' => $card->psn, 'href' => $href, 'current' => $needsLabel ? '待实物回扫' : ($step['name'] ?? '工序已完成'),
                'status' => $card->status, 'stored' => $stored->has($card->id)];
            $add = function (string $action, string $place, string $node, string $tab = '工艺流程') use (&$tasks, $card, $identifier, $href) {
                $tasks[] = ['unit' => $card->serial_unit_id, 'identifier' => $identifier, 'action' => $action, 'place' => $place, 'node' => $node, 'tab' => $tab,
                    'href' => $href.'&'.http_build_query(['node' => $node, 'tab' => $tab])];
            };
            if ($orderBlocker || in_array($card->status, ['shipped', 'scrapped'], true)) {
                continue;
            }
            $rw = $repairs->get($card->id);
            $blocked = $holds->get($card->batch_id, collect())->filter(fn ($h) => ! $h->card_id || $h->card_id === $card->id);
            if ($rw && $rw->status !== 'awaiting_retest') {
                $target = collect($steps)->firstWhere('number', $rw->target_step);
                if ($target && $operator && $qualified($target['station'], $target['critical']) && ($rw->status === 'open' || $rw->claimed_by === $actor->id)) {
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
            if ($beforePacking || ! $step) {
                $inspection = $packing ? $steps[count($steps) - 2] : $last;
                if (! $card->serial_no && $operator && $qualified($last['station'], $last['critical'])) {
                    $add('绑定成品 SN', $last['name'], 'm-'.$last['number']);
                } elseif ($card->serial_no && ! $card->fqc_at && $final && $qualified($inspection['station'], true)) {
                    $add('签署 FQC 放行', $inspection['name'], 'm-'.$last['number']);
                } elseif ($card->fqc_at && $packing && $operator && $qualified($last['station'], $last['critical'])) {
                    $palletState = $card->direct_state ?? $card->stacked_state;
                    $sealed = $card->packed_at && ($card->box_state || $palletState)
                        && $card->box_state !== 'open' && $palletState !== 'open';
                    if (! $sealed || ! $stored->has($card->id)) {
                        $add($sealed ? '确认包装入库' : ($stored->has($card->id) ? '补齐封装' : '包装整机'), $last['name'], 'm-'.$last['number']);
                    }
                } elseif ($card->fqc_at && ! $packing && ! $stored->has($card->id) && $warehouse) {
                    $add('确认入库', $last['name'], 'm-'.$last['number']);
                }

                continue;
            }
            $number = $step['number'];
            $node = 'm-'.$number;
            $shortages = [];
            if (($operator || $device && $step['test']) && $qualified($step['station'], $step['critical'])) {
                $shortages = $materials->shortages($frozenPlan, $number, $inventory, $card->id);
                if ($shortages !== []) {
                    $materialWaits[] = ['identifier' => $identifier, 'place' => $step['name'], 'shortages' => $shortages,
                        'href' => $href.'&node='.$node];
                }
            }
            if ($quality && $step['ipqc_every'] > 0 && ($card->ordinal - 1) % $step['ipqc_every'] === 0
                && ! $ipqc->get($card->id, collect())->first(fn ($q) => $q->step_no === $number && $q->cycle === $card->cycle)?->passed
                && $qualified($step['station'], true)) {
                $add('登记必检 IPQC', $step['name'], $node, '质量与返工');
            }
            $completed = $signed->get($card->id, collect())->where('cycle', $card->cycle);
            $prerequisites = true;
            foreach ($step['traveler']['signers'] ?? [] as $signer) {
                if (! $completed->contains(fn ($t) => $t->step_no === $number && $t->kind === 'signer' && $t->task_key === $signer['key'])) {
                    $prerequisites = false;
                    if ($operator && $qualified($signer['station'], $step['critical'])
                        && ! $completed->contains(fn ($t) => $t->step_no === $number && $t->kind === 'signer' && $t->performed_by === $actor->id)) {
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
                    }
                    if ($operator && $qualified($feeder['station'], $stage['critical'] || in_array($feeder['class'] ?? '', ['key', 'special'], true))) {
                        $add('登记预装', $feeder['label'], 'f-'.$stage['number'].'-'.$feeder['key']);
                    }
                }
            }
            if ($shortages === [] && $prerequisites && $qualified($step['station'], $step['critical']) && ($operator || ($device && $step['test']))) {
                $tested = $tests->get($card->id, collect())->first(fn ($r) => $r->step_no === $number && $r->cycle === $card->cycle)?->verdict === 'pass';
                if (! $operator && ($tested || ($step['timed'] && ! $records->get($number)?->started_at))) {
                    continue;
                }
                $action = ($step['timed'] && ! $records->get($number)?->started_at) ? '登记开工' : ($step['test'] && ! $tested ? '核对测试结果' : '办理工序');
                $add($action, $step['name'], $node);
            }
        }
        $first = $plan['steps'][0];
        $open = in_array($order->status, ['ACCEPTED', 'IN_PROGRESS'], true) && ! $orderBlocker;
        $remaining = max(0, (int) $order->planned_qty - $cards->count());

        return ['url' => $url, 'tasks' => $tasks, 'units' => $units, 'remaining' => $remaining, 'launched' => $cards->count(),
            'blocker' => $orderBlocker, 'can_launch' => $open && $remaining > 0 && $operator && $qualified($first['station'], $first['critical']),
            'materials_link' => $warehouse || $operator || $quality || Execution::can($actor, Execution::ENGINEER),
            'shortages' => $open && $remaining > 0 ? app(UnitProductionService::class)->launchShortages($order, $plan, $inventory) : [],
            'material_waits' => $materialWaits,
            'first' => $first, 'requires_unit_label' => UnitLabelService::required($plan),
            'status' => $order->status, 'order_no' => $order->order_no, 'product' => $order->productType?->name,
            'planned' => (int) $order->planned_qty, 'done' => (int) $order->produced_qty];
    }
}
