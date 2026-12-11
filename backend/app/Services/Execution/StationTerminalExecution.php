<?php

namespace App\Services\Execution;

use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Traceability\BindingException;
use App\Services\Traceability\SerialTraceService;
use App\Support\UnitSerialisation;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class StationTerminalExecution
{
    private const SCAN_REPEAT_MS = 1500;

    public function __construct(
        private StationTerminalWork $work,
        private UnitProductionService $production,
        private SerialTraceService $trace,
        private UnitLabelService $labels,
        private TestReportService $tests,
        private UnitQualityService $quality,
        private ProcessInspectionService $inspection,
        private MobilePhotoTokenService $photoTokens,
    ) {}

    public function codeMayBeWork(string $code, User $actor): bool
    {
        $normalized = app(UnitSerialisation::class)->normalize($code);
        if (! $normalized) {
            return false;
        }
        $compact = strtoupper(str_replace(' ', '', $normalized));

        return Execution::lookup($normalized, $actor) !== null
            || (PreassemblyInventory::isStockCode($normalized) && DB::table(PreassemblyInventory::PARTS.' as p')
                ->join(PreassemblyInventory::BATCHES.' as b', 'b.id', '=', 'p.preassembly_batch_id')
                ->where('b.tenant_key', $actor->tenant_id ?? 0)->where('p.code', strtoupper($normalized))->exists())
            || MaterialLot::where('tenant_id', $actor->tenant_id)
                ->whereRaw("UPPER(REPLACE(lot_number, ' ', '')) = ?", [$compact])->exists()
            || DB::table('execution_material_vouchers')->where('tenant_id', $actor->tenant_id)
                ->whereNull('deleted_at')
                ->whereRaw("UPPER(REPLACE(voucher_no, ' ', '')) = ?", [$compact])->exists()
            || ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('is_active', true)->where('code', $normalized)->exists()
            || DB::table('execution_identifiers as i')->join('serial_units as u', 'u.id', '=', 'i.serial_unit_id')
                ->where('i.tenant_key', $actor->tenant_id ?? 0)->where('u.tenant_id', $actor->tenant_id)
                ->where('i.identifier', $normalized)->whereNotNull('i.reserved_step_no')->whereNull('u.serial_no')->exists();
    }

    public function scan(Workstation $station, User $actor, array $data, string $session): array
    {
        $scan = $data['code'];
        if (isset($data['unit'], $data['step'], $data['cycle'], $data['release'])) {
            $record = DB::table('execution_passes as p')->join('execution_cards as c', 'c.id', '=', 'p.card_id')
                ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->where('u.tenant_id', $actor->tenant_id)
                ->whereIn('c.work_order_id', $this->work->orders($station, $actor)->select('id'))
                ->where(['c.serial_unit_id' => $data['unit'], 'p.step_no' => $data['step'], 'p.cycle' => $data['cycle'], 'c.release_id' => $data['release']])
                ->whereNull('p.finished_at')->whereNull('p.invalidated_at')->value('p.production_record');
            $pending = json_decode($record ?? '{}', true, flags: JSON_THROW_ON_ERROR)['pending_final_sn'] ?? null;
            if ($pending !== null && app(UnitSerialisation::class)->normalize($scan) === $pending) {
                $unit = $this->lockUnit($data['unit'], $station, $actor);
                $job = $this->requireStep($unit, $station, $actor, $data, $session);
                Execution::require($job['mine'] && ($job['next']['kind'] ?? null) === UnitProductionService::BIND_FINAL_SN,
                    'Scan the unit before confirming the prepared final serial number.');

                return $this->bindFinalSn($unit, $job, $station, $actor, $pending, $scan, $session);
            }
        }
        $found = Execution::lookup($scan, $actor);
        if (! $found || ($found->material_id !== null && ! $found->workOrder?->execution_release_id && isset($data['unit']))) {
            $notFound = '未找到编号「'.$scan.'」对应的设备，请核对标签或联系计划员先在后台生成 SN。';
            Execution::require(isset($data['unit'], $data['step'], $data['cycle']), $notFound);
            $unit = $this->lockUnit($data['unit'], $station, $actor);
            $job = $this->requireStep($unit, $station, $actor, $data, $session);
            Execution::require(in_array($job['next']['kind'] ?? null, ['material', 'store'], true), $notFound);
            if ($job['next']['kind'] === 'store') {
                return $this->store($unit, $job, $station, $actor, $scan);
            }

            return $this->material($unit, $job, $station, $actor, $scan, 1, $session);
        }
        $desk = $this->work->desk($station, $actor, session: $session);
        if (($desk['job']['mine'] ?? false) && $desk['job']['unit'] !== $found->id) {
            $activeUnit = SerialUnit::find($desk['job']['unit']);
            $openCoPack = $activeUnit
                && ($desk['job']['step'] ?? null)
                && $found->work_order_id === $activeUnit->work_order_id
                && $activeUnit->packed_at !== null
                && app(FinishedGoodsService::class)->packageStatus($activeUnit)['state'] === 'open'
                && collect($desk['job']['actions'] ?? [])->contains('kind', 'pack_to_stock')
                && $this->work->forUnit($found, $station, $actor, session: $session) !== null;
            if (! $openCoPack) {
                Execution::require(($desk['job']['next']['kind'] ?? null) === 'material' && $found->material_id !== null,
                    '当前工位人员已有在制设备，请扫描当前设备实物编号。');
                $target = $this->lockUnit($desk['job']['unit'], $station, $actor);
                $job = $this->requireStep($target, $station, $actor, $desk['job'], $session);

                return $this->material($target, $job, $station, $actor, $scan, 1, $session);
            }
        }
        if ((int) $found->workOrder?->line_id !== (int) $station->line_id
            || ! $this->work->orders($station, $actor)->whereKey($found->work_order_id)->exists()) {
            Execution::require(false, $this->work->diagnoseUnitUnavailable($found, $station, $actor));
        }
        $unit = $this->lockUnit($found->id, $station, $actor);
        $physical = app(UnitSerialisation::class)->normalize($scan);
        Execution::require($physical === ($unit->serial_no ?? $unit->psn), '请扫描本台实物标签上的编号。');
        $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
        if (! $card) {
            Execution::require(false, $this->work->diagnoseUnitUnavailable($unit, $station, $actor));
        }
        if ($focus = $this->repeatsPresentedContext($station, $unit, $card, $data, $session)) {
            return $this->result('duplicate', '已识别同一扫码，作业状态保持。', $unit, $focus);
        }
        $current = $this->work->forUnit($unit, $station, $actor, session: $session);
        if ($current === null && (int) ($data['unit'] ?? 0) !== $unit->id
            && ($focus = $this->repeatsLastScan($station, $card, $data, $session))) {
            return $this->result('duplicate', '已识别同一扫码，作业状态保持。', $unit, $focus);
        }
        if ($current === null) {
            Execution::require(false, $this->work->diagnoseUnitUnavailable($unit, $station, $actor));
        }
        if (isset($current['choices'])) {
            $selection = collect($current['choices'])->first(fn (array $choice) => (int) ($data['selected_step'] ?? 0) === $choice['step']
                && (int) ($data['selected_cycle'] ?? 0) === $choice['cycle']
                && (int) ($data['selected_release'] ?? 0) === $current['release']);
            if (! $selection) {
                return $this->result('choose', '此设备在本工位有多个可执行工序，请选择本次要办理的工序。', $unit)
                    + ['choices' => $current['choices'], 'release' => $current['release']];
            }
            $current = $this->work->forUnit($unit, $station, $actor, $selection['step'], $session);
        }
        if (isset($data['selected_step'])) {
            Execution::require($current && $current['step'] === (int) $data['selected_step']
                && $current['cycle'] === (int) $data['selected_cycle'] && $current['release'] === (int) $data['selected_release'],
                '所选工序或轮次已变化，请重新扫描本台实物。');
        }
        $step = Execution::step(Execution::plan($card->release_id), $current['step']);
        $previousScan = StationTerminalWork::stepState($station, $card, $step)->where('presented_session', $session)->value('scanned_at');
        if ($this->recentScan($previousScan)) {
            return $this->result('duplicate', '已识别同一扫码，作业状态保持。', $unit, $current);
        }
        Execution::require($current['waiting'] === null, $current['waiting'] ?? '');
        if ($current['mode'] === 'fqc') {
            $this->saveState($station, $card, $step, ['presented_by' => $actor->id, 'presented_session' => $session]);

            return $this->result('quality', '设备已核对，请逐项确认成品检验。', $unit, $current);
        }
        if ($current['mode'] === 'inspection_hold') {
            $this->saveState($station, $card, $step, ['presented_by' => $actor->id, 'presented_session' => $session]);

            return $this->result('inspection_held', __('The unit is on hold for process inspection.'), $unit, $current);
        }
        if ($current['mode'] === 'confirm_label') {
            $this->labels->confirm($unit, $station->id, $scan, $actor, shiftSupport: true);
        }
        if (! $current['mine']) {
            if (in_array($current['next']['kind'] ?? null, ['sign', 'ipqc'], true)
                || ($current['next']['mutual_available'] ?? false)
                || ($current['next']['independent_available'] ?? false)
                || ($current['next']['review_pending'] ?? false)) {
                $this->saveState($station, $card, $step, ['presented_by' => $actor->id, 'presented_session' => $session]);

                return $this->result('signer', '设备已核对，请核对并签认当前责任项。', $unit, $current);
            }
            $this->production->startTerminal($unit, $step['number'], $station->id, $actor, shiftSupport: true);
            $this->saveState($station, $card, $step, ['presented_by' => $actor->id, 'presented_session' => $session]);

            return $this->result('started', $current['mode'] === 'confirm_label' ? '实物 SN 已确认，工序已开工。' : '已登记本台工序开工。', $unit, $current);
        }

        $this->saveState($station, $card, $step, ['finish_requested_by' => $actor->id, 'finish_session' => $session,
            'presented_by' => $actor->id, 'presented_session' => $session]);

        return $this->completeIfReady($unit, $station, $actor, $step['number'], $session)
            ?? $this->result('pending', '已登记完工回扫。请完成当前作业要求。', $unit, $current);
    }

    public function action(Workstation $station, User $actor, Request $request, array $data, string $session): array
    {
        if (in_array($data['kind'], ['preparation', 'issue_label', 'launch_process'], true)) {
            return $this->orderAction($station, $actor, $data);
        }
        $unit = $this->lockUnit($data['unit'], $station, $actor);
        if ($data['kind'] === 'inspection_revoke_token') {
            $this->photoTokens->revokeToken($data['token_id'], $unit, $data['step'], $data['cycle'], $actor, shiftSupport: true);

            return $this->result('recorded', __('Inspection photo upload link revoked.'), $unit, $data);
        }
        $job = $this->requireStep($unit, $station, $actor, $data, $session);
        $card = Execution::card($unit);
        $step = Execution::step(Execution::plan($card->release_id), $job['step']);
        if (str_starts_with($data['kind'], 'inspection_')) {
            return $this->inspectionAction($unit, $job, $station, $actor, $data, $session, $request->attributes->get('stationTerminal'),
                $request->attributes->get('inspectionPhotoUpload'));
        }
        if ($data['kind'] === 'cancel_finish') {
            Execution::require($job['finish_requested'], '当前工序没有本人的待完工请求。');
            StationTerminalWork::stepState($station, $card, $step)
                ->update(['finish_requested_by' => null, 'finish_session' => null]);

            return $this->result('finish_cancelled', '已撤销待完工请求，工序仍在作业。', $unit, $job);
        }
        if ($data['kind'] === UnitProductionService::CANCEL_FINAL_SN) {
            Execution::require($job['mine'], __('Scan the unit before cancelling its prepared final serial number.'));
            $this->production->cancelFinalSn($unit, $job['step'], $station->id, $actor, shiftSupport: true);

            return $this->result('final_sn_cancelled', __('The prepared final serial number was cancelled.'), $unit, $job);
        }
        if (in_array($data['kind'], ['fqc_prepare', 'fqc'], true)) {
            Execution::require($job['mode'] === 'fqc', '该设备当前不能在本工位签放行。');
            Execution::require($job['presented'], '请先扫描本台实物编号，核对成品检验对象。');
            $signature = $this->quality->finishSignature($request, 'fqc', $unit,
                ['checks' => $data['checks'], 'station_id' => $station->id], $actor, $data['kind'] === 'fqc_prepare');

            return $signature === null
                ? $this->result('quality_signed', '成品检验已签放行。', $unit, $job)
                : $this->result('quality_challenge', '', $unit, $job) + ['signature' => $signature, 'job' => $job];
        }
        $next = $job['next'] ?? [];
        $required = match ($data['kind']) {
            'test_open', 'test_start', 'test_match', 'test_review' => 'test',
            'continue' => 'finish',
            default => $data['kind'],
        };
        Execution::require(($next['kind'] ?? null) === $required, '作业要求已变化，请按工位当前提示操作。');
        if (! in_array($data['kind'], ['sign', 'ipqc', 'test_review'], true)) {
            Execution::require($job['mine'], '请先扫描本台实物编号开始或接手作业。');
        }
        switch ($data['kind']) {
            case 'material':
                return $this->material($unit, $job, $station, $actor, $data['code'], (float) $data['quantity'], $session);
            case 'store':
                return $this->store($unit, $job, $station, $actor, $data['code']);
            case 'manual':
                $this->production->recordStationActions($unit, $job['step'], $station->id, $data['checks'], $data['records'] ?? [], $actor, shiftSupport: true);
                break;
            case 'legacy_manual':
                $this->legacyManual($data, $job, $station, $card, $step);
                break;
            case 'legacy_feeders':
                $this->legacyFeeders($data, $job, $station, $card, $step);
                break;
            case 'stock_feeders':
                $this->production->installPreassembly($unit, $job['step'], $station->id, $data['stock_feeders'], $actor, shiftSupport: true);
                break;
            case 'timed':
                $this->production->start($unit, $job['step'], $station->id, $actor, 'scan', shiftSupport: true);
                break;
            case UnitProductionService::BIND_FINAL_SN:
                return $this->bindFinalSn($unit, $job, $station, $actor, $data['code'], $data['rescan'] ?? null, $session);
            case 'sign':
                Execution::require($job['presented'], '请先在本工位回扫对应的设备。');
                app(RouteRequirements::class)->record($unit, $job['step'], 'signer', $next['key'], $station->id, null, null, $actor, shiftSupport: true);
                break;
            case 'ipqc':
                Execution::require($job['presented'], '请先扫描本台实物编号，核对巡检对象。');
                $this->quality->ipqc($unit, $job['step'], $data['passed'], false, $data['reason'], $actor, $station->id);
                break;
            case 'test_open':
                Execution::require($next['test']['can_test'] ?? false, '当前人员没有本工位测试报告权限。');
                $this->tests->open($unit->serial_no ?? '', $unit->id, $job['step'], $station->id, $actor);
                break;
            case 'test_start':
                Execution::require(! empty($next['test']['task']), '请先登记本台测试任务。');
                $this->tests->start($next['test']['task'], $actor);
                break;
            case 'test_match':
                Execution::require(! empty($next['test']['task']), '请先登记本台测试任务。');
                $this->tests->matchRun($next['test']['task'], $data['run_key'], $actor);
                break;
            case 'test_review':
                Execution::require($job['presented'] && ($next['review_pending'] ?? false), '请由具备本工位权限的质量人员回扫设备后复核。');
                $report = collect($next['test']['reports'] ?? [])->firstWhere('id', $data['report']);
                Execution::require($report && $report->status === 'review' && $report->task_id === $next['test']['task'],
                    '报告与当前设备或测试任务不符。');
                $this->tests->review($report->id, $data['reason'], $actor);
                break;
            case 'continue':
                Execution::require($job['finish_requested'], '请先回扫本台实物编号确认完工。');
                break;
        }

        $message = match ($data['kind']) {
            'test_open' => '本台测试任务已登记，请在仪器上开始测试。',
            'test_start' => '已登记仪器开测。',
            'test_match' => '设备报告已关联本台，请查看报告结果。',
            'test_review' => '质量复核已保存。',
            'sign' => '本人签认已记录。',
            'ipqc' => '巡检记录已保存。',
            default => '作业记录已保存。',
        };

        return $this->completeIfReady($unit, $station, $actor, $job['step'], $session)
            ?? $this->result('recorded', $message, $unit, $job);
    }

    private function bindFinalSn(SerialUnit $unit, array $job, Workstation $station, User $actor, string $code, ?string $rescan, string $session): array
    {
        $binding = $this->production->bindFinalSn($unit, $job['step'], $station->id, $code, $actor, $rescan, shiftSupport: true);
        $result = $binding['pending_rescan']
            ? $this->result('rescan_final_sn', __('Rescan the final serial label to confirm binding.'), $unit, $job)
            : ($this->completeIfReady($unit, $station, $actor, $job['step'], $session)
                ?? $this->result('recorded', __('Final serial number bound.'), $unit, $job));

        return $result + ['binding' => $binding];
    }

    private function inspectionAction(SerialUnit $unit, array $job, Workstation $station, User $actor, array $data, string $session, StationTerminal $terminal, ?InspectionPhotoUpload $photo): array
    {
        $checker = ($data['kind'] === 'inspection_sign' && in_array($data['role'], ['mutual', 'supervisor'], true))
            || ($data['kind'] === 'inspection_record' && ($data['inspector_role'] ?? 'self') === 'ipqc');
        $heldPhoto = $job['mode'] === 'inspection_hold' && in_array($data['kind'],
            ['inspection_photo', 'inspection_invalidate_photo', 'inspection_issue_token', 'inspection_ng_hold'], true);
        Execution::require($this->mayChangeInspection($job, $checker, $heldPhoto), __('Scan the unit before changing or signing its inspection.'));
        $step = $job['step'];
        $cycle = $job['cycle'];
        if ($data['kind'] === 'inspection_ng_hold') {
            $id = $this->inspection->triggerNgHold($unit, $step, $cycle, $station->id, $actor, shiftSupport: true);

            return $this->result('inspection_held', __('The unit is on hold for process inspection.'), $unit, $job) + ['hold_id' => $id];
        }
        $action = $data['action_id'];
        $extra = [];
        switch ($data['kind']) {
            case 'inspection_record':
                $this->inspection->recordItems($unit, $step, $cycle, $action, $data['items'], $station->id, $actor,
                    shiftSupport: true, inspectorRole: $data['inspector_role'] ?? 'self');
                break;
            case 'inspection_photo':
                Execution::require($photo !== null, __('Retry the photo upload with an active station session.'));
                $extra['evidence'] = $this->inspection->uploadEvidence($unit, $step, $cycle, $action, $data['item_id'], $photo,
                    $station->id, $actor, 'terminal', shiftSupport: true);
                break;
            case 'inspection_invalidate_photo':
                $this->inspection->invalidateEvidence($unit, $step, $cycle, $action, $data['item_id'], $data['evidence_id'], $data['reason'],
                    $station->id, $actor, shiftSupport: true);
                break;
            case 'inspection_issue_token':
                $token = $this->photoTokens->issueToken($unit, $step, $cycle, $action, $data['item_id'], $station->id, $actor,
                    shiftSupport: true, workerSessionHash: $session);

                return $this->result('inspection_token_issued', __('Mobile photo upload link created.'), $unit, $job) + ['photo_token' => $token];
            case 'inspection_sign':
                $this->inspection->signInspection($unit, $step, $cycle, $action, $data['role'], $station->id, $actor, $data,
                    shiftSupport: true, terminal: $terminal);
                break;
        }

        return ($this->completeIfReady($unit, $station, $actor, $step, $session)
            ?? $this->result('recorded', __('Process inspection updated.'), $unit, $job)) + $extra;
    }

    public function authorizeInspection(SerialUnit $unit, Workstation $station, User $actor, array $focus, string $session, bool $checker, bool $heldPhoto): void
    {
        $job = $this->work->forUnit($unit, $station, $actor, (int) $focus['step'], $session);
        abort_unless($job && $job['step'] === (int) $focus['step'] && $job['cycle'] === (int) $focus['cycle']
            && $job['release'] === (int) $focus['release'], 409, __('The unit or operation focus has changed.'));
        abort_unless($this->mayChangeInspection($job, $checker, $heldPhoto && $job['mode'] === 'inspection_hold'),
            403, __('Scan the unit before changing or signing its inspection.'));
    }

    private function mayChangeInspection(array $job, bool $checker, bool $heldPhoto): bool
    {
        return ($job['mine'] ?? false) || (($checker || $heldPhoto) && ($job['presented'] ?? false));
    }

    private function orderAction(Workstation $station, User $actor, array $data): array
    {
        $order = $this->work->orders($station, $actor)->whereKey($data['order_id'])->lockForUpdate()->firstOrFail();
        $desk = $this->work->desk($station, $actor);
        $job = $desk['job'] === null ? $this->work->orderJob($order, $station, $actor) : null;
        Execution::require($job && $job['order_id'] === $order->id && $job['mode'] === $data['kind'] && ! $job['waiting']
            && $job['release'] === (int) $data['release'],
            '当前工位应执行的作业已变化，请按最新提示操作。');
        if ($job['mode'] === 'preparation') {
            $plan = Execution::plan($order->execution_release_id);
            $preparation = collect(app(WorkOrderPreparation::class)->forTraveler($order->execution_release_id, $plan))->firstWhere('current', true);
            Execution::require($preparation && $preparation['id'] === $data['preparation'], '工单准备动作已变化，请刷新工位。');
            app(WorkOrderPreparation::class)->complete($order, $order->execution_release_id, $preparation['id'], $station->id, $actor, shiftSupport: true);

            return $this->result('recorded', '工单准备已确认。');
        }
        $issue = $job['mode'] === 'issue_label';
        $unit = $this->production->launch($order, $issue ? '' : ($data['code'] ?? ''), $actor, $station->id,
            $issue ? ($data['code'] ?? null) : null, $issue ? $data['operation'] : null, shiftSupport: true);

        return $this->result('issued', $issue ? 'SN 已登记。打印并粘贴标签后回扫实物。' : '过程码已登记。扫码开始本工序。', $unit);
    }

    private function material(SerialUnit $unit, array $job, Workstation $station, User $actor, string $code, float $quantity, string $session): array
    {
        Execution::require($job['mine'], '请先扫描本台实物编号开始或接手作业。');
        try {
            $this->trace->bindComponent($unit, $code, $actor, [
                'workstation_id' => $station->id, 'step_number' => $job['step'], 'quantity' => $quantity, 'reject_duplicate' => true,
            ], shiftSupport: true);
        } catch (BindingException $exception) {
            Execution::require(false, $exception->getMessage());
        }

        return $this->completeIfReady($unit, $station, $actor, $job['step'], $session)
            ?? $this->result('material_saved', '物料已绑定到当前设备和工序。', $unit, $job);
    }

    private function store(SerialUnit $unit, array $job, Workstation $station, User $actor, string $code): array
    {
        Execution::require($job['mine'] && $job['finish_requested'], '请先回扫本台实物编号确认包装完工。');
        $inputs = $job['inputs'];
        app(FinishedGoodsService::class)->store($unit, $code, $actor,
            $inputs['checks'] ?? [], $inputs['records'] ?? [], $inputs['feeders'] ?? [], $station->id);

        return $this->result('completed', '包装完工并已登记成品入库。', $unit, $job);
    }

    private function completeIfReady(SerialUnit $unit, Workstation $station, User $actor, int $number, string $session): ?array
    {
        $job = $this->work->forUnit($unit->fresh(), $station, $actor, $number, $session);
        if (! ($job['finish_requested'] ?? false) || ($job['next']['kind'] ?? null) !== 'finish') {
            return null;
        }
        $inputs = $job['inputs'];
        $this->production->finish($unit, $number, $station->id, $inputs['checks'] ?? [], $actor,
            $inputs['feeders'] ?? [], $inputs['records'] ?? [], shiftSupport: true);
        StationTerminalWork::stepState($station, Execution::card($unit), ['number' => $number])
            ->update(['finish_requested_by' => null, 'finish_session' => null]);

        return $this->result('completed', '本台工序已完工。', $unit, $job);
    }

    private function legacyManual(array $data, array $job, Workstation $station, object $card, array $step): void
    {
        $checks = $data['checks'];
        $records = $data['records'] ?? [];
        $next = $job['next'];
        Execution::require(array_diff($checks, $next['checks']) === [] && array_diff($next['checks'], $checks) === [],
            '请逐项确认锁定工序要求。');
        $fields = array_column($next['fields'], 'key');
        Execution::require(array_diff(array_keys($records), $fields) === [] && array_diff($fields, array_keys($records)) === [],
            '请填写本工序要求的全部生产数据。');
        $this->saveInputs($station, $card, $step, $job, compact('checks', 'records'));
    }

    private function legacyFeeders(array $data, array $job, Workstation $station, object $card, array $step): void
    {
        $feeders = $data['feeders'];
        $requirements = array_column($job['next']['feeders'], 'key');
        Execution::require(array_diff(array_keys($feeders), $requirements) === [] && array_diff($requirements, array_keys($feeders)) === [],
            '请扫描本工序要求的预装件。');
        $expected = DB::table('execution_route_tasks')->where(['card_id' => $card->id, 'step_no' => $step['number'],
            'cycle' => Execution::stepCycle($card, $step['number']), 'kind' => 'feeder'])->pluck('reference', 'task_key');
        foreach ($feeders as $key => $code) {
            Execution::require($expected->get($key) === $code, '预装件码与本台设备锁定的支线记录不符。');
        }
        $this->saveInputs($station, $card, $step, $job, ['feeders' => [...($job['inputs']['feeders'] ?? []), ...$feeders]]);
    }

    private function saveInputs(Workstation $station, object $card, array $step, array $job, array $inputs): void
    {
        StationTerminalWork::stepState($station, $card, $step)
            ->update(['inputs' => Execution::json([...$job['inputs'], ...$inputs])]);
    }

    private function saveState(Workstation $station, object $card, array $step, array $values): void
    {
        DB::table('station_terminal_step_state')->upsert([[
            'workstation_id' => $station->id, 'card_id' => $card->id, 'step_no' => $step['number'],
            'cycle' => Execution::stepCycle($card, $step['number']), 'scanned_at' => now()->format('Y-m-d H:i:s.u'),
            ...$values,
        ]], ['workstation_id', 'card_id', 'step_no', 'cycle'], ['scanned_at', ...array_keys($values)]);
    }

    private function repeatsLastScan(Workstation $station, object $card, array $data, string $session): ?array
    {
        if (isset($data['selected_release']) && (int) $data['selected_release'] !== (int) $card->release_id) {
            return null;
        }

        // The previous operation can still be scanned twice after work has moved off this station.
        $previous = DB::table('station_terminal_step_state')->where([
            'workstation_id' => $station->id, 'card_id' => $card->id, 'presented_session' => $session,
        ])->when(isset($data['selected_step']), fn ($query) => $query->where('step_no', $data['selected_step'])->where('cycle', $data['selected_cycle']))
            ->latest('scanned_at')->first(['step_no', 'cycle', 'scanned_at']);

        return $previous ? $this->repeatFocus($card, (int) $previous->step_no, (int) $previous->cycle, $previous->scanned_at) : null;
    }

    private function repeatsPresentedContext(Workstation $station, SerialUnit $unit, object $card, array $data, string $session): ?array
    {
        if (! isset($data['unit'], $data['step'], $data['cycle'], $data['release']) || (int) $data['unit'] !== $unit->id) {
            return null;
        }

        $prefix = isset($data['selected_step']) ? 'selected_' : '';
        $release = (int) $data[$prefix.'release'];
        if ($release !== (int) $card->release_id) {
            return null;
        }

        $step = (int) $data[$prefix.'step'];
        $cycle = (int) $data[$prefix.'cycle'];
        $previousScan = DB::table('station_terminal_step_state')->where([
            'workstation_id' => $station->id, 'card_id' => $card->id, 'presented_session' => $session,
            'step_no' => $step, 'cycle' => $cycle,
        ])->value('scanned_at');

        return $this->repeatFocus($card, $step, $cycle, $previousScan);
    }

    private function repeatFocus(object $card, int $step, int $cycle, ?string $scannedAt): ?array
    {
        return $cycle === Execution::stepCycle($card, $step) && $this->recentScan($scannedAt)
            ? ['step' => $step, 'cycle' => $cycle, 'release' => (int) $card->release_id]
            : null;
    }

    private function recentScan(?string $scannedAt): bool
    {
        return $scannedAt !== null && Carbon::parse($scannedAt)->addMilliseconds(self::SCAN_REPEAT_MS)->gt(now());
    }

    private function requireStep(SerialUnit $unit, Workstation $station, User $actor, array $data, string $session): array
    {
        $job = $this->work->forUnit($unit, $station, $actor, (int) $data['step'], $session);
        Execution::require($job && $job['step'] === (int) $data['step'] && $job['cycle'] === (int) $data['cycle']
            && $job['release'] === (int) $data['release'],
            '当前设备或工序批次已变化，请重新扫描本台实物。');

        return $job;
    }

    private function lockUnit(int $id, Workstation $station, User $actor): SerialUnit
    {
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)
            ->whereIn('work_order_id', $this->work->orders($station, $actor)->select('id'))->find($id);
        Execution::require($unit !== null, '扫描的设备不属于本工位可执行的工单。');
        Execution::order($unit->work_order_id, $actor, shiftSupport: true);

        return SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($id);
    }

    private function result(string $status, string $message, ?SerialUnit $unit = null, ?array $job = null): array
    {
        return ['status' => $status, 'message' => $message, 'unit' => $unit?->id]
            + ($job ? ['focus' => array_intersect_key($job, array_flip(['step', 'cycle', 'release']))] : []);
    }
}
