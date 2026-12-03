<?php

namespace App\Services\Execution;

use App\Enums\ChangeEffectivePoint;
use App\Enums\ChangeRequestStatus;
use App\Enums\WorkOrderStopType;
use App\Models\Batch;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Services\WorkOrder\ChangeRequestService;
use App\Services\WorkOrder\WorkOrderService;
use App\Services\WorkOrder\WorkOrderSnapshotService;
use App\Services\WorkOrder\WorkOrderStopService;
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
        $impact = $this->impact($order, $plan);
        $migrating = collect($data['migrate_cards'] ?? [])->map(fn ($id) => (int) $id)->unique();
        Execution::require($migrating->diff(collect($impact)->where('can_migrate', true)->pluck('card'))->isEmpty(), '部分选定设备已有工程变更点或后续工序的作业证据，请重新核对。');
        Execution::require(hash_equals($this->impactToken($impact), (string) ($data['impact_token'] ?? '')), '逐台实际进度已更新，请刷新核对后再提交。');

        $snapshot = json_decode($change->target_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $version = app(WorkOrderSnapshotService::class)->createVersion($order, $snapshot, ChangeEffectivePoint::NextBatch,
            $request, $actor, executionRelease: $release);
        $batch = $migrating->isNotEmpty()
            ? app(WorkOrderService::class)->createBatch($order, $migrating->count(), $plan['steps'][0]['station']) : null;

        foreach ($impact as $unitImpact) {
            $unit = SerialUnit::lockForUpdate()->findOrFail($unitImpact['unit']);
            $card = Execution::card($unit);
            $operation = $migrating->contains($card->id) ? 'migrated' : ($unitImpact['state'] === 'affected' ? 'held' : 'retained');
            $holdId = null;
            if ($operation === 'migrated') {
                DB::table('execution_cards')->where('id', $card->id)->update(['release_id' => $release->id, 'batch_id' => $batch->id, 'updated_at' => now()]);
                $unit->update(['batch_id' => $batch->id]);
            } elseif ($operation === 'held') {
                $holdId = DB::table('execution_holds')->insertGetId(['batch_id' => $card->batch_id, 'card_id' => $card->id,
                    'kind' => 'engineering_change', 'step_no' => $unitImpact['boundary'] ?? 0, 'reason' => $request->code.' '.$request->reason,
                    'raised_by' => $actor->id, 'created_at' => now()]);
            }
            DB::table('execution_engineering_unit_dispositions')->insert(['change_request_id' => $request->id,
                'card_id' => $card->id, 'prior_release_id' => $card->release_id, 'prior_batch_id' => $card->batch_id, 'hold_id' => $holdId, 'disposition' => $operation]);
            Execution::event($unit, $actor, 'engineering_change_'.$operation, ['request' => $request->code,
                'old_release' => $card->release_id, 'new_release' => $operation === 'migrated' ? $release->id : null, 'change_step' => $unitImpact['boundary']]);
        }

        $this->closeUnusedBatchCapacity($order, $batch);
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
        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.work_order_id', $order->id)->orderBy('c.ordinal')->get(['c.*', 'u.serial_no', 'u.psn', 'u.status', 'u.packed_at']);
        $plans = $cards->pluck('release_id')->unique()->mapWithKeys(fn ($id) => [$id => Execution::plan($id)]);
        $sources = ['execution_passes', 'execution_ipqc', 'execution_tests', 'execution_route_tasks'];
        foreach (['execution_test_tasks', 'execution_preassembly_bindings', 'execution_station_claims'] as $table) {
            if (Schema::hasTable($table)) {
                $sources[] = $table;
            }
        }
        $facts = collect($sources)->mapWithKeys(fn ($table) => [$table => DB::table($table)->whereIn('card_id', $cards->pluck('id'))
            ->when($table === 'execution_station_claims', fn ($query) => $query->where(fn ($claims) => $claims->whereNull('released_at')->orWhereNotNull('finished_at')))
            ->selectRaw('card_id, max(step_no) as last_step')->groupBy('card_id')->pluck('last_step', 'card_id')]);
        $bindings = DB::table('serial_unit_components as c')->leftJoin('batch_steps as s', 's.id', '=', 'c.batch_step_id')
            ->whereIn('serial_unit_id', $cards->pluck('serial_unit_id'))->selectRaw('serial_unit_id, max(coalesce(s.step_number, 2147483647)) as last_step')
            ->groupBy('serial_unit_id')->pluck('last_step', 'serial_unit_id');
        $labels = DB::table('execution_unit_labels')->whereIn('card_id', $cards->pluck('id'))->pluck('card_id')->flip();

        return $cards->map(function ($card) use ($plans, $target, $facts, $bindings, $labels) {
            $prior = $plans[$card->release_id];
            $boundary = $this->boundary($prior, $target);
            $stages = array_column(Execution::readySteps($card, $prior), 'number');
            $stage = $stages[0] ?? null;
            $last = max((int) ($bindings[$card->serial_unit_id] ?? 0), $facts->max(fn ($rows) => (int) ($rows[$card->id] ?? 0)));
            $disposed = in_array($card->status, SerialUnit::TERMINAL_STATUSES, true);
            $graph = Execution::hasGraph($prior) || Execution::hasGraph($target);
            // Step numbers are identifiers in graph routes. Keep existing evidence tied to its frozen plan.
            $threshold = $graph ? 1 : $boundary;
            $signed = $card->fqc_at || ($boundary !== null && max($facts['execution_ipqc'][$card->id] ?? 0,
                $facts['execution_tests'][$card->id] ?? 0, $facts->get('execution_test_tasks')?->get($card->id) ?? 0) >= $threshold);
            $restricted = $card->completed_at || $card->packed_at || $card->status === SerialUnit::STATUS_BLOCKED || Execution::holds($card)->exists() || Execution::openRework($card);
            $affected = $boundary !== null && ($last >= $threshold || ($graph && $labels->has($card->id)) || $restricted || $signed);
            $canMigrate = ! $disposed && ! $restricted && ! $signed && ! $affected;

            return ['card' => $card->id, 'unit' => $card->serial_unit_id, 'serial' => $card->serial_no ?? $card->psn,
                'boundary' => $boundary, 'current_step' => $stage, 'last_evidence_step' => $last, 'inspected' => (bool) $signed,
                'state' => match (true) { $disposed => 'closed', $affected => 'affected', $boundary !== null && in_array($boundary, $stages, true) => 'arrived', default => 'before' },
                'can_migrate' => $canMigrate, 'prior_version' => $prior['version']];
        })->all();
    }

    private function boundary(array $prior, array $target): ?int
    {
        $before = collect($prior['steps'])->keyBy('number');
        $after = collect($target['steps'])->keyBy('number');
        foreach ($before->keys()->merge($after->keys())->unique()->sort() as $number) {
            if ($before->get($number) != $after->get($number)
                || collect($prior['bom'])->where('step', $number)->values()->all() != collect($target['bom'])->where('step', $number)->values()->all()) {
                return (int) $number;
            }
        }

        return $this->qualityProfile($prior) !== $this->qualityProfile($target) ? (int) $before->keys()->last() : null;
    }

    private function qualityProfile(array $plan): array
    {
        $checks = collect($plan['steps'])->filter(fn ($step) => $step['test'] || $step['ipqc_every'] || ($step['traveler']['pack_to_stock'] ?? false))
            ->map(fn ($step) => [$step['number'], $step['test'], $step['ipqc_every'], $step['station'], $step['checks'],
                $step['test'] && $step['timed'], $step['test_report'] ?? null, $step['traveler']['pack_to_stock'] ?? false]);

        $graph = Execution::hasGraph($plan)
            ? array_map(fn (array $step) => [$step['id'], $step['depends_on'], $step['quality_disposition'] ?? null], $plan['steps'])
            : null;

        return [$checks->values()->all(), $plan['fqc'], $plan['inspection_profile'] ?? null, $graph];
    }

    private function impactToken(array $impact): string
    {
        return hash('sha256', Execution::json($impact));
    }
}
