<?php

namespace App\Services\Execution;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Models\Batch;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionDefectCode;
use App\Models\SerialUnit;
use App\Models\UnitStepHistory;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportPolicy;
use App\Services\Execution\Testing\TestReportService;
use App\Support\UnitSerialisation;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;

class UnitQualityService
{
    public const RECHECK_SCOPE_FULL = 'full_downstream';

    public const RECHECK_SCOPE_TARGETED = 'targeted';

    public function verifyBadPartRetest(SerialUnit $unit, ExecutionBadPartCase $case, ?int $testId, ?int $inspectionId, ?int $structuredHoldId = null, ?int $verifiedPassId = null): void
    {
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $rework = $case->rework_id ? DB::table('execution_reworks')->where('card_id', $card->id)->where('id', $case->rework_id)->firstOrFail() : null;
        Execution::require($card->id === $case->card_id && (! $rework || ($rework->status === 'closed' && $rework->closed_at
            && Carbon::parse($rework->closed_at)->gte($case->reinstalled_at))),
            '请在复装后完成关联返工单，再关闭坏件单。');

        $allowedStep = fn (int $number) => $rework ? $rework->test_step === $number
            : ($case->step_no === null || $case->step_no === $number || in_array($number, Execution::downstreamNumbers($plan, $case->step_no), true));
        $linkedKind = $rework?->inspection_hold_id ? DB::table('execution_holds')
            ->where(['id' => $rework->inspection_hold_id, 'card_id' => $card->id, 'step_no' => $rework->test_step])
            ->whereNotNull('cleared_at')->whereNull('disposition_type')->value('kind') : null;
        if ($verifiedPassId !== null) {
            Execution::require(! $rework?->inspection_hold_id || $linkedKind === 'ipqc', '过程检验返工须选择已签字的复检放行记录。');
            $pass = DB::table('execution_passes')->where(['id' => $verifiedPassId, 'card_id' => $card->id])
                ->whereNull('invalidated_at')->whereNotNull('finished_at')->firstOrFail();
            Execution::require($case->reinstalled_at && Carbon::parse($pass->finished_at)->gte($case->reinstalled_at)
                && $allowedStep($pass->step_no), '请选择复装后本工序或后续复验工序的有效完工记录。');
            $actions = StationActionSequence::actions(Execution::unitStep($plan, $pass->step_no));
            if (ProcessInspectionService::sheets($actions) !== []) {
                $gate = app(ProcessInspectionService::class)->evaluateGate($card, $pass->step_no, $pass->cycle, $actions);
                Execution::require($gate['ready'], $gate['summary']);
            }

            return;
        }

        if ($structuredHoldId !== null) {
            // Structured inspection release signs off the entire sheet, including its photos and signatures.
            $hold = DB::table('execution_holds')->where([
                'id' => $structuredHoldId, 'card_id' => $card->id, 'kind' => 'process_inspection',
            ])->whereNotNull('cleared_at')->whereNull('disposition_type')->firstOrFail();
            Execution::require(($rework->inspection_hold_id ?? null) === $hold->id && $rework->test_step === $hold->step_no
                && ! Execution::unitStep($plan, $hold->step_no)['test']
                && $hold->inspection_cycle !== null && Execution::stepCycle($card, $hold->step_no) > $hold->inspection_cycle
                && Carbon::parse($hold->cleared_at)->gte($case->reinstalled_at),
                '请选择本次复装及返工周期对应的已签字复检放行记录。');

            return;
        }

        if ($testId !== null) {
            $tests = DB::table('execution_tests')->where('card_id', $card->id);
            $test = (clone $tests)->where('id', $testId)->firstOrFail();
            $step = Execution::unitStep($plan, $test->step_no);
            $latest = $tests->where('step_no', $test->step_no)->where('cycle', Execution::stepCycle($card, $test->step_no))
                ->orderByDesc('tested_at')->orderByDesc('id')->value('id');
            Execution::require($step['test'] && $allowedStep($test->step_no) && $latest === $test->id && $test->id > $case->retest_after_id
                && Carbon::parse($test->tested_at, 'UTC')->gte($case->reinstalled_at) && TestReportService::requirementsMet($card, $step),
                '请选择复装后本工序当前周期最近一次通过的测试记录。');

            return;
        }

        $number = $rework?->test_step ?? $case->step_no;
        Execution::require($number !== null, '请选择有对应工序的复验记录。');
        Execution::require(! $rework || (($linkedKind === 'ipqc' || empty($rework->inspection_hold_id)) && ! Execution::unitStep($plan, $number)['test']),
            '请选择本次返工要求的设备复测或已签字的复检放行记录。');
        $inspections = DB::table('execution_ipqc')->where('card_id', $card->id)->where('step_no', $number)
            ->where('cycle', Execution::stepCycle($card, $number));
        $inspection = $inspections->latest('id')->first();
        Execution::require($inspection && $inspection->id === $inspectionId && $inspection->id > $case->reinspection_after_id
            && $inspection->passed && Carbon::parse($inspection->created_at)->gte($case->reinstalled_at),
            '请选择复装后本工序当前周期最近一次通过的巡检记录。');
    }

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

    public function lockBatchUnits(SerialUnit $unit, User $actor): SerialUnit
    {
        $batchId = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->value('batch_id') ?? $unit->batch_id;
        $orderIds = [$unit->work_order_id];
        $unitIds = [$unit->id];
        if ($batchId !== null) {
            $cards = DB::table('execution_cards')->where('batch_id', $batchId)->get(['work_order_id', 'serial_unit_id']);
            $orderIds = [...$orderIds, ...$cards->pluck('work_order_id')->all()];
            $unitIds = [...$unitIds, ...$cards->pluck('serial_unit_id')->all()];
        }
        $orderIds = array_values(array_unique(array_filter($orderIds)));
        $unitIds = array_values(array_unique(array_filter($unitIds)));
        if ($orderIds !== []) {
            Execution::lockForNoKeyUpdate(
                WorkOrder::where('tenant_id', $actor->tenant_id)->whereIn('id', $orderIds)->orderBy('id')
            )->get(['id']);
        }
        $locked = Execution::lockForNoKeyUpdate(
            SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('id', $unitIds)->orderBy('id')
        )->get()->keyBy('id');
        abort_unless($locked->has($unit->id), 404);

        return $locked->get($unit->id);
    }

    public function ipqc(SerialUnit $unit, int $number, bool $passed, bool $batchScope, string $notes, User $actor, ?int $station = null, bool $shiftSupport = false, ?int $defectCodeId = null): void
    {
        DB::transaction(fn () => $this->recordIpqc($unit, $number, $passed, $batchScope, $notes, $actor, $station, $shiftSupport, $defectCodeId), attempts: 3);
    }

