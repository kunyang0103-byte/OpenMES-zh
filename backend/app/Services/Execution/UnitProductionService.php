<?php

namespace App\Services\Execution;

use App\Models\Batch;
use App\Models\ExecutionUnitShortage;
use App\Models\LotSequence;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Lot\LotService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\SerialTraceService;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\UnitSerialisation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class UnitProductionService
{
    public const BIND_FINAL_SN = 'bind_final_sn';

    public const CANCEL_FINAL_SN = 'cancel_bind_final_sn';

    public function __construct(private MaterialHandoffService $materials, private StepMaterials $stepMaterials, private SubstituteApprovals $substitutes) {}

    public static function finalBindingStep(array $plan): ?array
    {
        return collect($plan['steps'])->first(fn ($step) => in_array(self::BIND_FINAL_SN, array_column($step['actions'] ?? [], 'kind'), true));
    }

    public function bindFinalSn(SerialUnit $unit, int $number, int $station, string $serial, User $actor, ?string $rescan = null, bool $shiftSupport = false): array
    {
        return DB::transaction(function () use ($unit, $number, $station, $serial, $actor, $rescan, $shiftSupport) {
            $unit = app(ProcessInspectionService::class)->lockUnit($unit->id, $actor, $shiftSupport);
            [$card, , $step] = $this->station($unit, $number, $station, $actor, shiftSupport: $shiftSupport);
            $action = collect(StationActionSequence::actions($step))->firstWhere('kind', self::BIND_FINAL_SN);
            Execution::require($action !== null && filled($unit->psn), 'This operation does not bind a final serial number.');
            $serials = app(UnitSerialisation::class);
            $normalized = $serials->normalize($serial);
            Execution::require($normalized !== null, 'Enter the final serial number.');
            if ($unit->serial_no !== null) {
                Execution::require($unit->serial_no === $normalized, 'A different final serial number is already bound to this unit.');

                return ['serial_no' => $normalized, 'pending_rescan' => false];
            }
            $sequence = app(StationActionSequence::class);
            $sequence->assertReady($unit, $card, $step, self::BIND_FINAL_SN);
            $record = $sequence->record($card, $step);
            if ($action['parameters']['rescan'] && $rescan !== null) {
                Execution::require(($record['pending_final_sn'] ?? null) === $normalized && $serials->normalize($rescan) === $normalized,
                    'Physically rescan the final serial number prepared for this unit.');
            }
            $sn = app(UnitLabelService::class)->reserveSerial($unit->workOrder, $actor, $normalized);
            $prior = $record['pending_final_sn'] ?? null;
            if ($action['parameters']['rescan']) {
                Execution::reserveFinalSerial($unit, $sn, $number);
            }
            if ($action['parameters']['rescan'] && $rescan === null) {
                if ($prior !== null && $prior !== $sn) {
                    Execution::releaseSerialReservations($unit, [$number], $prior);
                }
                $this->passRecord($card, $number, $actor);
                $sequence->write($card, $step, [...$record, 'pending_final_sn' => $sn]);

                return ['serial_no' => $sn, 'pending_rescan' => true];
            }

            Execution::claim($unit, $sn);
            $unit->update(['serial_no' => $sn, 'extra_data' => [...($unit->extra_data ?? []), 'label_applied_at' => now()->toIso8601String()]]);
            unset($record['pending_final_sn']);
            $this->passRecord($card, $number, $actor);
            $sequence->write($card, $step, [...$record, 'bound_final_sn' => $sn, 'bound_final_sn_at' => now()->toIso8601String()]);
            Execution::event($unit, $actor, 'final_sn_bound', ['psn' => $unit->psn, 'sn' => $sn, 'step' => $number,
                'cycle' => Execution::stepCycle($card, $number), 'action_id' => $action['id'], 'rescanned' => $rescan !== null], $station);

            return ['serial_no' => $sn, 'pending_rescan' => false];
        });
    }

    public function cancelFinalSn(SerialUnit $unit, int $number, int $station, User $actor, bool $shiftSupport = false): void
    {
        DB::transaction(function () use ($unit, $number, $station, $actor, $shiftSupport) {
            $unit = app(ProcessInspectionService::class)->lockUnit($unit->id, $actor, $shiftSupport);
            [$card, , $step] = $this->station($unit, $number, $station, $actor, shiftSupport: $shiftSupport);
            $sequence = app(StationActionSequence::class);
            $record = $sequence->record($card, $step);
            $pending = $record['pending_final_sn'] ?? null;
            Execution::require($pending !== null && $unit->serial_no === null, 'This operation has no prepared final serial number.');
            Execution::releaseSerialReservations($unit, [$number], $pending);
            unset($record['pending_final_sn']);
            $sequence->write($card, $step, $record);
            Execution::event($unit, $actor, 'final_sn_preparation_cancelled', ['sn' => $pending, 'step' => $number,
                'cycle' => Execution::stepCycle($card, $number)], $station);
        });
    }

    public function launch(WorkOrder $order, string $psn, User $actor, ?int $station = null, ?string $sn = null, ?string $requestKey = null, bool $shiftSupport = false): SerialUnit
    {
        return DB::transaction(fn () => $this->launchLocked($order, $psn, $actor, $station, $sn, $requestKey, $shiftSupport), attempts: 3);
    }

    private function launchLocked(WorkOrder $order, string $psn, User $actor, ?int $station, ?string $sn, ?string $requestKey, bool $shiftSupport): SerialUnit
    {
        Execution::authorize($actor, Execution::OPERATE);
        $order = Execution::order($order->id, $actor, shiftSupport: $shiftSupport);
        Execution::require((bool) $order->execution_release_id, '请先下达并接收有效的逐台工单。');
        $plan = Execution::plan($order->execution_release_id);
        $labelStep = UnitLabelService::labelStep($plan);
        $first = $labelStep ?? $plan['steps'][0];
        $requiresLabel = $labelStep !== null;
        $labels = app(UnitLabelService::class);
        if ($requiresLabel) {
            Execution::require($station && $requestKey && $psn === '', '请在锁定路线的贴标工序登记最终 SN。');
            $requestKey = strtolower($requestKey);
            $labels->qualifyLabelStation($order, $first, $station, $actor, $shiftSupport);
            if ($prior = $labels->existingPreparation($order, $requestKey, $sn, $station, $actor)) {
                return $prior;
            }
            app(WorkOrderPreparation::class)->assertComplete($order->execution_release_id, $plan);
        } else {
            Execution::require($sn === null, '本工单请先登记过程码，按锁定工艺绑定成品 SN。');
            $station ??= $first['station'];
            if (Execution::hasGraph($plan)) {
                $first = collect(Execution::readyAfter($plan, []))->first(
                    fn (array $step) => in_array($station, StationAssignments::stationIds($step), true),
                );
                Execution::require($first !== null, '请在锁定路线的起始工位登记上线。');
            }
            app(StationAssignments::class)->qualify($order, $first, $station, $actor, shiftSupport: $shiftSupport);
        }
        Execution::require(in_array($order->status, ['ACCEPTED', 'IN_PROGRESS'], true), '请先下达并接收有效的逐台工单。');
        $order->assertProductionAvailable();
        if (! $requiresLabel) {
            if ($psn === '') {
                Execution::require(app(LotService::class)->previewNext($order->productType, LotSequence::PURPOSE_PROCESS_SERIAL, $order->erp_project_no) !== null, '请配置过程码发号规则，或扫描已有的过程码。');
            }
            $psn = $psn === '' ? app(LotService::class)->generate($order->productType, LotSequence::PURPOSE_PROCESS_SERIAL, $order->erp_project_no)
                : app(UnitSerialisation::class)->normalize($psn);
            Execution::require(filled($psn), '请扫描过程码或配置产品过程码发号规则。');
            SerialTraceService::lockProcessSerial($actor->tenant_id, $psn, force: true);
            if ($existing = Execution::lookup($psn, $actor)) {
                Execution::require($existing->work_order_id === $order->id && $existing->psn === $psn, '该编号已用于其他整机。');
                Execution::card($existing);

                return $existing;
            }
        }
        $count = DB::table('execution_cards')->where('work_order_id', $order->id)->count();
        $planning = app(WorkOrderPlanService::class);
        $capacity = $planning->launchCapacity($order);
        Execution::require($capacity > 0, '上线台数已达到工单计划，请核对补投授权。');
        $this->assertNoMaterialShortages($this->launchShortages($order, $plan));
        $snapshotVersion = (int) ($order->snapshot_version ?? $plan['version']);
        $batches = $order->batches()->where('snapshot_version', $snapshotVersion)
            ->whereNotIn('status', [Batch::STATUS_CANCELLED, Batch::STATUS_DONE])
            ->whereNotExists(fn ($q) => $q->from('execution_cards')
                ->whereColumn('execution_cards.batch_id', 'batches.id')
                ->where('execution_cards.release_id', '!=', $order->execution_release_id))
            ->orderBy('id')->get();
        $batch = $batches->first(fn ($b) => DB::table('execution_cards')->where('batch_id', $b->id)->count() < $b->target_qty);
        $batch ??= app(WorkOrderService::class)->createBatch($order, $capacity, $station);
        Execution::require(! DB::table('execution_holds')->where('batch_id', $batch->id)->whereNull('card_id')->whereNull('cleared_at')->exists(), '该生产批次正处于巡检冻结。');
        // Keep the internal process identifier aligned with SN for existing scanner and device entry points.
        $sn = $requiresLabel ? $labels->reserveSerial($order, $actor, $sn) : null;
        $psn = $sn ?? $psn;
        [$unit, $cardId] = $this->createUnit($order, $batch, $psn, $sn, $count + 1, $plan);
        if ($requiresLabel) {
            $labels->recordPreparation($unit, Execution::card($unit), $labelStep, $requestKey, $station, $actor);
        } else {
            Execution::event($unit, $actor, 'unit_started', ['version' => $plan['version'], 'psn' => $psn], $station);
        }
        $planning->linkReplacement($order, $unit, $cardId, $actor);

        return $unit;
    }

    /** @return Collection<int, SerialUnit> */
    public function batchLaunch(WorkOrder $order, int $quantity, User $actor, ?int $station = null, array $serials = [], ?string $requestKey = null): Collection
    {
        abort_unless(UnitLabelService::canBatchManageLabels($actor), 403);

        return DB::transaction(function () use ($order, $quantity, $actor, $station, $serials, $requestKey) {
            $order = Execution::order($order->id, $actor, lock: true);
            Execution::require((bool) $order->execution_release_id, '请先下达并接收有效的逐台工单。');
            Execution::require($quantity >= 1 && $quantity <= 500, '单次批量生成台数须在 1 到 500 之间。');
            Execution::require($requestKey === null || Str::isUuid($requestKey), '请填写有效的发号请求 UUID。');
            $baseKey = strtolower($requestKey ?? (string) Str::uuid());
            $serialisation = app(UnitSerialisation::class);
            if ($serials !== []) {
                Execution::require(array_is_list($serials) && count($serials) === $quantity, '请填写与生成台数一致的编号清单。');
                foreach ($serials as $index => $value) {
                    $serial = is_string($value) ? $serialisation->normalize($value) : null;
                    Execution::require(Validator::make(['sn' => $serial], ['sn' => $serialisation->serialRules()])->passes(),
                        '第 '.($index + 1).' 个编号不符合规则，请核对编号清单。');
                    $serials[$index] = $serial;
                }
                Execution::require(count(array_unique($serials)) === $quantity, '编号清单包含重复编号，请去重后重试。');
            }
            $receipt = DB::table('execution_batch_launch_requests')->where(['work_order_id' => $order->id, 'request_key' => $baseKey]);
            $fingerprint = hash('sha256', Execution::json([$actor->id, $quantity, $station, $serials]));
            if ($requestKey !== null && ($previous = $receipt->first())) {
                Execution::require(hash_equals($previous->fingerprint, $fingerprint), '此发号请求已使用，请核对参数或使用新的请求编号。');

                return SerialUnit::hydrate(json_decode($previous->units, true, flags: JSON_THROW_ON_ERROR));
            }

            Execution::require(in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true), '当前工单状态不允许批量生成设备 SN。');
            $order->assertProductionAvailable();
            $blocker = Execution::orderBlocker($order);
            Execution::require($blocker === null, $blocker ?? '');

            $plan = Execution::plan($order->execution_release_id);
            $labelStep = UnitLabelService::labelStep($plan);
            $unitSteps = Execution::unitSteps($plan);
            Execution::require($unitSteps !== [], '本工单锁定工艺路线中没有生产工序。');
            $first = $labelStep ?? $unitSteps[0];
            $allowedStations = StationAssignments::stationIds($first);
            if ($station !== null) {
                Execution::require(in_array($station, $allowedStations, true)
                    && Workstation::active()->where('tenant_id', $actor->tenant_id)->where('line_id', $order->line_id)->whereKey($station)->exists(),
                    '请选择本工单首道工序的有效候选工位。');
            }
            $batchStationId = $station ?? ($first['station'] ?? $allowedStations[0] ?? null);

            $planning = app(WorkOrderPlanService::class);
            $capacity = $planning->launchCapacity($order);
            Execution::require($quantity <= $capacity, "剩余可生成台数不足（当前还可生成 {$capacity} 台，请求 {$quantity} 台）。");
            $lots = app(LotService::class);
            if ($serials === []) {
                $purpose = $labelStep ? LotSequence::PURPOSE_UNIT_SERIAL : LotSequence::PURPOSE_PROCESS_SERIAL;
                Execution::require($lots->previewNext($order->productType, $purpose, $order->erp_project_no) !== null,
                    $labelStep ? '请配置成品 SN 发号规则，或填写指定的 SN 清单。' : '请配置过程码发号规则，或填写指定的过程码清单。');
            }

            $labels = app(UnitLabelService::class);
            $units = collect();
            $count = DB::table('execution_cards')->where('work_order_id', $order->id)->count();
            $batchCardCount = DB::table('execution_cards')->selectRaw('count(*)')->whereColumn('batch_id', 'batches.id');
            $snapshotVersion = (int) ($order->snapshot_version ?? $plan['version']);
            $batches = $order->batches()->where('snapshot_version', $snapshotVersion)
                ->whereNotIn('status', [Batch::STATUS_CANCELLED, Batch::STATUS_DONE])
                ->whereNotExists(fn ($q) => $q->from('execution_cards')
                    ->whereColumn('execution_cards.batch_id', 'batches.id')
                    ->where('execution_cards.release_id', '!=', $order->execution_release_id))
                ->orderBy('id')
                ->select('batches.*')->selectSub($batchCardCount, 'card_count')->get();
            $batchCounts = $batches->pluck('card_count', 'id')->all();
            $namespace = Uuid::fromString($baseKey);

            for ($i = 0; $i < $quantity; $i++) {
                $batch = $batches->first(fn (Batch $candidate) => $batchCounts[$candidate->id] < $candidate->target_qty);
                if ($batch === null) {
                    $batch = app(WorkOrderService::class)->createBatch($order, $capacity - $i, $batchStationId);
                    $batches->push($batch);
                    $batchCounts[$batch->id] = 0;
                }
                Execution::require(! DB::table('execution_holds')->where('batch_id', $batch->id)->whereNull('card_id')->whereNull('cleared_at')->exists(),
                    '该生产批次正处于巡检冻结。');
                $entered = $serials[$i] ?? null;
                $sn = $labelStep ? $labels->reserveSerial($order, $actor, $entered) : null;
                $psn = $sn ?? $entered ?? $lots->generate($order->productType, LotSequence::PURPOSE_PROCESS_SERIAL, $order->erp_project_no);
                if (! $labelStep) {
                    Execution::require(filled($psn) && mb_strlen($psn) <= UnitSerialisation::IDENTIFIER_MAX_LENGTH,
                        '过程码为空或过长，请核对发号规则。');
                    Execution::require(! Execution::lookup($psn, $actor), "编号 {$psn} 已被其他设备占用。");
                }
                [$unit, $cardId] = $this->createUnit($order, $batch, $psn, $sn, ++$count, $plan, preLaunched: true);
                $batchCounts[$batch->id]++;
                if ($labelStep) {
                    $unitKey = Uuid::uuid5($namespace, 'batch-unit:'.$i)->toString();
                    $labels->recordPreparation($unit, Execution::card($unit), $labelStep, $unitKey, $station, $actor);
                } else {
                    Execution::event($unit, $actor, 'unit_started', ['version' => $plan['version'], 'psn' => $psn], $batchStationId);
                }
                $planning->linkReplacement($order, $unit, $cardId, $actor);
                $units->push($unit);
            }

            if ($requestKey !== null) {
                $receipt->insert([
                    'work_order_id' => $order->id, 'request_key' => $baseKey, 'fingerprint' => $fingerprint,
                    'units' => Execution::json($units->map(fn (SerialUnit $unit) => $unit->getAttributes())->all()),
                    'launch_capacity' => $planning->launchCapacity($order),
                ]);
            }

            return $units;
        }, 3);
    }

    private function createUnit(WorkOrder $order, Batch $batch, string $psn, ?string $sn, int $ordinal, array $plan, bool $preLaunched = false): array
    {
        if ($sn !== null || $preLaunched) {
            SerialTraceService::lockProcessSerial($order->tenant_id, $psn, force: true);
            Execution::require(! SerialUnit::where('tenant_id', $order->tenant_id)->where('psn', $psn)->exists(), '该编号已用于其他整机。');
        }
        try {
            $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => $psn,
                'serial_no' => $sn, 'status' => SerialUnit::STATUS_IN_PRODUCTION, 'tenant_id' => $order->tenant_id]);
        } catch (UniqueConstraintViolationException $e) {
            Execution::require($sn === null, '该 SN 已被另一台设备占用，请核对现有记录。');
            throw $e;
        }
        Execution::claim($unit, $psn);
        $cardId = DB::table('execution_cards')->insertGetId(['release_id' => $order->execution_release_id, 'work_order_id' => $order->id, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => $ordinal, 'pre_launched' => $preLaunched, 'created_at' => now(), 'updated_at' => now()]);
        $batch->update(['status' => Batch::STATUS_IN_PROGRESS]);
        $order->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);
        if ($sn !== null) {
            $prepared = $batch->steps()->where('status', '!=', 'DONE');
            if (Execution::hasGraph($plan)) {
                $prepared->whereIn('step_number', array_column(array_filter($plan['steps'], Execution::preparationStep(...)), 'number'));
            } else {
                $prepared->where('step_number', '<', UnitLabelService::labelStep($plan)['number']);
            }
            $prepared = $prepared->update(['status' => 'DONE']);
            if ($prepared > 0) {
                $batch->promoteReadySteps();
            }
        }

        return [$unit, $cardId];
    }

    public function launchShortages(WorkOrder $order, array $plan, ?array $inventory = null): array
    {
        $inventory ??= $this->stepMaterials->forOrder($order);
        $shortages = [];
        foreach (Execution::readyAfter($plan, []) as $step) {
            array_push($shortages, ...$this->stepMaterials->shortages($plan, $step['number'], $inventory));
        }

        return $shortages;
    }

    public function assertMaterialReady(SerialUnit $unit, array $plan, array $step): void
    {
        if (! StepMaterials::stepRequiresMaterials($plan, $step['number'])) {
            return;
        }
        $this->assertNoMaterialShortages($this->stepMaterials->shortages($plan, $step['number'],
            $this->stepMaterials->forOrder($unit->workOrder), Execution::card($unit)->id));
    }

    private function assertNoMaterialShortages(array $shortages): void
    {
        Execution::require($shortages === [], '本工序已签收的合格物料不足：'.implode('、', array_map(
            fn ($row) => $row['code'].($row['revision'] === null ? '' : ' 版本 '.$row['revision']).' 缺 '.$row['short'], $shortages)));
    }

    public function station(SerialUnit $unit, int $number, int $station, User $actor, bool $repair = false, bool $forStart = false, bool $shiftSupport = false): array
    {
        Execution::authorize($actor, Execution::OPERATE);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        app(UnitLabelService::class)->assertConfirmed($card, $plan);
        $step = Execution::readyStep($card, $plan, $number);
        Execution::require($step !== null, '前序未完成或该工序已完成。');
        if ($forStart) {
            app(StationAssignments::class)->qualify($unit->workOrder, $step, $station, $actor, shiftSupport: $shiftSupport);
        } else {
            app(StationAssignments::class)->at($unit, $card, $step, $actor, $station, shiftSupport: $shiftSupport);
        }
        $this->assertAvailable($unit, $card, $plan, $step, $actor, $repair);

        return [$card, $plan, $step];
    }

    public static function allowsReworkStep(array $plan, object $work, int $number, User $actor, bool $repair = true): bool
    {
        return ($repair && $work->status === 'claimed' && $work->claimed_by === $actor->id && $work->target_step === $number)
            || ($work->status === 'awaiting_retest' && Execution::allowsRetestStep($plan, $work, $number));
    }

    private function excludeLinkedInspectionHolds(Builder $holds, object $card, object $work): void
    {
        // Repeated inspection failures keep earlier holds open until the final clearance.
        $holds->whereNot(fn ($query) => $query->where([
            'card_id' => $card->id, 'step_no' => $work->test_step, 'kind' => ProcessInspectionService::HOLD_KIND,
        ])->orWhere('id', $work->inspection_hold_id));
    }

    public function assertAvailable(SerialUnit $unit, object $card, array $plan, array $step, User $actor, bool $repair = false): void
    {
        $number = $step['number'];
        $rw = Execution::openRework($card);
        if ($rw && self::allowsReworkStep($plan, $rw, $number, $actor, $repair)) {
            Execution::assertReworkTargetFinished($card, $rw, $number);
            Execution::assertReworkHolds($unit, $card, $rw);
        } else {
            Execution::eligible($unit, $card);
        }
        $blocker = Execution::orderBlocker($unit->workOrder);
        Execution::require($blocker === null, $blocker ?? '');
    }

    public function startTerminal(SerialUnit $unit, int $number, int $station, User $actor, bool $shiftSupport = false, ?string $session = null): bool
    {
        return DB::transaction(function () use ($unit, $number, $station, $actor, $shiftSupport, $session) {
            $this->start($unit, $number, $station, $actor, 'scan', $shiftSupport, terminal: true);
            $card = Execution::card($unit);
            $step = Execution::unitStep(Execution::plan($card->release_id), $number);

            return $session !== null && ! StationTerminalWork::usesLaborClock($step)
                && app(StationAssignments::class)->claimTerminal($unit, $card, $step, $station, $actor, $session);
        }, 3);
    }

    public function start(SerialUnit $unit, int $number, int $station, User $actor, string $mode = 'manual', bool $shiftSupport = false, bool $terminal = false): void
    {
        DB::transaction(function () use ($unit, $number, $station, $actor, $mode, $shiftSupport, $terminal) {
            Execution::order($unit->work_order_id, $actor, lock: false, shiftSupport: $shiftSupport);
            $unit = Execution::lockForNoKeyUpdate(SerialUnit::query())->findOrFail($unit->id);
            [$card, $plan, $step] = $this->station($unit, $number, $station, $actor, true, true, $shiftSupport);
            $mapped = isset($step['stations']);
            $assignments = app(StationAssignments::class);
            Execution::require(! $mapped || $mode === 'scan' || $assignments->actual($card, $step) === $station, '请扫描本台整机条码登记工位开工。');
            app(RouteRequirements::class)->assertFeedersReady($card, $step);
            $sequence = app(StationActionSequence::class);
            $priorStart = StationActionSequence::pass($card, $step)->whereNotNull('started_at')->exists();
            if (! $priorStart) {
                $this->assertMaterialReady($unit, $plan, $step);
            }
            $actions = StationActionSequence::actions($step);
            $blocker = null;
            if ($actions !== []) {
                $record = $sequence->record($card, $step);
                if (! $priorStart) {
                    $record = $sequence->displayInstructions($unit, $card, $step, $actor, $record);
                }
                $blocker = $sequence->blocker($unit, $card, $step, 'timed_operation', $record);
            }
            if (! $terminal && $actions !== []) {
                if (! $step['timed'] && ($mapped || ($step['traveler']['pack_to_stock'] ?? false))) {
                    if ($assignments->actual($card, $step) === null) {
                        $assignments->claim($unit, $card, $step, $station, $actor, shiftSupport: $shiftSupport);
                    }

                    if ($assignments->actual($card, $step) === $station) {
                        return;
                    }
                }
                if ($mapped && $assignments->actual($card, $step) === null && $blocker !== null) {
                    $assignments->claim($unit, $card, $step, $station, $actor, shiftSupport: $shiftSupport);

                    return;
                }
                Execution::require($step['timed'], '本工序没有登记开工动作。');
                Execution::require($blocker === null, $blocker ?? '');
            }
            $assignments->claim($unit, $card, $step, $station, $actor, shiftSupport: $shiftSupport);
            $pass = $this->passRecord($card, $number, $actor);
            if (StationTerminalWork::usesLaborClock($step)) {
                app(ProductionTimeService::class)->start($unit, $card, $pass, $station, $actor, $mode);
            }
            if ($actions !== []) {
                if ($step['timed'] && (! $priorStart || (array_key_exists('timed_action_at', $record)
                    && $record['timed_action_at'] === null && $blocker === null))) {
                    $record['timed_action_at'] = $blocker === null ? now()->toIso8601String() : null;
                }
                if ($record !== []) {
                    $sequence->write($card, $step, $record);
                }
            }
        }, 3);
    }

    public function recordStationActions(SerialUnit $unit, int $number, int $station, array $checks, array $values, User $actor, bool $shiftSupport = false): void
    {
        [$card, , $step] = $this->station($unit, $number, $station, $actor, shiftSupport: $shiftSupport);
        app(StepCrew::class)->assertStepCrewReady($unit, $card, $step, $actor, $shiftSupport);
        Execution::require(StationActionSequence::actions($step) !== [] && ($checks !== [] || $values !== []), '请提交本工序当前待办的检查或记录。');
        app(StationActionSequence::class)->saveManual($unit, $card, $step, $station, $checks, $values, $actor);
    }

    public function installPreassembly(SerialUnit $unit, int $number, int $station, array $scans, User $actor, bool $shiftSupport = false): void
    {
        [$card, , $step] = $this->station($unit, $number, $station, $actor, true, shiftSupport: $shiftSupport);
        $sequence = app(StationActionSequence::class);
        $actions = StationActionSequence::actions($step);
        Execution::require(($actions === [] || in_array('material_bind', array_column($actions, 'kind'), true))
            && ! empty($step['traveler']['stock_feeders']), '本工序未配置通用预装件安装动作。');
        $sequence->assertReady($unit, $card, $step, 'material_bind');
        app(RouteRequirements::class)->assertFeedersReady($card, $step);
        $record = $sequence->record($card, $step);
        $record['stock_feeders'] = app(PreassemblyInventory::class)->bind($unit, $card, $step, $station, $scans, $actor, shiftSupport: $shiftSupport);
        $sequence->write($card, $step, $record);
    }

    public function returnStation(SerialUnit $unit, int $number, int $station, User $actor, string $reason, bool $shiftSupport = false): void
    {
        DB::transaction(function () use ($unit, $number, $station, $actor, $reason, $shiftSupport) {
            abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::SUPERVISE), 403);
            Execution::order($unit->work_order_id, $actor, lock: false, shiftSupport: $shiftSupport);
            $unit = Execution::lockForNoKeyUpdate(SerialUnit::query())->findOrFail($unit->id);
            $card = Execution::card($unit);
            $step = Execution::readyStep($card, Execution::plan($card->release_id), $number);
            Execution::require($step && ! Execution::openRework($card)
                && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '仅当前工序的未执行认领可退回。');
            app(StationAssignments::class)->returnUnused($unit, $card, $step, $station, $actor, $reason,
                managerOverride: Execution::can($actor, Execution::SUPERVISE));
            Execution::releaseSerialReservations($unit, [$number]);
            $pass = StationActionSequence::pass($card, $step)->first();
            if ($pass) {
                app(ProductionTimeService::class)->returnUnused($pass, $actor);
                DB::table('execution_passes')->where('id', $pass->id)->update(['started_at' => null, 'started_by' => null, 'production_record' => null]);
            }
            app(StepCrew::class)->close(DB::table(StepCrew::TABLE)->where([
                'card_id' => $card->id, 'step_no' => $number, 'cycle' => Execution::stepCycle($card, $number), 'workstation_id' => $station,
            ]), $actor, 'returned', now());
        }, 3);
    }

    private function passRecord(object $card, int $n, User $actor, ?string $startedAt = null): object
    {
        $key = ['card_id' => $card->id, 'step_no' => $n, 'cycle' => Execution::stepCycle($card, $n)];
        $q = DB::table('execution_passes')->where($key);
        $startedAt ??= now()->toDateTimeString();
        if (! $q->exists()) {
            DB::table('execution_passes')->insert([...$key, 'started_by' => $actor->id, 'started_at' => $startedAt]);
        } else {
            (clone $q)->whereNull('started_at')->update(['started_by' => $actor->id, 'started_at' => $startedAt]);
        }

        return $q->firstOrFail();
    }

    /**
     * Decide before acquiring serial_units lock whether finishing this step can
     * complete the unit and update work_orders.produced_qty. Pre-locking
     * work_orders only for terminal steps preserves work_orders -> serial_units
     * acyclic order while eliminating order-row contention on all non-final steps (R-03).
     */
    public function shouldLockOrderForFinish(SerialUnit $unit, ?int $number = null): bool
    {
        $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
        if (! $card) {
            return false;
        }
        // A retained downstream pass can make a non-leaf rework step the last one.
        if (Execution::openRework($card)) {
            return true;
        }
        if ($card->completed_at !== null) {
            return false;
        }
        $plan = Execution::plan($card->release_id);
        $pending = Execution::pendingSteps($card, $plan);
        if ($pending === []) {
            return false;
        }
        if ($number !== null && count(Execution::downstreamNumbers($plan, $number)) === 1) {
            return true;
        }
        if (! Execution::hasGraph($plan)) {
            return count($pending) === 1 && ($number === null || (int) $pending[0]['number'] === $number);
        }
        $ready = Execution::readySteps($card, $plan);
        if (count($ready) === count($pending)) {
            return true;
        }
        if ($number === null) {
            foreach ($ready as $step) {
                if (count(Execution::downstreamNumbers($plan, (int) $step['number'])) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    public function finish(SerialUnit $unit, int $number, int $station, array $checks, User $actor, array $scanned = [], array $values = [], bool $puttingAway = false, array $stockScans = [], bool $shiftSupport = false): void
    {
        DB::transaction(function () use ($unit, $number, $station, $checks, $actor, $scanned, $values, $puttingAway, $stockScans, $shiftSupport) {
            $lockOrder = $this->shouldLockOrderForFinish($unit, $number);
            $unit = app(ProcessInspectionService::class)->lockUnit($unit->id, $actor, $shiftSupport, lockOrder: $lockOrder);
            $this->complete($unit, $number, $station, $checks, $actor, $scanned, $values, $puttingAway, $stockScans, $shiftSupport);
        });
    }

    private function complete(SerialUnit $unit, int $number, int $station, array $checks, User $actor, array $scanned, array $values, bool $puttingAway, array $stockScans, bool $shiftSupport): void
    {
        $card = Execution::card($unit);
        $done = DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', $number)->whereNull('invalidated_at')->whereNotNull('finished_at')->first();
        if ($done) {
            Execution::authorize($actor, Execution::OPERATE);
            app(StationAssignments::class)->at($unit, $card, Execution::step(Execution::plan($card->release_id), $number), $actor, $station, shiftSupport: $shiftSupport);
            if ($stockScans !== []) {
                $bound = json_decode($done->production_record ?? '{}', true, 512, JSON_THROW_ON_ERROR)['stock_feeders'] ?? [];
                Execution::require(PreassemblyInventory::normalizeScans($stockScans) === PreassemblyInventory::normalizeScans($bound),
                    '这道工序已完工，扫描的预装件与已绑定记录不一致。');
            }

            return;
        }
        [$card,$plan,$step] = $this->station($unit, $number, $station, $actor, true, shiftSupport: $shiftSupport);
        app(StepCrew::class)->assertStepCrewReady($unit, $card, $step, $actor, $shiftSupport);
        if ($step['traveler']['pack_to_stock'] ?? false) {
            UnitShortageService::assertNoOpenShortages($unit);
            // Serialized subassemblies finish packing before the separate material receipt.
            $semi = ($plan['end_mode'] ?? null) === 'semi_finished';
            if ($semi) {
                app(FinishedGoodsService::class)->requireSealedPackage($unit);
            }
            Execution::require(($puttingAway || $semi) && $unit->packed_at && $card->fqc_at, '请先完成成品质检和包装，再扫描库位完成包装入库。');
        }
        $rw = Execution::openRework($card);
        Execution::require(! $rw || $rw->status === 'awaiting_retest', '请先登记返工处理结果，再继续过站。');
        $inspection = app(ProcessInspectionService::class)->evaluateGate($card, $number, Execution::stepCycle($card, $number), StationActionSequence::actions($step));
        Execution::require($inspection['ready'], $inspection['summary']);
        $sequence = app(StationActionSequence::class);
        $hasActions = StationActionSequence::actions($step) !== [];
        $actionRecord = $sequence->record($card, $step);
        $hasStock = ! empty($step['traveler']['stock_feeders']) || $stockScans !== [];
        // Respect manual prerequisites on either side of the material action.
        $manualFirst = $hasStock && $hasActions && $sequence->blocker($unit, $card, $step, 'material_bind', $actionRecord) !== null;
        if ($manualFirst) {
            $actionRecord = $sequence->saveManual($unit, $card, $step, $station, $checks, $values, $actor);
        }
        if ($hasStock) {
            $this->installPreassembly($unit, $number, $station, $stockScans ?: ($actionRecord['stock_feeders'] ?? []), $actor, $shiftSupport);
            $actionRecord = $sequence->record($card, $step);
        }
        if ($hasActions) {
            if (! $manualFirst) {
                $actionRecord = $sequence->saveManual($unit, $card, $step, $station, $checks, $values, $actor);
            }
            $sequence->assertReady($unit, $card, $step, 'finish_step', $actionRecord);
            $checks = $step['checks'];
            if ($step['sop']) {
                $checks[] = '已阅读作业指导';
            }
            $values = array_intersect_key(array_map(fn ($entry) => $entry['value'], $actionRecord['action_records'] ?? []),
                array_flip(array_column($step['traveler']['fields'] ?? [], 'key')));
        }
        $record = [...$actionRecord, ...app(RouteRequirements::class)->validateCompletion($card, $step, $scanned, $values)];
        $required = $step['checks'];
        if ($step['sop']) {
            $required[] = '已阅读作业指导';
        }
        Execution::require(! array_diff($required, $checks) && ! array_diff($checks, $required), '尚未逐项确认锁定的工序要求。');
        // lockUnit holds the order lock. Use the very same instant for the gate and the pass.
        $finishedAt = now();
        $blockers = $this->completionBlockers($unit, $card, $plan, $step, actor: $actor, shiftSupport: $shiftSupport,
            finishedAt: $finishedAt->toDateTimeString());
        Execution::require($blockers === [], $blockers[0] ?? '');
        $pass = $this->passRecord($card, $number, $actor, $finishedAt->toDateTimeString());
        app(ProductionTimeService::class)->finish($unit, $card, $pass, $station, $actor, $finishedAt);
        DB::table('execution_passes')->where('id', $pass->id)->update(['finished_at' => $finishedAt, 'finished_by' => $actor->id, 'checks' => Execution::json($checks), 'production_record' => Execution::json($record)]);
        if (ProcessInspectionService::sheets(StationActionSequence::actions($step)) !== []) {
            DB::table(MobilePhotoTokenService::TABLE)->where(['card_id' => $card->id, 'step_no' => $number, 'cycle' => $pass->cycle])
                ->whereNull('revoked_at')->update(['revoked_at' => $finishedAt, 'updated_at' => $finishedAt]);
        }
        app(StationAssignments::class)->finish($card, $step, $finishedAt);
        if ($rw && ($rw->test_step === $number || in_array($number, Execution::reworkSteps($rw) ?? [], true))) {
            app(UnitQualityService::class)->completeFqcRework($card, $rw, $actor);
        }
        $batchStep = $unit->batch->steps()->where('step_number', $number)->first();
        Execution::event($unit, $actor, 'unit_step_completed', ['step' => $number, 'cycle' => $pass->cycle, 'checks' => $checks], $station, $batchStep);
        $completedUnit = false;
        if (Execution::pendingSteps($card, $plan) === []) {
            DB::table('execution_cards')->where('id', $card->id)->update(['completed_at' => $finishedAt, 'updated_at' => $finishedAt]);
            $unit->update(['produced_at' => $finishedAt]);
            $completedUnit = true;
        }
        if ($completedUnit) {
            $this->refreshProgress($unit->workOrder, $unit->batch);
        } else {
            $this->refreshSingleBatchStep($unit->batch, $number);
        }
        app(LinesideWarehouseService::class)->backflush($unit, $card, $plan, $number, $actor);
    }

    public function materialProgress(SerialUnit $unit, array $plan, int $number, ?array $inventory = null, bool $includeIdentifiers = false): array
    {
        if (! StepMaterials::stepRequiresMaterials($plan, $number)) {
            return [];
        }

        return $this->stepMaterials->progress($plan, $number, $unit->id, $inventory ?? $this->stepMaterials->forUnit($unit->workOrder, $unit), $includeIdentifiers);
    }

    public function completionBlockers(SerialUnit $unit, object $card, array $plan, array $step, ?array $inventory = null, ?User $actor = null, bool $shiftSupport = false, ?string $finishedAt = null): array
    {
        $key = ['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number'])];
        $blockers = [];
        $actions = StationActionSequence::actions($step);
        $inspection = app(ProcessInspectionService::class)->evaluateGate($card, $step['number'], $key['cycle'], $actions);
        if (! $inspection['ready']) {
            $blockers[] = $inspection['summary'];
        }
        if (ProcessInspectionService::sheets($actions) !== []) {
            if (Execution::holds($card)->where([
                'card_id' => $card->id, 'step_no' => $step['number'], 'kind' => ProcessInspectionService::HOLD_KIND,
            ])->exists()) {
                $blockers[] = '质量人员须先解除过程检验冻结后方可继续作业。';
            } elseif ($inspection['ready'] && ($blocker = app(UnitQualityService::class)->inspectionReleaseBlocker($card, $step['number'], $key['cycle'], $actions))) {
                $blockers[] = $blocker;
            }
        }
        if (Execution::holds($card)->where(['card_id' => $card->id, 'step_no' => $step['number'], 'kind' => 'ipqc'])
            ->whereIn('id', DB::table('execution_reworks')->where('card_id', $card->id)->whereNull('closed_at')->select('inspection_hold_id'))->exists()) {
            $blockers[] = '质量人员须先完成本轮 IPQC 复检并解除冻结后方可完工过站。';
        }
        if (! $unit->serial_no && in_array(self::BIND_FINAL_SN, array_column($actions, 'kind'), true)) {
            $blockers[] = '完工前须先绑定并复扫确认整机最终序列号。';
        }
        if (UnitLabelService::required($plan) && ! app(UnitLabelService::class)->record($card)?->confirmed_at) {
            $blockers[] = UnitLabelService::BLOCKER;
        }
        if (isset($step['stations']) && ! app(StationAssignments::class)->actual($card, $step)) {
            $blockers[] = '等待在合格工位扫描整机开工。';
        }
        if ($step['timed'] && ! DB::table('execution_passes')->where($key)->whereNull('invalidated_at')->whereNotNull('started_at')->exists()) {
            $blockers[] = '等待登记本工位开工。';
        }
        try {
            app(StepCrew::class)->assertStepCrewReady($unit, $card, $step, $actor, $shiftSupport);
        } catch (ValidationException $exception) {
            $blockers[] = $exception->errors()['execution'][0];
        }
        $packing = $step['traveler']['pack_to_stock'] ?? false;
        if ($packing) {
            try {
                app(UnitShortageService::class)->assertNoOpenShortages($unit);
            } catch (ValidationException $exception) {
                $blockers[] = $exception->errors()['execution'][0];
            }
        }
        foreach ($this->materialProgress($unit, $plan, $step['number'], $inventory) as $material) {
            if ($material['invalid']) {
                $blockers[] = $material['code'].' 有版本不符或未放行的在装件，请核对。';
            }
            $authorized = $packing ? 0.0 : $material['authorized_short_qty'];
            if ($material['required'] !== round($material['installed'] + $authorized, 4)) {
                $blockers[] = $material['code'].' 应装 '.$material['required'].'，已装 '.$material['installed']
                    .($authorized > 0 ? '，已授权欠料 '.$authorized : '').'。';
            }
        }
        if ($step['test']) {
            $work = Execution::openRework($card);
            $hold = Execution::holds($card)->where('kind', '!=', 'fqc');
            // A linked inspection hold remains active until its own step is rechecked.
            if ($work?->inspection_hold_id && $work->status === 'awaiting_retest' && $step['number'] !== $work->test_step
                && Execution::allowsRetestStep($plan, $work, $step['number'])) {
                $this->excludeLinkedInspectionHolds($hold, $card, $work);
            }
            $hold = $hold->where(function ($q) use ($plan, $step) {
                $q->where('kind', '!=', 'test');
                if (! Execution::hasGraph($plan)) {
                    $q->orWhere('step_no', '<=', $step['number']);
                } else {
                    $q->orWhereIn('step_no', [...Execution::predecessorNumbers($plan, $step['number']), $step['number']]);
                }
            })->exists();
            if (! TestReportService::requirementsMet($card, $step) || $hold) {
                $blockers[] = '等待本工位的合格测试结果。';
            }
        }
        if ($reason = IpqcRequirement::check($card, $step, $key['cycle'], $finishedAt)) {
            $blockers[] = '等待质量员完成'.$reason.'。';
        }

        return $blockers;
    }

    public function refreshProgress(WorkOrder $order, Batch $batch): void
    {
        $order = Execution::lockForNoKeyUpdate(WorkOrder::whereKey($order->id))->firstOrFail();
        $this->refreshBatchProgress($order, $batch);
        $completed = WorkOrderPlanService::completedCards($order);
        $total = $completed->count();
        $updates = ['produced_qty' => $total];
        // A route without a packing step can finish before replenishment. Keep the
        // order open for warehouse issues until its last shortage is resolved.
        if (! in_array($order->status, [...WorkOrder::HELD_STATUSES, ...WorkOrder::TERMINAL_STATUSES], true)
            && in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true)
            && $total >= $order->planned_qty
            && ! WorkOrderPlanService::completedCardsHaveOpenShortages($order)) {
            $updates['status'] = WorkOrder::STATUS_DONE;
        }
        $order->update($updates);
    }

    /**
     * Targeted single-step refresh for non-final step completions: updates only
     * the finished step's batch_steps row without locking work_orders or batches (R-03).
     */
    private function refreshSingleBatchStep(Batch $batch, int $stepNumber): void
    {
        $step = Execution::lockForNoKeyUpdate($batch->steps()->where('step_number', $stepNumber))->first();
        if (! $step || $step->status === 'SKIPPED') {
            return;
        }
        $count = DB::table('execution_passes as p')
            ->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->where('c.batch_id', $batch->id)
            ->where('p.step_no', $stepNumber)
            ->whereNull('p.invalidated_at')
            ->whereNotNull('p.finished_at')
            ->count();
        $step->update([
            'passed_qty' => $count,
            'status' => $count >= $batch->target_qty ? 'DONE' : ($count > 0 ? 'IN_PROGRESS' : 'READY'),
        ]);
    }

    public function refreshBatchProgress(WorkOrder $order, Batch $batch): void
    {
        $batch = Execution::lockForNoKeyUpdate(Batch::whereKey($batch->id))->firstOrFail();
        $cards = DB::table('execution_cards')->where('batch_id', $batch->id);
        $release = (clone $cards)->value('release_id');
        $plan = $release ? Execution::plan($release) : null;
        $labelStep = $plan ? UnitLabelService::labelStep($plan) : null;
        $graph = $plan && Execution::hasGraph($plan);
        $unitNumbers = $graph ? array_column(Execution::unitSteps($plan), 'number') : [];
        $countsByStep = DB::table('execution_passes as p')
            ->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->where('c.batch_id', $batch->id)
            ->whereNull('p.invalidated_at')
            ->whereNotNull('p.finished_at')
            ->groupBy('p.step_no')
            ->selectRaw('p.step_no, count(*) as total')
            ->pluck('total', 'p.step_no');
        foreach ($batch->steps as $step) {
            if ($step->status === 'SKIPPED' || ($graph
                ? ! in_array($step->step_number, $unitNumbers, true)
                : $labelStep && $step->step_number < $labelStep['number'])) {
                continue;
            }
            $count = (int) $countsByStep->get($step->step_number, 0);
            $step->update(['passed_qty' => $count, 'status' => $count >= $batch->target_qty ? 'DONE' : ($count > 0 ? 'IN_PROGRESS' : 'READY')]);
        }
        $produced = WorkOrderPlanService::completedCards($order)->where('c.batch_id', $batch->id)->count();
        $settled = app(WorkOrderPlanService::class)->settledBatchCards($batch);
        $batchUpdates = ['produced_qty' => $produced];
        if ($batch->status !== Batch::STATUS_CANCELLED) {
            $batchUpdates['status'] = $settled >= $batch->target_qty ? Batch::STATUS_DONE : Batch::STATUS_IN_PROGRESS;
        }
        $batch->update($batchUpdates);
    }

    public function bindingStep(SerialUnit $unit, object $card, array $plan, array $context, User $actor): array
    {
        $ready = Execution::readySteps($card, $plan);
        $number = isset($context['step_number']) ? (int) $context['step_number'] : null;
        if (! empty($context['batch_step_id'])) {
            $batchNumber = $unit->batch->steps()->whereKey($context['batch_step_id'])->value('step_number');
            Execution::require($batchNumber && ($number === null || $number === $batchNumber), '部件工序与本台生产批次或工位不符。');
            $number = $batchNumber;
        }
        if ($number !== null) {
            $ready = array_values(array_filter($ready, fn (array $step) => $step['number'] === $number));
        } elseif (Execution::hasGraph($plan)) {
            $station = (int) ($context['workstation_id'] ?? $actor->workstation_id);
            $assignments = app(StationAssignments::class);
            $ready = array_values(array_filter($ready, fn (array $step) => $assignments->actual($card, $step) === $station));
        }
        // Only the locked model passed by UnitShortageService can target a completed
        // pass. Plain scanner input (including a shortage id) cannot reopen a step.
        $shortage = $context['shortage'] ?? null;
        if ($shortage instanceof ExecutionUnitShortage) {
            Execution::require($shortage->exists && $shortage->status === ExecutionUnitShortage::STATUS_OPEN
                && $shortage->tenant_id === $actor->tenant_id && (int) $shortage->serial_unit_id === $unit->id
                && (int) $shortage->card_id === (int) $card->id && (int) $shortage->step_no === $number,
                '欠料记录与当前设备、工序或轮次不符。');
            if ($ready === []) {
                $step = Execution::unitStep($plan, $number);
                Execution::require(UnitShortageService::hasRetainedPass($shortage),
                    '尚未到达欠料工序，不能提前补料。');

                return $step;
            }
            Execution::require((int) $shortage->cycle === Execution::stepCycle($card, $number), '欠料记录与当前设备、工序或轮次不符。');
        }
        Execution::require(count($ready) === 1, '请确认本台在当前工位已到达指定工序，再扫码绑定。');

        return $ready[0];
    }

    public function verifyBinding(SerialUnit $unit, ?MaterialLot $lot, ?SerialUnit $component, array $context, User $actor, bool $already, bool $shiftSupport = false): ?string
    {
        return $this->verifyBindingDetailed($unit, $lot, $component, $context, $actor, $already, $shiftSupport)['revision'];
    }

    /** @return array{revision: ?string, item: array, approval: ?object} */
    public function verifyBindingDetailed(SerialUnit $unit, ?MaterialLot $lot, ?SerialUnit $component, array $context, User $actor, bool $already, bool $shiftSupport = false): array
    {
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $actual = $lot?->material_id ?? $component?->material_id;
        Execution::require($actual && (! isset($context['material_id']) || (int) $context['material_id'] === (int) $actual), '部件未登记或所选物料与实际条码不符。');
        $next = $this->bindingStep($unit, $card, $plan, $context, $actor);
        $revision = $lot ? $this->materials->revision($lot) : ($component?->extra_data['revision'] ?? null);
        $approvalId = isset($context['substitute_approval_id']) ? (int) $context['substitute_approval_id'] : null;
        $approval = $approvalId === null ? null : $this->substitutes->match(
            $unit->workOrder, $card->release_id, $approvalId, (int) $actual, $revision, $next['number']
        );
        $item = $approval
            ? $this->substitutes->line($plan, $next['number'], $approval->primary_material_id, $approval->primary_revision)
            : $this->substitutes->line($plan, $next['number'], (int) $actual, $revision);
        Execution::require((bool) $item, '实物料号或版本与当前锁定工序不符。存在差异时请注明原因，交工艺按原渠道办理。');
        Execution::require(Execution::requiresMaterialBinding($item), '此物料无须逐台扫码安装。');
        $shortage = $context['shortage'] ?? null;
        $resolving = $shortage instanceof ExecutionUnitShortage;
        app(RouteRequirements::class)->assertFeedersReady($card, $next, $resolving ? (int) $shortage->cycle : null);
        $station = (int) ($context['workstation_id'] ?? $actor->workstation_id);
        if ($resolving) {
            $manager = UnitShortageService::canAuthorize($actor);
            abort_unless(Execution::can($actor, Execution::OPERATE) || $manager, 403);
            Execution::require((int) $item['id'] === (int) $shortage->material_id && $item['revision'] === $shortage->material_revision,
                '扫码物料或替代批准与待补物料及版本不符。');
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            app(StationAssignments::class)->at($unit, $card, $next, $actor, $station,
                critical: $manager ? false : null, shiftSupport: $manager || $shiftSupport,
                requireCraft: ! $manager, requireCertifications: ! $manager);
            $this->assertAvailable($unit, $card, $plan, $next, $actor, true);
        } else {
            $this->station($unit, $item['step'], $station, $actor, true, shiftSupport: $shiftSupport);
        }
        $qty = (float) ($context['quantity'] ?? 1);
        Execution::require($qty > 0 && is_finite($qty) && round($qty, 4) === $qty, '绑定数量无效。');
        $inventory = $this->stepMaterials->forOrder($unit->workOrder, reserveActive: ! $resolving);
        $progress = collect($this->stepMaterials->progress($plan, $next['number'], $unit->id, $inventory))->first(fn ($row) => (int) $row['id'] === (int) $item['id'] && $row['revision'] === $item['revision']);
        if ($lot) {
            if ($approval !== null) {
                // A recorded serial requirement wins over batch transfers in the same signed pool.
                $frozen = $this->materials->signedBindingTransfers($unit->work_order_id)
                    ->where('t.material_lot_id', $lot->id)->where('t.substitute_approval_id', $approvalId)
                    ->where('t.release_id', $card->release_id)->whereNotNull('t.requires_serial')
                    ->orderByDesc('t.requires_serial')->value('t.requires_serial');
                $requiresSerialScan = $frozen === null ? $lot->material?->tracking_type === 'serial' : (bool) $frozen;
            } else {
                $requiresSerialScan = Execution::captureMode($item, $lot->material?->tracking_type) === 'serial';
            }
            Execution::require(! $requiresSerialScan || ($component && $qty === 1.0), '序列号物料须逐件扫描已登记的零件 SN。');
            Execution::require(in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true), '在装件来源批次已被隔离或拒收。');
            $signed = $this->materials->netSigned($unit->work_order_id, $lot->id, $approvalId, $card->release_id);
            $used = $this->materials->used($unit->work_order_id, $lot->id, $approvalId, $card->release_id);
            Execution::require(MaterialHandoffService::decimilliunits($signed) >= MaterialHandoffService::decimilliunits($used)
                + ($already ? 0 : MaterialHandoffService::decimilliunits($qty)), '该批次未按此用途签收或签收量不足。');
        } else {
            Execution::require(($component->extra_data['revision'] ?? null) === $item['revision']
                && $component->status === SerialUnit::STATUS_COMPLETED, '子件版本或完工状态不符。');
            Execution::require($already, '本工序零件须先办理对应批次的发料和实收签收。');
        }
        $equivalent = $approval ? $this->substitutes->equivalent($approval, $qty) : $qty;
        Execution::require($progress['invalid'] === 0 && round($progress['installed'] + ($already ? 0 : $equivalent), 4) <= $progress['required'], '请核对单台 BOM 安装数量和在装件。');
        if (! $already) {
            if (! $resolving) {
                Execution::require(round($progress['installed'] + $equivalent + $progress['authorized_short_qty'], 4) <= $progress['required'],
                    '该数量已授权欠料放行，请从欠料记录扫码补料。');
            }
            app(StationActionSequence::class)->assertReady($unit, $card, $next, 'material_bind');
            if (! $resolving) {
                $this->assertNoMaterialShortages($this->stepMaterials->shortages($plan, $next['number'], $inventory, $card->id));
            }
            $this->stepMaterials->assertDraw($item, $card, $inventory, $approval, $equivalent);
        }

        return ['revision' => $revision, 'item' => $item, 'approval' => $approval];
    }

    public function verifyFinalAssembly(SerialUnit $unit, array $plan): void
    {
        app(UnitShortageService::class)->assertNoOpenShortages($unit);
        $inventory = $this->stepMaterials->forUnit($unit->workOrder, $unit);
        foreach ($plan['steps'] as $step) {
            foreach ($this->stepMaterials->progress($plan, $step['number'], $unit->id, $inventory) as $item) {
                Execution::require($item['invalid'] === 0 && $item['installed'] === $item['required'], '实际在装数量、批次状态或版本与锁定 BOM 不一致。');
            }
        }
        foreach ($unit->components()->installed()->with('materialLot')->get() as $bound) {
            if ($lot = $bound->materialLot) {
                Execution::require(in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
                    && ! MaterialLotStopService::isStopped($lot->id), '在装件的来源批次已被冻结或拒收。');
            }
        }
    }

    public function removalStation(SerialUnitComponent $component, object $card, array $plan, User $actor): ?int
    {
        $unit = $component->unit;
        if ($component->unbound_at || $unit->packed_at || in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)
            || ! Execution::can($actor, Execution::OPERATE)) {
            return null;
        }
        try {
            $number = $this->removalStep($component, $plan);
            $step = Execution::readyStep($card, $plan, $number);
            $station = $step ? app(StationAssignments::class)->actual($card, $step) : null;
            if ($station) {
                $this->station($unit, $number, $station, $actor, true);
            }

            return $station;
        } catch (ValidationException) {
            return null;
        }
    }

    private function removalStep(SerialUnitComponent $component, array $plan): int
    {
        $approval = $component->substitute_approval_id
            ? DB::table('execution_substitute_approvals')->find($component->substitute_approval_id)
            : null;
        $material = $approval->primary_material_id ?? $component->material_id;
        Execution::require($material !== null, '该组件缺少锁定 BOM 物料记录。');

        return $this->materials->item($plan, $material, $component->batchStep?->step_number)['step'];
    }

    public function verifyRemoval(SerialUnitComponent $component, User $actor, ?int $station, string $reason, bool $shiftSupport = false, bool $qualityRegistration = false): void
    {
        $unit = $component->unit;
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $number = $this->removalStep($component, $plan);
        if ($qualityRegistration) {
            Execution::authorize($actor, Execution::QUALITY);
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            $step = Execution::readyStep($card, $plan, $number);
            Execution::require($step !== null, '前序未完成或该工序已完成。');
            Execution::require($station && app(StationAssignments::class)->actual($card, $step) === $station,
                '请在本台本工序实际认领的工位办理。');
            Execution::require(Workstation::active()->where('tenant_id', $actor->tenant_id)
                ->where('line_id', $unit->workOrder->line_id)->whereKey($station)->exists(), '工位未启用或不属于本工单产线。');
            $this->assertAvailable($unit, $card, $plan, $step, $actor, true);
        } else {
            $this->station($unit, $number, (int) $station, $actor, true, shiftSupport: $shiftSupport);
        }
        Execution::require(trim($reason) !== '', '拆件必须登记原因。');
    }
}
