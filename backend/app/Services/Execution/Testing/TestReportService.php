<?php

namespace App\Services\Execution\Testing;

use App\Models\SerialUnit;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\QualityDispositionService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationActionSequence;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationQualifications;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Traceability\TestLog\TestLogImporter;
use App\Services\Traceability\TestLog\TestRun;
use App\Support\UnitSerialisation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TestReportService
{
    public function __construct(
        private readonly DeviceTestReport $decoder,
        private readonly TestLogImporter $importer,
        private readonly UnitSerialisation $identifiers,
    ) {}

    public function open(string $sn, int $unitId, int $number, int $station, User $actor): object
    {
        Execution::authorize($actor, Execution::DEVICE);

        return DB::transaction(function () use ($sn, $unitId, $number, $station, $actor) {
            $unit = Execution::unit($sn, $actor);
            Execution::require($unit->id === $unitId && $unit->serial_no !== null && $unit->serial_no === $this->identifiers->normalize($sn), '请回扫当前流转卡对应的出厂 SN。');
            [$card, $step] = $this->current($unit, $number, $station, $actor);
            if (! empty($step['quality_disposition'])) {
                QualityDispositionService::assertReportIntakeAllowed($card, $step);
            }
            Execution::require($number === $step['number'], '测试任务与当前工序不符。');
            $key = ['card_id' => $card->id, 'step_no' => $number, 'cycle' => Execution::stepCycle($card, $number), 'active_slot' => 1];
            $existing = DB::table('execution_test_tasks')->where($key)->first();
            if ($existing) {
                Execution::require($existing->tester_id === $actor->id, '本次测试任务已由另一位测试员领取。');

                return $existing;
            }
            $id = (string) Str::uuid();
            DB::table('execution_test_tasks')->insert([...$key, 'id' => $id, 'workstation_id' => $station,
                'tester_id' => $actor->id, 'opened_at' => $this->nowStamp()]);
            Execution::event($unit, $actor, 'test_task_opened', ['task_id' => $id, 'step' => $number, 'cycle' => $key['cycle']], $station);

            return DB::table('execution_test_tasks')->where('id', $id)->first();
        });
    }

    public function start(string $taskId, User $actor): void
    {
        Execution::authorize($actor, Execution::DEVICE);
        DB::transaction(function () use ($taskId, $actor) {
            [$task, $unit] = $this->ownedTask($taskId, $actor);
            if ($task->started_at !== null) {
                return;
            }
            DB::table('execution_test_tasks')->where('id', $taskId)
                ->update(['started_at' => $this->nowStamp(), 'started_by' => $actor->id]);
            Execution::event($unit, $actor, 'test_task_started_at_instrument', ['task_id' => $taskId,
                'step' => $task->step_no, 'cycle' => $task->cycle], $task->workstation_id);
        });
    }

    public function interrupt(string $taskId, string $reason, User $actor, ?string $raw = null, ?string $filename = null): void
    {
        Execution::authorize($actor, Execution::DEVICE);
        DB::transaction(function () use ($taskId, $reason, $actor, $raw, $filename) {
            [$task, $unit] = $this->ownedTask($taskId, $actor);
            Execution::require($task->started_at && ! DB::table('execution_test_reports')->where('task_id', $taskId)->exists(),
                '只有已开测且未收到本次判定的任务可登记中断。');
            $evidence = null;
            if ($raw !== null) {
                [$evidence] = $this->archive($raw, $filename ?? 'interrupted-test', $task->workstation_id, $actor,
                    null, $taskId, 'interruption', 'upload', $reason);
                DB::table('execution_test_reports')->where('id', $evidence->id)->update(['status' => 'interruption']);
            }
            $this->voidTask($task, $unit, $actor, 'test_task_interrupted', $reason, $evidence);
        });
    }

    /** StationAssignments calls this inside the transaction holding the order and unit locks. */
    public function cancelUnused(SerialUnit $unit, object $card, array $step, User $actor): void
    {
        $task = DB::table('execution_test_tasks')->where(['card_id' => $card->id, 'step_no' => $step['number'],
            'cycle' => Execution::stepCycle($card, $step['number']), 'active_slot' => 1])->lockForUpdate()->first();
        if (! $task) {
            return;
        }
        Execution::require($task->started_at === null && ! DB::table('execution_test_reports')->where('task_id', $task->id)->exists(),
            '本次仪器测试已开测，请先登记中断及凭据或办理判定。');
        $this->voidTask($task, $unit, $actor, 'unused_test_task_voided', '工位认领退回');
    }

    private function ownedTask(string $taskId, User $actor): array
    {
        $task = $this->tasks($actor)->where('t.id', $taskId)->first(['t.*', 'u.serial_no']);
        abort_unless($task, 404);
        $unit = Execution::unit($task->serial_no, $actor);
        $active = $this->tasks($actor)->where('t.id', $taskId)->first(['t.*']);
        Execution::require($active && $active->tester_id === $actor->id, '请由本次任务的测试员操作。');
        $this->assertTask($active, $unit, $active->workstation_id, $actor);

        return [$active, $unit];
    }

    private function voidTask(object $task, SerialUnit $unit, User $actor, string $event, string $reason, ?object $evidence = null): void
    {
        DB::table('execution_test_tasks')->where('id', $task->id)->update(['active_slot' => null,
            'voided_at' => $this->nowStamp(), 'voided_by' => $actor->id, 'void_reason' => $reason,
            'void_evidence_id' => $evidence?->id]);
        Execution::event($unit, $actor, $event, ['task_id' => $task->id, 'step' => $task->step_no,
            'cycle' => $task->cycle, 'reason' => $reason, 'sha256' => $evidence?->sha256], $task->workstation_id);
    }

    public function usesReports(SerialUnit $unit, ?TestRun $run): bool
    {
        if (! $unit->workOrder?->execution_release_id) {
            return false;
        }
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $steps = collect(Execution::readySteps($card, $plan));
        if (Execution::hasGraph($plan) && $run?->station) {
            $station = Workstation::where('code', $run->station)->where('line_id', $unit->workOrder->line_id)->value('id');
            $assignments = app(StationAssignments::class);
            $steps = $steps->filter(fn (array $step) => $assignments->actual($card, $step) === $station);
        }

        return $steps->contains(fn (array $step) => TestReportPolicy::configured($step))
            || ($run?->runId !== null && $this->reportsForUnit($unit)->where('r.run_key', $run->runId)->exists());
    }

    /** Resolve instrument-supplied codes only inside the token's organization. */
    public function deviceStation(?string $code, ?string $taskHint, User $actor): Workstation
    {
        Execution::authorize($actor, Execution::DEVICE);
        $task = $taskHint ? $this->tasks($actor)->where('t.id', $taskHint)->first(['t.*', 'tc.release_id']) : null;
        $byTask = $task?->workstation_id;
        $stations = Workstation::where('is_active', true)->whereHas('line', fn ($line) => $line->where('tenant_id', $actor->tenant_id));
        $station = $code !== null ? $stations->where('code', $code)->first() : $stations->find($byTask ?? $actor->workstation_id);
        Execution::require($station && (! $byTask || $station->id === (int) $byTask), '设备工位与任务不符，或未提供可识别的报告工位。');
        Execution::require($this->qualifiedForReport($actor, $station, $task), '操作人缺少该工位有效授权或关键岗位资质确认。');

        return $station;
    }

    public function ingest(string $raw, string $filename, Workstation $station, User $actor, string $intake): array
    {
        Execution::authorize($actor, Execution::DEVICE);
        abort_unless($station->is_active && $station->line?->tenant_id === $actor->tenant_id, 404);
        [$run, $hint] = $this->decoder->decode($raw);
        $key = DeviceTestReport::hasRunKey($run) ? $run->runId : null;
        $task = $key !== null ? $this->automaticTask($hint, $run, $station->id, $actor) : null;
        Execution::require($this->qualifiedForReport($actor, $station, $task), '操作人缺少该工位有效授权或关键岗位资质确认。');
        $reason = match (true) {
            ! $run => '报告格式暂无法识别，需核对原文件。',
            $key === null => '报告缺少可识别的唯一运行号。',
            default => '等待核对报告对应的测试任务。',
        };
        [$report, $new] = $this->archive($raw, $filename, $station->id, $actor, $key, $hint, 'device', $intake, $reason);
        if (! $run || $key === null || $report->status !== 'pending') {
            return [$report, $new];
        }

        try {
            if ($task) {
                $report = DB::transaction(fn () => $this->attach($task, $report->id, $run, $actor, $station->id));
            }
        } catch (ValidationException $e) {
            DB::table('execution_test_reports')->where('id', $report->id)->where('status', 'pending')->update(['reason' => $e->getMessage()]);
            $report = DB::table('execution_test_reports')->where('id', $report->id)->first();
        }

        return [$report, $new];
    }

    public function matchRun(string $taskId, string $runKey, User $actor): object
    {
        Execution::authorize($actor, Execution::DEVICE);
        $task = $this->tasks($actor)->where('t.id', $taskId)->first(['t.*', 'u.serial_no']);
        abort_unless($task, 404);
        Execution::require($task->tester_id === $actor->id, '请由本次任务的测试员核对仪器屏幕和原件。');
        $report = $this->stationReports($task->workstation_id, $actor)->where('run_key', $runKey)->firstOrFail();
        Execution::require($report->source === 'device' && ($report->task_hint === null || $report->task_hint === $taskId), '报告任务号不符，或该记录来自人工录入。');
        [$run] = $this->decoder->decode($this->original($report));
        Execution::require(DeviceTestReport::hasRunKey($run) && $run->runId === $runKey, '报告原文与核对的唯一运行号不符。');

        return DB::transaction(fn () => $this->attach($task, $report->id, $run, $actor, $task->workstation_id));
    }

    public function manual(string $taskId, array $data, string $raw, string $filename, User $actor): object
    {
        Execution::authorize($actor, Execution::DEVICE);
        $task = $this->tasks($actor)->where('t.id', $taskId)->first(['t.*', 'u.serial_no']);
        abort_unless($task, 404);
        Execution::require($task->tester_id === $actor->id, '请由本次任务的测试员如实填写实测记录。');

        return DB::transaction(function () use ($task, $data, $raw, $filename, $actor) {
            $unit = Execution::unit($task->serial_no, $actor);
            $step = $this->assertTask($task, $unit, $task->workstation_id, $actor);
            $policy = $step['test_report'];
            Execution::require($policy['mode'] === 'manual', '质量批准的工艺尚未允许在本站人工录入。');
            $items = $data['measurements'] ?? [];
            Execution::require(count($items) === count($policy['measurements']), '须逐项填写已批准的测项。');
            $measurements = [];
            foreach ($policy['measurements'] as $index => $spec) {
                $value = trim($items[$index] ?? '');
                Execution::require($value !== '', '请填写实测值：'.$spec['id']);
                Execution::require(($spec['min'] === null && $spec['max'] === null) || (is_numeric($value) && is_finite((float) $value)), '请填写有效的数值：'.$spec['id']);
                $measurements[] = ['id' => $spec['id'], 'value' => $value, 'unit' => $spec['unit']];
            }
            $manual = [
                'verdict' => $data['verdict'], 'ended_at' => CarbonImmutable::parse($data['ended_at'])->utc()->toIso8601String(),
                'reason' => $data['reason'], 'measurements' => $measurements,
            ];
            [$report] = $this->archive($raw, $filename, $task->workstation_id, $actor, $data['run_key'], $task->id, 'manual', 'manual', null, $manual);

            return $this->attach($task, $report->id, $this->manualRun($report), $actor, $task->workstation_id);
        });
    }

    public function review(int $reportId, string $note, User $actor): object
    {
        Execution::authorize($actor, Execution::QUALITY);
        $report = DB::table('execution_test_reports')->where('tenant_key', $actor->tenant_id ?? 0)->find($reportId);
        abort_unless($report?->task_id, 404);
        $task = $this->tasks($actor)->where('t.id', $report->task_id)->first(['t.*', 'u.serial_no']);
        abort_unless($task, 404);

        return DB::transaction(function () use ($task, $reportId, $note, $actor) {
            $unit = Execution::unit($task->serial_no, $actor);
            $report = $this->stationReports($task->workstation_id, $actor)->lockForUpdate()->find($reportId);
            abort_unless($report, 404);
            Execution::require($report->status === 'review' && $report->attached_by !== $actor->id, '该报告须由独立质量人员处置。');
            $this->assertTask($task, $unit, $task->workstation_id, $actor);
            $run = $report->source === 'manual' ? $this->manualRun($report) : $this->decoder->decode($this->original($report))[0];
            Execution::require((bool) $run, '无法读取已封存报告。');
            DB::table('execution_test_reports')->where('id', $report->id)->update([
                'reviewed_by' => $actor->id, 'reviewed_at' => $this->nowStamp(), 'review_note' => $note,
            ]);
            $report->review_note = $note;
            $result = $this->record($unit, $report, $run, $actor, TestRun::FAIL);
            Execution::event($unit, $actor, 'test_report_reviewed', ['report' => $report->id, 'run_id' => $report->run_key,
                'instrument_verdict' => $run->verdict, 'disposition' => TestRun::FAIL, 'reason' => $note], $task->workstation_id);

            return $result;
        });
    }

    private function archive(string $raw, string $filename, int $station, User $actor, ?string $key, ?string $hint, string $source, string $intake, ?string $reason, ?array $manual = null): array
    {
        Execution::require($raw !== '' && strlen($raw) <= 10 * 1024 * 1024, '原始报告须在 10 MB 以内且不能为空。');
        $sha = hash('sha256', $raw);
        $tenant = $actor->tenant_id ?? 0;
        $encoded = $manual !== null ? Execution::json($manual) : null;
        $written = DB::table('execution_test_reports')->insertOrIgnore([
            'tenant_key' => $tenant, 'workstation_id' => $station, 'run_key' => $key, 'task_hint' => $hint, 'source' => $source, 'intake' => $intake,
            'sha256' => $sha, 'filename' => mb_substr(preg_replace('/[[:cntrl:]]/', '', basename(str_replace('\\', '/', $filename))), 0, 200) ?: 'report',
            'original_base64' => base64_encode($raw), 'manual_record' => $encoded, 'status' => 'pending',
            'reason' => $reason, 'received_by' => $actor->id, 'received_at' => $this->nowStamp(),
        ]);
        $report = DB::table('execution_test_reports')->where(['tenant_key' => $tenant, 'sha256' => $sha])->first();
        Execution::require($report && $report->workstation_id === $station && $report->run_key === $key
            && $report->task_hint === $hint && $report->source === $source && $report->manual_record === $encoded,
            '运行号或原文件已登记，且本次来源、工位或内容与留档不符。');

        return [$report, $written === 1];
    }

    private function automaticTask(?string $hint, TestRun $run, int $station, User $actor): ?object
    {
        $query = $this->tasks($actor)->where('t.workstation_id', $station);
        if ($hint) {
            return $query->where('t.id', $hint)->first(['t.*', 'u.serial_no', 'tc.release_id']);
        }
        $sn = $this->identifiers->normalize($run->serialNo);
        if ($sn === null) {
            return null;
        }
        $tasks = $query->where('u.serial_no', $sn)->where('t.active_slot', 1)
            ->whereNotExists(fn ($pass) => $pass->from('execution_passes as p')
                ->whereColumn('p.card_id', 't.card_id')->whereColumn('p.step_no', 't.step_no')
                ->whereNotNull('p.finished_at')->whereNull('p.invalidated_at'))
            ->whereNotExists(fn ($voided) => $voided->from('execution_test_tasks as v')->whereColumn('v.card_id', 't.card_id')
                ->whereColumn('v.step_no', 't.step_no')->whereColumn('v.cycle', 't.cycle')->whereColumn('v.workstation_id', 't.workstation_id')
                ->whereNotNull('v.voided_at'))->get(['t.*', 'u.serial_no', 'tc.cycle as card_cycle', 'tc.operation_cycles', 'tc.release_id']);
        $tasks = $tasks->filter(fn (object $task) => $task->cycle === Execution::stepCycle(
            (object) ['cycle' => $task->card_cycle, 'operation_cycles' => $task->operation_cycles], $task->step_no,
        ));

        return $tasks->count() === 1 ? $tasks->first() : null;
    }

    private function attach(object $task, int $reportId, TestRun $run, User $actor, int $station): object
    {
        $unit = Execution::unit($task->serial_no, $actor);
        $report = $this->stationReports($station, $actor)->lockForUpdate()->find($reportId);
        abort_unless($report, 404);
        if ($report->task_id) {
            Execution::require($report->task_id === $task->id, '该报告已关联其他测试任务。');

            return $report;
        }
        $step = $this->assertTask($task, $unit, $station, $actor);
        $policy = $step['test_report'];
        Execution::require($policy['mode'] === $report->source, '该工艺锁定的报告来源与本记录不符。');
        $sn = $this->identifiers->normalize($run->serialNo);
        $psn = $this->identifiers->normalize($run->psn);
        $workstation = Workstation::findOrFail($station);
        Execution::require(($sn === null || $sn === $unit->serial_no) && ($psn === null || $psn === $unit->psn)
            && ($run->station === null || $run->station === $workstation->code), '报告原文的出厂 SN、过程码或工位与任务不符。');
        Execution::require($run->endedAt && $run->endedAt->gte(CarbonImmutable::parse($task->opened_at)->startOfSecond())
            && $run->endedAt->lte(now()->addMinutes(5)) && (! $run->startedAt || $run->startedAt->lte($run->endedAt)), '报告测试时间与本次任务不符或缺少结束时间。');
        $comparison = TestReportPolicy::assess($run, $policy);
        $review = $comparison['issues'] !== [];
        if ($review && ! empty($step['quality_disposition'])) {
            app(UnitQualityService::class)->closeConfiguredRetest(Execution::card($unit), $step['number']);
        }
        DB::table('execution_test_tasks')->where('id', $task->id)->whereNull('started_at')
            ->update(['started_at' => $this->nowStamp(), 'started_by' => $actor->id]);
        DB::table('execution_test_reports')->where('id', $report->id)->update([
            'task_id' => $task->id, 'attached_by' => $actor->id, 'attached_at' => $this->nowStamp(),
            'status' => $review ? 'review' : 'attached', 'reason' => $review ? implode(' ', $comparison['issues']) : null,
            'comparison' => Execution::json($comparison),
        ]);
        Execution::event($unit, $actor, 'test_report_attached', ['task_id' => $task->id, 'run_id' => $report->run_key,
            'sha256' => $report->sha256, 'status' => $review ? 'review' : 'linked'], $station);
        $report = DB::table('execution_test_reports')->find($report->id);

        return $review ? $report : $this->record($unit, $report, $run, $actor, $run->verdict);
    }

    private function record(SerialUnit $unit, object $report, TestRun $original, User $actor, string $effective): object
    {
        $station = Workstation::findOrFail($report->workstation_id);
        $run = new TestRun($unit->serial_no, $original->psn, $report->run_key, $original->verdict, $original->startedAt, $original->endedAt,
            $station->code, $original->line, $original->operator, $original->steps, $original->failedSteps, $original->extra, $original->verdictDeclared);
        $number = DB::table('execution_test_tasks')->where('id', $report->task_id)->value('step_no');
        $result = $this->importer->import($run, ['operator' => $actor, 'workstation' => $station, 'report_unit' => $unit,
            'operation_number' => $number,
            'source' => $report->source === 'manual' ? 'approved_manual_report' : 'device_report',
            'production_report' => ['id' => $report->id, 'source' => $report->source, 'sha256' => $report->sha256,
                'reason' => $report->review_note ?? $report->reason ?? (json_decode($report->manual_record ?? '{}', true)['reason'] ?? null),
                'reviewed' => $report->status === 'review', 'effective_verdict' => $effective]]);
        Execution::require((bool) $result['entry'], '该运行号已记录在本台测试历史。');
        DB::table('execution_test_reports')->where('id', $report->id)->update(['status' => 'recorded', 'history_id' => $result['entry']->id]);

        return DB::table('execution_test_reports')->find($report->id);
    }

    private function manualRun(object $report): TestRun
    {
        $data = json_decode($report->manual_record, true, 512, JSON_THROW_ON_ERROR);

        return new TestRun('', null, $report->run_key, $data['verdict'], null, CarbonImmutable::parse($data['ended_at']),
            null, null, null, [['id' => 'manual', 'name' => '获准人工记录', 'verdict' => null, 'duration_ms' => null, 'measurements' => $data['measurements']]]);
    }

    private function assertTask(object $task, SerialUnit $unit, int $station, User $actor): array
    {
        Execution::require(DB::table('execution_test_tasks')->where('id', $task->id)->where('active_slot', 1)->exists(),
            '该测试任务已作废，原始报告保留待核。');
        [$card, $step] = $this->current($unit, $task->step_no, $station, $actor);
        Execution::require($task->card_id === $card->id && $task->cycle === Execution::stepCycle($card, $step['number']) && $task->step_no === $step['number']
            && $task->workstation_id === $station, '报告只能关联本台本轮未放行的测试任务。');

        return $step;
    }

    private function current(SerialUnit $unit, int $number, int $station, User $actor): array
    {
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $step = Execution::readyStep($card, $plan, $number);
        Execution::require($step && $step['test'] && TestReportPolicy::configured($step), '该台当前没有已配置的测试任务。');
        $blocker = Execution::orderBlocker($unit->workOrder);
        Execution::require($blocker === null, $blocker ?? '');
        $rework = Execution::openRework($card);
        if ($rework) {
            Execution::require($rework->status === 'awaiting_retest' && Execution::allowsRetestStep($plan, $rework, $number), '请先完成本台的返工作业，再办理复测。');
            app(UnitProductionService::class)->assertAvailable($unit, $card, $plan, $step, $actor);
        }
        Execution::require(! $card->fqc_at && ! $unit->packed_at && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)
            && ($rework || (! Execution::holds($card)->where('kind', '!=', 'test')->exists() && empty($unit->extra_data['hold']))),
            '该台已放行或仍有其他质量冻结。');
        if (isset($step['stations'])) {
            app(StationAssignments::class)->at($unit, $card, $step, $actor, $station, true, requireCraft: false);
        } else {
            Execution::require($station === $step['station'], '任务与测试工位不符。');
            Execution::qualify($actor, $station, true, $step['capability_id'] ?? null);
        }
        app(StationActionSequence::class)->assertReady($unit, $card, $step, 'device_test');
        if ($step['timed'] && StationActionSequence::actions($step) === []) {
            Execution::require(StationActionSequence::pass($card, $step)->whereNotNull('started_at')->exists(), '请先登记本工位开工。');
        }

        return [$card, $step];
    }

    private function tasks(User $actor): Builder
    {
        return DB::table('execution_test_tasks as t')->join('execution_cards as tc', 'tc.id', '=', 't.card_id')
            ->join('serial_units as u', 'u.id', '=', 'tc.serial_unit_id')->where('u.tenant_id', $actor->tenant_id);
    }

    private function stationReports(int $station, User $actor): Builder
    {
        return DB::table('execution_test_reports')->where(['tenant_key' => $actor->tenant_id ?? 0, 'workstation_id' => $station]);
    }

    private function reportsForUnit(SerialUnit $unit): Builder
    {
        return DB::table('execution_test_reports as r')->join('execution_test_tasks as t', 't.id', '=', 'r.task_id')
            ->join('execution_cards as c', 'c.id', '=', 't.card_id')->where('c.serial_unit_id', $unit->id);
    }

    public static function requirementsMet(object $card, array $step): bool
    {
        $key = ['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number'])];
        $tests = DB::table('execution_tests')->where($key)->orderByDesc('tested_at')->orderByDesc('id');
        if (! TestReportPolicy::configured($step)) {
            return $tests->value('verdict') === TestRun::PASS;
        }
        if (DB::table('execution_test_reports as r')->join('execution_test_tasks as t', 't.id', '=', 'r.task_id')
            ->where(['t.card_id' => $card->id, 't.step_no' => $step['number'], 't.cycle' => $key['cycle'], 'r.status' => 'review'])->exists()) {
            return false;
        }
        $needed = $step['test_report']['min_reports'];
        $latest = $tests->limit($needed)->get(['verdict', 'source']);

        return $latest->count() === $needed && $latest->every(fn ($test) => $test->verdict === TestRun::PASS
            && in_array($test->source, [$step['test_report']['mode'], 'simulation'], true))
            && $latest->pluck('source')->unique()->count() === 1;
    }

    public function traveler(object $card, array $step, User $actor): ?array
    {
        if (! TestReportPolicy::configured($step)) {
            return null;
        }
        $station = isset($step['stations']) ? app(StationAssignments::class)->actual($card, $step) : $step['station'];
        $tasks = DB::table('execution_test_tasks')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number'])]);
        $task = (clone $tasks)->where('active_slot', 1)->first();
        $bench = $station ? StationQualifications::station($actor, $station) : null;
        $qualified = $bench && app(ShiftSupport::class)->permanent($actor, $bench->line_id)
            && StationQualifications::qualifiedForStep($actor, $bench, $step['capability_id'] ?? null, critical: true);
        $canTest = $qualified && Execution::can($actor, Execution::DEVICE);
        $canTest = $canTest && (empty($step['quality_disposition']) || ! QualityDispositionService::blocksReportIntake($card, $step));
        $canReview = $qualified && Execution::can($actor, Execution::QUALITY);
        $pendingQualified = ($canTest || $canReview) && $this->qualifiedForReport($actor, $bench, null);
        $query = DB::table('execution_test_reports as r')->leftJoin('users as a', 'a.id', '=', 'r.attached_by')
            ->where('r.tenant_key', $actor->tenant_id ?? 0)->where('r.workstation_id', $station)
            ->where(function ($query) use ($task, $canTest, $canReview) {
                if ($task) {
                    $query->orWhere('r.task_id', $task->id);
                }
                if ($canTest || $canReview) {
                    $query->orWhere(fn ($pending) => $pending->whereNull('r.task_id')->where('r.status', 'pending'));
                }
                if (! $task && ! $canTest && ! $canReview) {
                    $query->whereRaw('1 = 0');
                }
            });
        $rows = $query->orderByDesc('r.id')->limit(50)->get(['r.id', 'r.task_id', 'r.run_key', 'r.source', 'r.intake', 'r.status', 'r.filename',
            'r.reason', 'r.comparison', 'r.failure_hold_id', 'r.reviewed_at', 'r.attached_at', 'r.workstation_id', 'a.name as attached_by'])->map(function ($row) use ($actor, $task, $bench, $qualified, $pendingQualified) {
                $row->comparison = json_decode($row->comparison ?? 'null', true);
                $row->can_download_original = $this->canDownloadOriginal($actor, $bench, $row->task_id ? $task : null,
                    $row->task_id ? $qualified : $pendingQualified);

                return $row;
            });

        $ended = $tasks->whereNotNull('voided_at')->orderByDesc('voided_at')->limit(10)
            ->get(['id', 'voided_at', 'void_reason', 'void_evidence_id']);

        return ['station' => $station, 'task' => $task?->id, 'started' => $task?->started_at !== null, 'ended' => $ended,
            'can_interrupt' => $task?->started_at !== null && ! DB::table('execution_test_reports')->where('task_id', $task->id)->exists(),
            'mine' => $task?->tester_id === $actor->id,
            'can_test' => (bool) $canTest, 'can_review' => (bool) $canReview, 'reports' => $rows,
            'satisfied' => self::requirementsMet($card, $step)];
    }

    public function evidence(int $id, User $actor): object
    {
        abort_unless(Execution::can($actor, Execution::DEVICE) || Execution::can($actor, Execution::QUALITY)
            || Execution::can($actor, Execution::FINAL), 403);
        $report = DB::table('execution_test_reports')->where('tenant_key', $actor->tenant_id ?? 0)->find($id);
        abort_unless($report, 404);
        $task = null;
        if ($report->task_id) {
            $task = $this->tasks($actor)->where('t.id', $report->task_id)->first(['t.*', 'tc.work_order_id', 'tc.release_id']);
            abort_unless($task, 404);
            Execution::order($task->work_order_id, $actor, false);
        }
        $station = StationQualifications::station($actor, $report->workstation_id);
        abort_unless($this->canDownloadOriginal($actor, $station, $task), 403);

        return $report;
    }

    private function canDownloadOriginal(User $actor, ?Workstation $station, ?object $task, ?bool $qualified = null): bool
    {
        $device = Execution::can($actor, Execution::DEVICE);
        $quality = Execution::can($actor, Execution::QUALITY);
        $final = Execution::can($actor, Execution::FINAL);
        if (! $task) {
            return $station !== null && ($device || $quality) && ($qualified ?? $this->qualifiedForReport($actor, $station, null));
        }

        return $final || (($device || $quality) && ($task->tester_id === $actor->id
            || ($quality && $station !== null && ($qualified ?? $this->qualifiedForReport($actor, $station, $task)))));
    }

    private function qualifiedForReport(User $actor, Workstation $station, ?object $task): bool
    {
        return app(ShiftSupport::class)->permanent($actor, $station->line_id) && ($task
            ? StationQualifications::qualifiedForStep($actor, $station, $this->taskCapability($task), critical: true)
            : StationQualifications::canAccessStation($actor, $station, critical: true));
    }

    private function taskCapability(object $task): ?int
    {
        return Execution::unitStep(Execution::plan($task->release_id), $task->step_no)['capability_id'] ?? null;
    }

    public function original(object $report): string
    {
        $raw = base64_decode($report->original_base64, true);
        abort_unless($raw !== false && hash_equals($report->sha256, hash('sha256', $raw)), 500, '报告摘要核对失败。');

        return $raw;
    }

    private function nowStamp(): string
    {
        return now()->format('Y-m-d H:i:s.u');
    }
}
