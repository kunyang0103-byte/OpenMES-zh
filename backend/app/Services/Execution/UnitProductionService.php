<?php

namespace App\Services\Execution;

use App\Models\Batch;
use App\Models\LotSequence;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Lot\LotService;
use App\Services\WorkOrder\WorkOrderService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class UnitProductionService
{
    public function __construct(private MaterialHandoffService $materials) {}

    public function launch(WorkOrder $order, string $psn, User $actor, ?int $station = null, ?string $sn = null, ?string $requestKey = null): SerialUnit
    {
        Execution::authorize($actor, Execution::OPERATE);
        $order = Execution::order($order->id, $actor);
        Execution::require((bool) $order->execution_release_id, '请先下达并接收有效的逐台工单。');
        $plan = Execution::plan($order->execution_release_id);
        $first = $plan['steps'][0];
        $requiresLabel = UnitLabelService::required($plan);
        $labels = app(UnitLabelService::class);
        if ($requiresLabel) {
            Execution::require($station && $requestKey && $psn === '', '请从首站工位登记本台最终 SN。');
            $requestKey = strtolower($requestKey);
            $labels->qualifyFirst($order, $first, $station, $actor);
            if ($prior = $labels->existingPreparation($order, $requestKey, $sn, $station, $actor)) {
                return $prior;
            }
        } else {
            Execution::require($sn === null, '本工单请先登记过程码，按锁定工艺绑定成品 SN。');
            Execution::require(! $station || $station === $first['station'], '设备只能在首道工序上线。');
            Execution::qualify($actor, $first['station'], $first['critical']);
        }
        Execution::require(in_array($order->status, ['ACCEPTED', 'IN_PROGRESS'], true), '请先下达并接收有效的逐台工单。');
        $order->assertProductionAvailable();
        if (! $requiresLabel) {
            if ($psn === '') {
                Execution::require(app(LotService::class)->previewNext($order->productType, LotSequence::PURPOSE_PROCESS_SERIAL) !== null, '请配置过程码发号规则，或扫描已有的过程码。');
            }
            $psn = $psn === '' ? app(LotService::class)->generate($order->productType, LotSequence::PURPOSE_PROCESS_SERIAL)
                : app(\App\Support\UnitSerialisation::class)->normalize($psn);
            Execution::require(filled($psn), '请扫描过程码或配置产品过程码发号规则。');
            if ($existing = Execution::lookup($psn, $actor)) {
                Execution::require($existing->work_order_id === $order->id && $existing->psn === $psn, '该编号已用于其他整机。');
                Execution::card($existing);

                return $existing;
            }
        }
        $count = DB::table('execution_cards')->where('work_order_id', $order->id)->count();
        Execution::require($count < $order->planned_qty, '上线台数已达到工单计划。');
        $shortages = $this->launchShortages($order,$plan);
        Execution::require(!$shortages, '产线已签收的合格物料不足以开工：'.implode('、',array_column($shortages,'code')));
        $batches = $order->batches()->where('snapshot_version', $plan['version'])->orderBy('id')->get();
        $batch = $batches->first(fn ($b) => DB::table('execution_cards')->where('batch_id', $b->id)->count() < $b->target_qty);
        $batch ??= app(WorkOrderService::class)->createBatch($order, $order->planned_qty - $count, $first['station']);
        Execution::require(! DB::table('execution_holds')->where('batch_id', $batch->id)->whereNull('card_id')->whereNull('cleared_at')->exists(), '该生产批次正处于巡检冻结。');
        // Keep the internal process identifier aligned with SN for existing scanner and device entry points.
        $sn = $requiresLabel ? $labels->reserveSerial($order, $actor, $sn) : null;
        $psn = $sn ?? $psn;
        try {
            $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => $psn,
                'serial_no' => $sn, 'status' => SerialUnit::STATUS_IN_PRODUCTION, 'tenant_id' => $order->tenant_id]);
        } catch (UniqueConstraintViolationException $e) {
            Execution::require(! $requiresLabel, '该 SN 已被另一台设备占用，请核对现有记录。');
            throw $e;
        }
        Execution::claim($unit, $psn);
        DB::table('execution_cards')->insert(['release_id' => $order->execution_release_id, 'work_order_id' => $order->id, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => $count + 1, 'created_at' => now(), 'updated_at' => now()]);
        $batch->update(['status' => Batch::STATUS_IN_PROGRESS]);
        $order->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);
        if ($requiresLabel) {
            $labels->recordPreparation($unit, Execution::card($unit), $requestKey, $station, $actor);
        } else {
            Execution::event($unit, $actor, 'unit_started', ['version' => $plan['version'], 'psn' => $psn], $first['station']);
        }

        return $unit;
    }

    /** Compare the signed quantities to all previously launched units and one additional unit. */
    public function launchShortages(WorkOrder $order, array $plan): array
    {
        $keyFor = static fn ($material, $revision) => json_encode([(int) $material, $revision], JSON_THROW_ON_ERROR);
        $needed = [];
        foreach ($plan['bom'] as $item) {
            $key = $keyFor($item['id'], $item['revision']);
            $needed[$key] ??= ['code' => $item['code'], 'revision' => $item['revision'], 'qty' => 0.0];
            $needed[$key]['qty'] += $item['qty'];
        }
        $launched = DB::table('execution_cards')->where('work_order_id', $order->id)
            ->groupBy('release_id')->selectRaw('release_id, count(*) as qty')->pluck('qty', 'release_id');
        $releases = DB::table('execution_releases')->whereIn('id', $launched->keys())->pluck('plan', 'id');
        foreach ($releases as $releaseId => $saved) {
            foreach (json_decode($saved, true, 512, JSON_THROW_ON_ERROR)['bom'] as $item) {
                $key = $keyFor($item['id'], $item['revision']);
                if (isset($needed[$key])) {
                    $needed[$key]['qty'] += $item['qty'] * $launched[$releaseId];
                }
            }
        }
        $signed = DB::table('execution_transfers')->where('work_order_id', $order->id)->whereNotNull('signed_at')
            ->groupBy('material_lot_id')->selectRaw('material_lot_id, sum(quantity - returned_qty) as qty')->pluck('qty', 'material_lot_id');
        $lots = MaterialLot::whereIn('id', $signed->keys())->whereIn('status', [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED])
            ->get(['id', 'material_id', 'inspection_id', 'extra_data']);
        $revisions = \App\Models\PurchaseReceipt::whereIn('inspection_id', $lots->pluck('inspection_id')->filter())
            ->pluck('material_revision', 'inspection_id');
        $available = [];
        foreach ($lots as $lot) {
            $revision = $revisions->get($lot->inspection_id) ?? ($lot->extra_data['revision'] ?? null);
            $key = $keyFor($lot->material_id, $revision);
            $available[$key] = ($available[$key] ?? 0) + $signed[$lot->id];
        }
        $shortages = [];
        foreach ($needed as $key => $item) {
            $missing = round($item['qty'], 3) - round($available[$key] ?? 0, 3);
            if ($missing > 0) {
                $shortages[] = ['code' => $item['code'], 'revision' => $item['revision'], 'short' => round($missing, 3)];
            }
        }
        return $shortages;
    }

    public function station(SerialUnit $unit, int $number, int $station, User $actor, bool $repair = false): array
    {
        Execution::authorize($actor, Execution::OPERATE);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        app(UnitLabelService::class)->assertConfirmed($card, $plan);
        $step = Execution::step($plan, $number);
        $next = Execution::nextStep($card, $plan);
        Execution::require($next && $next['number'] === $number && $station === $step['station'], '前序未完成或扫描工位与工艺路线不符。');
        Execution::qualify($actor, $station, $step['critical']);
        $rw = Execution::openRework($card);
        $repairing = $repair && $rw && $rw->status === 'claimed' && $rw->claimed_by === $actor->id && $rw->target_step === $number;
        $retesting = $rw && $rw->status === 'awaiting_retest';
        if ($repairing || $retesting) {
            Execution::require(empty($unit->extra_data['hold']) && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)
                && ! Execution::holds($card)->where('kind', '!=', 'test')->exists(), '仍有其他冻结，应先由质量确认。');
        } else {
            Execution::eligible($unit, $card);
        }
        $blocker = Execution::orderBlocker($unit->workOrder);
        Execution::require($blocker === null, $blocker ?? '');

        return [$card, $plan, $step];
    }

    public function start(SerialUnit $unit, int $number, int $station, User $actor): void
    {
        [$card,, $step] = $this->station($unit, $number, $station, $actor, true);
        app(RouteRequirements::class)->assertFeedersReady($card,$step);
        Execution::require($step['timed'], '该工序只需扫码完工。');
        $this->passRecord($card, $number, $actor);
    }

    private function passRecord(object $card, int $n, User $actor): object
    {
        $key = ['card_id' => $card->id, 'step_no' => $n, 'cycle' => $card->cycle];
        $q = DB::table('execution_passes')->where($key);
        if (! $q->exists()) {
            DB::table('execution_passes')->insert([...$key, 'started_by' => $actor->id, 'started_at' => now()]);
        }

        return $q->firstOrFail();
    }

    public function finish(SerialUnit $unit, int $number, int $station, array $checks, User $actor, array $scanned = [], array $values = [], bool $puttingAway = false): void
    {
        $card = Execution::card($unit);
        $done = DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', $number)->whereNull('invalidated_at')->whereNotNull('finished_at')->first();
        if ($done) {
            Execution::authorize($actor, Execution::OPERATE);
            Execution::require($station === Execution::step(Execution::plan($card->release_id), $number)['station'], '工位不符。');

            return;
        }
        [$card,$plan,$step] = $this->station($unit, $number, $station, $actor, true);
        Execution::require(! ($step['traveler']['pack_to_stock'] ?? false) || ($puttingAway && $unit->packed_at && $card->fqc_at), '请先完成成品质检和包装，再扫描库位完成包装入库。');
        $record = app(RouteRequirements::class)->validateCompletion($card,$step,$scanned,$values);
        $rw = Execution::openRework($card);
        Execution::require(! $rw || $rw->status === 'awaiting_retest', '请先登记返工处理结果，再继续过站。');
        $required = $step['checks'];
        if ($step['sop']) {
            $required[] = '已阅读作业指导';
        }
        Execution::require(! array_diff($required, $checks) && ! array_diff($checks, $required), '尚未逐项确认锁定的工序要求。');
        $blockers = $this->completionBlockers($unit, $card, $plan, $step);
        Execution::require($blockers === [], $blockers[0] ?? '');
        $pass = $this->passRecord($card, $number, $actor);
        DB::table('execution_passes')->where('id', $pass->id)->update(['finished_at' => now(), 'finished_by' => $actor->id, 'checks' => Execution::json($checks), 'production_record'=>Execution::json($record)]);
        $batchStep = $unit->batch->steps()->where('step_number', $number)->first();
        Execution::event($unit, $actor, 'unit_step_completed', ['step' => $number, 'cycle' => $card->cycle, 'checks' => $checks], $station, $batchStep);
        if (! Execution::nextStep($card, $plan)) {
            DB::table('execution_cards')->where('id', $card->id)->update(['completed_at' => now(), 'updated_at' => now()]);
            $unit->update(['produced_at' => now()]);
        }
        $this->refreshProgress($unit->workOrder, $unit->batch);
    }

    public function materialProgress(SerialUnit $unit, array $plan, int $number): array
    {
        $components = $unit->components()->installed()->get(['material_id', 'batch_step_id', 'quantity']);
        $stepId = $unit->batch->steps()->where('step_number', $number)->value('id');
        $occurrences = array_count_values(array_column($plan['bom'], 'id'));
        return collect($plan['bom'])->where('step', $number)->map(function ($item) use ($components, $stepId, $occurrences) {
            $matches = $components->where('material_id', $item['id']);
            if ($occurrences[$item['id']] > 1) {
                $matches = $matches->where('batch_step_id', $stepId);
            }
            return ['code' => $item['code'], 'required' => round((float) $item['qty'], 3),
                'installed' => round((float) $matches->sum('quantity'), 3)];
        })->values()->all();
    }

    public function completionBlockers(SerialUnit $unit, object $card, array $plan, array $step): array
    {
        $key = ['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $card->cycle];
        $blockers = [];
        if (UnitLabelService::required($plan) && ! app(UnitLabelService::class)->record($card)?->confirmed_at) {
            $blockers[] = UnitLabelService::BLOCKER;
        }
        if ($step['timed'] && ! DB::table('execution_passes')->where($key)->whereNull('invalidated_at')->whereNotNull('started_at')->exists()) {
            $blockers[] = '等待登记本工位开工。';
        }
        foreach ($this->materialProgress($unit, $plan, $step['number']) as $material) {
            if ($material['required'] !== $material['installed']) {
                $blockers[] = $material['code'].' 应装 '.$material['required'].'，已装 '.$material['installed'].'。';
            }
        }
        if ($step['test']) {
            $verdict = DB::table('execution_tests')->where($key)->orderByDesc('tested_at')->orderByDesc('id')->value('verdict');
            $hold = Execution::holds($card)->where(fn ($q) => $q->where('kind', '!=', 'test')->orWhere('step_no', '<=', $step['number']))->exists();
            if ($verdict !== 'pass' || $hold) {
                $blockers[] = '等待本工位的合格测试结果。';
            }
        }
        if ($step['ipqc_every'] > 0 && ($card->ordinal - 1) % $step['ipqc_every'] === 0 &&
            ! DB::table('execution_ipqc')->where($key)->latest('id')->value('passed')) {
            $blockers[] = '等待质量员完成本台必检巡检。';
        }
        return $blockers;
    }

    public function refreshProgress(WorkOrder $order, Batch $batch): void
    {
        $cards = DB::table('execution_cards')->where('batch_id', $batch->id);
        foreach ($batch->steps as $step) {
            if ($step->status === 'SKIPPED') {
                continue;
            }
            $count = DB::table('execution_passes')->whereIn('card_id', (clone $cards)->select('id'))
                ->where('step_no', $step->step_number)->whereNull('invalidated_at')->whereNotNull('finished_at')->count();
            $step->update(['passed_qty' => $count, 'status' => $count >= $batch->target_qty ? 'DONE' : ($count > 0 ? 'IN_PROGRESS' : 'READY')]);
        }
        $produced = (clone $cards)->whereNotNull('completed_at')->count();
        $batch->update(['produced_qty' => $produced, 'status' => $produced >= $batch->target_qty ? 'DONE' : 'IN_PROGRESS']);
        $total = DB::table('execution_cards')->where('work_order_id', $order->id)->whereNotNull('completed_at')->count();
        $order->update(['produced_qty' => $total, 'status' => $total >= $order->planned_qty ? 'DONE' : 'IN_PROGRESS']);
    }

    public function verifyBinding(SerialUnit $unit, ?MaterialLot $lot, ?SerialUnit $component, array $context, User $actor, bool $already): void
    {
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $actual = $lot?->material_id ?? $component?->material_id;
        Execution::require($actual && (! isset($context['material_id']) || (int) $context['material_id'] === (int) $actual), '部件未登记或所选物料与实际条码不符。');
        $next = Execution::nextStep($card, $plan);
        Execution::require((bool) $next, '整机已经完工，不能再绑定零部件。');
        $item = $this->materials->item($plan, (int) $actual, $next['number']);
        app(RouteRequirements::class)->assertFeedersReady($card,$next);
        $this->station($unit, $item['step'], (int) ($context['workstation_id'] ?? $actor->workstation_id), $actor, true);
        if (! empty($context['batch_step_id'])) {
            Execution::require($unit->batch->steps()->whereKey($context['batch_step_id'])->where('step_number', $item['step'])->exists(), '部件工序与本台生产批次或工位不符。');
        }
        $qty = (float) ($context['quantity'] ?? 1);
        Execution::require($qty > 0 && is_finite($qty), '绑定数量无效。');
        if ($lot) {
            Execution::require($lot->material->tracking_type !== 'serial' || ($component && $qty === 1.0), '序列号物料须逐件扫描已登记的零件 SN。');
            Execution::require(in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
                && $this->materials->revision($lot) === $item['revision'], '批次被隔离或部件版本与工单不符。');
            Execution::require($this->materials->netSigned($unit->work_order_id, $lot->id) >=
                round($this->materials->used($unit->work_order_id, $lot->id) + ($already ? 0 : $qty), 3), '该批次未签收或签收量不足。');
        } else {
            Execution::require(($component->extra_data['revision'] ?? null) === $item['revision']
                && $component->status === SerialUnit::STATUS_COMPLETED, '子件版本或完工状态不符。');
        }
        $current = $this->installedQuantity($unit, $plan, $item);
        Execution::require(round($current + ($already ? 0 : $qty), 3) <= round($item['qty'], 3), '超过单台 BOM 安装数量。');
    }

    public function verifyFinalAssembly(SerialUnit $unit, array $plan): void
    {
        foreach ($plan['bom'] as $item) {
            Execution::require(round($this->installedQuantity($unit, $plan, $item), 3) === round($item['qty'], 3), '实际在装数量与锁定 BOM 不一致。');
        }
        foreach ($unit->components()->installed()->with('materialLot')->get() as $bound) {
            if ($lot = $bound->materialLot) {
                Execution::require(in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true), '在装件的来源批次已被冻结或拒收。');
            }
        }
    }

    private function installedQuantity(SerialUnit $unit, array $plan, array $item): float
    {
        $bound = $unit->components()->installed()->where('material_id', $item['id']);
        if (collect($plan['bom'])->where('id', $item['id'])->count() > 1) {
            $bound->where('batch_step_id', $unit->batch->steps()->where('step_number', $item['step'])->value('id'));
        }

        return (float) $bound->sum('quantity');
    }

    public function verifyRemoval(SerialUnitComponent $component, User $actor, ?int $station, string $reason): void
    {
        $unit = $component->unit;
        $card = Execution::card($unit);
        $stepNo = $component->batch_step_id ? \App\Models\BatchStep::findOrFail($component->batch_step_id)->step_number : null;
        $item = $this->materials->item(Execution::plan($card->release_id), $component->material_id, $stepNo);
        $this->station($unit, $item['step'], (int) $station, $actor, true);
        Execution::require(trim($reason) !== '', '拆件必须登记原因。');
    }
}
