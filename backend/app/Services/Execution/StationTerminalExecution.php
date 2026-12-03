<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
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
    ) {}

    public function scan(Workstation $station, User $actor, array $data): array
    {
        $scan = $data['code'];
        $found = Execution::lookup($scan, $actor);
        if (! $found || ! $found->workOrder?->execution_release_id) {
            Execution::require(isset($data['unit'], $data['step'], $data['cycle']), '未找到匹配的设备。请扫描本工位实物编号。');
            $unit = $this->lockUnit($data['unit'], $station, $actor);
            $job = $this->requireStep($unit, $station, $actor, $data);
            Execution::require(in_array($job['next']['kind'] ?? null, ['material', 'store'], true),
                '未找到匹配的设备，当前也没有等待批次或库位扫描的作业。');
            if ($job['next']['kind'] === 'store') {
                return $this->store($unit, $job, $station, $actor, $scan);
            }

            return $this->material($unit, $job, $station, $actor, $scan, 1);
        }
        $desk = $this->work->desk($station, $actor);
        if (($desk['job']['mine'] ?? false) && $desk['job']['unit'] !== $found->id) {
            Execution::require(($desk['job']['next']['kind'] ?? null) === 'material' && $found->material_id !== null,
                '当前工位人员已有在制设备，请扫描当前设备实物编号。');
            $target = $this->lockUnit($desk['job']['unit'], $station, $actor);
            $job = $this->requireStep($target, $station, $actor, $desk['job']);

            return $this->material($target, $job, $station, $actor, $scan, 1);
        }
        $unit = $this->lockUnit($found->id, $station, $actor);
        $physical = app(UnitSerialisation::class)->normalize($scan);
        Execution::require($physical === ($unit->serial_no ?? $unit->psn), '请扫描本台实物标签上的编号。');
        $card = Execution::card($unit);
        $previousScan = DB::table('station_terminal_step_state')->where('workstation_id', $station->id)
            ->where('card_id', $card->id)->max('scanned_at');
        if ($previousScan && Carbon::parse($previousScan)->addMilliseconds(self::SCAN_REPEAT_MS)->gt(now())) {
            return $this->result('duplicate', '已识别同一扫码，作业状态保持。', $unit);
        }
        $current = $this->work->forUnit($unit, $station, $actor);
        Execution::require($current !== null, '该设备当前没有可在本工位办理的作业。');
        if (isset($current['choices'])) {
            $selection = collect($current['choices'])->first(fn (array $choice) => (int) ($data['selected_step'] ?? 0) === $choice['step']
                && (int) ($data['selected_cycle'] ?? 0) === $choice['cycle']);
            if (! $selection) {
                return $this->result('choose', '此设备在本工位有多个可执行工序，请选择本次要办理的工序。', $unit)
                    + ['choices' => $current['choices']];
            }
            $current = $this->work->forUnit($unit, $station, $actor, $selection['step']);
        }
        Execution::require($current['waiting'] === null, $current['waiting'] ?? '');
        $step = Execution::step(Execution::plan($card->release_id), $current['step']);
        if ($current['mode'] === 'fqc') {
            $this->saveState($station, $card, $step, ['presented_by' => $actor->id]);

            return $this->result('quality', '设备已核对，请逐项确认成品检验。', $unit);
        }
        if ($current['mode'] === 'confirm_label') {
            $this->labels->confirm($unit, $station->id, $scan, $actor);
        }
        if (! $current['mine']) {
            if (($current['next']['kind'] ?? null) === 'sign') {
                $this->saveState($station, $card, $step, ['presented_by' => $actor->id]);

                return $this->result('signer', '设备已核对，请核对并签认当前责任项。', $unit);
            }
            $this->production->startTerminal($unit, $step['number'], $station->id, $actor);
            $this->saveState($station, $card, $step, ['finish_requested_by' => null, 'presented_by' => $actor->id]);

            return $this->result('started', $current['mode'] === 'confirm_label' ? '实物 SN 已确认，工序已开工。' : '已登记本台工序开工。', $unit);
        }

        $this->saveState($station, $card, $step, ['finish_requested_by' => $actor->id, 'presented_by' => $actor->id]);

        return $this->completeIfReady($unit, $station, $actor, $step['number'])
            ?? $this->result('pending', '已登记完工回扫。请完成下方作业要求。', $unit);
    }

    public function action(Workstation $station, User $actor, Request $request, array $data): array
    {
        if (in_array($data['kind'], ['preparation', 'issue_label', 'launch_process'], true)) {
            return $this->orderAction($station, $actor, $data);
        }
        $unit = $this->lockUnit($data['unit'], $station, $actor);
        $job = $this->requireStep($unit, $station, $actor, $data);
        $card = Execution::card($unit);
        $step = Execution::step(Execution::plan($card->release_id), $job['step']);
        if (in_array($data['kind'], ['fqc_prepare', 'fqc'], true)) {
            Execution::require($job['mode'] === 'fqc', '该设备当前不能在本工位签放行。');
            Execution::require(StationTerminalWork::stepState($station, $card, $step)->value('presented_by') === $actor->id,
                '请先扫描本台实物编号，核对成品检验对象。');
            $signature = $this->quality->finishSignature($request, 'fqc', $unit,
                ['checks' => $data['checks'], 'station_id' => $station->id], $actor, $data['kind'] === 'fqc_prepare');

            return $signature === null
                ? $this->result('quality_signed', '成品检验已签放行。', $unit)
                : $this->result('quality_challenge', '', $unit) + ['signature' => $signature];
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
                return $this->material($unit, $job, $station, $actor, $data['code'], (float) $data['quantity']);
            case 'store':
                return $this->store($unit, $job, $station, $actor, $data['code']);
            case 'manual':
                $this->production->recordStationActions($unit, $job['step'], $station->id, $data['checks'], $data['records'] ?? [], $actor);
                break;
            case 'legacy_manual':
                $this->legacyManual($data, $job, $station, $card, $step);
                break;
            case 'legacy_feeders':
                $this->legacyFeeders($data, $job, $station, $card, $step);
                break;
            case 'stock_feeders':
                $this->production->installPreassembly($unit, $job['step'], $station->id, $data['stock_feeders'], $actor);
                break;
            case 'timed':
                $this->production->start($unit, $job['step'], $station->id, $actor, 'scan');
                break;
            case 'sign':
                Execution::require($job['presented'], '请先在本工位回扫对应的设备。');
                app(RouteRequirements::class)->record($unit, $job['step'], 'signer', $next['key'], $station->id, null, null, $actor);
                break;
            case 'ipqc':
                $this->quality->ipqc($unit, $job['step'], $data['passed'], false, $data['reason'], $actor, $station->id);
                break;
            case 'test_open':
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
                $report = collect($next['test']['reports'] ?? [])->firstWhere('id', $data['report']);
                Execution::require($report && $report->status === 'review' && $report->task_id === $next['test']['task'],
                    '报告与当前设备或测试任务不符。');
                $this->tests->review($report->id, $data['reason'], $actor);
                break;
            case 'continue':
                Execution::require($job['finish_requested'], '请先回扫本台实物编号确认完工。');
                break;
        }

        return $this->completeIfReady($unit, $station, $actor, $job['step'])
            ?? $this->result('recorded', '作业记录已保存。', $unit);
    }

    private function orderAction(Workstation $station, User $actor, array $data): array
    {
        $order = $this->work->orders($station, $actor)->whereKey($data['order_id'])->lockForUpdate()->firstOrFail();
        $desk = $this->work->desk($station, $actor);
        $job = $desk['job'];
        Execution::require($job && $job['order_id'] === $order->id && $job['mode'] === $data['kind'] && ! $job['waiting'],
            '当前工位应执行的作业已变化，请按最新提示操作。');
        if ($job['mode'] === 'preparation') {
            $plan = Execution::plan($order->execution_release_id);
            $preparation = collect(app(WorkOrderPreparation::class)->forTraveler($order->execution_release_id, $plan))->firstWhere('current', true);
            app(WorkOrderPreparation::class)->complete($order, $order->execution_release_id, $preparation['id'], $station->id, $actor);

            return $this->result('recorded', '工单准备已确认。');
        }
        $issue = $job['mode'] === 'issue_label';
        $unit = $this->production->launch($order, $issue ? '' : ($data['code'] ?? ''), $actor, $station->id,
            $issue ? ($data['code'] ?? null) : null, $issue ? $data['operation'] : null);

        return $this->result('issued', $issue ? 'SN 已登记。打印并粘贴标签后回扫实物。' : '过程码已登记。扫码开始本工序。', $unit);
    }

    private function material(SerialUnit $unit, array $job, Workstation $station, User $actor, string $code, float $quantity): array
    {
        Execution::require($job['mine'], '请先扫描本台实物编号开始或接手作业。');
        try {
            $this->trace->bindComponent($unit, $code, $actor, [
                'workstation_id' => $station->id, 'step_number' => $job['step'], 'quantity' => $quantity,
            ]);
        } catch (BindingException $exception) {
            Execution::require(false, $exception->getMessage());
        }

        return $this->completeIfReady($unit, $station, $actor, $job['step'])
            ?? $this->result('material_saved', '物料已绑定到当前设备和工序。', $unit);
    }

    private function store(SerialUnit $unit, array $job, Workstation $station, User $actor, string $code): array
    {
        Execution::require($job['mine'] && $job['finish_requested'], '请先回扫本台实物编号确认包装完工。');
        $inputs = $job['inputs'];
        app(FinishedGoodsService::class)->store($unit, $code, $actor,
            $inputs['checks'] ?? [], $inputs['records'] ?? [], $inputs['feeders'] ?? [], $station->id);

        return $this->result('completed', '包装完工并已登记成品入库。', $unit);
    }

    private function completeIfReady(SerialUnit $unit, Workstation $station, User $actor, int $number): ?array
    {
        $job = $this->work->forUnit($unit->fresh(), $station, $actor, $number);
        if (! ($job['finish_requested'] ?? false) || ($job['next']['kind'] ?? null) !== 'finish') {
            return null;
        }
        $inputs = $job['inputs'];
        $this->production->finish($unit, $number, $station->id, $inputs['checks'] ?? [], $actor,
            $inputs['feeders'] ?? [], $inputs['records'] ?? []);
        StationTerminalWork::stepState($station, Execution::card($unit), ['number' => $number])
            ->update(['finish_requested_by' => null]);

        return $this->result('completed', '本台工序已完工。', $unit);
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

    private function requireStep(SerialUnit $unit, Workstation $station, User $actor, array $data): array
    {
        $job = $this->work->forUnit($unit, $station, $actor, (int) $data['step']);
        Execution::require($job && $job['step'] === (int) $data['step'] && $job['cycle'] === (int) $data['cycle'],
            '当前设备或工序批次已变化，请重新扫描本台实物。');

        return $job;
    }

    private function lockUnit(int $id, Workstation $station, User $actor): SerialUnit
    {
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)
            ->whereIn('work_order_id', $this->work->orders($station, $actor)->select('id'))->find($id);
        Execution::require($unit !== null, '扫描的设备不属于本工位可执行的工单。');
        Execution::order($unit->work_order_id, $actor);

        return SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($id);
    }

    private function result(string $status, string $message, ?SerialUnit $unit = null): array
    {
        return ['status' => $status, 'message' => $message, 'unit' => $unit?->id];
    }
}
