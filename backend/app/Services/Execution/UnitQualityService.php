<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\UnitStepHistory;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UnitQualityService
{
    public function assign(User $person, Workstation $station, string $expiry, User $actor): void
    {
        Execution::authorize($actor, Execution::SUPERVISE);
        Execution::require($person->tenant_id === $actor->tenant_id && $station->line?->tenant_id === $actor->tenant_id
            && ! $person->isWorkstationAccount() && ($person->hasRole('Admin') || $person->lines()->where('lines.id', $station->line_id)->exists()), '人员与工位必须属于同一组织和授权产线。');
        DB::table('execution_qualifications')->updateOrInsert(['user_id' => $person->id, 'workstation_id' => $station->id],
            ['assigned_by' => $actor->id, 'approved_by' => null, 'valid_until' => $expiry, 'updated_at' => now()]);
    }

    public function certify(int $id, User $actor): void
    {
        abort_unless(Execution::can($actor, Execution::ENGINEER) || Execution::can($actor, Execution::QUALITY), 403);
        $q = DB::table('execution_qualifications')->where('id', $id)->lockForUpdate()->firstOrFail();
        $person = User::where('tenant_id', $actor->tenant_id)->findOrFail($q->user_id);
        Execution::require($q->assigned_by !== $actor->id && $actor->id !== $person->id && $q->valid_until >= today()->toDateString(), '关键岗位须由独立的工艺或质量人员确认有效资质。');
        if (! $q->approved_by) {
            DB::table('execution_qualifications')->where('id', $id)->update(['approved_by' => $actor->id, 'updated_at' => now()]);
        }
    }

    public function ipqc(SerialUnit $unit, int $number, bool $passed, bool $batchScope, string $notes, User $actor, ?int $station = null): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        app(UnitLabelService::class)->assertConfirmed($card, $plan);
        $step = Execution::unitStep($plan, $number);
        $station = app(StationAssignments::class)->at($unit, $card, $step, $actor, $station, true, requireCraft: false);
        Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '终态整机不能登记新的现场巡检。');
        $next = Execution::nextStep($card, $plan);
        Execution::require(! $next || $number <= $next['number'], '整机还未到达该工序。');
        $cycle = DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $number])
            ->whereNull('invalidated_at')->whereNotNull('finished_at')->value('cycle') ?? $card->cycle;
        DB::table('execution_ipqc')->insert(['card_id' => $card->id, 'step_no' => $number, 'cycle' => $cycle, 'passed' => $passed,
            'observations' => $notes, 'inspector_id' => $actor->id, 'created_at' => now()]);
        if (! $passed) {
            $this->hold($card, $number, $batchScope, 'ipqc', $notes, $actor);
        }
        Execution::event($unit, $actor, 'ipqc', ['step' => $number, 'pass' => $passed, 'scope' => $batchScope ? 'batch' : 'unit', 'notes' => $notes], $station);
    }

    private function hold(object $card, int $step, bool $batchScope, string $kind, string $reason, User $actor): void
    {
        $key = ['batch_id' => $card->batch_id, 'card_id' => $batchScope ? null : $card->id, 'kind' => $kind, 'step_no' => $step];
        if (! DB::table('execution_holds')->where($key)->whereNull('cleared_at')->exists()) {
            DB::table('execution_holds')->insert([...$key, 'reason' => $reason, 'raised_by' => $actor->id, 'created_at' => now()]);
        }
        $cards = DB::table('execution_cards')->where('batch_id', $card->batch_id)->when(! $batchScope, fn ($q) => $q->where('id', $card->id));
        app(ProductionTimeService::class)->interruptCards(clone $cards, $actor);
        (clone $cards)->update(['fqc_at' => null, 'fqc_by' => null, 'fqc_results' => null, 'updated_at' => now()]);
        SerialUnit::whereIn('id', (clone $cards)->select('serial_unit_id'))->whereNotIn('status', SerialUnit::TERMINAL_STATUSES)
            ->update(['status' => SerialUnit::STATUS_BLOCKED]);
    }

    public function finishSignature(Request $request, string $action, SerialUnit $unit, array $data, User $actor, bool $prepare): ?array
    {
        abort_unless(in_array($action, UnitQualitySignature::ACTIONS, true) && $actor->isUserAccount() && ! $actor->force_password_change, 403);
        Execution::authorize($actor, $action === 'fqc' ? Execution::FINAL : Execution::QUALITY);
        $card = Execution::card($unit);
        $holds = DB::table('execution_holds')->where('batch_id', $card->batch_id)
            ->where(fn ($query) => $query->whereNull('card_id')->orWhere('card_id', $card->id));
        $hold = null;
        if ($action === 'fqc') {
            $plan = Execution::plan($card->release_id);
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            $inspectionSteps = Execution::unitSteps($plan);
            $packing = RouteRequirements::packStep($plan);
            if ($packing) {
                array_pop($inspectionSteps);
            }
            $station = app(StationAssignments::class)->at($unit, $card, collect($inspectionSteps)->last(), $actor,
                isset($data['station_id']) ? (int) $data['station_id'] : null, true, requireCraft: false);
            $checks = array_values($data['checks']);
            sort($checks, SORT_STRING);
            $payload = ['checks' => $checks, 'release' => $card->release_id, 'latest_hold' => $holds->max('id'), 'station' => $station];
        } else {
            $hold = $holds->where('id', $data['hold_id'])->where('kind', 'ipqc')->lockForUpdate()->firstOrFail();
            $payload = ['reason' => $data['reason']];
        }

        $subject = ['action' => $action, 'serial_unit_id' => $unit->id, 'card_id' => $card->id,
            'cycle' => (int) $card->cycle, 'hold_id' => $hold?->id];
        $signature = app(UnitQualitySignature::class);
        if ($prepare) {
            Execution::require(! $card->fqc_at || $hold, '本台已完成 FQC 放行。');
            Execution::require(! $hold?->cleared_at, '该巡检冻结已解除。');

            return $signature->prepare($request, $actor, $subject, $payload);
        }
        $signatureId = $signature->record($request, $actor, $subject, $payload);
        if ($signatureId === null) {
            return null;
        }
        if ($hold) {
            Execution::require(! $hold->cleared_at, '该巡检冻结已解除。');
            $this->clearInspectionHold($unit, $card, $hold, $data['reason'], $actor, $signatureId);
        } else {
            Execution::require(! $card->fqc_at, '本台已完成 FQC 放行。');
            $this->signFinal($unit, $card, $plan, $inspectionSteps, $packing, $data['checks'], $actor, $signatureId, $station);
        }

        return null;
    }

    private function clearInspectionHold(SerialUnit $unit, object $card, object $hold, string $reason, User $actor, string $signatureId): void
    {
        DB::table('execution_holds')->where('id', $hold->id)->update(['cleared_by' => $actor->id, 'cleared_at' => now(), 'clear_reason' => $reason]);
        $cards = DB::table('execution_cards')->where('batch_id', $card->batch_id)->when($hold->card_id, fn ($q) => $q->where('id', $hold->card_id))->get();
        foreach ($cards as $affected) {
            $this->syncStatus($affected);
        }
        Execution::event($unit, $actor, 'ipqc_hold_cleared', ['hold' => $hold->id, 'reason' => $reason, 'signature_id' => $signatureId]);
    }

    private function syncStatus(object $card): void
    {
        $unit = SerialUnit::lockForUpdate()->findOrFail($card->serial_unit_id);
        if ($unit->status !== SerialUnit::STATUS_BLOCKED || isset($unit->extra_data['hold'])
            || Execution::holds($card)->exists() || Execution::openRework($card)) {
            return;
        }
        $unit->update(['status' => $unit->packed_at ? SerialUnit::STATUS_COMPLETED : SerialUnit::STATUS_IN_PRODUCTION]);
    }

    public function openRework(SerialUnit $unit, int $target, int $retest, string $reason, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        app(UnitLabelService::class)->assertConfirmed($card, $plan);
        $repairStep = Execution::unitStep($plan, $target);
        $test = Execution::unitStep($plan, $retest);
        Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true) && ! $unit->packed_at
            && ! DB::table('execution_stock_units')->where('card_id', $card->id)->exists(), '返工前须撤销成品入库并移出包装。');
        Execution::require($test['test'] && $target <= $retest && ! Execution::openRework($card), '返工或复测工序无效，或该台已有返工单。');
        $next = Execution::nextStep($card, $plan);
        Execution::require(! $next || $target <= $next['number'], '返工不能跳到尚未到达的工序。');
        $assignments = app(StationAssignments::class);
        $station = $assignments->actual($card, $repairStep);
        $assignments->interrupt($card);
        app(ProductionTimeService::class)->interrupt($unit, $card, $actor);
        DB::table('execution_reworks')->insert(['card_id' => $card->id, 'target_step' => $target, 'test_step' => $retest, 'reason' => $reason, 'status' => 'open',
            'opened_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', '>=', $target)->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
        DB::table('execution_cards')->where('id', $card->id)->update(['cycle' => $card->cycle + 1, 'completed_at' => null, 'fqc_at' => null, 'fqc_by' => null, 'fqc_results' => null, 'updated_at' => now()]);
        $this->hold($card, $retest, false, 'test', $reason, $actor);
        app(UnitProductionService::class)->refreshProgress($unit->workOrder, $unit->batch);
        Execution::event($unit, $actor, 'serial_rework_open', ['target' => $target, 'retest' => $retest, 'reason' => $reason], $station);
    }

    public function repair(SerialUnit $unit, string $phase, string $notes, User $actor, ?int $station = null, ?string $scannedUnit = null): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $card = Execution::card($unit);
        $rw = Execution::openRework($card);
        Execution::require((bool) $rw, '没有可处理的单台返工单。');
        $plan = Execution::plan($card->release_id);
        $target = Execution::step($plan, $rw->target_step);
        $assignments = app(StationAssignments::class);
        $production = app(UnitProductionService::class);
        if ($phase === 'claim') {
            Execution::require($rw->status === 'open', '该返工单已签收。');
            if (isset($target['stations'])) {
                Execution::require($station !== null, '请选择返工的实际工位。');
                $scanned = app(\App\Support\UnitSerialisation::class)->normalize($scannedUnit);
                Execution::require(filled($scanned) && in_array($scanned, [$unit->psn, $unit->serial_no], true), '请扫描本台整机条码再签收返工。');
            }
            $station ??= $target['station'];
            $assignments->qualify($unit->workOrder, $target, $station, $actor);
            $assignments->claim($unit, $card, $target, $station, $actor);
            $updates = ['status' => 'claimed', 'claimed_by' => $actor->id, 'claimed_at' => now()];
        } else {
            Execution::require($rw->status === 'claimed' && $rw->claimed_by === $actor->id && trim($notes) !== '', '请由签收人登记实际返工和换件情况。');
            $station = $assignments->at($unit, $card, $target, $actor, $station);
            $production->station($unit, $target['number'], $station, $actor, true);
            $preassembly = app(PreassemblyInventory::class);
            $preassembly->assertNoPendingReplacement($preassembly->unitBindings($card->id)->where('step_no', $target['number']));
            foreach ($production->materialProgress($unit, $plan, $target['number']) as $material) {
                Execution::require($material['required'] === $material['installed'], '请先完成换件并核对在装数量：'.$material['code']);
            }
            $updates = ['status' => 'awaiting_retest', 'repair_notes' => $notes, 'repaired_at' => now()];
        }
        DB::table('execution_reworks')->where('id', $rw->id)->update([...$updates, 'updated_at' => now()]);
        Execution::event($unit, $actor, 'rework_'.$phase, ['ticket' => $rw->id, 'notes' => $notes], $station);
    }

    public function capture(SerialUnit $unit, UnitStepHistory $entry, User $actor, array $proof = [], array $report = []): void
    {
        Execution::authorize($actor, $proof || ($report['reviewed'] ?? false) ? Execution::QUALITY : Execution::DEVICE);
        Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '该整机已经结束生产或已发运。');
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        app(UnitLabelService::class)->assertConfirmed($card, $plan);
        $station = (int) $entry->workstation_id;
        $next = Execution::nextStep($card, $plan);
        $assignments = app(StationAssignments::class);
        $step = $next && $next['test'] && $assignments->actual($card, $next) === $station ? $next : null;
        if (! $step && $card->completed_at) {
            $step = collect($plan['steps'])->last(fn ($s) => $s['test'] && $assignments->actual($card, $s) === $station);
        }
        Execution::require((bool) $step, '设备工位与本台当前待测工序不符。');
        $assignments->at($unit, $card, $step, $actor, $station, true, requireCraft: false);
        if ($next) {
            app(StationActionSequence::class)->assertReady($unit, $card, $step, 'device_test');
            if (StationActionSequence::actions($step) === []) {
                app(UnitProductionService::class)->assertMaterialReady($unit, $plan, $step);
            }
        }
        Execution::require(isset($entry->parameters['run_id']) && $entry->parameters['run_id'] !== '' && ! empty($entry->parameters['ended_at']), '测试结果须包含唯一运行号及结束时间。');
        $tested = Carbon::parse($entry->parameters['ended_at'])->utc();
        $claim = $assignments->record($card, $step);
        $cycle = $claim?->cycle ?? $card->cycle;
        if ($claim) {
            Execution::require($tested->gte(Carbon::parse($claim->claimed_at)), '测试结束时间不能早于该工位本次认领。');
        }
        if ($step['timed'] && StationActionSequence::actions($step) === []) {
            $started = DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $cycle])
                ->whereNull('invalidated_at')->value('started_at');
            Execution::require($started && $tested->gte(Carbon::parse($started)->startOfSecond()), '测试结束时间不能早于该工位本次开工。');
        }
        if ($next) {
            app(StationActionSequence::class)->assertTestTime(
                $unit, $card, $plan, $step, Carbon::parse($entry->parameters['started_at'] ?? $entry->parameters['ended_at']),
            );
        }
        Execution::require($tested->lte(now()->addMinutes(5)) && $tested->gte(Carbon::parse($card->created_at)->subSecond()), '测试时间超出本台生产记录。');
        $rw = Execution::openRework($card);
        if ($rw) {
            Execution::require($rw->status === 'awaiting_retest' && $step['number'] >= $rw->target_step
                && $step['number'] <= $rw->test_step && $tested->gte(Carbon::parse($rw->repaired_at)->startOfSecond()),
                '请在本次返工登记完成后，按工艺顺序测试。');
        }
        $simulated=($entry->parameters['source'] ?? '') === 'local_training_simulator';
        Execution::require(! $simulated || LocalTrainingTester::enabledFor($unit),'该现场接口未启用本机演练测试。');
        Execution::require(! TestReportPolicy::configured($step) || $report || $simulated, '请通过本台测试任务接收设备报告或按工艺获准手录。');
        $verdict = $report['effective_verdict'] ?? $entry->result;
        $source = $report['source'] ?? ($proof ? 'manual' : ($simulated ? 'simulation' : 'device'));
        $last = DB::table('execution_tests')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $cycle])->orderByDesc('tested_at')->orderByDesc('id')->first();
        DB::table('execution_tests')->insert(['card_id' => $card->id, 'history_id' => $entry->id, 'step_no' => $step['number'], 'cycle' => $cycle,
            'run_key' => $entry->parameters['run_id'], 'verdict' => $verdict, 'tested_at' => $tested->format('Y-m-d H:i:s.u'), 'source' => $source,
            'evidence_path' => $proof['path'] ?? null, 'evidence_sha256' => $report['sha256'] ?? $proof['sha256'] ?? null, 'reason' => $report['reason'] ?? $proof['reason'] ?? null]);
        if (! $report && $last && $tested->lt(Carbon::parse($last->tested_at, 'UTC'))) {
            return;
        }
        if ($verdict !== 'pass') {
            $this->hold($card, $step['number'], false, 'test', '测试未通过：'.$entry->parameters['run_id'], $actor);
            if ($rw) {
                $assignments->interrupt($card);
                app(ProductionTimeService::class)->interrupt($unit, $card, $actor);
                DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', '>=', $rw->target_step)
                    ->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
                DB::table('execution_cards')->where('id', $card->id)->increment('cycle');
                DB::table('execution_reworks')->where('id', $rw->id)->update(['status' => 'open', 'claimed_by' => null, 'claimed_at' => null, 'repaired_at' => null, 'updated_at' => now()]);
            }
        } elseif ($rw && \App\Services\Execution\Testing\TestReportService::requirementsMet($card, $step)) {
            Execution::holds($card)->where('card_id', $card->id)->where('kind', 'test')->where('step_no', $step['number'])
                ->update(['cleared_at' => now(), 'cleared_by' => $actor->id, 'clear_reason' => '返工复测 '.$entry->parameters['run_id']]);
            if ($rw->test_step === $step['number']) {
                DB::table('execution_reworks')->where('id', $rw->id)->update(['closed_at' => now(), 'status' => 'closed', 'updated_at' => now()]);
                $this->syncStatus($card);
            }
        }
        $unit->fresh()->pallet?->recomputeQualityStatus();
    }

    private function signFinal(SerialUnit $unit, object $card, array $plan, array $inspectionSteps, ?array $packing, array $checks, User $actor, string $signatureId, int $station): void
    {
        Execution::eligible($unit, $card);
        $next = Execution::nextStep($card, $plan);
        $ready = $card->completed_at && ! $next;
        if ($packing && $next && $next['number'] === $packing['number']) {
            $ready = true;
        }
        Execution::require($unit->serial_no && $ready, '请先绑定成品 SN 并完成放行前的全部工序。');
        app(UnitProductionService::class)->verifyFinalAssembly($unit, $plan);
        foreach ($inspectionSteps as $step) {
            $pass = DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $step['number']])->whereNull('invalidated_at')->whereNotNull('finished_at')->first();
            Execution::require((bool) $pass, '缺少有效的逐台完工记录。');
            if ($step['ipqc_every'] > 0 && (($card->ordinal - 1) % $step['ipqc_every']) === 0) {
                $last = DB::table('execution_ipqc')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $pass->cycle])->latest('id')->first();
                Execution::require($last && $last->passed, '该工序最近的必检记录未通过。');
            }
        }
        Execution::require(! array_diff($plan['fqc'], $checks) && ! array_diff($checks, $plan['fqc']), '须逐项确认本版本成品检验要求。');
        DB::table('execution_cards')->where('id', $card->id)->update(['fqc_at' => now(), 'fqc_by' => $actor->id, 'fqc_results' => Execution::json($checks), 'updated_at' => now()]);
        Execution::event($unit, $actor, 'fqc_signed', ['checks' => $checks, 'cycle' => $card->cycle, 'signature_id' => $signatureId], $station);
    }
}
