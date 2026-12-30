<?php

namespace App\Services\Execution;

use App\Enums\ChangeEffectivePoint;
use App\Enums\ChangeRequestStatus;
use App\Enums\WorkOrderStopType;
use App\Models\Batch;
use App\Models\ExecutionBadPartCase;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Services\Quality\MaterialLotStopService;
use App\Services\WorkOrder\ChangeRequestService;
use App\Services\WorkOrder\WorkOrderService;
use App\Services\WorkOrder\WorkOrderSnapshotService;
use App\Services\WorkOrder\WorkOrderStopService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EngineeringChangeService
{
    public static function isSerialChange(WorkOrderChangeRequest $request): bool
    {
        return DB::table('execution_engineering_changes')->where('change_request_id', $request->id)->exists();
    }

    public function hasPending(WorkOrder $order): bool
    {
        return $this->requestFor($order, true) !== null;
    }

    public function wasWithdrawnForStop(WorkOrder $order, int $stopId): bool
    {
        return $order->changeRequests()->where('work_order_stop_id', $stopId)
            ->whereIn('id', DB::table('execution_engineering_changes')->select('change_request_id'))
            ->whereIn('status', [ChangeRequestStatus::Cancelled, ChangeRequestStatus::Rejected])->exists();
    }

    public function propose(WorkOrder $order, ProductRevision $revision, string $reason, User $actor): WorkOrderChangeRequest
    {
        Execution::authorize($actor, Execution::ENGINEER);

        return DB::transaction(function () use ($order, $revision, $reason, $actor) {
            $order = Execution::order($order->id, $actor);
            $open = $this->requestFor($order, true);
            if ($open) {
                Execution::require((int) $open->proposedChanges()['product_revision_id'] === $revision->id
                    && $open->reason === $reason, '该工单已有待处理的工程变更。');

                return $open;
            }
            $status = $order->status;
            Execution::require($order->execution_release_id && in_array($status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS, WorkOrder::STATUS_PAUSED], true), '请选择已接收、在制或暂停的逐台工单。');
            $previous = $order->execution_release_id;
            $native = app(WorkOrderService::class)->rebuildProcessSnapshot($order->product_type_id, [$revision->process_template_id], $revision->id);
            $order->process_snapshot = $native;
            $target = app(ReleaseService::class)->release($order, $revision, $actor, $reason);
            $snapshot = $order->process_snapshot;
            $order->refresh();
            $targetPlan = Execution::plan($target);
            $previousPlan = Execution::plan($previous);
            $this->assertGraphChangeAllowed($order, $previousPlan, $targetPlan);
            $impact = $this->impact($order, $targetPlan);
            Execution::require($this->boundary($previousPlan, $targetPlan) !== null || $previousPlan['revision'] !== $targetPlan['revision'], '没有需要发布到该工单的工程变更。');

            $stop = $status === WorkOrder::STATUS_IN_PROGRESS
                ? app(WorkOrderStopService::class)->stop($order, ['type' => WorkOrderStopType::EngineeringChange, 'reason' => $reason, 'requires_change' => true], $actor)
                : null;
            if (! $stop) {
                $order->update(['status' => WorkOrder::STATUS_CHANGE_HOLD]);
            }
            $requests = app(ChangeRequestService::class);
            $request = $requests->create($order, ['title' => '逐台工程变更', 'reason' => $reason,
                'proposed' => ['product_revision_id' => $revision->id], 'work_order_stop_id' => $stop?->id], $actor);
            DB::table('execution_engineering_changes')->insert(['change_request_id' => $request->id,
                'previous_release_id' => $previous, 'target_release_id' => $target, 'target_snapshot' => Execution::json($snapshot),
                'prior_order_status' => $status, 'quality_required' => $this->qualityProfile($previousPlan) !== $this->qualityProfile($targetPlan),
                'impact' => Execution::json($impact)]);

            return $requests->submit($request, $actor);
        });
    }

    public function qualitySign(WorkOrderChangeRequest $request, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        DB::transaction(function () use ($request, $actor) {
            $order = Execution::order($request->work_order_id, $actor);
            $request = WorkOrderChangeRequest::lockForUpdate()->findOrFail($request->id);
            $change = $this->change($request);
            Execution::require(! $request->status->isTerminal() && $change->quality_required
                && $request->requested_by_id !== $actor->id && $order->isOnChangeHold(), '仅独立质量人员可签署待实施的检验或放行变更。');
            if (! $change->quality_signed_at) {
                DB::table('execution_engineering_changes')->where('change_request_id', $request->id)
                    ->update(['quality_signed_by' => $actor->id, 'quality_signed_at' => now()]);
            }
        });
    }

    public function applyLocked(WorkOrderChangeRequest $request, WorkOrder $order, User $actor, array $data): WorkOrderChangeRequest
    {
        abort_unless($actor->can('apply', $request), 403);
        $change = $this->change($request);
        Execution::require($order->isOnChangeHold() && $order->execution_release_id === $change->previous_release_id, '工单已切换或已退出本次变更冻结。');
        Execution::require(! $change->quality_required || $change->quality_signed_at, '本变更影响检验或放行，须先独立质量签署。');
        Execution::require((bool) ($data['confirm_units'] ?? false), '请确认逐台影响及处置后再应用。');
        $release = DB::table('execution_releases')->where('id', $change->target_release_id)->firstOrFail();
        $plan = Execution::plan($release->id);
        $this->assertGraphChangeAllowed($order, Execution::plan($change->previous_release_id), $plan);
        $impact = $this->impact($order, $plan);
        $migrating = collect($data['migrate_cards'] ?? [])->map(fn ($id) => (int) $id)->unique();
        Execution::require($migrating->diff(collect($impact)->where('can_migrate', true)->pluck('card'))->isEmpty(), '部分选定设备已有工程变更点或后续工序的作业证据，请重新核对。');
        Execution::require(hash_equals($this->impactToken($impact), (string) ($data['impact_token'] ?? '')), '逐台实际进度已更新，请刷新核对后再提交。');

        $snapshot = json_decode($change->target_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $version = app(WorkOrderSnapshotService::class)->createVersion($order, $snapshot, ChangeEffectivePoint::NextBatch,
            $request, $actor, executionRelease: $release);
        $batch = $migrating->isNotEmpty()
            ? app(WorkOrderService::class)->createBatch($order, $migrating->count(), $plan['steps'][0]['station']) : null;
        $priorGraphBatches = [];

        foreach ($impact as $unitImpact) {
            $unit = SerialUnit::lockForUpdate()->findOrFail($unitImpact['unit']);
            $card = Execution::card($unit);
            $operation = $migrating->contains($card->id) ? 'migrated' : ($unitImpact['state'] === 'affected' ? 'held' : 'retained');
            $holdId = null;
            if ($operation === 'migrated') {
                DB::table('execution_cards')->where('id', $card->id)->update(['release_id' => $release->id, 'batch_id' => $batch->id, 'updated_at' => now()]);
                $unit->update(['batch_id' => $batch->id]);
                if (isset($unitImpact['changed_steps'])) {
                    $priorGraphBatches[] = $card->batch_id;
                }
            } elseif ($operation === 'held') {
                $holdId = DB::table('execution_holds')->insertGetId(['batch_id' => $card->batch_id, 'card_id' => $card->id,
                    'kind' => 'engineering_change', 'step_no' => $unitImpact['impact_step'] ?? $unitImpact['boundary'] ?? 0, 'reason' => $request->code.' '.$request->reason,
                    'raised_by' => $actor->id, 'created_at' => now()]);
            }
            DB::table('execution_engineering_unit_dispositions')->insert(['change_request_id' => $request->id,
                'card_id' => $card->id, 'prior_release_id' => $card->release_id, 'prior_batch_id' => $card->batch_id, 'hold_id' => $holdId, 'disposition' => $operation]);
            Execution::event($unit, $actor, 'engineering_change_'.$operation, ['request' => $request->code,
                'old_release' => $card->release_id, 'new_release' => $operation === 'migrated' ? $release->id : null,
                'change_step' => $unitImpact['impact_step'] ?? $unitImpact['boundary'],
                ...(isset($unitImpact['changed_steps']) ? ['changed_steps' => $unitImpact['changed_steps']] : [])]);
        }

        $this->closeUnusedBatchCapacity($order, $batch);
        foreach (array_chunk(array_unique($priorGraphBatches), 500) as $ids) {
            foreach ($order->batches()->whereIn('id', $ids)->where('status', '!=', Batch::STATUS_CANCELLED)->get() as $priorBatch) {
                app(UnitProductionService::class)->refreshBatchProgress($order, $priorBatch);
            }
        }
        if ($batch) {
            app(UnitProductionService::class)->refreshBatchProgress($order, $batch);
        }
        DB::table('execution_engineering_changes')->where('change_request_id', $request->id)->update(['impact' => Execution::json($impact)]);
        $request->update(['status' => ChangeRequestStatus::Applied, 'previous_values' => ['release_id' => $change->previous_release_id],
            'resulting_snapshot_version' => $version->version, 'applied_by_id' => $actor->id, 'applied_at' => now()]);
        $this->leaveHold($request, $order, $change, $actor, true);

        return $request->fresh();
    }

    public function withdraw(WorkOrderChangeRequest $request, User $actor, ?string $rejectionReason = null): WorkOrderChangeRequest
    {
        return DB::transaction(function () use ($request, $actor, $rejectionReason) {
            $order = Execution::order($request->work_order_id, $actor);
            $request = WorkOrderChangeRequest::lockForUpdate()->findOrFail($request->id);
            $next = $rejectionReason === null ? ChangeRequestStatus::Cancelled : ChangeRequestStatus::Rejected;
            Execution::require($request->status->canTransitionTo($next), '该工程变更当前不可撤回或驳回。');
            abort_unless($rejectionReason === null ? ($request->requested_by_id === $actor->id && Execution::can($actor, Execution::ENGINEER)) || $actor->can('cancel', $request)
                : $actor->can('reject', $request), 403);
            $request->update(['status' => $next, ...($rejectionReason === null ? [] : ['rejected_by_id' => $actor->id,
                'rejected_at' => now(), 'rejection_reason' => $rejectionReason])]);
            $this->leaveHold($request, $order, $this->change($request), $actor, false);

            return $request->fresh();
        });
    }

    public function resolve(WorkOrderChangeRequest $request, array $input, User $actor): void
    {
        DB::transaction(function () use ($request, $input, $actor) {
            $order = Execution::order($request->work_order_id, $actor);
            Execution::require($request->status === ChangeRequestStatus::Applied, '请先应用工程变更。');
            $decision = DB::table('execution_engineering_unit_dispositions')->where('change_request_id', $request->id)
                ->where('card_id', $input['card_id'])->where('disposition', 'held')->lockForUpdate()->firstOrFail();
            $change = $this->change($request);
            $impact = collect(json_decode($change->impact, true, 512, JSON_THROW_ON_ERROR))->firstWhere('card', $decision->card_id);
            $quality = $change->quality_required || $impact['inspected'] || $input['resolution'] === 'retest';
            abort_unless($quality ? Execution::can($actor, Execution::QUALITY) : $actor->can('apply', $request), 403);
            if ($decision->resolution) {
                Execution::require($decision->resolution === $input['resolution'] && $decision->notes === $input['notes'], '本台已有已确认的工程处置。');

                return;
            }
            $unit = SerialUnit::lockForUpdate()->findOrFail($impact['unit']);
            DB::table('execution_holds')->where('id', $decision->hold_id)->update(['cleared_by' => $actor->id, 'cleared_at' => now(), 'clear_reason' => $input['notes']]);
            if ($input['resolution'] === 'retest') {
                $blocker = Execution::orderBlocker($order);
                Execution::require($blocker === null, $blocker ?? '');
                app(UnitQualityService::class)->openRework($unit, (int) $input['target_step'], (int) $input['test_step'], $input['notes'], $actor);
            }
            DB::table('execution_engineering_unit_dispositions')->where('id', $decision->id)->update(['resolution' => $input['resolution'],
                'notes' => $input['notes'], 'resolved_by' => $actor->id, 'resolved_at' => now()]);
            Execution::event($unit, $actor, 'engineering_disposition_confirmed', ['request' => $request->code,
                'decision' => $input['resolution'], 'notes' => $input['notes']]);
        });
    }

    public function workbench(WorkOrder $order, ?int $selected = null): ?array
    {
        $history = $order->changeRequests()->whereIn('id', DB::table('execution_engineering_changes')->select('change_request_id'));
        $request = $selected ? (clone $history)->findOrFail($selected) : $this->requestFor($order);
        if (! $request) {
            return null;
        }
        $change = $this->change($request);
        $prior = Execution::plan($change->previous_release_id);
        $plan = Execution::plan($change->target_release_id);
        $impact = $request->status->isTerminal() ? json_decode($change->impact, true, 512, JSON_THROW_ON_ERROR) : $this->impact($order, $plan);
        $dispositions = DB::table('execution_engineering_unit_dispositions')->where('change_request_id', $request->id)
            ->get(['card_id', 'disposition', 'resolution', 'notes'])->keyBy('card_id');

        return ['id' => $request->id, 'code' => $request->code, 'status' => $request->status->value, 'reason' => $request->reason,
            'requested_by' => $request->requested_by_id, 'quality_required' => (bool) $change->quality_required, 'quality_signed' => (bool) $change->quality_signed_at,
            'prior_revision' => $prior['revision'], 'prior_version' => $prior['version'], 'boundary' => $this->boundary($prior, $plan),
            'unlaunched' => app(WorkOrderPlanService::class)->launchCapacity($order), 'history' => $history->latest('id')->get(['id', 'code', 'status']),
            'target_revision' => $plan['revision'], 'target_version' => $plan['version'], 'impact_token' => $this->impactToken($impact),
            'units' => collect($impact)->map(fn ($row) => [...$row, 'disposition' => $dispositions->get($row['card'])])->all()];
    }

    private function requestFor(WorkOrder $order, bool $open = false): ?WorkOrderChangeRequest
    {
        return $order->changeRequests()->whereIn('id', DB::table('execution_engineering_changes')->select('change_request_id'))
            ->when($open, fn ($query) => $query->whereIn('status', [ChangeRequestStatus::Submitted, ChangeRequestStatus::Approved]))->latest('id')->first();
    }

    private function change(WorkOrderChangeRequest $request): object
    {
        return DB::table('execution_engineering_changes')->where('change_request_id', $request->id)->firstOrFail();
    }

    private function assertGraphChangeAllowed(WorkOrder $order, array $prior, array $target): void
    {
        if (Execution::hasGraph($prior) || Execution::hasGraph($target)) {
            Execution::require(! PreassemblyInventory::isBranchOrder($order->id), '预装批次已锁定支线版本，请另行下达新版本的预装批次。');
        }
    }

    private function leaveHold(WorkOrderChangeRequest $request, WorkOrder $order, object $change, User $actor, bool $applied): void
    {
        if ($change->prior_order_status !== WorkOrder::STATUS_IN_PROGRESS) {
            $order->update(['status' => $change->prior_order_status]);

            return;
        }
        if (! $applied) {
            $order->update(['status' => WorkOrder::STATUS_PAUSED]);

            return;
        }
        app(WorkOrderStopService::class)->resume($order, ['change_request_id' => $request->id], $actor);
    }

    private function closeUnusedBatchCapacity(WorkOrder $order, ?Batch $migrated): void
    {
        foreach ($order->batches()->whereNotIn('status', [Batch::STATUS_DONE, Batch::STATUS_CANCELLED])->get() as $batch) {
            if ($batch->id === $migrated?->id) {
                $batch->update(['status' => Batch::STATUS_IN_PROGRESS]);

                continue;
            }
            $launched = DB::table('execution_cards')->where('batch_id', $batch->id)->count();
            $batch->update(['target_qty' => $launched, 'status' => match (true) {
                $launched === 0 => Batch::STATUS_CANCELLED,
                app(WorkOrderPlanService::class)->settledBatchCards($batch) >= $launched => Batch::STATUS_DONE,
                default => $batch->status,
            }]);
        }
    }

    private function impact(WorkOrder $order, array $target): array
    {
        $inspectionSources = [ProcessInspectionService::RESULTS, ProcessInspectionService::EVIDENCE, ProcessInspectionService::SIGNATURES];
        $sources = ['execution_passes', 'execution_ipqc', 'execution_tests', 'execution_route_tasks', MobilePhotoTokenService::TABLE, ...$inspectionSources];
        foreach (['execution_test_tasks', 'execution_preassembly_bindings', 'execution_station_claims'] as $table) {
            if (Schema::hasTable($table)) {
                $sources[] = $table;
            }
        }

        $impact = [];
        DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.work_order_id', $order->id)->select(['c.*', 'u.serial_no', 'u.psn', 'u.status', 'u.packed_at'])
            ->chunkById(500, function (Collection $cards) use ($target, $sources, $inspectionSources, &$impact) {
                array_push($impact, ...$this->cardImpact($cards, $target, $sources, $inspectionSources));
            }, 'c.ordinal', 'ordinal');

        return $impact;
    }

    /** Keep both graph and legacy evidence lookups bounded by the card block. */
    private function cardImpact(Collection $cards, array $target, array $sources, array $inspectionSources): array
    {
        $plans = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())
            ->pluck('plan', 'id')->map(fn ($raw) => json_decode($raw, true, flags: JSON_THROW_ON_ERROR));
        $graphPlans = $plans->filter(fn (array $prior) => Execution::hasGraph($prior) || Execution::hasGraph($target));
        $graphCards = $cards->whereIn('release_id', $graphPlans->keys());
        $legacyCards = $cards->whereNotIn('release_id', $graphPlans->keys());
        $ids = $cards->pluck('id');
        $batchHolds = DB::table('execution_holds')->whereNull('cleared_at')->whereNull('card_id')
            ->whereIn('batch_id', $cards->pluck('batch_id')->unique())->pluck('batch_id')->flip();
        $unitHolds = DB::table('execution_holds as h')->join('execution_cards as c', 'c.id', '=', 'h.card_id')
            ->whereColumn('h.batch_id', 'c.batch_id')->whereNull('h.cleared_at')->whereIn('h.card_id', $ids)
            ->distinct()->pluck('h.card_id')->flip();
        $reworks = DB::table('execution_reworks')->whereNull('closed_at')->whereIn('card_id', $ids)->pluck('card_id')->flip();
        $done = DB::table('execution_passes')->whereIn('card_id', $legacyCards->pluck('id'))->whereNull('invalidated_at')
            ->whereNotNull('finished_at')->get(['card_id', 'step_no'])->groupBy('card_id')->map->pluck('step_no');
        $facts = collect($sources)->mapWithKeys(fn ($table) => [$table => DB::table($table)->whereIn('card_id', $legacyCards->pluck('id'))
            ->when($table === 'execution_station_claims', fn ($query) => $query->where(fn ($claims) => $claims->whereNull('released_at')->orWhereNotNull('finished_at')))
            ->selectRaw('card_id, max(step_no) as last_step')->groupBy('card_id')->pluck('last_step', 'card_id')]);
        $bindings = DB::table('serial_unit_components as c')->leftJoin('batch_steps as s', 's.id', '=', 'c.batch_step_id')
            ->whereIn('serial_unit_id', $legacyCards->pluck('serial_unit_id'))->selectRaw('serial_unit_id, max(coalesce(s.step_number, 2147483647)) as last_step')
            ->groupBy('serial_unit_id')->pluck('last_step', 'serial_unit_id');
        $labels = DB::table('execution_unit_labels')->whereIn('card_id', $graphCards->pluck('id'))->pluck('card_id')->flip();
        $openBadParts = DB::table('execution_bad_part_cases')
            ->whereIn('serial_unit_id', $cards->pluck('serial_unit_id'))
            ->whereNull('deleted_at')
            ->whereNotIn('status', [ExecutionBadPartCase::CLOSED, ExecutionBadPartCase::CANCELLED])
            ->pluck('serial_unit_id')
            ->flip();
        $graphFacts = $graphCards->isEmpty() ? [] : $this->graphEvidence($graphCards, $sources);
        $boundaries = $plans->except($graphPlans->keys())->map(fn (array $prior) => $this->boundary($prior, $target));
        $graphChanges = $graphPlans->map(fn (array $prior) => $this->graphChanges($prior, $target));

        return $cards->map(function ($card) use ($plans, $target, $boundaries, $facts, $bindings, $labels, $openBadParts, $graphFacts, $graphChanges, $inspectionSources, $batchHolds, $unitHolds, $reworks, $done) {
            $card->restricted = $batchHolds->has($card->batch_id) || $unitHolds->has($card->id) || $reworks->has($card->id);
            $prior = $plans[$card->release_id];
            if ($graphChanges->has($card->release_id)) {
                return $this->graphImpact($card, $prior, $target, $graphChanges[$card->release_id], $graphFacts, $labels->has($card->id), $openBadParts->has($card->serial_unit_id));
            }
            $boundary = $boundaries[$card->release_id];
            $stages = array_column(Execution::readyAfter($prior, $done->get($card->id, collect())->all()), 'number');
            $stage = $stages[0] ?? null;
            $last = max((int) ($bindings[$card->serial_unit_id] ?? 0), $facts->max(fn ($rows) => (int) ($rows[$card->id] ?? 0)));
            $disposed = in_array($card->status, SerialUnit::TERMINAL_STATUSES, true);
            $qualityFacts = $facts->only(['execution_ipqc', 'execution_tests', 'execution_test_tasks', ...$inspectionSources]);
            $signed = $card->fqc_at || ($boundary !== null && $qualityFacts->max(fn ($rows) => (int) ($rows[$card->id] ?? 0)) >= $boundary);
            $restricted = $card->completed_at || $card->packed_at || $card->status === SerialUnit::STATUS_BLOCKED || $card->restricted || $openBadParts->has($card->serial_unit_id);
            $affected = $boundary !== null && ($last >= $boundary || $restricted || $signed);
            $canMigrate = ! $disposed && ! $restricted && ! $signed && ! $affected;

            return ['card' => $card->id, 'unit' => $card->serial_unit_id, 'serial' => $card->serial_no ?? $card->psn,
                'boundary' => $boundary, 'current_step' => $stage, 'last_evidence_step' => $last, 'inspected' => (bool) $signed,
                'state' => match (true) {
                    $disposed => 'closed', $affected => 'affected', $boundary !== null && in_array($boundary, $stages, true) => 'arrived', default => 'before'
                },
                'can_migrate' => $canMigrate, 'prior_version' => $prior['version']];
        })->all();
    }

    private function graphEvidence(Collection $cards, array $sources): array
    {
        $cardIds = $cards->pluck('id');
        $evidence = [];
        $quality = [];
        foreach ($sources as $table) {
            foreach (DB::table($table)->whereIn('card_id', $cardIds)->distinct()->get(['card_id', 'step_no']) as $row) {
                $evidence[$row->card_id][$row->step_no] = true;
                if (in_array($table, ['execution_ipqc', 'execution_tests', 'execution_test_tasks',
                    ProcessInspectionService::RESULTS, ProcessInspectionService::EVIDENCE, ProcessInspectionService::SIGNATURES], true)) {
                    $quality[$row->card_id][$row->step_no] = true;
                }
            }
        }
        foreach (DB::table('execution_reworks')->whereIn('card_id', $cardIds)->get(['card_id', 'target_step', 'test_step']) as $row) {
            $evidence[$row->card_id][$row->target_step] = $evidence[$row->card_id][$row->test_step] = true;
            $quality[$row->card_id][$row->test_step] = true;
        }
        $releaseBound = [];
        $unitCards = $cards->pluck('id', 'serial_unit_id');
        foreach (DB::table('serial_unit_components as c')->leftJoin('batch_steps as s', 's.id', '=', 'c.batch_step_id')
            ->whereIn('serial_unit_id', $unitCards->keys())->get(['serial_unit_id', 's.step_number', 'substitute_approval_id']) as $row) {
            $cardId = $unitCards[$row->serial_unit_id];
            $number = $row->step_number ?? 0;
            $evidence[$cardId][$number] = true;
            // Substitute stock and its consumption ledger are release-scoped.
            if ($row->substitute_approval_id !== null) {
                $releaseBound[$cardId][$number] = true;
            }
        }
        $done = DB::table('execution_passes')->whereIn('card_id', $cardIds)->whereNull('invalidated_at')->whereNotNull('finished_at')
            ->get(['card_id', 'step_no'])->groupBy('card_id')->map->pluck('step_no');
        $lotHeld = MaterialLotStopService::heldUnits()->whereIn('u.serial_unit_id', $unitCards->keys())->pluck('u.serial_unit_id')->flip();

        return compact('evidence', 'quality', 'releaseBound', 'done', 'lotHeld');
    }

    private function graphImpact(object $card, array $prior, array $target, array $changes, array $facts, bool $labelReserved, bool $hasOpenBadPart = false): array
    {
        ['before' => $before, 'after' => $after, 'changed' => $changed, 'qualityChanged' => $qualityChanged] = $changes;
        $done = $facts['done']->get($card->id, collect())->all();
        $stages = array_column(Execution::readyAfter($prior, $done), 'number');
        $priorIdsByNumber = array_column($before, 'id', 'number');
        $priorLabel = UnitLabelService::labelStep($prior);
        $targetLabel = UnitLabelService::labelStep($target);
        $identityExists = $labelReserved || $card->serial_no !== null || $card->psn !== null;
        $evidence = ($facts['evidence'][$card->id] ?? []) + array_filter(Execution::operationCycles($card), fn ($key) => is_int($key), ARRAY_FILTER_USE_KEY);
        if ($identityExists && $priorLabel) {
            $evidence[$priorLabel['number']] = true;
        }
        $recorded = array_intersect_key($priorIdsByNumber, $evidence);
        $protected = $this->predecessorClosure($before, $recorded) + $this->predecessorClosure($after, $recorded);
        $impacted = array_intersect_key($changed, $protected);
        $checks = array_intersect_key($priorIdsByNumber, $facts['quality'][$card->id] ?? []);
        $qualitySteps = $this->predecessorClosure($before, $checks) + $this->predecessorClosure($after, $checks);
        $inspected = (bool) $card->fqc_at || (bool) array_intersect_key($changed, $qualitySteps);
        $labelChanged = ($priorLabel['id'] ?? null) !== ($targetLabel['id'] ?? null)
            || ($priorLabel === null) !== ($targetLabel === null);
        $restricted = $card->completed_at || $card->packed_at || $card->status === SerialUnit::STATUS_BLOCKED
            || $facts['lotHeld']->has($card->serial_unit_id) || $card->restricted || $hasOpenBadPart;
        $disposed = in_array($card->status, SerialUnit::TERMINAL_STATUSES, true);
        $boundary = reset($changed) ?: ($qualityChanged ? (int) end($prior['steps'])['number'] : null);
        $releaseBoundStep = array_key_first($facts['releaseBound'][$card->id] ?? []);
        $affected = $releaseBoundStep !== null || ($boundary !== null && ($restricted || $card->fqc_at || $impacted !== []
            || array_diff_key($evidence, $recorded) !== [] || ($identityExists && $labelChanged) || Execution::pendingAfter($target, $done) === []));

        return ['card' => $card->id, 'unit' => $card->serial_unit_id, 'serial' => $card->serial_no ?? $card->psn,
            'boundary' => $boundary, 'impact_step' => (reset($impacted) ?: $releaseBoundStep), 'current_step' => $stages[0] ?? null,
            'last_evidence_step' => array_key_last($recorded) ?? 0, 'inspected' => $inspected,
            'state' => match (true) {
                $disposed => 'closed', $affected => 'affected', $boundary !== null && in_array($boundary, $stages, true) => 'arrived', default => 'before'
            },
            'can_migrate' => ! $disposed && ! $restricted && ! $card->fqc_at && ! $affected,
            'prior_version' => $prior['version'], 'changed_steps' => array_keys($changed), 'evidence_steps' => array_values($recorded)];
    }

    private function graphChanges(array $prior, array $target): array
    {
        $before = $this->graphSteps($prior);
        $after = $this->graphSteps($target);
        $changed = [];
        foreach ($before + $after as $id => $step) {
            if ($this->stepChanged($before[$id] ?? null, $after[$id] ?? null)) {
                $changed[$id] = $step['number'];
            }
        }
        $qualityChanged = $this->qualityProfile($prior) !== $this->qualityProfile($target);

        return compact('before', 'after', 'changed', 'qualityChanged');
    }

    private function stepChanged(?array $before, ?array $after, bool $strict = true): bool
    {
        if ($before === null || $after === null) {
            return $before !== $after;
        }
        foreach (['bom', 'direct_bom'] as $key) {
            foreach ($before[$key] as $index => $row) {
                $next = $after[$key][$index] ?? null;
                if ($next === null) {
                    return true;
                }
                // A legacy release inherited the master. Only an override changes that requirement.
                if (! array_key_exists('capture_mode', $row) && ($next['capture_mode'] ?? null) === ($next['tracking_type'] ?? null)) {
                    unset($after[$key][$index]['capture_mode']);
                }
                unset($before[$key][$index]['tracking_type'], $after[$key][$index]['tracking_type']);
            }
        }

        return $strict ? $before !== $after : $before != $after;
    }

    private function graphSteps(array $plan): array
    {
        $bom = collect($plan['bom'] ?? [])->groupBy('step');
        $direct = collect(Execution::directBom($plan))->groupBy('step');
        $conditions = $this->optionConditions($plan);
        $steps = [];
        foreach ($plan['steps'] as $step) {
            $id = Execution::hasGraph($plan) ? $step['id'] : 'legacy:'.$step['number'];
            $step['id'] = $id;
            $step['depends_on'] ??= [];
            sort($step['depends_on']);
            if (isset($step['stations'])) {
                sort($step['stations']);
            }
            unset($step['bom_lines']);
            $step['bom'] = $bom->get($step['number'], collect())->sortBy('id')->values()->all();
            $step['direct_bom'] = $direct->get($step['number'], collect())->sortBy('id')->values()->all();
            $step['option_condition'] ??= $conditions[$id] ?? null;
            $steps[$id] = $this->canonical($step);
        }

        return $steps;
    }

    private function optionConditions(array $plan): array
    {
        $conditions = $plan['graph']['conditions'] ?? null;
        if ($conditions === null && Execution::hasGraph($plan) && isset($plan['route_version_id'])) {
            // Older release snapshots resolve the same conditions without storing the mapping.
            $frozen = DB::table('execution_route_versions')->where('id', $plan['route_version_id'])->where('version', '>', 0)->value('frozen');
            $conditions = $frozen === null ? [] : (json_decode($frozen, true, 512, JSON_THROW_ON_ERROR)['graph']['conditions'] ?? []);
        }

        return array_column($conditions ?? [], null, 'step_id');
    }

    private function predecessorClosure(array $steps, array $ids): array
    {
        $known = [];
        while ($ids !== []) {
            $id = array_pop($ids);
            if (isset($known[$id]) || ! isset($steps[$id])) {
                continue;
            }
            $known[$id] = true;
            array_push($ids, ...$steps[$id]['depends_on']);
        }

        return $known;
    }

    private function canonical(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values);
        }

        return array_map(fn ($value) => is_array($value) ? $this->canonical($value) : $value, $values);
    }

    private function boundary(array $prior, array $target): ?int
    {
        if (Execution::hasGraph($prior) || Execution::hasGraph($target)) {
            ['changed' => $changed, 'qualityChanged' => $qualityChanged] = $this->graphChanges($prior, $target);

            return reset($changed) ?: ($qualityChanged ? (int) end($prior['steps'])['number'] : null);
        }
        $before = collect($this->graphSteps($prior))->keyBy('number');
        $after = collect($this->graphSteps($target))->keyBy('number');
        foreach ($before->keys()->merge($after->keys())->unique()->sort() as $number) {
            if ($this->stepChanged($before->get($number), $after->get($number), strict: false)) {
                return (int) $number;
            }
        }

        return $this->qualityProfile($prior) !== $this->qualityProfile($target) ? (int) $before->keys()->last() : null;
    }

    private function qualityProfile(array $plan): array
    {
        if (Execution::hasGraph($plan)) {
            return $this->graphQualityProfile($plan);
        }
        $checks = collect($plan['steps'])->filter(fn ($step) => $step['test'] || $step['ipqc_every'] || ! empty($step['ipqc_daily_first']) || ($step['traveler']['pack_to_stock'] ?? false))
            ->map(fn ($step) => [$step['number'], $step['test'], $step['ipqc_every'], ! empty($step['ipqc_daily_first']), $step['station'], $step['checks'],
                $step['test'] && $step['timed'], $step['test_report'] ?? null, $step['traveler']['pack_to_stock'] ?? false]);

        return [$checks->values()->all(), $plan['fqc'], $plan['inspection_profile'] ?? null];
    }

    private function graphQualityProfile(array $plan): array
    {
        $steps = $this->graphSteps($plan);
        $controls = [];
        foreach ($steps as $id => $step) {
            $settings = ['test' => $step['test'], 'ipqc_every' => $step['ipqc_every'], 'ipqc_daily_first' => ! empty($step['ipqc_daily_first']), 'checks' => $step['checks'],
                'test_report' => $step['test_report'] ?? null, 'quality_disposition' => $step['quality_disposition'] ?? null,
                'critical' => $step['critical'] ?? false, 'pack_to_stock' => $step['traveler']['pack_to_stock'] ?? false,
                'signers' => $step['traveler']['signers'] ?? [],
                'quality_feeders' => array_values(array_filter($step['traveler']['stock_feeders'] ?? [], fn (array $feeder) => $feeder['requires_quality'] ?? false))];
            if (array_filter($settings) !== []) {
                $controls[$id] = [...$settings, 'station' => $step['station'], 'stations' => $step['stations'] ?? null,
                    'capability_id' => $step['capability_id'] ?? null, 'timed_test' => $step['test'] && $step['timed']];
            }
        }
        $required = $plan['fqc'] === [] ? $this->predecessorClosure($steps, array_keys($controls)) : $steps;
        $path = array_map(fn (array $step) => array_intersect_key($step, array_flip(['number', 'depends_on', 'option_condition'])),
            array_intersect_key($steps, $required));

        return $this->canonical([$controls, $path, $plan['fqc'], $plan['inspection_profile'] ?? null]);
    }

    private function impactToken(array $impact): string
    {
        return hash('sha256', Execution::json($impact));
    }
}
