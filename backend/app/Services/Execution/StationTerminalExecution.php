<?php

namespace App\Services\Execution;

use App\Models\Batch;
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
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

    public function scan(Workstation $station, User $actor, array $data, string $session, StationTerminal $terminal): array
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
                $unit = $this->lockUnit($data['unit'], $station, $actor, finishStep: isset($data['step']) ? (int) $data['step'] : null);
                $job = $this->requireStep($unit, $station, $actor, $data, $session);
                Execution::require($job['mine'] && ($job['next']['kind'] ?? null) === UnitProductionService::BIND_FINAL_SN,
                    'Scan the unit before confirming the prepared final serial number.');

                return $this->bindFinalSn($unit, $job, $station, $actor, $pending, $scan, $session);
            }
        }
        $found = Execution::lookup($scan, $actor);
        if (! $found || (isset($data['unit']) && (int) $data['unit'] !== $found->id && $this->isComponent($found))) {
            $notFound = '未找到编号「'.$scan.'」对应的设备，请核对标签或联系计划员先在后台生成 SN。';
            Execution::require(isset($data['unit'], $data['step'], $data['cycle']), $notFound);
            $unit = $this->lockUnit($data['unit'], $station, $actor, $data['step'], finishStep: (int) $data['step']);
            $job = $this->requireStep($unit, $station, $actor, $data, $session);
            if (($job['next']['kind'] ?? null) === 'store_semi_finished' || $job['mode'] === 'stored') {
                Execution::require(! $found, '请扫描半成品入库库位码。');
                $receipt = app(SemiFinishedStockService::class)->store($unit, $scan, $actor, $station->id);

                return $this->result('completed', '半成品已入库。', $unit, $job)
                    + ['semi_finished_stock' => $receipt, 'already_stored' => $job['mode'] === 'stored'];
            }
            if (($job['next']['kind'] ?? null) !== 'material' && $job['mine']) {
                $compact = strtoupper(str_replace(' ', '', $scan));
                $matches = fn (?string $code) => $code !== null && strtoupper(str_replace(' ', '', $code)) === $compact;
                Execution::require(! collect($job['installed_components'] ?? [])->contains(fn ($component) => $matches($component['identifier'])
                    || $matches($component['lot_number'])),
                    '该物料在本工序已绑齐或将超出 BOM 需求量，请勿重复扫描。');
            }
            Execution::require(in_array($job['next']['kind'] ?? null, ['material', 'store'], true), $notFound);
            if ($job['next']['kind'] === 'store') {
                return $this->store($unit, $job, $station, $actor, $scan);
            }

            if (! $found && $job['mine'] && ! isset($data['substitute_approval_id'])
                && collect($job['next']['materials'])->contains(fn ($item) => Execution::captureMode($item) === 'serial'
                    && ! $item['invalid'] && $item['installed'] < $item['required'])
                && ! $this->codeMayBeWork($scan, $actor)) {
                // The registry resolves the actual signed lot and its live, lot-wide serial deficit.
                $probe = app(LotSerialRegistry::class)->inspectJitCandidate($unit, $job, $scan);
                if ($probe !== null && ($eligible = array_filter($probe['candidates'], fn ($lot) => $lot['serial_deficit'] > 0))) {
                    $candidates = array_map(fn ($lot) => $lot + ['material_revision' => $lot['revision'], 'serial_no' => $probe['serial_no']],
                        array_values($eligible));

                    return $this->result('sn_jit_candidate', '该核心件 SN 尚未登记，请核对物料和批次后确认补录。', $unit, $job)
                        + ['serial_no' => $probe['serial_no'], 'candidates' => $candidates, 'candidate' => count($candidates) === 1 ? $candidates[0] : null];
                }
            }

            return $this->material($unit, $job, $station, $actor, $scan, 1, $session, $data['substitute_approval_id'] ?? null);
        }
        $desk = $this->work->desk($station, $actor, session: $session);
        if (($desk['job']['mine'] ?? false) && $desk['job']['unit'] !== $found->id) {
            $activeUnit = SerialUnit::find($desk['job']['unit']);
            $otherJob = (int) $found->workOrder?->line_id === (int) $station->line_id
                && $this->work->orders($station, $actor)->whereKey($found->work_order_id)->exists()
                ? $this->work->forUnit($found, $station, $actor, session: $session) : null;
            $sameOrderPacking = $activeUnit
                && ($desk['job']['step'] ?? null)
                && $found->work_order_id === $activeUnit->work_order_id
                && $activeUnit->packed_at !== null
                && (RouteRequirements::packStep(Execution::plan($desk['job']['release']))['number'] ?? null) === $desk['job']['step']
                && $otherJob !== null
                && (RouteRequirements::packStep(Execution::plan($otherJob['release']))['number'] ?? null) === $otherJob['step'];
            $package = $sameOrderPacking ? app(FinishedGoodsService::class)->packageStatus($activeUnit) : null;
            $packageState = $package['state'] ?? null;
            $openCoPack = $sameOrderPacking && ($packageState === 'open' || $otherJob['mine']);
            if (! $openCoPack && ($otherJob['mode'] ?? null) !== 'preparation_required') {
                Execution::require($packageState !== 'sealed', ($package['pallet_id'] ?? null) !== null
                    ? '当前托盘已封托，请先扫码入库后再作业下一台。'
                    : '当前外箱已封箱，暂不能直接扫入下一台。如需多箱合托，请先开新托盘并点击「本箱上托」后再扫下一台；如需直接入库，请先扫码入库。');
                Execution::require(($desk['job']['next']['kind'] ?? null) === 'material' && $this->isComponent($found),
                    '当前工位人员已有在制设备，请扫描当前设备实物编号。');
                $target = $this->lockUnit($desk['job']['unit'], $station, $actor, finishStep: isset($desk['job']['step']) ? (int) $desk['job']['step'] : null);
                $job = $this->requireStep($target, $station, $actor, $desk['job'], $session);

                return $this->material($target, $job, $station, $actor, $scan, 1, $session, $data['substitute_approval_id'] ?? null);
            }
        }
        if ((int) $found->workOrder?->line_id !== (int) $station->line_id
            || ! $this->work->orders($station, $actor)->whereKey($found->work_order_id)->exists()) {
            Execution::require(false, $this->work->diagnoseUnitUnavailable($found, $station, $actor));
        }
        $finishStep = isset($data['selected_step'])
            ? (int) $data['selected_step']
            : ((int) ($data['unit'] ?? 0) === $found->id && isset($data['step']) ? (int) $data['step'] : null);
        $unit = $this->lockUnit($found->id, $station, $actor, finishStep: $finishStep);
        $physical = app(UnitSerialisation::class)->normalize($scan);
        Execution::require($physical === ($unit->serial_no ?? $unit->psn), '请扫描本台实物标签上的编号。');
        $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
        if (! $card) {
            Execution::require(false, $this->work->diagnoseUnitUnavailable($unit, $station, $actor));
        }
        $current = $this->work->forUnit($unit, $station, $actor, session: $session);
        $sealed = ($current['mine'] ?? false) && ($current['next']['kind'] ?? null) === 'finish'
            && (RouteRequirements::packStep(Execution::plan($card->release_id))['number'] ?? null) === $current['step'];
        if (! $sealed && ($focus = $this->repeatsPresentedContext($station, $unit, $card, $data, $session))) {
            return $this->result('duplicate', '已识别同一扫码，作业状态保持。', $unit, $focus);
        }
        if ($current === null && (int) ($data['unit'] ?? 0) !== $unit->id
            && ($focus = $this->repeatsLastScan($station, $card, $data, $session))) {
            return $this->result('duplicate', '已识别同一扫码，作业状态保持。', $unit, $focus);
        }
        if ($current === null) {
            $message = $this->work->diagnoseUnitUnavailable($unit, $station, $actor, $diagnosis);
            $this->blockedStart($message, $diagnosis);
        }
        if ($current['mode'] === 'preparation_required') {
            return $this->preparationResult($unit, $current, $terminal, $session);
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
        $previousScan = $this->lastPresentation($station, $card, $session, $current['step'], $current['cycle'])?->scanned_at;
        if (! $sealed && $this->recentScan($previousScan)) {
            return $this->result('duplicate', '已识别同一扫码，作业状态保持。', $unit, $current);
        }
        if ($current['waiting'] !== null) {
            $this->blockedStart($current['waiting'], $current['shortage_diagnosis'] ?? null);
        }
        if ($current['mode'] === 'stored') {
            return $this->result('completed', '该半成品已入库。', $unit, $current)
                + ['semi_finished_stock' => $current['semi_finished_stock'], 'already_stored' => true];
        }
        if ($current['mode'] === 'store_semi_finished') {
            return $this->result('pending', '已核对半成品，请扫描半成品仓库位码。', $unit, $current);
        }
        if (in_array($current['mode'], ['rework_open', 'rework_claimed', 'rework_handover'], true)) {
            $this->present($station, $card, $step, $actor, $session);

            return $this->result($current['mode'], $current['next']['name'].'。', $unit, $current);
        }
        if ($current['mode'] === 'fqc') {
            $this->present($station, $card, $step, $actor, $session);

            $message = $current['end_mode'] === 'semi_finished' ? '已核对半成品，请逐项确认终检。' : '设备已核对，请逐项确认成品检验。';

            return $this->result('quality', $message, $unit, $current);
        }
        if ($current['mode'] === 'inspection_hold') {
            $this->present($station, $card, $step, $actor, $session);

            return $this->result('inspection_held', __('The unit is on hold for process inspection.'), $unit, $current);
        }
        if ($current['mode'] === 'confirm_label') {
            $this->labels->confirm($unit, $station->id, $scan, $actor, shiftSupport: true);
        }
        if (! $current['mine']) {
            $hasNg = ! empty($current['inspection']['gate']['ng_items']) || ! empty($current['inspection']['gate']['ng_ipqc_items']);
            if (in_array($current['next']['kind'] ?? null, ['sign', 'ipqc'], true)
                || ($current['next']['mutual_available'] ?? false)
                || ($current['next']['independent_available'] ?? false)
                || ($current['next']['review_pending'] ?? false)
                || ($hasNg && (($current['next']['can_ng_hold'] ?? false) || ($current['can_ng_hold'] ?? false)))) {
                $this->present($station, $card, $step, $actor, $session);

                return $this->result('signer', '设备已核对，请核对并签认当前责任项。', $unit, $current);
            }

            return $this->startJob($unit, $card, $step, $current, $station, $actor, $session);
        }

        if (($current['next']['kind'] ?? null) !== 'finish') {
            $blockers = $this->pendingActions($current, $step);

            return $this->result('not_ready', '当前待办：'.implode('、', $blockers).'。请补齐后再回扫本台 SN 完工。', $unit, $current)
                + ['blockers' => $blockers];
        }

        $this->present($station, $card, $step, $actor, $session);
        StationTerminalWork::stepState($station, $card, $step)
            ->update(['finish_requested_by' => $actor->id, 'finish_session' => $session]);
        if (($step['traveler']['pack_to_stock'] ?? false) && $current['end_mode'] !== 'semi_finished') {
            return $this->result('pending', '已核对本台包装，请扫描成品库位。', $unit, $current);
        }

        $result = $this->completeIfReady($unit, $station, $actor, $step['number'], $session);
        Execution::require($result !== null, '工序状态已变化，请刷新后重新扫描本台 SN。');

        // Only the finishing session needs a short debounce marker after presentations are cleared.
        StationTerminalWork::stepState($station, $card, $step)
            ->update(['presented_session' => $session, 'scanned_at' => now()->format('Y-m-d H:i:s.u')]);

        return $result;
    }

    private function isComponent(SerialUnit $unit): bool
    {
        return $unit->material_id !== null && (! $unit->workOrder?->execution_release_id
            || ($unit->status === SerialUnit::STATUS_COMPLETED && ! empty($unit->extra_data['received_lot_id'])));
    }

    private function blockedStart(string $message, ?array $diagnosis): never
    {
        $error = ValidationException::withMessages(['execution' => $message]);
        if ($diagnosis !== null) {
            $error->response = response()->json([
                'message' => $message, 'errors' => $error->errors(), 'shortage_diagnosis' => $diagnosis,
            ], 422);
        }

        throw $error;
    }

    private function pendingActions(array $job, array $step): array
    {
        $gate = $job['inspection']['gate'] ?? [];
        $roles = array_column([...($gate['missing_signatures'] ?? []), ...($gate['stale_signatures'] ?? [])], 'role_type');
        $pending = [];
        if (! StationActionSequence::materialQuantitiesComplete($step, $job['materials'] ?? [])) {
            $pending[] = '未绑齐合格物料';
        }
        if (! empty($gate['missing_items']) || in_array('self', $roles, true)) {
            $pending[] = '待录自检或签名';
        }
        if (! empty($gate['missing_photos']) || ! empty($gate['invalid_evidence'])) {
            $pending[] = '待补检验照片';
        }
        if (! empty($gate['ng_items']) || ! empty($gate['ng_ipqc_items'])) {
            $pending[] = '待处理不合格项';
        }
        if (! empty($gate['missing_ipqc_items'])) {
            $pending[] = '待 IPQC 复核';
        }
        if (in_array('supervisor', $roles, true)) {
            $pending[] = '待主管签核';
        }
        if (in_array('mutual', $roles, true)) {
            $pending[] = '待互检';
        }
        if (collect($job['actions'] ?? [])->contains(fn ($row) => $row['kind'] === 'pack_to_stock' && ! $row['recorded'])) {
            $pending[] = '待包装封箱或封托';
        }
        if ($pending === [] || ($job['next']['kind'] ?? null) !== InspectionDefinition::KIND) {
            $pending[] = $job['next']['name'] ?? '待完成当前作业';
        }

        return $pending;
    }

    private function startJob(SerialUnit $unit, object $card, array $step, array $job, Workstation $station, User $actor, string $session): array
    {
        $takeover = $this->production->startTerminal($unit, $step['number'], $station->id, $actor, shiftSupport: true, session: $session);
        app(StationExceptionService::class)->autoResolveForUnitStep($station, $unit, $step['number'], $actor);
        $this->present($station, $card, $step, $actor, $session);
        $message = $job['mode'] === 'confirm_label' ? '实物 SN 已确认，工序已开工。' : '已登记本台工序开工。';

        return $this->result('started', $takeover ? '原会话已结束，已接手本台工序。' : $message, $unit, $job);
    }

    public function action(Workstation $station, User $actor, Request $request, array $data, string $session): array
    {
        if (in_array($data['kind'], ['preparation', 'issue_label', 'launch_process'], true)) {
            return $this->orderAction($station, $actor, $data, $request->attributes->get('stationTerminal'), $session);
        }
        // TestReportService re-enters Execution::unit(), including on non-final operations.
        $unit = $this->lockUnit($data['unit'], $station, $actor, $data['kind'] === 'store' ? $data['step'] : null,
            finishStep: isset($data['step']) ? (int) $data['step'] : null,
            lockOrder: in_array($data['kind'], ['test_open', 'test_start', 'test_match', 'test_review', 'store'], true));
        if ($data['kind'] === 'inspection_revoke_token') {
            $this->photoTokens->revokeToken($data['token_id'], $unit, $data['step'], $data['cycle'], $actor, shiftSupport: true);

            return $this->result('recorded', __('Inspection photo upload link revoked.'), $unit, $data);
        }
        $job = $this->requireStep($unit, $station, $actor, $data, $session);
        Execution::require(! in_array($job['mode'], ['store_semi_finished', 'stored'], true), '本台半成品工序已完成，不能再修改作业记录。');
        $card = Execution::card($unit);
        $step = Execution::step(Execution::plan($card->release_id), $job['step']);
        if (str_starts_with($job['mode'], 'rework_')) {
            Execution::require($job['mode'] === 'rework_claimed' && $job['mine'] && in_array($data['kind'], ['material', 'stock_feeders'], true),
                '请通过当前返工单办理签收、接手或修复。');
            if ($data['kind'] === 'stock_feeders' && ($job['next']['kind'] ?? null) === 'rework_repair') {
                // A detached feeder can need replacement even when all ordinary BOM lines are full.
                $bindings = DB::table(PreassemblyInventory::BINDINGS)->where('card_id', $card->id)->where('step_no', $job['target_step'])
                    ->get(['feeder_key', 'rework_id', 'detached_at']);
                $removed = $bindings->where('rework_id', $job['rework_id'])->whereNotNull('detached_at')->pluck('feeder_key');
                $installed = $bindings->whereNull('detached_at')->countBy('feeder_key');
                Execution::require($job['target_step'] === $job['step'] && collect($step['traveler']['stock_feeders'] ?? [])->contains(
                    fn ($feeder) => $removed->containsStrict($feeder['key']) && $installed->get($feeder['key'], 0) < $feeder['quantity']
                ), '本轮返工没有待更换的预装件。');
                $job['next']['kind'] = 'stock_feeders';
            }
        }
        if (str_starts_with($data['kind'], 'inspection_')) {
            return $this->inspectionAction($unit, $job, $station, $actor, $data, $session, $request->attributes->get('stationTerminal'),
                $request->attributes->get('inspectionPhotoUpload'));
        }
        if ($data['kind'] === 'cancel_misscan') {
            return $this->cancelMisscan($unit, $card, $step, $job, $station, $actor, $data['reason'] ?? null);
        }
        if ($data['kind'] === 'unbind_mistake') {
            Execution::require($job['mine'], '请先扫描本台实物编号开始或接手作业。');
            $component = $unit->components()->where('tenant_id', $actor->tenant_id)
                ->whereRelation('batchStep', 'step_number', $job['step'])->findOrFail($data['component_id']);
            $this->trace->unbindComponent($component, $actor, trim((string) ($data['reason'] ?? '')) ?: '现场误扫撤销',
                $station->id, shiftSupport: true, restoreQuota: true);

            return $this->result('material_saved', '已撤销误绑物料并恢复领料余量。', $unit, $job);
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

            $message = $job['end_mode'] === 'semi_finished' ? '半成品终检已签放行。' : '成品检验已签放行。';

            return $signature === null
                ? $this->result('quality_signed', $message, $unit, $job)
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
                return $this->material($unit, $job, $station, $actor, $data['code'], (float) $data['quantity'], $session, $data['substitute_approval_id'] ?? null);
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

    private function cancelMisscan(SerialUnit $unit, object $card, array $step, array $job, Workstation $station, User $actor, ?string $reason): array
    {
        Execution::require($job['mode'] === 'work' && $job['mine'] && ! $job['finish_requested']
            && (int) app(StationAssignments::class)->record($card, $step, $job['cycle'])?->claimed_by === $actor->id,
            '只能撤销本人在当前工位误扫开工且尚未申请完工的设备。');
        $key = ['card_id' => $card->id, 'step_no' => $job['step'], 'cycle' => $job['cycle']];
        $record = app(StationActionSequence::class)->record($card, $step);
        Execution::require(($job['time_clock']['participant_count'] ?? 1) === 1 && $job['crew_checkins']->isEmpty()
            && ! DB::table(StepCrew::TABLE)->where($key)->exists()
            && ! DB::table('execution_time_segments as s')->join('execution_time_runs as r', 'r.id', '=', 's.run_id')
                ->join('execution_passes as p', 'p.id', '=', 'r.pass_id')->where('p.card_id', $card->id)
                ->where('p.step_no', $job['step'])->where('p.cycle', $job['cycle'])->where('s.user_id', '!=', $actor->id)->exists(),
            '当前工序已有协作人员，请由主管核查，不能撤销误扫。');
        Execution::require(! app(StationAssignments::class)->hasExceptionOrShortage($unit, $card, $step, includeResolvedExceptions: true),
            '本轮工序已有工位异常或未撤销的欠料记录，不能撤销误扫。');
        Execution::require(empty($job['inputs']) && empty($record['pending_final_sn']) && empty($record['bound_final_sn'])
            && ! collect($job['materials'])->contains(fn ($item) => $item['installed'] > 0 || $item['invalid'] || ! empty($item['open_shortages']))
            && ! $unit->components()->where('tenant_id', $actor->tenant_id)->whereRelation('batchStep', 'step_number', $job['step'])
                ->where(fn ($q) => $q->whereNull('unbound_at')->orWhere('restores_lot_quota', false))->exists()
            && ! DB::table('execution_route_tasks')->where($key)->exists()
            && ! DB::table('execution_test_tasks')->where($key)->exists()
            && ! DB::table('execution_bad_part_cases')->where($key)->where('tenant_id', $actor->tenant_id)->whereNull('deleted_at')->exists(),
            '本工序已有装配、测试或作业记录，不能撤销误扫或转移工位。');

        // returnStation calls StationAssignments::returnUnused for the claim, signatures, inspections and photos,
        // then resets the pass, clock and crew together under the same order and unit locks.
        $this->production->returnStation($unit, $job['step'], $station->id, $actor, trim((string) $reason) ?: '工位误扫撤销', shiftSupport: true);

        return $this->result('misscan_cancelled', '已撤销误扫开工，请到正确工位重新扫码。', $unit, $job);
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
        if ($data['kind'] === 'inspection_ng_hold') {
            abort_unless(ProcessInspectionService::canTriggerNgHold($actor), 403, '仅质量员或系统管理员可执行过程检验 NG 冻结。');
        }
        $checker = ($data['kind'] === 'inspection_sign' && in_array($data['role'], ['mutual', 'supervisor'], true))
            || ($data['kind'] === 'inspection_record' && ($data['inspector_role'] ?? 'self') === 'ipqc')
            || ($data['kind'] === 'inspection_ng_hold' && ProcessInspectionService::canTriggerNgHold($actor));
        $heldPhoto = $job['mode'] === 'inspection_hold' && in_array($data['kind'],
            ['inspection_photo', 'inspection_invalidate_photo', 'inspection_issue_token', 'inspection_ng_hold'], true);
        Execution::require($this->mayChangeInspection($job, $checker, $heldPhoto), __('Scan the unit before changing or signing its inspection.'));
        $step = $job['step'];
        $cycle = $job['cycle'];
        if ($data['kind'] === 'inspection_ng_hold') {
            $id = $this->inspection->triggerNgHold($unit, $step, $cycle, $station->id, $actor, shiftSupport: true,
                reason: $data['reason'] ?? null, defectCodeId: $data['defect_code_id'] ?? null);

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
        $ngHold = request()->routeIs('mes-inline.ng-hold');
        if ($ngHold) {
            abort_unless(ProcessInspectionService::canTriggerNgHold($actor), 403, '仅质量员或系统管理员可执行过程检验 NG 冻结。');
        }
        $job = $this->work->forUnit($unit, $station, $actor, (int) $focus['step'], $session);
        abort_unless($job && $job['step'] === (int) $focus['step'] && $job['cycle'] === (int) $focus['cycle']
            && $job['release'] === (int) $focus['release'], 409, __('The unit or operation focus has changed.'));
        $checker = $checker || ($ngHold && ProcessInspectionService::canTriggerNgHold($actor));
        abort_unless($this->mayChangeInspection($job, $checker, $heldPhoto && $job['mode'] === 'inspection_hold'),
            403, __('Scan the unit before changing or signing its inspection.'));
    }

    private function canHoldIpqc(array $job): bool
    {
        return ($job['next']['can_ipqc'] ?? false) && ! empty($job['inspection']['gate']['ng_ipqc_items']);
    }

    private function mayChangeInspection(array $job, bool $checker, bool $heldPhoto): bool
    {
        if (in_array($job['mode'], ['store_semi_finished', 'stored'], true)) {
            return false;
        }

        return ($job['mine'] ?? false) || (($checker || $heldPhoto) && ($job['presented'] ?? false));
    }

    private function preparationResult(SerialUnit $unit, array $job, StationTerminal $terminal, string $session): array
    {
        $payload = ['terminal_id' => $terminal->id, 'session_hash' => $session, 'station_id' => $terminal->workstation_id,
            'unit_id' => $unit->id, 'serial' => $unit->serial_no, 'order_id' => $unit->work_order_id,
            'release_id' => $job['release'], 'preparation' => $job['preparation']['id'], 'expires_at' => now()->addSeconds(180)->timestamp];

        return $this->result('preparation_required', '本工单尚有贴码前工单准备待确认。', $unit, $job) + [
            'order_id' => $unit->work_order_id, 'release' => $job['release'], 'preparation' => $job['preparation'],
            'continuation_token' => Crypt::encryptString(Execution::json($payload)),
        ];
    }

    private function continuePreparation(Workstation $station, User $actor, array $data, StationTerminal $terminal, string $session): array
    {
        Execution::authorize($actor, Execution::OPERATE);
        try {
            $token = json_decode(Crypt::decryptString($data['continuation_token']), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $token = null;
        }
        $rescan = '续办凭证已过期或作业状态已变化，请重新扫描实物 SN。';
        Execution::require(($token['terminal_id'] ?? null) === $terminal->id && ($token['session_hash'] ?? null) === $session
            && ($token['station_id'] ?? null) === $station->id && ($token['order_id'] ?? null) === (int) $data['order_id']
            && ($token['release_id'] ?? null) === (int) $data['release'] && ($token['preparation'] ?? null) === $data['preparation']
            && ($token['expires_at'] ?? 0) > now()->timestamp, $rescan);
        $order = Execution::order($data['order_id'], $actor, lock: true, shiftSupport: true);
        $unit = Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id))
            ->find($token['unit_id']);
        Execution::require($unit && $order->line_id === $station->line_id && $unit->serial_no === $token['serial']
            && $token['expires_at'] > now()->timestamp, $rescan);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $label = $this->labels->record($card);
        $current = $this->work->pendingPreparation($card, $plan, $station, $actor);
        Execution::require($label && ! $label->confirmed_at && $card->release_id === $token['release_id']
            && ($current['id'] ?? null) === $data['preparation'], '工单准备或贴码已由他端办理，请重新扫描实物 SN。');
        Execution::require($current['station_allowed'], '请到以下工位办理工单准备：'.implode('、', $current['required_station_names']).'。');
        Execution::eligible($unit, $card);
        app(WorkOrderPreparation::class)->complete($order, $card->release_id, $current['id'], $station->id, $actor, shiftSupport: true);
        $job = $this->work->forUnit($unit, $station, $actor, session: $session);
        if (($job['mode'] ?? null) === 'preparation_required') {
            return $this->preparationResult($unit, $job, $terminal, $session);
        }
        if (($job['mode'] ?? null) !== 'confirm_label') {
            return $this->result('recorded', '工单准备已确认，请到有权贴码的工位重新扫描实物 SN。');
        }
        $step = Execution::unitStep($plan, $job['step']);
        if (StationTerminalWork::usesLaborClock($step) && DB::table('execution_time_segments')->where('user_id', $actor->id)
            ->whereNull('ended_at')->whereNull('superseded_at')->where('shift_ends_at', '>', now())->exists()) {
            return $this->result('recorded', '工单准备已确认，请先完成在制设备作业，再重新扫描实物 SN。');
        }
        if ($job['waiting'] !== null) {
            return $this->result('recorded', '工单准备已确认，'.$job['waiting'])
                + array_intersect_key($job, ['shortage_diagnosis' => true]);
        }
        $this->labels->confirm($unit, $station->id, $unit->serial_no, $actor, shiftSupport: true);

        return $this->startJob($unit, $card, $step, $job, $station, $actor, $session);
    }

    private function orderAction(Workstation $station, User $actor, array $data, StationTerminal $terminal, string $session): array
    {
        if ($data['kind'] === 'preparation' && isset($data['continuation_token'])) {
            return $this->continuePreparation($station, $actor, $data, $terminal, $session);
        }
        $order = Execution::lockForNoKeyUpdate($this->work->orders($station, $actor)->whereKey($data['order_id']))->firstOrFail();
        $desk = $this->work->desk($station, $actor, session: $session);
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

    private function material(SerialUnit $unit, array $job, Workstation $station, User $actor, string $code, float $quantity, string $session, ?int $substituteApprovalId = null): array
    {
        return app(LinesideWarehouseService::class)->transaction(fn () => $this->bindAndFinish(
            $unit, $job, $station, $actor, $code, $quantity, $session, $substituteApprovalId
        ));
    }

    private function bindAndFinish(SerialUnit $unit, array $job, Workstation $station, User $actor, string $code, float $quantity, string $session, ?int $substituteApprovalId): array
    {
        Execution::require($job['mine'], '请先扫描本台实物编号开始或接手作业。');
        if ($substituteApprovalId === null && $job['substitute_approvals']->isNotEmpty()) {
            $lot = MaterialLot::where('tenant_id', $actor->tenant_id)
                ->whereRaw("UPPER(REPLACE(lot_number, ' ', '')) = ?", [strtoupper(str_replace(' ', '', $code))])->first();
            if ($lot) {
                $revision = app(MaterialHandoffService::class)->revision($lot);
                $direct = collect(Execution::directBom(Execution::plan($job['release'])))->contains(fn ($line) => $line['step'] === $job['step']
                    && (int) $line['id'] === $lot->material_id
                    && $line['revision'] === $revision && Execution::requiresMaterialBinding($line));
                if (! $direct) {
                    $matches = $job['substitute_approvals']->where('actual_material_id', $lot->material_id)
                        ->whereStrict('actual_revision', $revision);
                    Execution::require($matches->count() <= 1, '该批次匹配多条替代批准，请在「按批录入数量」中选择替代批准编号。');
                    $substituteApprovalId = $matches->first()['id'] ?? null;
                }
            }
        }
        try {
            $this->trace->bindComponent($unit, $code, $actor, [
                'substitute_approval_id' => $substituteApprovalId,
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
        app(FinishedGoodsService::class)->storePackage($unit, $code, $actor,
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
        if ($job['end_mode'] === 'semi_finished') {
            $next = $this->work->forUnit($unit->fresh(), $station, $actor, $number, $session);
            if (($next['mode'] ?? null) === 'store_semi_finished') {
                return $this->result('pending', '半成品已完工，请扫描半成品仓库位码。', $unit, $next);
            }
            if (($next['mode'] ?? null) === 'fqc') {
                $this->present($station, Execution::card($unit), Execution::step(Execution::plan($job['release']), $number), $actor, $session);

                return $this->result('quality', '半成品已完工，请逐项确认终检。', $unit, $next);
            }
        }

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

    private function present(Workstation $station, object $card, array $step, User $actor, string $session): void
    {
        $key = ['workstation_id' => $station->id, 'card_id' => $card->id, 'step_no' => $step['number'],
            'cycle' => Execution::stepCycle($card, $step['number'])];
        $now = now()->format('Y-m-d H:i:s.u');
        DB::table('station_terminal_step_state')->insertOrIgnore([...$key, 'scanned_at' => $now]);
        DB::table('station_terminal_presentations')->upsert([[
            ...$key, 'session_hash' => $session, 'user_id' => $actor->id, 'scanned_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]], [...array_keys($key), 'session_hash'], ['user_id', 'scanned_at', 'updated_at']);
    }

    private function lastPresentation(Workstation $station, object $card, string $session, ?int $step = null, ?int $cycle = null): ?object
    {
        $where = ['workstation_id' => $station->id, 'card_id' => $card->id];
        if ($step !== null) {
            $where += ['step_no' => $step, 'cycle' => $cycle];
        }
        $fields = ['step_no', 'cycle', 'scanned_at'];

        return DB::table('station_terminal_presentations')->where($where)->where('session_hash', $session)->select($fields)
            ->unionAll(DB::table('station_terminal_step_state')->where($where)->where('presented_session', $session)->select($fields))
            ->latest('scanned_at')->first();
    }

    private function repeatsLastScan(Workstation $station, object $card, array $data, string $session): ?array
    {
        if (isset($data['selected_release']) && (int) $data['selected_release'] !== (int) $card->release_id) {
            return null;
        }

        // The previous operation can still be scanned twice after work has moved off this station.
        $previous = $this->lastPresentation($station, $card, $session, $data['selected_step'] ?? null, $data['selected_cycle'] ?? null);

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
        $previousScan = $this->lastPresentation($station, $card, $session, $step, $cycle)?->scanned_at;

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

    private function lockUnit(int $id, Workstation $station, User $actor, ?int $storageStep = null, ?int $finishStep = null, bool $lockOrder = false): SerialUnit
    {
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)
            ->whereIn('work_order_id', $this->work->orders($station, $actor)->select('id'))->find($id);
        Execution::require($unit !== null, '扫描的设备不属于本工位可执行的工单。');
        $card = $storageStep !== null ? DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first() : null;
        $plan = $card ? Execution::plan($card->release_id) : null;
        if ($storageStep !== null && $unit->packed_at && $plan !== null
            && (RouteRequirements::packStep($plan)['number'] ?? null) === $storageStep) {
            Execution::order($unit->work_order_id, $actor, lock: true, shiftSupport: true);
            Execution::lockForNoKeyUpdate(Batch::whereKey($unit->batch_id))->first();

            return app(FinishedGoodsService::class)->lockPackage($unit, $actor)->find($id);
        }
        $lockOrder = $lockOrder || ($storageStep !== null && $card !== null && $card->completed_at !== null)
            || $this->production->shouldLockOrderForFinish($unit, $finishStep);
        Execution::order($unit->work_order_id, $actor, lock: $lockOrder, shiftSupport: true);
        if ($lockOrder && $unit->batch_id !== null) {
            Execution::lockForNoKeyUpdate(Batch::whereKey($unit->batch_id))->first();
        }

        return Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id))->findOrFail($id);
    }

    private function result(string $status, string $message, ?SerialUnit $unit = null, ?array $job = null): array
    {
        return ['status' => $status, 'message' => $message, 'unit' => $unit?->id]
            + ($job ? ['focus' => array_intersect_key($job, array_flip(['step', 'cycle', 'release']))] : []);
    }
}
