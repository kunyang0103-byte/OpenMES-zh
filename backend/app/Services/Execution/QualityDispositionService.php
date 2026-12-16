<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Testing\TestReportPolicy;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QualityDispositionService
{
    public const ACTION = 'authorize-retest';

    public static function blocksReportIntake(object $card, array $step): bool
    {
        return ! empty($step['quality_disposition']) && self::failedReport($card, $step) !== null;
    }

    public static function assertReportIntakeAllowed(object $card, array $step): void
    {
        Execution::require(! self::blocksReportIntake($card, $step), '本轮测试已判不合格，请由质量人员办理锁定的复测处置。');
    }

    public static function assertManualReworkAllowed(object $card, array $plan): void
    {
        foreach (Execution::unitSteps($plan) as $step) {
            Execution::require(! TestReportPolicy::configured($step) || ! self::reportNeedsReview($card, $step), '报告结论待质量复核，请先完成复核。');
            Execution::require(! self::blocksReportIntake($card, $step), '请按本台锁定的工艺要求签字办理复测。');
        }
    }

    public static function linkFailure(object $card, array $step, int $reportId): void
    {
        $hold = self::testHold($card, $step)->value('id');
        DB::table('execution_test_reports')->where('id', $reportId)->update(['failure_hold_id' => $hold]);
    }

    public static function offers(object $card, array $plan, User $actor): array
    {
        return array_values(array_filter(array_map(fn ($step) => self::offer($card, $plan, $step, $actor), Execution::unitSteps($plan))));
    }

    private static function offer(object $card, array $plan, array $step, User $actor): ?array
    {
        if (empty($step['quality_disposition']) || ! ($failure = self::failedReport($card, $step))) {
            return null;
        }
        $pendingReview = self::reworkNeedsReview($card, $plan, $step['quality_disposition']['target_step']);
        $canSign = ! $pendingReview && ! Execution::openRework($card)
            && Execution::can($actor, Execution::QUALITY) && $actor->isUserAccount() && ! $actor->force_password_change
            && Execution::readyStep($card, $plan, $step['number']) !== null
            && self::canSignAt(WorkOrder::findOrFail($card->work_order_id), $step, $failure, $actor);

        return [...$step['quality_disposition'], 'test_step' => $step['number'], 'report_id' => $failure->id,
            'run_key' => $failure->run_key, 'can_sign' => $canSign, 'pending_review' => $pendingReview];
    }

    private static function canSignAt(WorkOrder $order, array $step, object $failure, User $actor): bool
    {
        try {
            app(StationAssignments::class)->qualify($order, $step, (int) $failure->workstation_id, $actor, true, requireCraft: false);

            return true;
        } catch (ValidationException|ModelNotFoundException) {
            return false;
        }
    }

    /** The caller holds the work-order and serial locks for both preparing and consuming the signature. */
    public function finishSignature(Request $request, SerialUnit $unit, array $data, User $actor, bool $prepare, ?string $maxReworkOverrideReason = null): ?array
    {
        Execution::authorize($actor, Execution::QUALITY);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $step = Execution::unitStep($plan, (int) $data['number']);
        $rule = $step['quality_disposition'] ?? null;
        $failure = $rule ? self::failedReport($card, $step) : null;
        Execution::require($failure && (int) $failure->id === (int) $data['report_id'], '可按锁定工艺处置的不合格报告已变动。');
        Execution::require(! self::reworkNeedsReview($card, $plan, $rule['target_step']), '本次返工涉及报告结论待质量复核，请先完成复核。');
        Execution::require(! Execution::openRework($card) && ! $card->fqc_at && ! $unit->packed_at
            && Execution::readyStep($card, $plan, $step['number']) !== null
            && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '本台状态已变动，请重新核对。');
        $target = Execution::unitStep($plan, $rule['target_step']);
        if ($rule['mode'] === QualityDispositionRule::REWORK) {
            Execution::require(DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $target['number']])
                ->whereNotNull('finished_at')->whereNull('invalidated_at')->exists(), '指定返工工序尚无有效的本台完工记录。');
        }
        app(StationAssignments::class)->qualify($unit->workOrder, $step, (int) $failure->workstation_id, $actor, true, requireCraft: false);
        $hold = self::testHold($card, $step)->where('id', $failure->failure_hold_id)->lockForUpdate()->firstOrFail();
        $subject = ['action' => self::ACTION, 'serial_unit_id' => $unit->id, 'card_id' => $card->id,
            'cycle' => (int) $failure->cycle, 'hold_id' => $hold->id,
            'subject_type' => 'test_report', 'subject_id' => $failure->id];
        $payload = ['release' => $card->release_id, 'failure' => $failure->sha256, 'step' => $step['number'],
            'current_cycle' => Execution::stepCycle($card, $step['number']), 'station' => $failure->workstation_id, 'rule' => $rule, 'reason' => $data['reason']];
        if (filled($maxReworkOverrideReason)) {
            $payload['max_rework_override_reason'] = $maxReworkOverrideReason;
        }
        $quality = app(UnitQualityService::class);
        $signature = app(UnitQualitySignature::class);
        if ($prepare) {
            $quality->reworkLimit($card, $actor, $maxReworkOverrideReason);

            return $signature->prepare($request, $actor, $subject, $payload);
        }
        $id = $signature->record($request, $actor, $subject, $payload);
        if ($id !== null) {
            $quality->openRework($unit, $target['number'], $step['number'], $data['reason'], $actor, [
                'mode' => $rule['mode'], 'report_id' => $failure->id, 'signature_id' => $id,
            ], maxReworkOverrideReason: $maxReworkOverrideReason);
            Execution::event($unit, $actor, 'test_retest_authorized', ['report_id' => $failure->id, 'run_id' => $failure->run_key,
                'sha256' => $failure->sha256, 'cycle' => $subject['cycle'], 'signature_id' => $id,
                'step' => $step['number'], 'target_step' => $target['number'], 'mode' => $rule['mode'], 'reason' => $data['reason']],
                (int) $failure->workstation_id);
        }

        return null;
    }

    private static function failedReport(object $card, array $step): ?object
    {
        $holdId = self::testHold($card, $step)->value('id');
        if ($holdId === null) {
            return null;
        }
        $report = self::reports($card, $step)->join('execution_tests as x', 'x.history_id', '=', 'r.history_id')
            ->whereColumn('x.card_id', 't.card_id')->whereColumn('x.step_no', 't.step_no')->whereColumn('x.cycle', 't.cycle')
            ->whereColumn('x.evidence_sha256', 'r.sha256')->whereIn('x.verdict', ['fail', 'rework'])
            ->where('r.failure_hold_id', $holdId)->where('r.status', 'recorded')->whereNull('r.reviewed_at')
            ->whereNotExists(fn ($query) => $query->from('execution_reworks as w')->whereColumn('w.failed_report_id', 'r.id'))
            ->orderByDesc('x.id')->first(['r.id', 'r.workstation_id', 'r.run_key', 'r.sha256', 'r.comparison', 'r.failure_hold_id', 't.cycle']);
        $comparison = $report ? json_decode($report->comparison ?? 'null', true) : null;

        return ($comparison['issues'] ?? null) === [] && in_array($comparison['reported_verdict'] ?? null, ['fail', 'rework'], true)
            ? $report : null;
    }

    private static function reportNeedsReview(object $card, array $step): bool
    {
        return self::reports($card, $step)->where('t.cycle', Execution::stepCycle($card, $step['number']))->where('r.status', 'review')->exists();
    }

    private static function reworkNeedsReview(object $card, array $plan, int $target): bool
    {
        $impacted = Execution::downstreamNumbers($plan, $target);

        return collect(Execution::unitSteps($plan))->contains(fn ($step) => in_array($step['number'], $impacted, true)
            && TestReportPolicy::configured($step) && self::reportNeedsReview($card, $step));
    }

    private static function reports(object $card, array $step): Builder
    {
        return DB::table('execution_test_reports as r')->join('execution_test_tasks as t', 't.id', '=', 'r.task_id')
            ->where(['t.card_id' => $card->id, 't.step_no' => $step['number']]);
    }

    private static function testHold(object $card, array $step): Builder
    {
        return Execution::holds($card)->where(['card_id' => $card->id, 'kind' => 'test', 'step_no' => $step['number']]);
    }
}