    private function recordIpqc(SerialUnit $unit, int $number, bool $passed, bool $batchScope, string $notes, User $actor, ?int $station, bool $shiftSupport, ?int $defectCodeId): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        $card = Execution::card($unit);
        if ($batchScope && ! $passed) {
            // Serialise batch orders and units in ascending ID order before testing for an existing batch hold.
            $unit = $this->lockBatchUnits($unit, $actor);
        }
        $plan = Execution::plan($card->release_id);
        app(UnitLabelService::class)->assertConfirmed($card, $plan);
        $step = Execution::unitStep($plan, $number);
        $work = Execution::openRework($card);
        Execution::assertReworkTargetFinished($card, $work, $number);
        if ($passed && $work?->inspection_hold_id && in_array($work->status, ['open', 'claimed'], true)) {
            Execution::require(! Execution::holds($card)->where(['id' => $work->inspection_hold_id,
                'card_id' => $card->id, 'step_no' => $number, 'kind' => 'ipqc'])->exists(), '返工尚未完成修复，暂不可录入合格复检。');
        }
        $defect = $passed ? null : self::defectCode($actor, $defectCodeId);
        $station = app(StationAssignments::class)->at($unit, $card, $step, $actor, $station, true, $shiftSupport,
            requireCraft: false, requireCertifications: false);
        Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '终态整机不能登记新的现场巡检。');
        $completed = DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $number])
            ->whereNull('invalidated_at')->whereNotNull('finished_at')->value('cycle');
        Execution::require($completed !== null || Execution::readyStep($card, $plan, $number) !== null, '整机还未到达该工序。');
        $cycle = $completed ?? Execution::stepCycle($card, $number);
        DB::table('execution_ipqc')->insert(['card_id' => $card->id, 'step_no' => $number, 'cycle' => $cycle, 'passed' => $passed,
            'observations' => $notes, 'inspector_id' => $actor->id, 'created_at' => now()]);
        if (! $passed) {
            if (! $batchScope) {
                $this->supersedeRetest($card, $actor);
            }
            $this->hold($card, $number, $batchScope, 'ipqc', $notes, $actor, $cycle, $defect?->id);
        }
        Execution::event($unit, $actor, 'ipqc', ['step' => $number, 'pass' => $passed, 'scope' => $batchScope ? 'batch' : 'unit', 'notes' => $notes, 'defect_code_id' => $defect?->id], $station);
    }

    private function hold(object $card, int $step, bool $batchScope, string $kind, string $reason, User $actor, ?int $cycle = null, ?int $defectCodeId = null): void
    {
        $key = ['batch_id' => $card->batch_id, 'card_id' => $batchScope ? null : $card->id, 'kind' => $kind, 'step_no' => $step];
        if (! DB::table('execution_holds')->where($key)->whereNull('cleared_at')->exists()) {
            DB::table('execution_holds')->insert([...$key, 'inspection_cycle' => $cycle, 'defect_code_id' => $defectCodeId, 'reason' => $reason, 'raised_by' => $actor->id, 'created_at' => now()]);
        }
        $this->applyHold($card, $batchScope, $actor);
    }

    public static function defectCode(User $actor, ?int $id): ?ExecutionDefectCode
    {
        if ($id === null) {
            return null;
        }
        $code = ExecutionDefectCode::where('tenant_id', $actor->tenant_id)->where('is_active', true)->find($id);
        Execution::require($code !== null, '请选择本组织启用的缺陷代码。');

        return $code;
    }

    public function holdProcessInspection(SerialUnit $unit, object $card, int $step, int $cycle, array $failures, int $station, User $actor, ?string $reason = null, ?int $defectCodeId = null): int
    {
        abort_unless($actor->tenant_id === $unit->tenant_id && $card->serial_unit_id === $unit->id
            && $card->work_order_id === $unit->work_order_id, 404);
        $defect = self::defectCode($actor, $defectCodeId);
        $text = ($reason !== null && trim($reason) !== '') ? trim($reason) : __('Process inspection failed.');
        $this->supersedeRetest($card, $actor);
        $id = DB::table('execution_holds')->insertGetId([
            'batch_id' => $card->batch_id, 'card_id' => $card->id, 'kind' => ProcessInspectionService::HOLD_KIND, 'step_no' => $step,
            'inspection_cycle' => $cycle, 'inspection_failures' => Execution::json($failures),
            'defect_code_id' => $defect?->id, 'reason' => $text, 'raised_by' => $actor->id, 'created_at' => now(),
        ]);
        $this->applyHold($card, false, $actor);
        Execution::event($unit, $actor, 'process_inspection_hold', ['hold_id' => $id, 'step' => $step, 'cycle' => $cycle,
            'failed_items' => $failures, 'defect_code_id' => $defect?->id, 'reason' => $text], $station);

        return $id;
    }

    private function supersedeRetest(object $card, User $actor): void
    {
        $updated = DB::table('execution_reworks')->where(['card_id' => $card->id, 'status' => 'awaiting_retest'])
            ->whereNull('closed_at')->update(['status' => 'superseded', 'closed_at' => now(), 'updated_at' => now()]);
        if ($updated) {
            Execution::holds($card)->where(['card_id' => $card->id, 'kind' => 'fqc'])
                ->update(['cleared_by' => $actor->id, 'cleared_at' => now(), 'clear_reason' => '复检出现新的不合格项，转入新冻结处置。']);
        }
    }

    private function applyHold(object $card, bool $batchScope, User $actor): void
    {
        $cards = DB::table('execution_cards')->where('batch_id', $card->batch_id)->when(! $batchScope, fn ($q) => $q->where('id', $card->id));
        if ($batchScope) {
            $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->whereIn('id', (clone $cards)->select('work_order_id'));
            Execution::lockForNoKeyUpdate($orders->orderBy('id'))->get(['id']);
            $units = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('id', (clone $cards)->select('serial_unit_id'));
            Execution::lockForNoKeyUpdate($units->orderBy('id'))->get(['id']);
        }
        app(ProductionTimeService::class)->interruptCards(clone $cards, $actor);
        StationAssignments::releaseTerminalWork((clone $cards)->pluck('id')->all());
        (clone $cards)->update(['fqc_at' => null, 'fqc_by' => null, 'fqc_results' => null, 'updated_at' => now()]);
        SerialUnit::whereIn('id', (clone $cards)->select('serial_unit_id'))->whereNotIn('status', SerialUnit::TERMINAL_STATUSES)
            ->update(['status' => SerialUnit::STATUS_BLOCKED]);
    }

    public function finishSignature(Request $request, string $action, SerialUnit $unit, array $data, User $actor, bool $prepare, bool $shiftSupport = false): ?array
    {
        abort_unless(in_array($action, UnitQualitySignature::ACTIONS, true) && $actor->isUserAccount() && ! $actor->force_password_change, 403);
        Execution::authorize($actor, $action === 'fqc' ? Execution::FINAL : Execution::QUALITY);
        $card = Execution::card($unit);
        $holds = DB::table('execution_holds')->where('batch_id', $card->batch_id)
            ->where(fn ($query) => $query->whereNull('card_id')->orWhere('card_id', $card->id));
        $hold = null;
        if ($action === 'fqc') {
            $plan = Execution::plan($card->release_id);
            $this->assertFinalRoute($card, $plan);
            if ($prepare) {
                app(UnitShortageService::class)->assertNoOpenShortages($unit);
            }
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            $inspectionSteps = RouteRequirements::inspectionSteps($plan);
            Execution::order($unit->work_order_id, $actor, lock: false, shiftSupport: $shiftSupport);
            $station = isset($data['station_id']) ? (int) $data['station_id'] : null;
            if ($station !== null) {
                Execution::require(
                    Workstation::active()
                        ->where('line_id', $unit->workOrder->line_id)
                        ->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
                        ->whereKey($station)
                        ->exists(),
                    '工位未启用或不属于本工单产线。'
                );
            }
            $checks = array_values($data['checks']);
            sort($checks, SORT_STRING);
            $payload = ['checks' => $checks, 'release' => $card->release_id, 'latest_hold' => $holds->max('id'), 'station' => $station];
        } else {
            $hold = $holds->where('id', $data['hold_id'])->whereIn('kind', ['ipqc', ProcessInspectionService::HOLD_KIND])->lockForUpdate()->firstOrFail();
            $payload = ['reason' => $data['reason']];
            if (($data['disposition'] ?? null) === 'concession') {
                $payload = $this->concessionPayload($card, $hold, $actor, $data['reason'], $data['concession_ref']);
            } elseif (! $hold->cleared_at) {
                if ($hold->kind === ProcessInspectionService::HOLD_KIND) {
                    $payload += $this->processInspectionRelease($card, $hold);
                } elseif ($hold->card_id === null) {
                    $this->assertBatchHoldReleasable($hold);
                } else {
                    $plan = Execution::plan($card->release_id);
                    $step = Execution::unitStep($plan, $hold->step_no);
                    $work = Execution::openRework($card);
                    if ($this->requiresIpqcRecheck($step, $hold, $work)) {
                        $cycle = Execution::stepCycle($card, $hold->step_no);
                        $this->assertCascadeRechecked($card, $plan, $step, $work, $hold);
                        $last = DB::table('execution_ipqc')->where(['card_id' => $card->id, 'step_no' => $hold->step_no, 'cycle' => $cycle])->latest('id')->first();
                        Execution::require($this->ipqcRechecked($hold, $work, $last), '请先完成返工并取得本轮合格巡检记录。');
                        $payload += ['inspection_cycle' => $cycle, 'ipqc_id' => $last->id];
                    }
                }
            }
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
            if (($payload['disposition'] ?? null) === 'concession') {
                $this->releaseConcession($unit, $card, $hold, $payload, $actor, $signatureId);
            } else {
                $this->clearInspectionHold($unit, $card, $hold, $payload, $actor, $signatureId);
            }
        } else {
            Execution::require(! $card->fqc_at, '本台已完成 FQC 放行。');
            $this->signFinal($unit, $card, $plan, $inspectionSteps, $data['checks'], $actor, $signatureId, $station);
        }

        return null;
    }

    /** Read-only projection keyed by hold ID. Cards and open reworks are keyed by card ID. */
    public function holdGuidance(Collection $holds, User $actor, Collection $cards, Collection $reworks, Collection $failedReports): Collection
    {
        $plans = DB::table('execution_releases')->whereIn('work_order_id', $holds->pluck('order_id')->unique())
            ->whereIn('id', $cards->pluck('release_id')->unique())->pluck('plan', 'id')
            ->map(fn ($plan) => json_decode($plan, true, flags: JSON_THROW_ON_ERROR));
        $steps = $plans->map(fn ($plan) => array_column(Execution::unitSteps($plan), null, 'number'));
        $stationIds = $steps->flatten(1)->flatMap(fn ($step) => $step['stations'] ?? [$step['station'] ?? null])->filter()->unique();
        $stations = Workstation::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', $stationIds)
            ->get(['id', 'code', 'name'])->map(fn ($station) => $station->only('id', 'code', 'name'))->keyBy('id');
        $routes = $steps->map(fn ($route) => collect($route)->map(fn ($step) => [
            'number' => (int) $step['number'], 'name' => (string) ($step['name'] ?? ''), 'test' => (bool) ($step['test'] ?? false),
            'is_packing' => (bool) ($step['traveler']['pack_to_stock'] ?? false),
            'failure_routing' => $step['failure_routing'] ?? null, 'quality_disposition' => $step['quality_disposition'] ?? null,
            'stations' => collect($step['stations'] ?? [$step['station'] ?? null])->map(fn ($id) => $stations->get($id))
                ->filter()->values()->all(),
        ])->all());

        $edges = $plans->map(fn ($plan) => Execution::routeEdges($plan));
        $ids = $cards->keys();
        $passes = DB::table('execution_passes')->whereIn('card_id', $ids)->whereNull('invalidated_at')->whereNotNull('finished_at')
            ->get(['card_id', 'step_no', 'cycle'])->groupBy('card_id');
        $claims = DB::table('execution_station_claims')->whereIn('card_id', $ids)
            ->where(fn ($q) => $q->whereNull('released_at')->orWhereNotNull('finished_at'))
            ->get(['card_id', 'step_no', 'cycle', 'workstation_id'])->keyBy(self::cycleKey(...));
        $ipqc = $this->latestIpqc($ids, $holds->where('kind', 'ipqc')->pluck('step_no'));
        $gates = $this->holdInspectionGates($holds, $actor, $cards, $steps);
        $batches = $cards->groupBy('batch_id');
        $guidance = [];
        foreach ($holds as $hold) {
            $card = $cards->get($hold->card_id);
            $work = $reworks->get($hold->card_id);
            $batch = $hold->card_id === null;
            $affected = $batch ? $batches->get($hold->batch_id, collect()) : collect([$card])->filter();
            $active = $affected->whereNotIn('unit_status', SerialUnit::TERMINAL_STATUSES);
            $release = ($card ?? $active->first() ?? $affected->first())?->release_id;
            $route = $routes->get($release, []);
            $number = (int) $hold->step_no;
            $step = $steps[$release][$number] ?? null;
            $target = $work?->target_step ?? $number;
            $activeStep = $steps[$release][$target] ?? null;
            $choices = $route[$target]['stations'] ?? [];
            $finished = $passes->get($hold->card_id, collect())->keyBy('step_no');
            $claimed = null;
            if ($card && $choices !== []) {
                // StationAssignments::actual uses the finished pass cycle for a retained bench assignment.
                $claimCycle = $finished->get($target)?->cycle ?? Execution::stepCycle($card, $target);
                $claimed = isset($activeStep['stations'])
                    ? $claims->get("$card->id:$target:$claimCycle")?->workstation_id
                    : app(StationAssignments::class)->actual($card, $activeStep);
                if (! $stations->has($claimed)) {
                    $claimed = null;
                }
            }

            $cleared = $hold->cleared_at !== null;
            $process = $hold->kind === ProcessInspectionService::HOLD_KIND;
            $recheck = $hold->kind === 'ipqc' && ! $batch && $this->requiresIpqcRecheck($step ?? [], $hold, $work);
            $cycle = $card ? Execution::stepCycle($card, $number) : 0;
            $key = "$hold->card_id:$number:$cycle";
            $gate = $gates[$key] ?? null;
            $cascadeReady = $step && ! array_diff($this->effectiveRequiredRecheckSteps($plans[$release], $step, $work, $hold), $finished->keys()->all());
            $openInBatch = $batch && $affected->contains(fn ($row) => $reworks->has($row->id));
            $batchBlocker = $batch && $hold->kind === 'ipqc'
                ? $this->batchHoldBlocker($hold, $active, $openInBatch, $passes, $ipqc, $plans) : null;
            $canClear = ! $cleared && match (true) {
                $process => $card && $this->processReworkReady($hold, $work, $cycle) && ($gate['ready'] ?? false) && $cascadeReady,
                $hold->kind !== 'ipqc' => false,
                $batch => $batchBlocker === null,
                $recheck => $this->ipqcRechecked($hold, $work, $ipqc->get($key)) && $cascadeReady,
                default => true,
            };
            $allowConcession = ! $cleared && ! $work && (int) $hold->raised_by !== $actor->id
                && ($process || $hold->kind === 'ipqc') && $affected->isNotEmpty()
                && (! $batch || $this->batchHoldBlocker($hold, $active, $openInBatch, $passes, $ipqc, $plans, true) === null)
                && $affected->pluck('release_id')->unique()->every(fn ($id) => $this->stepAllowsConcession($steps[$id][$number] ?? null))
                && (! $process || ($gate['ng_ipqc_items'] ?? null) === []);
            $stage = match (true) {
                $cleared => 'cleared',
                $canClear => 'ready_to_clear',
                $work !== null => match ($work->status) {
                    'open' => 'claim_rework',
                    'claimed' => 'repair_rework',
                    'awaiting_retest' => 'awaiting_reinspection',
                    default => 'other',
                },
                $hold->kind === 'test' && $failedReports->has($hold->id) => 'authorize_retest',
                ! $batch && in_array($hold->kind, [ProcessInspectionService::HOLD_KIND, 'ipqc', 'test'], true) => 'open_rework',
                default => 'other',
            };
            $guidance[$hold->id] = [
                'step_name' => $step['name'] ?? null, 'route_edges' => $edges->get($release, []),
                'failure_routing' => $step['failure_routing'] ?? null, 'quality_disposition' => $step['quality_disposition'] ?? null,
                'route_steps' => array_map(fn ($s) => [...$s, 'completed' => $finished->has($s['number'])], array_values($route)),
                'station_choices' => $choices, 'claimed_station_id' => $claimed,
                'allow_concession' => $allowConcession, 'can_standard_clear' => $canClear,
                'can_clear' => $canClear, 'stage' => $stage,
                'can_open_rework' => $stage === 'open_rework' || ($canClear && ! $work && ! $batch && $hold->kind === 'ipqc'),
                'reinspection_ready' => ($process || $recheck) && $canClear, 'guidance_stage' => $stage,
                'guidance_text' => $this->guidanceText($stage, $hold, $claimed ? [$stations[$claimed]] : $choices, $batchBlocker,
                    $work, array_keys($route)),
            ];
        }

        return collect($guidance);
    }

    private function guidanceText(string $stage, object $hold, array $stations, ?string $batchBlocker, ?object $work, array $route): string
    {
        $routeBack = $work && $work->target_step !== $work->test_step;
        $station = $stations ? implode('、', array_map(fn ($s) => $s['code'].' '.$s['name'], $stations)) : '对应工位';
        $where = $routeBack ? "从{$station}开始，按工艺顺序" : "在{$station}";

        $message = match ($stage) {
            'cleared' => '此冻结已解除。',
            'ready_to_clear' => '请由质量人员核对记录并签字解除冻结。',
            'open_rework' => '请确认返工工序和复检工序，填写原因并开启返工。',
            'claim_rework' => "请在{$station}扫描整机条码，签收返工单。",
            'repair_rework' => '请由签收人完成返工并登记维修和换件情况。',
            'awaiting_reinspection' => match ($hold->kind) {
                ProcessInspectionService::HOLD_KIND => "请{$where}完成复检，合格后由质量人员解除冻结，无需点击授权复测。",
                'ipqc' => "请{$where}完成本轮巡检，合格后由质量人员解除冻结。",
                default => "请{$where}完成复测。",
            },
            'authorize_retest' => '请由质量人员核对不合格报告并授权复测。',
            default => $batchBlocker ?? '请由质量人员核对冻结原因并按对应流程处理。',
        };
        if ($work && (int) $hold->step_no === (int) $work->test_step
            && in_array($stage, ['claim_rework', 'repair_rework', 'awaiting_reinspection'], true)
            && ($steps = Execution::reworkSteps($work))) {
            $message .= ' 定向返工（跳过未选工序）：'.implode(' → ', array_map(fn ($n) => "工序 {$n}", array_intersect($route, $steps)));
        }

        return $message;
    }

    private static function cycleKey(object $row): string
    {
        return $row->card_id.':'.$row->step_no.':'.$row->cycle;
    }

    /** Evaluate each current inspection cycle once, even when several earlier holds remain open. */
    private function holdInspectionGates(Collection $holds, User $actor, Collection $cards, Collection $steps): array
    {
        $pending = $holds->whereNull('cleared_at')->where('kind', ProcessInspectionService::HOLD_KIND)
            ->filter(fn ($hold) => $cards->has($hold->card_id))->unique(fn ($hold) => $hold->card_id.':'.$hold->step_no);
        if ($pending->isEmpty()) {
            return [];
        }

        $ids = $pending->pluck('card_id')->unique();
        $numbers = $pending->pluck('step_no')->unique();
        $rows = fn ($table) => DB::table($table)->where('tenant_id', $actor->tenant_id)
            ->whereIn('card_id', $ids)->whereIn('step_no', $numbers);
        // Keep computeDigest's ordering within each sheet and include invalidated signatures to detect stale sign-offs.
        $results = $rows(ProcessInspectionService::RESULTS)->whereNull('invalidated_at')->orderBy('item_id')->orderBy('inspector_role')
            ->get(['card_id', 'step_no', 'cycle', 'action_id', 'item_id', 'inspector_role', 'numeric_value', 'numeric_value_scaled',
                'text_value', 'note', 'verdict', 'recorded_by'])->groupBy(self::cycleKey(...));
        $evidence = $rows(ProcessInspectionService::EVIDENCE)->whereNull('invalidated_at')->orderBy('item_id')->orderBy('sha256')
            ->get(['card_id', 'step_no', 'cycle', 'action_id', 'item_id', 'disk', 'path', 'size_bytes', 'sha256'])->groupBy(self::cycleKey(...));
        $signatures = $rows(ProcessInspectionService::SIGNATURES)->latest('id')
            ->get(['card_id', 'step_no', 'cycle', 'action_id', 'role_type', 'payload_digest', 'invalidated_at'])->groupBy(self::cycleKey(...));
        $concessions = DB::table('execution_holds')->whereIn('card_id', $ids)->whereIn('step_no', $numbers)
            ->where(['kind' => ProcessInspectionService::HOLD_KIND, 'disposition_type' => 'concession'])->whereNotNull('cleared_at')
            ->orderBy('id')->get(['*', 'inspection_cycle as cycle'])->keyBy(self::cycleKey(...));
        $approvals = DB::table('execution_signatures')->whereIn('card_id', $ids)->where('action', 'clear-hold')
            ->whereIn('hold_id', $concessions->pluck('id'))->get(['card_id', 'hold_id', 'user_id', 'payload_digest'])->groupBy('hold_id');

        $inspection = app(ProcessInspectionService::class);
        $gates = [];
        foreach ($pending as $hold) {
            $card = $cards[$hold->card_id];
            $cycle = Execution::stepCycle($card, $hold->step_no);
            $key = "$card->id:$hold->step_no:$cycle";
            $step = $steps[$card->release_id][$hold->step_no] ?? [];
            $sheets = ProcessInspectionService::sheets(StationActionSequence::actions($step));
            $concession = $concessions->get($key);
            $digests = $issues = [];
            $photos = $evidence->get($key, collect());
            foreach ($sheets as $sheet) {
                $id = $sheet['id'];
                $values = $results->get($key, collect())->whereStrict('action_id', $id);
                $images = $photos->whereStrict('action_id', $id);
                $signed = $signatures->get($key, collect())->whereStrict('action_id', $id);
                $digest = $inspection->digestFromRows($values, $images);
                if ($concession) {
                    $digests[$id] = $inspection->digestFromRows($values, $images, selfOnly: true);
                }
                foreach ($inspection->sheetChecks($sheet, $values, $images->pluck('item_id')->flip()->all(), $signed, $digest) as $field => $items) {
                    $issues[$field] = [...($issues[$field] ?? []), ...$items];
                }
            }
            if ($concession && isset($issues['ng_items'])) {
                $digest = $inspection->concessionDigest($concession, $cycle, $digests);
                if ($approvals->get($concession->id, collect())->contains(fn ($approval) => $approval->card_id === $card->id
                    && $approval->user_id === $concession->concession_approved_by && hash_equals($approval->payload_digest, $digest))) {
                    $conceded = json_decode($concession->inspection_failures, true, flags: JSON_THROW_ON_ERROR);
                    $issues['ng_items'] = array_filter($issues['ng_items'], fn ($item) => ! in_array($item, $conceded, true));
                }
            }
            $gates[$key] = [
                'ng_ipqc_items' => $issues['ng_ipqc_items'] ?? [],
                'ready' => $sheets !== [] && ! array_filter($issues)
                    && $photos->whereInStrict('action_id', array_column($sheets, 'id'))->every($this->validInspectionPhoto(...)),
            ];
        }

        return $gates;
    }

    /** Match ProcessInspectionService's evidence check before advertising a ready inspection. */
    private function validInspectionPhoto(object $photo): bool
    {
        if ($photo->disk !== 'local') {
            return false;
        }
        try {
            $file = Storage::disk('local')->readStream($photo->path);
        } catch (FilesystemException) {
            return false;
        }
        if (! is_resource($file)) {
            return false;
        }
        try {
            $hash = hash_init('sha256');

            return hash_update_stream($hash, $file) === (int) $photo->size_bytes
                && hash_equals($photo->sha256, hash_final($hash)) && rewind($file);
        } finally {
            fclose($file);
        }
    }

    private function requiresIpqcRecheck(array $step, object $hold, ?object $work): bool
    {
        return in_array($step['failure_routing']['mode'] ?? null, [QualityDispositionRule::DIRECT_RECHECK, QualityDispositionRule::ROUTE_BACK], true)
            || $work?->inspection_hold_id === $hold->id;
    }

    private function ipqcRechecked(object $hold, ?object $work, ?object $last): bool
    {
        return $work?->inspection_hold_id === $hold->id && $work->status === 'awaiting_retest' && $last?->passed;
    }

    private function stepAllowsConcession(?array $step): bool
    {
        return (bool) ($step['failure_routing']['allow_concession'] ?? false);
    }

    private function concessionPayload(object $card, object $hold, User $actor, string $reason, string $reference): array
    {
        Execution::require(filled($reference) && mb_strlen($reference) <= 200, '请填写让步接收批准单号。');
        Execution::require((int) $hold->raised_by !== $actor->id, '让步接收必须由独立的质量人员批准。');
        $cards = DB::table('execution_cards')->where('batch_id', $card->batch_id)
            ->when($hold->card_id, fn ($q) => $q->where('id', $hold->card_id))->pluck('release_id')->unique();
        foreach ($cards as $releaseId) {
            $step = Execution::unitStep(Execution::plan($releaseId), $hold->step_no);
            Execution::require($this->stepAllowsConcession($step), '当前工艺不允许对此工序让步接收。');
        }
        $payload = ['reason' => $reason, 'disposition' => 'concession', 'concession_ref' => $reference,
            'inspection_cycle' => (int) ($hold->inspection_cycle ?? Execution::stepCycle($card, $hold->step_no))];
        if ($hold->card_id === null) {
            $this->assertBatchHoldReleasable($hold, true);
        } else {
            $lockedCard = Execution::lockForNoKeyUpdate(DB::table('execution_cards')->where('id', $card->id))->first();
            Execution::require($payload['inspection_cycle'] === Execution::stepCycle($lockedCard, $hold->step_no)
                && ! Execution::openRework($lockedCard), '返工已开始或检验周期已变化，不能让步放行原检验。');
        }
        if ($hold->kind === ProcessInspectionService::HOLD_KIND) {
            $step = Execution::unitStep(Execution::plan($card->release_id), $hold->step_no);
            $inspection = app(ProcessInspectionService::class);
            $actions = StationActionSequence::actions($step);
            $gate = $inspection->evaluateGate($card, $hold->step_no, $payload['inspection_cycle'], $actions);
            Execution::require($gate['missing_items'] === [], '请先填写全部必填自检值，再办理让步接收。');
            Execution::require($gate['ng_ipqc_items'] === [], 'IPQC 验证不合格，须复检合格后方可放行。');
            Execution::require($gate['missing_photos'] === [] && $gate['invalid_evidence'] === [], '请先补齐并核验过程检验照片。');
            $payload['inspection_digests'] = $inspection->sheetDigests($card, $hold->step_no, $payload['inspection_cycle'], $actions, selfOnly: true);
        }

        return $payload;
    }

    private function releaseConcession(SerialUnit $unit, object $card, object $hold, array $payload, User $actor, string $signatureId): void
    {
        DB::table('execution_holds')->where('id', $hold->id)->update([
            'disposition_type' => 'concession', 'concession_ref' => $payload['concession_ref'], 'concession_approved_by' => $actor->id,
            'inspection_cycle' => $payload['inspection_cycle'], 'cleared_by' => $actor->id, 'cleared_at' => now(), 'clear_reason' => $payload['reason'],
        ]);
        $cards = DB::table('execution_cards')->where('batch_id', $card->batch_id)->when($hold->card_id, fn ($q) => $q->where('id', $hold->card_id))->get();
        foreach ($cards as $affected) {
            $this->syncStatus($affected);
        }
        Execution::event($unit, $actor, 'concession_released', ['hold' => $hold->id, 'step' => $hold->step_no, 'signature_id' => $signatureId, ...$payload]);
    }

    public static function ipqcAccepted(object $card, int $step, int $cycle): bool
    {
        return IpqcRequirement::acceptedForCycle($card, $step, $cycle);
    }

    private function clearInspectionHold(SerialUnit $unit, object $card, object $hold, array $payload, User $actor, string $signatureId): void
    {
        $reason = $payload['reason'];
        if ($hold->kind === ProcessInspectionService::HOLD_KIND) {
            Execution::holds($card)->where(['card_id' => $card->id, 'step_no' => $hold->step_no, 'kind' => $hold->kind])
                ->update(['cleared_by' => $actor->id, 'cleared_at' => now(), 'clear_reason' => $reason]);
            DB::table('execution_reworks')->where('id', Execution::openRework($card)->id)
                ->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now(), 'inspection_release' => Execution::json([
                    'cycle' => $payload['inspection_cycle'], 'digests' => $payload['inspection_digests'], 'signature_id' => $signatureId,
                ])]);
            $this->syncStatus($card);
            Execution::event($unit, $actor, 'process_inspection_hold_cleared', ['hold' => $hold->id, 'signature_id' => $signatureId, ...$payload]);

            return;
        }
        if ($hold->card_id === null) {
            $cards = $this->assertBatchHoldReleasable($hold);
        } else {
            $cards = Execution::lockForNoKeyUpdate(DB::table('execution_cards')->where('id', $hold->card_id))->get();
        }
        DB::table('execution_holds')->where('id', $hold->id)->update(['cleared_by' => $actor->id, 'cleared_at' => now(), 'clear_reason' => $reason]);
        if (isset($payload['ipqc_id'])) {
            DB::table('execution_reworks')->where('id', Execution::openRework($card)->id)
                ->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
        }
        foreach ($cards as $affected) {
            $this->syncStatus($affected);
        }
        Execution::event($unit, $actor, 'ipqc_hold_cleared', ['hold' => $hold->id, 'reason' => $reason, 'signature_id' => $signatureId]);
    }

    private function latestIpqc(Collection $ids, Collection $steps): Collection
    {
        $latest = DB::table('execution_ipqc')->whereIn('card_id', $ids)->whereIn('step_no', $steps)
            ->groupBy('card_id', 'step_no', 'cycle')->selectRaw('MAX(id)');

        return DB::table('execution_ipqc')->whereIn('id', $latest)
            ->get(['id', 'card_id', 'step_no', 'cycle', 'passed', 'created_at'])->keyBy(self::cycleKey(...));
    }

    private function assertBatchHoldReleasable(object $hold, bool $concession = false): Collection
    {
        $activeCards = Execution::lockForNoKeyUpdate(DB::table('execution_cards as c')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.batch_id', $hold->batch_id)
            ->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)
            ->orderBy('c.id'))
            ->select('c.*')
            ->get();

        $hasOpenRework = DB::table('execution_reworks')->whereNull('closed_at')
            ->whereIn('card_id', DB::table('execution_cards')->where('batch_id', $hold->batch_id)->select('id'))->exists();
        $ids = $activeCards->pluck('id');
        $passes = DB::table('execution_passes')->whereIn('card_id', $ids)->whereNull('invalidated_at')->whereNotNull('finished_at')
            ->get(['card_id', 'step_no', 'cycle'])->groupBy('card_id');
        $ipqc = $this->latestIpqc($ids, collect([$hold->step_no]));
        $plans = DB::table('execution_releases')->whereIn('id', $activeCards->pluck('release_id')->unique())
            ->pluck('plan', 'id')->map(fn ($raw) => json_decode($raw, true, flags: JSON_THROW_ON_ERROR));
        $blocker = $this->batchHoldBlocker($hold, $activeCards, $hasOpenRework, $passes, $ipqc, $plans, $concession);
        Execution::require($blocker === null, $blocker ?? '');

        return $activeCards;
    }

    private function batchHoldBlocker(object $hold, Collection $activeCards, bool $hasOpenRework, Collection $passes,
        Collection $ipqc, Collection $plans, bool $concession = false): ?string
    {
        if ($hasOpenRework) {
            return '批次内仍有未关闭的返工单，不能解除整批巡检冻结。';
        }

        // The hold records the sampled unit's cycle. A sibling's cycle is independent.
        $number = (int) $hold->step_no;
        $cycles = $activeCards->mapWithKeys(function ($card) use ($passes, $number) {
            $pass = $passes->get($card->id)?->firstWhere('step_no', $number);

            return [$card->id => (int) ($pass->cycle ?? Execution::stepCycle($card, $number))];
        });
        $sample = (int) ($hold->inspection_cycle ?? $cycles->first());
        if ($cycles->every(fn ($cycle) => $cycle === $sample)) {
            return null;
        }
        foreach ($activeCards as $activeCard) {
            $cycle = $cycles[$activeCard->id];
            $last = $ipqc->get("$activeCard->id:$number:$cycle");
            // A batch concession covers failures only in the cycle named by the hold.
            if ($concession && ($cycle === $sample || ! $last || $last->passed)) {
                continue;
            }
            $done = $passes->get($activeCard->id, collect())->pluck('step_no')->all();
            $plan = $plans->get($activeCard->release_id);
            if (! $plan || ! in_array($number, array_column(Execution::unitSteps($plan), 'number'), true)) {
                return '批次内存在工艺不匹配的设备，请核对冻结工序。';
            }
            // Units still upstream cannot be inspected under the freeze. Their normal gates remain in force.
            if (! $last && ! in_array($number, $done, true) && ! in_array($number, array_column(Execution::readyAfter($plan, $done), 'number'), true)) {
                continue;
            }
            if (! $last?->passed || $last->created_at < $hold->created_at) {
                return '批次内检验周期不同，请对已到达该工序的设备逐台完成当前轮次的合格巡检。';
            }
        }

        return null;
    }

    private function processReworkReady(object $hold, ?object $work, int $cycle): bool
    {
        return $work && $work->inspection_hold_id && (int) $work->test_step === (int) $hold->step_no
            && $work->status === 'awaiting_retest' && $cycle > (int) $hold->inspection_cycle;
    }

    private function processInspectionRelease(object $card, object $hold): array
    {
        $work = Execution::openRework($card);
        $cycle = Execution::stepCycle($card, $hold->step_no);
        Execution::require($this->processReworkReady($hold, $work, $cycle), '请先完成返工并在工位重新检验合格后，再解除此冻结。');
        $plan = Execution::plan($card->release_id);
        $step = Execution::unitStep($plan, $hold->step_no);
        $this->assertCascadeRechecked($card, $plan, $step, $work, $hold);
        $actions = ProcessInspectionService::sheets(StationActionSequence::actions($step));
        $inspection = app(ProcessInspectionService::class);
        $gate = $inspection->evaluateGate($card, $hold->step_no, $cycle, $actions);
        Execution::require($actions !== [] && $gate['ready'], $gate['summary']);

        return ['inspection_cycle' => $cycle, 'inspection_digests' => $inspection->sheetDigests($card, $hold->step_no, $cycle, $actions)];
    }

    public function inspectionReleaseBlocker(object $card, int $step, int $cycle, array $actions): ?string
    {
        $work = $this->releasedInspection($card, $step, $cycle);
        if (! $work) {
            return null;
        }
        $digests = app(ProcessInspectionService::class)->sheetDigests($card, $step, $cycle, $actions);
        $matches = $work->approval !== null
            ? $work->approval['digests'] === $digests
            : hash_equals($work->legacySignature->payload_digest, hash('sha256', Execution::json([
                'reason' => $work->legacySignature->clear_reason, 'inspection_cycle' => $cycle, 'inspection_digests' => $digests,
            ])));

        return $matches ? null : '质量放行后复检记录已被修改，需由质量人员重新复核放行。';
    }

    public function reopenReleasedInspection(SerialUnit $unit, object $card, int $step, int $cycle, User $actor): void
    {
        $work = $this->releasedInspection($card, $step, $cycle);
        if (! $work) {
            return;
        }
        DB::table('execution_holds')->where('id', $work->inspection_hold_id)
            ->update(['cleared_by' => null, 'cleared_at' => null, 'clear_reason' => null]);
        DB::table('execution_reworks')->where('id', $work->id)
            ->update(['status' => 'awaiting_retest', 'closed_at' => null, 'updated_at' => now()]);
        $this->applyHold($card, false, $actor);
        Execution::event($unit, $actor, 'process_inspection_release_reopened', ['hold' => $work->inspection_hold_id, 'step' => $step,
            'cycle' => $cycle, 'prior_signature_id' => $work->approval['signature_id'] ?? $work->legacySignature->id]);
    }

    private function releasedInspection(object $card, int $step, int $cycle): ?object
    {
        $work = DB::table('execution_reworks')->where(['card_id' => $card->id, 'test_step' => $step, 'status' => 'closed'])
            ->whereNotNull('inspection_hold_id')->latest('id')->first();
        if (! $work) {
            return null;
        }
        $work->approval = json_decode($work->inspection_release ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        if ($work->approval !== null) {
            return $work->approval['cycle'] === $cycle ? $work : null;
        }
        // Earlier releases stored the signed bundle hash on the quality signature.
        $work->legacySignature = DB::table('execution_signatures as s')->join('execution_holds as h', 'h.id', '=', 's.hold_id')
            ->where(['s.card_id' => $card->id, 's.action' => 'clear-hold', 'h.step_no' => $step, 'h.kind' => ProcessInspectionService::HOLD_KIND])
            ->whereBetween('s.cycle', [$cycle, $card->cycle])->whereBetween('s.verified_at', [$work->repaired_at, $work->closed_at])
            ->whereNotNull('h.cleared_at')->where('h.inspection_cycle', '<', $cycle)->latest('s.id')
            ->first(['s.id', 's.payload_digest', 'h.clear_reason']);

        return $work->legacySignature ? $work : null;
    }

    private function syncStatus(object $card): void
    {
        $unit = Execution::lockForNoKeyUpdate(SerialUnit::query())->findOrFail($card->serial_unit_id);
        if ($unit->status !== SerialUnit::STATUS_BLOCKED || isset($unit->extra_data['hold'])
            || Execution::holds($card)->exists() || Execution::openRework($card)) {
            return;
        }
        $unit->update(['status' => self::statusAfterRelease($unit, $card)]);
    }

    public static function statusAfterRelease(SerialUnit $unit, ?object $card): string
    {
        // A hold invalidates the prior FQC. Keep a received serial out of the
        // available pool until its route's release has been signed again.
        $complete = $card && SemiFinishedStockService::stored($card->id)
            ? $card->fqc_at || ! self::requiresFqc(Execution::plan($card->release_id))
            : $unit->packed_at;

        return $complete ? SerialUnit::STATUS_COMPLETED : SerialUnit::STATUS_IN_PRODUCTION;
    }

    public static function requiresFqc(array $plan): bool
    {
        // Legacy branch plans use route_type, independent subassemblies use end_mode.
        return ($plan['end_mode'] ?? null) === 'semi_finished'
            ? ! empty($plan['fqc'])
            : ($plan['route_type'] ?? 'main') !== 'semi_finished';
    }

    private function assertFinalRoute(object $card, array $plan): void
    {
        Execution::require(self::requiresFqc($plan) && ! PreassemblyInventory::isBranchOrder($card->work_order_id),
            '预装支线或未配置终检的半成品无需 FQC 放行。');
    }

    public static function awaitingFqc(object $card, array $plan): bool
    {
        if (! self::routeReadyForFqc($card, $plan) || PreassemblyInventory::isBranchOrder($card->work_order_id)) {
            return false;
        }
        $unit = SerialUnit::where('work_order_id', $card->work_order_id)->findOrFail($card->serial_unit_id);
        try {
            app(UnitShortageService::class)->assertNoOpenShortages($unit);
        } catch (ValidationException) {
            // One unit with outstanding shortages must not hide the rest of the queue.
            return false;
        }

        return true;
    }

    public static function routeReadyForFqc(object $card, array $plan, ?array $finished = null): bool
    {
        if ($card->fqc_at || ! self::requiresFqc($plan)) {
            return false;
        }
        $finished ??= DB::table('execution_passes')->where('card_id', $card->id)
            ->whereNotNull('finished_at')->whereNull('invalidated_at')->pluck('step_no')->all();
        $pending = array_column(Execution::pendingAfter($plan, $finished), 'number');
        $pack = RouteRequirements::packStep($plan);

        return ($card->completed_at && $pending === []) || ($pack && $pending === [$pack['number']]
            && Execution::readyAfter($plan, $finished) !== []);
    }

    /** The stored targeted list includes both endpoints in frozen route order. */
    public function resolveRecheckPlan(array $plan, int $target, int $retest, array $baseline, ?string $scope, ?array $steps, ?array $candidateOverride = null): array
    {
        $unitOrder = array_column(Execution::unitSteps($plan), 'number');
        $orderSteps = fn (array $numbers) => array_values(array_intersect($unitOrder, $numbers));
        $candidates = $candidateOverride ?? Execution::reworkCandidateSteps($plan, $target, $retest);
        $allowed = array_unique([$target, ...$candidates, $retest]);
        $effectiveBaseline = $orderSteps(array_intersect($baseline, $allowed));
        $scope ??= $steps !== null || $effectiveBaseline !== [] ? self::RECHECK_SCOPE_TARGETED : self::RECHECK_SCOPE_FULL;
        if ($scope === self::RECHECK_SCOPE_FULL) {
            Execution::require(empty($steps), '全下游重做模式无需单独指定重检工序。');

            return [
                'scope' => $scope, 'recheck_steps' => null, 'cascade_hold_steps' => $effectiveBaseline,
                'invalidated' => $orderSteps([...Execution::downstreamNumbers($plan, $target), ...$effectiveBaseline]),
            ];
        }

        Execution::require($scope === self::RECHECK_SCOPE_TARGETED, '请选择有效的重检范围。');
        $picked = $steps ?? $effectiveBaseline;
        Execution::require(! array_diff($picked, $allowed), '重检工序必须位于返工工序与复检工序之间（或为本次返工允许的重检工序）。');
        $missing = array_diff($effectiveBaseline, [$target, $retest], $picked);
        Execution::require(! $missing, '不能取消工艺规定的必检重检工序：'.implode('、', array_map(fn ($n) => "工序 {$n}", $missing)).'。');
        $invalidated = $orderSteps([$target, ...$picked, ...$effectiveBaseline, $retest]);

        return [
            'scope' => $scope, 'invalidated' => $invalidated, 'recheck_steps' => $invalidated,
            'cascade_hold_steps' => array_values(array_diff($invalidated, [$target])),
        ];
    }

    public function rejectFqc(SerialUnit $unit, int $targetStep, string $reason, User $actor, ?int $retestStep = null,
        ?string $maxReworkOverrideReason = null, ?string $recheckScope = null, ?array $recheckSteps = null): array
    {
        abort_unless(Execution::can($actor, Execution::FINAL) || Execution::can($actor, Execution::QUALITY), 403);

        return DB::transaction(function () use ($unit, $targetStep, $reason, $actor, $retestStep, $maxReworkOverrideReason, $recheckScope, $recheckSteps) {
            $order = Execution::order($unit->work_order_id, $actor);
            Execution::lockForNoKeyUpdate(Batch::where('work_order_id', $order->id))->findOrFail($unit->batch_id);
            $unit = Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id))->findOrFail($unit->id);
            $unit->setRelation('workOrder', $order);
            $card = Execution::lockForNoKeyUpdate(DB::table('execution_cards')->where(['work_order_id' => $order->id, 'serial_unit_id' => $unit->id]))->firstOrFail();
            $plan = Execution::plan($card->release_id);
            $this->assertFinalRoute($card, $plan);
            Execution::eligible($unit, $card);
            BadPartWorkflowService::assertNoOpenCases($unit);
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            Execution::require(! in_array($order->status, WorkOrder::HELD_STATUSES, true)
                && $unit->serial_no && ! $unit->packed_at && ! $unit->carton_id && ! $unit->pallet_id
                && ! DB::table('execution_stock_units')->where('card_id', $card->id)->exists()
                && ! SemiFinishedStockService::stored($card->id)
                && self::awaitingFqc($card, $plan), '仅待成品检验且未包装入库的设备可退回返工。');
            Execution::require(trim($reason) !== '', '请填写成品检验退回原因。');
            $inspectionSteps = array_column(RouteRequirements::inspectionSteps($plan), 'number');
            $completed = DB::table('execution_passes')->where('card_id', $card->id)->whereNull('invalidated_at')
                ->whereNotNull('finished_at')->pluck('step_no')->all();
            $completedDownstream = array_values(array_intersect($inspectionSteps, Execution::downstreamNumbers($plan, $targetStep), $completed));
            Execution::require(in_array($targetStep, $completedDownstream, true)
                && ($retestStep === null || in_array($retestStep, $completedDownstream, true)),
                '请选择已完工的非包装工序返工，复验工序须为该工序或其后续非包装工序。');

            if ($recheckScope === self::RECHECK_SCOPE_TARGETED || ($recheckScope === null && $recheckSteps !== null)) {
                $picked = $recheckSteps ?? [];
                if ($retestStep === null) {
                    Execution::require(! array_diff($picked, $completedDownstream), '重检工序必须为返工工序或其后续已完工的非包装工序。');
                    // With no fixed endpoint, FQC can select independent branches.
                    $selected = array_intersect($completedDownstream, [$targetStep, ...$picked]);
                    $retestStep = $selected[array_key_last($selected)];
                    $candidates = array_diff($completedDownstream, [$targetStep, $retestStep]);
                } else {
                    $candidates = array_intersect(Execution::reworkCandidateSteps($plan, $targetStep, $retestStep), $completedDownstream);
                }
                $resolved = $this->resolveRecheckPlan($plan, $targetStep, $retestStep, [], self::RECHECK_SCOPE_TARGETED, $picked, $candidates);
            } else {
                $retestStep ??= $targetStep;
                $resolved = $this->resolveRecheckPlan($plan, $targetStep, $retestStep, [], $recheckScope, $recheckSteps);
            }
            $id = DB::table('execution_reworks')->insertGetId([
                'card_id' => $card->id, 'target_step' => $targetStep, 'test_step' => $retestStep,
                'recheck_scope' => $resolved['scope'], 'recheck_steps' => $resolved['recheck_steps'] ? Execution::json($resolved['recheck_steps']) : null,
                'status' => 'open', 'reason' => $reason, 'opened_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
                ...$this->reworkLimit($card, $actor, $maxReworkOverrideReason),
            ]);
            $this->invalidateRework($unit, $card, $actor, $resolved['invalidated']);
            $this->hold($card, $retestStep, false, 'fqc', $reason, $actor, $card->cycle + 1);
            if ($resolved['cascade_hold_steps']) {
                Execution::holds($card)->where(['card_id' => $card->id, 'step_no' => $retestStep, 'kind' => 'fqc'])
                    ->update(['cascade_recheck_steps' => Execution::json($resolved['cascade_hold_steps'])]);
            }
            if ($order->status === WorkOrder::STATUS_DONE) {
                $order->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);
            }
            app(UnitProductionService::class)->refreshProgress($order, $unit->batch);
            Execution::event($unit, $actor, 'fqc_rejected', ['ticket' => $id, 'target' => $targetStep, 'retest' => $retestStep, 'reason' => $reason,
                'recheck_scope' => $resolved['scope'], 'recheck_steps' => $resolved['recheck_steps']]);

            return (array) Execution::presentRework(DB::table('execution_reworks')->find($id));
        }, 3);
    }

    /** A non-test operation has no device verdict. Its completed pass is the retest evidence. */
    public function completeFqcRework(object $card, object $work, User $actor): void
    {
        $required = Execution::reworkSteps($work) ?? array_unique([$work->target_step, $work->test_step]);
        $finished = DB::table('execution_passes')->where('card_id', $card->id)->whereIn('step_no', $required)
            ->whereNull('invalidated_at')->whereNotNull('finished_at')->pluck('step_no')->all();
        if (array_diff($required, $finished)) {
            return;
        }

        $cleared = Execution::holds($card)->where(['card_id' => $card->id, 'kind' => 'fqc', 'step_no' => $work->test_step])
            ->update(['cleared_by' => $actor->id, 'cleared_at' => now(), 'clear_reason' => '成品退回返工已完成复验过站，待重新终检。']);
        if ($cleared) {
            DB::table('execution_reworks')->where('id', $work->id)->whereNull('closed_at')
                ->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
            $this->syncStatus($card);
        }
    }

    /** A failed ordinary retest reuses its ticket, but consumes another repair attempt. */
    private function reachedReworkLimit(object $card): ?int
    {
        $limit = filter_var(config('execution.max_rework_count', 3), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'default' => 3]]);
        if ($limit === 0) {
            return null;
        }
        $tickets = DB::table('execution_reworks')->where('card_id', $card->id)->count();
        $reopens = UnitStepHistory::where('serial_unit_id', $card->serial_unit_id)->where('parameters->event', 'rework_reopened')->count();

        return $tickets + $reopens >= $limit ? $limit : null;
    }

    /** The caller holds the order and unit locks, including for an FQC rejection. */
    public function reworkLimit(object $card, User $actor, ?string $reason): array
    {
        $limit = $this->reachedReworkLimit($card);
        if ($limit === null) {
            return [];
        }
        $reason = trim($reason ?? '');
        if ($reason === '') {
            $message = "本台已达到 {$limit} 次返工上限，请填写超限返工原因。";
            $exception = ValidationException::withMessages(['max_rework_override_reason' => $message]);
            if (request()->expectsJson()) {
                $exception->response = ExecutionJson::error('MAX_REWORK_LIMIT_REACHED', $message, 422, [
                    'errors' => $exception->errors(), 'max_rework_count' => $limit,
                ]);
            }
            throw $exception;
        }
        Execution::require(mb_strlen($reason) <= 1500, '超限返工原因最多 1500 个字符。');

        return ['max_rework_override_reason' => $reason, 'max_rework_override_by' => $actor->id];
    }

    public function openRework(SerialUnit $unit, int $target, int $retest, string $reason, User $actor, ?array $disposition = null,
        ?string $maxReworkOverrideReason = null, ?string $recheckScope = null, ?array $recheckSteps = null): void
    {
        Execution::authorize($actor, Execution::QUALITY);

        DB::transaction(function () use ($unit, $target, $retest, $reason, $actor, $disposition, $maxReworkOverrideReason, $recheckScope, $recheckSteps) {
            $order = Execution::order($unit->work_order_id, $actor, shiftSupport: true);
            Execution::lockForNoKeyUpdate(Batch::where('work_order_id', $order->id))->findOrFail($unit->batch_id);
            $unit = Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id))->findOrFail($unit->id);
            $unit->setRelation('workOrder', $order);
            $blocker = Execution::orderBlocker($order);
            Execution::require($blocker === null, $blocker ?? '');
            $card = Execution::card($unit);
            $plan = Execution::plan($card->release_id);
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            $repairStep = Execution::unitStep($plan, $target);
            $test = Execution::unitStep($plan, $retest);
            $structuredHold = $disposition !== null ? null : Execution::holds($card)->where([
                'card_id' => $card->id, 'step_no' => $retest, 'kind' => ProcessInspectionService::HOLD_KIND,
                'inspection_cycle' => Execution::stepCycle($card, $retest),
            ])->value('id');
            $failureRouting = $test['failure_routing'] ?? null;
            $ipqcHold = $disposition === null ? Execution::holds($card)->where([
                'card_id' => $card->id, 'step_no' => $retest, 'kind' => 'ipqc',
            ])->value('id') : null;
            $inspectionHold = $structuredHold ?? $ipqcHold;
            if (! $inspectionHold && $disposition === null && self::awaitingFqc($card, $plan) && ! Execution::holds($card)->exists()) {
                $this->rejectFqc($unit, $target, $reason, $actor, $retest, $maxReworkOverrideReason, $recheckScope, $recheckSteps);

                return;
            }
            Execution::require(! in_array($order->status, [...WorkOrder::HELD_STATUSES, ...WorkOrder::TERMINAL_STATUSES], true), '工单已暂停、冻结或终态，不能开启返工。');
            if ($failureRouting && $disposition === null && $failureRouting['mode'] !== QualityDispositionRule::REVIEW) {
                Execution::require($target === $failureRouting['target_step']
                    && ($inspectionHold || Execution::holds($card)->where(['card_id' => $card->id, 'step_no' => $retest, 'kind' => 'test'])->exists()),
                    '返工或复检必须按本台锁定工艺处理实际不合格的工序。');
            }
            if ($structuredHold) {
                $gate = app(ProcessInspectionService::class)->evaluateGate($card, $retest, Execution::stepCycle($card, $retest), StationActionSequence::actions($test));
                $failures = collect([...$gate['ng_items'], ...$gate['ng_ipqc_items']]);
                $failedPhotos = array_filter([...$gate['missing_photos'], ...$gate['invalid_evidence']],
                    fn ($item) => $failures->where('action_id', $item['action_id'])->contains('item_id', $item['item_id']));
                Execution::require($failedPhotos === [], '开启返工前，请先上传不合格项要求的检验照片。');
            }
            if ($disposition === null && ! $inspectionHold && collect($plan['steps'])->contains(fn (array $step) => ! empty($step['quality_disposition']))) {
                QualityDispositionService::assertManualReworkAllowed($card, $plan);
            }
            Execution::require(! SemiFinishedStockService::stored($card->id), '返工前须先撤销半成品入库。');
            Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true) && ! $unit->packed_at
                && ! DB::table('execution_stock_units')->where('card_id', $card->id)->exists(), '返工前须撤销成品入库并移出包装。');
            Execution::require(($test['test'] || $inspectionHold) && in_array($retest, Execution::downstreamNumbers($plan, $target), true)
                && ! Execution::openRework($card), '返工或复测工序无效，或该台已有返工单。');
            $completed = DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $target])
                ->whereNull('invalidated_at')->whereNotNull('finished_at')->exists();
            Execution::require($completed || Execution::readyStep($card, $plan, $target) !== null, '返工不能跳到尚未到达的工序。');
            $station = app(StationAssignments::class)->actual($card, $repairStep);
            $policy = $inspectionHold ? ['inspection_hold_id' => $inspectionHold] : [];
            $status = 'open';
            if ($disposition === null && ($failureRouting['mode'] ?? null) === QualityDispositionRule::DIRECT_RECHECK) {
                $status = 'awaiting_retest';
                $policy['repaired_at'] = now();
            }
            if ($disposition !== null) {
                $mode = $disposition['mode'];
                Execution::require(($test['quality_disposition']['mode'] ?? null) === $mode
                    && $test['quality_disposition']['target_step'] === $target, '复测授权须与本台已锁定的工艺一致。');
                $policy = ['disposition_mode' => $mode, 'failed_report_id' => $disposition['report_id'], 'signature_id' => $disposition['signature_id']];
                if ($mode === QualityDispositionRule::DIRECT) {
                    $status = 'awaiting_retest';
                    $policy['repaired_at'] = now();
                }
            }
            $resolved = $this->resolveRecheckPlan($plan, $target, $retest, $this->cascadeSteps($plan, $test), $recheckScope, $recheckSteps);
            $id = DB::table('execution_reworks')->insertGetId(['card_id' => $card->id, 'target_step' => $target, 'test_step' => $retest, 'reason' => $reason, 'status' => $status,
                'recheck_scope' => $resolved['scope'], 'recheck_steps' => $resolved['recheck_steps'] ? Execution::json($resolved['recheck_steps']) : null,
                'opened_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(), ...$policy,
                ...$this->reworkLimit($card, $actor, $maxReworkOverrideReason)]);
            // A failed ticket can no longer supply passing evidence for its pending replacements.
            ExecutionBadPartCase::where('tenant_id', $actor->tenant_id)->where('card_id', $card->id)->where('step_no', $target)
                ->whereNotIn('status', [ExecutionBadPartCase::CANCELLED, ExecutionBadPartCase::CLOSED])
                ->whereIn('rework_id', DB::table('execution_reworks')->where([
                    'card_id' => $card->id, 'target_step' => $target, 'test_step' => $retest, 'status' => 'retest_failed',
                ])->select('id'))->update(['rework_id' => $id]);
            $cascade = $resolved['cascade_hold_steps'];
            $this->invalidateRework($unit, $card, $actor, $resolved['invalidated']);
            if (! $inspectionHold) {
                $this->hold($card, $retest, false, 'test', $reason, $actor);
            }
            Execution::holds($card)->where(['card_id' => $card->id, 'step_no' => $retest])
                ->when($inspectionHold, fn ($q) => $q->where('id', $inspectionHold), fn ($q) => $q->where('kind', 'test'))
                ->update(['cascade_recheck_steps' => $cascade !== [] ? Execution::json($cascade) : null]);
            app(UnitProductionService::class)->refreshProgress($order, $unit->batch);
            Execution::event($unit, $actor, 'serial_rework_open', ['target' => $target, 'retest' => $retest, 'reason' => $reason,
                'recheck_scope' => $resolved['scope'], 'recheck_steps' => $resolved['recheck_steps']], $station);
        });
    }

    public function closeConfiguredRetest(object $card, int $number): bool
    {
        return DB::table('execution_reworks')->where('card_id', $card->id)->whereNull('closed_at')
            ->where('status', 'awaiting_retest')->where('test_step', $number)->whereNotNull('disposition_mode')
            ->update(['status' => 'retest_failed', 'closed_at' => now(), 'updated_at' => now()]) > 0;
    }

    private function cascadeSteps(array $plan, array $step): array
    {
        return array_values(array_intersect($step['failure_routing']['cascade_recheck_steps'] ?? [], array_column(Execution::unitSteps($plan), 'number')));
    }

    private function effectiveRequiredRecheckSteps(array $plan, array $step, ?object $work = null, ?object $hold = null): array
    {
        $selected = $work ? [(int) $work->target_step, ...(Execution::reworkSteps($work) ?? [])] : [];
        $held = json_decode($hold->cascade_recheck_steps ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $required = array_unique([...$this->cascadeSteps($plan, $step), ...$selected, ...$held]);

        return array_diff($required, [$step['number']]);
    }

    private function assertCascadeRechecked(object $card, array $plan, array $step, ?object $work, ?object $hold): void
    {
        $required = $this->effectiveRequiredRecheckSteps($plan, $step, $work, $hold);
        if ($required !== []) {
            $finished = DB::table('execution_passes')->where('card_id', $card->id)->whereIn('step_no', $required)
                ->whereNull('invalidated_at')->whereNotNull('finished_at')->pluck('step_no')->all();
            Execution::require(! array_diff($required, $finished), '请先完成本次返工的全部连带复检工序。');
        }
    }

    private function invalidateRework(SerialUnit $unit, object $card, User $actor, array $numbers): void
    {
        $numbers = array_values(array_unique($numbers));
        app(StationAssignments::class)->interrupt($card, $numbers);
        app(ProductionTimeService::class)->interrupt($unit, $card, $actor);
        DB::table('execution_passes')->where('card_id', $card->id)->whereIn('step_no', $numbers)
            ->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
        app(ProcessInspectionService::class)->invalidateCycles($card, $numbers);
        Execution::releaseSerialReservations($unit, $numbers);
        $cycle = $card->cycle + 1;
        $changes = ['cycle' => $cycle, 'completed_at' => null, 'fqc_at' => null, 'fqc_by' => null, 'fqc_results' => null, 'updated_at' => now()];
        // Retained upstream passes, signers and shortages stay in their original cycle, even on linear routes.
        $cycles = Execution::operationCycles($card);
        $cycles['initial'] ??= (int) $card->cycle;
        if ($card->operation_cycles === null && $card->cycle > 1) {
            $cycles += DB::table('execution_passes')->where('card_id', $card->id)
                ->whereNull('invalidated_at')->whereNotNull('finished_at')->pluck('cycle', 'step_no')->all();
        }
        foreach ($numbers as $number) {
            $cycles[$number] = $cycle;
        }
        $changes['operation_cycles'] = Execution::json($cycles);
        DB::table('execution_cards')->where('id', $card->id)->update($changes);
        $unit->update(['produced_at' => null]);
    }

    /** Re-read the ticket after taking the same order and unit locks used by production. */
    private function lockedRework(SerialUnit $unit, User $actor, bool $shiftSupport = false): array
    {
        $order = Execution::order($unit->work_order_id, $actor, shiftSupport: $shiftSupport);
        Execution::lockForNoKeyUpdate(Batch::where('work_order_id', $order->id))->findOrFail($unit->batch_id);
        $unit = Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id))
            ->findOrFail($unit->id)->setRelation('workOrder', $order);
        $card = Execution::card($unit);
        $rw = DB::table('execution_reworks')->where('card_id', $card->id)->whereNull('closed_at')->lockForUpdate()->first();
        Execution::require($rw !== null && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '没有可处理的单台返工单。');
        $plan = Execution::plan($card->release_id);

        return [$unit, $card, $rw, Execution::unitStep($plan, $rw->target_step), $plan];
    }

    public function claimRework(SerialUnit $unit, User $actor, ?int $station = null, ?string $scannedUnit = null, bool $shiftSupport = false): void
    {
        $this->repair($unit, 'claim', '', $actor, $station, $scannedUnit, $shiftSupport);
    }

    public function handoverRework(SerialUnit $unit, User $actor, ?int $station = null, ?string $reason = null, bool $shiftSupport = false): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $this->transferRework($unit, $actor, $actor, $station, $reason, false, $shiftSupport);
    }

    public function reassignRework(SerialUnit $unit, int $targetUserId, User $actor, ?int $station = null, ?string $reason = null, bool $shiftSupport = false): void
    {
        abort_unless(Execution::can($actor, Execution::SUPERVISE) || Execution::can($actor, Execution::QUALITY), 403);
        $assignee = User::where('tenant_id', $actor->tenant_id)->findOrFail($targetUserId);
        Execution::require($assignee->isUserAccount() && ! $assignee->force_password_change && Execution::can($assignee, Execution::OPERATE)
            && (! $assignee->worker_id || $assignee->worker()->where('tenant_id', $actor->tenant_id)->where('is_active', true)->exists()),
            '请选择本组织具备生产作业权限的在岗人员。');
        $this->transferRework($unit, $actor, $assignee, $station, $reason, true, $shiftSupport);
    }

    private function transferRework(SerialUnit $unit, User $actor, User $assignee, ?int $station, ?string $reason, bool $reassign, bool $shiftSupport): void
    {
        DB::transaction(function () use ($unit, $actor, $assignee, $station, $reason, $reassign, $shiftSupport) {
            [$unit, $card, $rw, $target] = $this->lockedRework($unit, $actor, $shiftSupport);
            Execution::require($rw->status === 'claimed', '仅已签收且未完成的返工单可以交接或改派。');
            Execution::require($reassign || $rw->claimed_by === $assignee->id || $station !== null, '请指定原签收工位办理交接。');
            $assignments = app(StationAssignments::class);
            $station = $assignments->at($unit, $card, $target, $assignee, $station, shiftSupport: $shiftSupport);
            if ($rw->claimed_by === $assignee->id) {
                return;
            }
            $this->interruptRework($unit, $card, $target, $actor);
            $this->updateStationOperator($card, $target, $station, $assignee);
            $now = now();
            DB::table('execution_reworks')->where('id', $rw->id)->update([
                'claimed_by' => $assignee->id, 'claimed_at' => $now, 'handover_count' => $rw->handover_count + 1,
                'last_handover_from' => $rw->claimed_by, 'last_handover_at' => $now, 'updated_at' => $now,
                ...($reassign ? ['reassigned_by' => $actor->id, 'reassigned_at' => $now] : []),
            ]);
            Execution::event($unit, $actor, $reassign ? 'rework_reassigned' : 'rework_handover', [
                'ticket' => $rw->id, 'from' => $rw->claimed_by, 'to' => $assignee->id, 'reason' => $reason,
            ], $station);
        }, 3);
    }

    public function releaseReworkClaim(SerialUnit $unit, User $actor, ?int $station = null, ?string $reason = null, bool $shiftSupport = false): void
    {
        $manager = Execution::can($actor, Execution::SUPERVISE) || Execution::can($actor, Execution::QUALITY);
        abort_unless($manager || Execution::can($actor, Execution::OPERATE), 403);
        DB::transaction(function () use ($unit, $actor, $station, $reason, $manager, $shiftSupport) {
            [$unit, $card, $rw, $target] = $this->lockedRework($unit, $actor, $shiftSupport);
            Execution::require($rw->status === 'claimed', '仅已签收的返工单可以释放签收。');
            abort_unless($manager || $rw->claimed_by === $actor->id, 403);
            $assignments = app(StationAssignments::class);
            $actual = $assignments->actual($card, $target);
            Execution::require($station === null || $station === $actual, '请在返工单实际认领的工位释放签收。');
            $this->interruptRework($unit, $card, $target, $actor);
            // Keep the physical bench for work in progress. An unused claim can be returned to the queue.
            $claim = $assignments->record($card, $target);
            if ($claim && ! $claim->released_at && ($claim->claimed_by === $actor->id || $manager)
                && ! StationActionSequence::pass($card, $target)->exists() && $assignments->returnBlocker($unit, $card, $target, $claim) === null) {
                $assignments->returnUnused($unit, $card, $target, $actual, $actor, $reason ?: '释放返工签收', managerOverride: $manager);
            }
            DB::table('execution_reworks')->where('id', $rw->id)->update([
                'status' => 'open', 'claimed_by' => null, 'claimed_at' => null, 'updated_at' => now(),
            ]);
            Execution::event($unit, $actor, 'rework_claim_released', [
                'ticket' => $rw->id, 'from' => $rw->claimed_by, 'reason' => $reason,
            ], $actual);
        }, 3);
    }

    private function interruptRework(SerialUnit $unit, object $card, array $target, User $actor): void
    {
        app(ProductionTimeService::class)->interrupt($unit, $card, $actor);
        StationAssignments::releaseTerminalWork([$card->id], [$target['number']], Execution::stepCycle($card, $target['number']));
    }

    private function updateStationOperator(object $card, array $target, int $station, User $actor): void
    {
        // Preserve claimed_at: it anchors the validity window for tests and installed components.
        if (isset($target['stations'])) {
            DB::table('execution_station_claims')->where([
                'card_id' => $card->id, 'step_no' => $target['number'], 'cycle' => Execution::stepCycle($card, $target['number']),
                'workstation_id' => $station,
            ])->whereNull('released_at')->update(['claimed_by' => $actor->id]);
        }
    }

    public function repair(SerialUnit $unit, string $phase, string $notes, User $actor, ?int $station = null, ?string $scannedUnit = null, bool $shiftSupport = false): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        DB::transaction(function () use ($unit, $phase, $notes, $actor, $station, $scannedUnit, $shiftSupport) {
            [$unit, $card, $rw, $target, $plan] = $this->lockedRework($unit, $actor, $shiftSupport);
            $assignments = app(StationAssignments::class);
            if ($phase === 'claim') {
                Execution::require($rw->status === 'open', '该返工单已签收。');
                if (isset($target['stations'])) {
                    Execution::require($station !== null, '请选择返工的实际工位。');
                }
                if (isset($target['stations']) || $scannedUnit !== null) {
                    $scanned = app(UnitSerialisation::class)->normalize($scannedUnit);
                    Execution::require(filled($scanned) && in_array($scanned, [$unit->psn, $unit->serial_no], true), '请扫描本台整机条码再签收返工。');
                }
                $station ??= $target['station'];
                $assignments->qualify($unit->workOrder, $target, $station, $actor, shiftSupport: $shiftSupport);
                $assignments->claim($unit, $card, $target, $station, $actor, shiftSupport: $shiftSupport);
                $this->updateStationOperator($card, $target, $station, $actor);
                $updates = ['status' => 'claimed', 'claimed_by' => $actor->id, 'claimed_at' => now()];
            } else {
                Execution::require(in_array($phase, ['repair', 'complete'], true) && $rw->status === 'claimed'
                    && $rw->claimed_by === $actor->id && trim($notes) !== '', '请由签收人登记实际返工和换件情况。');
                $station = $assignments->at($unit, $card, $target, $actor, $station, shiftSupport: $shiftSupport);
                $production = app(UnitProductionService::class);
                $production->station($unit, $target['number'], $station, $actor, true, shiftSupport: $shiftSupport);
                $preassembly = app(PreassemblyInventory::class);
                $preassembly->assertNoPendingReplacement($preassembly->unitBindings($card->id)->where('step_no', $target['number']));
                foreach ($production->materialProgress($unit, $plan, $target['number']) as $material) {
                    Execution::require($material['required'] === $material['installed'] && $material['invalid'] === 0,
                        '请先完成换件并核对在装数量：'.$material['code']);
                }
                $updates = ['status' => 'awaiting_retest', 'repair_notes' => $notes, 'repaired_at' => now()];
            }
            DB::table('execution_reworks')->where('id', $rw->id)->update([...$updates, 'updated_at' => now()]);
            Execution::event($unit, $actor, 'rework_'.$phase, ['ticket' => $rw->id, 'notes' => $notes], $station);
        }, 3);
    }

    public function capture(SerialUnit $unit, UnitStepHistory $entry, User $actor, array $proof = [], array $report = [], ?int $number = null): void
    {
        Execution::authorize($actor, $proof || ($report['reviewed'] ?? false) ? Execution::QUALITY : Execution::DEVICE);
        DB::transaction(function () use ($unit, $entry, $actor, $proof, $report, $number) {
            $order = Execution::lockForNoKeyUpdate(WorkOrder::where('tenant_id', $actor->tenant_id))->findOrFail($unit->work_order_id);
            Execution::lockForNoKeyUpdate(Batch::where('work_order_id', $order->id))->findOrFail($unit->batch_id);
            $unit = Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id))->findOrFail($unit->id);
            $unit->setRelation('workOrder', $order);
            $blocker = Execution::orderBlocker($order);
            Execution::require($blocker === null, $blocker ?? '');
            Execution::require(! in_array($order->status, [...WorkOrder::HELD_STATUSES, ...WorkOrder::TERMINAL_STATUSES], true), '工单已暂停、冻结或终态，不能采集测试结果。');
            Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '该整机已经结束生产或已发运。');
            $card = Execution::card($unit);
            $plan = Execution::plan($card->release_id);
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            $station = (int) $entry->workstation_id;
            $pending = Execution::pendingSteps($card, $plan);
            $assignments = app(StationAssignments::class);
            $steps = collect(Execution::readySteps($card, $plan))->filter(fn (array $step) => $step['test']
                && ($number === null || $number === $step['number']) && $assignments->actual($card, $step) === $station);
            if ($steps->isEmpty() && $pending === [] && $card->completed_at) {
                $finished = collect(Execution::unitSteps($plan))->filter(fn (array $step) => $step['test']
                    && ($number === null || $number === $step['number']) && $assignments->actual($card, $step) === $station);
                $steps = Execution::hasGraph($plan) ? $finished : $finished->take(-1);
            }
            Execution::require($steps->count() === 1, '设备工位须对应本台唯一待测工序，或通过本次测试任务指定工序。');
            $step = $steps->first();
            $rw = Execution::openRework($card);
            Execution::assertReworkTargetFinished($card, $rw, $step['number']);
            $assignments->at($unit, $card, $step, $actor, $station, true, requireCraft: false);
            if ($pending !== []) {
                app(StationActionSequence::class)->assertReady($unit, $card, $step, 'device_test');
                if (StationActionSequence::actions($step) === []) {
                    app(UnitProductionService::class)->assertMaterialReady($unit, $plan, $step);
                }
            }
            Execution::require(isset($entry->parameters['run_id']) && $entry->parameters['run_id'] !== '' && ! empty($entry->parameters['ended_at']), '测试结果须包含唯一运行号及结束时间。');
            $tested = Carbon::parse($entry->parameters['ended_at'])->utc();
            $claim = $assignments->record($card, $step);
            $cycle = $claim?->cycle ?? Execution::stepCycle($card, $step['number']);
            if ($pending === []) {
                $cycle = DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', $step['number'])
                    ->whereNull('invalidated_at')->whereNotNull('finished_at')->value('cycle') ?? $cycle;
            }
            if ($claim) {
                Execution::require($tested->gte(Carbon::parse($claim->claimed_at)), '测试结束时间不能早于该工位本次认领。');
            }
            if ($step['timed'] && StationActionSequence::actions($step) === []) {
                $started = DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $cycle])
                    ->whereNull('invalidated_at')->value('started_at');
                Execution::require($started && $tested->gte(Carbon::parse($started)->startOfSecond()), '测试结束时间不能早于该工位本次开工。');
            }
            if ($pending !== []) {
                app(StationActionSequence::class)->assertTestTime(
                    $unit, $card, $plan, $step, Carbon::parse($entry->parameters['started_at'] ?? $entry->parameters['ended_at']),
                );
            }
            Execution::require($tested->lte(now()->addMinutes(5)) && $tested->gte(Carbon::parse($card->created_at)->subSecond()), '测试时间超出本台生产记录。');
            if ($rw) {
                Execution::require($rw->status === 'awaiting_retest' && Execution::allowsRetestStep($plan, $rw, $step['number'])
                    && $tested->gte(Carbon::parse($rw->repaired_at)->startOfSecond()),
                    '请在本次返工登记完成后，按工艺顺序测试。');
            }
            $simulated = ($entry->parameters['source'] ?? '') === 'local_training_simulator';
            Execution::require(! $simulated || LocalTrainingTester::enabledFor($unit), '该现场接口未启用本机演练测试。');
            Execution::require(! $simulated || empty($rw->disposition_mode), '受控复测须记录实际测试报告。');
            if (! empty($step['quality_disposition']) && ! ($report['reviewed'] ?? false)) {
                QualityDispositionService::assertReportIntakeAllowed($card, $step);
            }
            Execution::require(! TestReportPolicy::configured($step) || $report || $simulated, '请通过本台测试任务接收设备报告或按工艺获准手录。');
            $verdict = $report['effective_verdict'] ?? $entry->result;
            if ($rw && $rw->test_step === $step['number'] && $verdict === 'pass') {
                $hold = Execution::holds($card)->where(['card_id' => $card->id, 'step_no' => $step['number'], 'kind' => 'test'])->first();
                // FQC may select independent branches. Its derived endpoint need not finish last.
                if ($hold || ! Execution::holds($card)->where(['card_id' => $card->id, 'kind' => 'fqc'])->exists()) {
                    $this->assertCascadeRechecked($card, $plan, $step, $rw, $hold);
                }
            }
            $source = $report['source'] ?? ($proof ? 'manual' : ($simulated ? 'simulation' : 'device'));
            $last = DB::table('execution_tests')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $cycle])->orderByDesc('tested_at')->orderByDesc('id')->first();
            DB::table('execution_tests')->insert(['card_id' => $card->id, 'history_id' => $entry->id, 'step_no' => $step['number'], 'cycle' => $cycle,
                'run_key' => $entry->parameters['run_id'], 'verdict' => $verdict, 'tested_at' => $tested->format('Y-m-d H:i:s.u'), 'source' => $source,
                'evidence_path' => $proof['path'] ?? null, 'evidence_sha256' => $report['sha256'] ?? $proof['sha256'] ?? null, 'reason' => $report['reason'] ?? $proof['reason'] ?? null]);
            if (! $report && $last && $tested->lt(Carbon::parse($last->tested_at, 'UTC'))) {
                return;
            }
            if ($verdict !== 'pass') {
                if ($rw && ($rw->test_step !== $step['number'] || $rw->inspection_hold_id
                    || Execution::holds($card)->where(['card_id' => $card->id, 'kind' => 'fqc'])->exists())) {
                    $this->supersedeRetest($card, $actor);
                    $rw = null;
                }
                $this->hold($card, $step['number'], false, 'test', '测试未通过：'.$entry->parameters['run_id'], $actor);
                if (! empty($step['quality_disposition']) && isset($report['id']) && ! ($report['reviewed'] ?? false)) {
                    QualityDispositionService::linkFailure($card, $step, (int) $report['id']);
                }
                if ($rw && ! $rw->inspection_hold_id && (empty($rw->disposition_mode) || ! $this->closeConfiguredRetest($card, $step['number']))) {
                    if ($this->reachedReworkLimit($card) !== null) {
                        // Keep the failed test and hold. Only a new, explicitly authorized ticket may proceed.
                        DB::table('execution_reworks')->where('id', $rw->id)->update([
                            'status' => 'retest_failed', 'closed_at' => now(), 'updated_at' => now(),
                        ]);
                    } else {
                        $targeted = Execution::reworkSteps($rw);
                        $numbers = $targeted ?? [...Execution::downstreamNumbers($plan, $rw->target_step), ...$this->cascadeSteps($plan, $step)];
                        $this->invalidateRework($unit, $card, $actor, $numbers);
                        DB::table('execution_reworks')->where('id', $rw->id)->update([
                            'status' => 'open', 'claimed_by' => null, 'claimed_at' => null, 'repaired_at' => null, 'updated_at' => now(),
                        ]);
                        Execution::event($unit, $actor, 'rework_reopened', ['ticket' => $rw->id, 'cycle' => $cycle, 'history_id' => $entry->id], $station);
                        app(UnitProductionService::class)->refreshProgress($order, $unit->batch);
                    }
                }
            } elseif ($rw && TestReportService::requirementsMet($card, $step)) {
                Execution::holds($card)->where('card_id', $card->id)->where('kind', 'test')->where('step_no', $step['number'])
                    ->update(['cleared_at' => now(), 'cleared_by' => $actor->id, 'clear_reason' => '返工复测 '.$entry->parameters['run_id']]);
                if (! $rw->inspection_hold_id && $rw->test_step === $step['number']
                    && ! Execution::holds($card)->where(['card_id' => $card->id, 'kind' => 'fqc'])->exists()) {
                    DB::table('execution_reworks')->where('id', $rw->id)->update(['closed_at' => now(), 'status' => 'closed', 'updated_at' => now()]);
                    $this->syncStatus($card);
                }
            }
            $unit->fresh()->pallet?->recomputeQualityStatus();
        });
    }

    public function signFqc(SerialUnit $unit, array $checks, User $actor, int $station, string $signatureId): void
    {
        Execution::authorize($actor, Execution::FINAL);
        abort_unless($actor->isUserAccount() && ! $actor->force_password_change && $actor->tenant_id === $unit->tenant_id, 403);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $this->assertFinalRoute($card, $plan);
        $last = RouteRequirements::inspectionStep($plan);
        Execution::require($last && ! $card->fqc_at, '本台当前不可进行成品签放行。');
        app(UnitLabelService::class)->assertConfirmed($card, $plan);
        $pack = RouteRequirements::packStep($plan);
        $assignments = app(StationAssignments::class);
        if ($assignments->actual($card, $last) === $station) {
            $assignments->at($unit, $card, $last, $actor, $station,
                shiftSupport: true, requireCraft: false, requireCertifications: false);
        } elseif ($pack !== null
            && Execution::readyStep($card, $plan, $pack['number']) !== null
            && ($assignments->actual($card, $pack) === $station
                || ($assignments->actual($card, $pack) === null && in_array($station, StationAssignments::stationIds($pack), true)))) {
            $assignments->qualify($unit->workOrder, $pack, $station, $actor,
                shiftSupport: true, requireCraft: false, requireCertifications: false);
        } else {
            Execution::require(false, '请在终检或包装入库对应工位办理成品放行。');
        }
        abort_unless(DB::table('execution_signatures')->where([
            'id' => $signatureId, 'action' => 'fqc', 'user_id' => $actor->id, 'serial_unit_id' => $unit->id,
            'card_id' => $card->id, 'cycle' => $card->cycle,
        ])->exists(), 403);
        $this->signFinal($unit, $card, $plan, RouteRequirements::inspectionSteps($plan),
            $checks, $actor, $signatureId, $station);
    }

    private function signFinal(SerialUnit $unit, object $card, array $plan, array $inspectionSteps, array $checks, User $actor, string $signatureId, ?int $station): void
    {
        $this->assertFinalRoute($card, $plan);
        Execution::eligible($unit, $card);
        BadPartWorkflowService::assertNoOpenCases($unit);
        app(UnitShortageService::class)->assertNoOpenShortages($unit);
        Execution::require($unit->serial_no && self::routeReadyForFqc($card, $plan), '请先绑定成品 SN 并完成放行前的全部工序。');
        app(UnitProductionService::class)->verifyFinalAssembly($unit, $plan);
        foreach ($inspectionSteps as $step) {
            $pass = DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $step['number']])->whereNull('invalidated_at')->whereNotNull('finished_at')->first();
            Execution::require((bool) $pass, '缺少有效的逐台完工记录。');
            $reason = IpqcRequirement::check($card, $step, $pass->cycle, $pass->finished_at);
            Execution::require($reason === null, $reason === IpqcRequirement::DAILY
                ? '工序完工当日没有通过每日首件必检。' : '该工序最近的必检记录未通过。');
        }
        Execution::require(! array_diff($plan['fqc'], $checks) && ! array_diff($checks, $plan['fqc']), '须逐项确认本版本成品检验要求。');
        DB::table('execution_cards')->where('id', $card->id)->update(['fqc_at' => now(), 'fqc_by' => $actor->id, 'fqc_results' => Execution::json($checks), 'updated_at' => now()]);
        if (($plan['end_mode'] ?? null) === 'semi_finished' && SemiFinishedStockService::stored($card->id)) {
            $unit->update(['status' => SerialUnit::STATUS_COMPLETED]);
        }
        if ($last = RouteRequirements::inspectionStep($plan)) {
            StationAssignments::releaseTerminalWork([$card->id], [$last['number']], Execution::stepCycle($card, $last['number']));
        }
        Execution::event($unit, $actor, 'fqc_signed', ['checks' => $checks, 'cycle' => $card->cycle, 'signature_id' => $signatureId], $station);
        $freshUnit = $unit->fresh(['pallet', 'carton.pallet']);
        $freshUnit?->pallet?->recomputeQualityStatus();
        if ($freshUnit?->carton?->pallet && $freshUnit->carton->pallet->id !== $freshUnit->pallet?->id) {
            $freshUnit->carton->pallet->recomputeQualityStatus();
        }
    }
}
