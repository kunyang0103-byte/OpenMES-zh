<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Execution\AndonDowntimeRequest;
use App\Models\DowntimeReason;
use App\Models\Issue;
use App\Models\IssueAction;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\ProductionDowntime;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use App\Services\IssueService;
use App\Services\Production\DowntimeService;
use App\Services\Quality\IssueActionService;
use App\Sync\MesRealtimeBroadcaster;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AndonDowntimeController
{
    use RespondsWithMesJson;

    private const TYPE_FIELDS = ['id', 'code', 'name', 'severity', 'is_blocking', 'is_active'];

    private const REASON_FIELDS = ['id', 'code', 'name', 'kind', 'is_active'];

    private const ACTION_FIELDS = ['id', 'issue_id', 'type', 'title', 'description', 'due_date', 'status', 'completed_by_id', 'verified_by_id', 'notes'];

    private function owned(string $model, ?int $tenant): Builder
    {
        return $model::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant);
    }

    private function tenantIssues(?int $tenant): Builder
    {
        return Issue::whereHas('workOrder', fn ($orders) => $orders
            ->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant));
    }

    private function station(AndonDowntimeRequest $request): ?Workstation
    {
        if (! $request->inline()) {
            return null;
        }
        $tenant = $request->user()->tenant_id;
        $terminal = $request->attributes->get('stationTerminal');
        abort_unless($terminal && $terminal->tenant_id === $tenant, 404);

        return $this->owned(Workstation::class, $tenant)->active()
            ->whereIn('line_id', $this->owned(Line::class, $tenant)->active()->select('id'))
            ->findOrFail($terminal->workstation_id);
    }

    private function orders(?int $tenant): Builder
    {
        return $this->owned(WorkOrder::class, $tenant)->whereIn('status', WorkOrder::ACTIVE_STATUSES)
            ->whereIn('line_id', $this->owned(Line::class, $tenant)->active()->select('id'));
    }

    public function options(AndonDowntimeRequest $request): JsonResponse
    {
        $station = $this->station($request);
        $tenant = $request->user()->tenant_id;

        return $this->ok([
            'station_id' => $station->id,
            'work_orders' => $this->orders($tenant)->where('line_id', $station->line_id)->latest('id')->get(['id', 'order_no']),
            'issue_types' => $this->owned(IssueType::class, $tenant)->active()->orderBy('code')->get(self::TYPE_FIELDS),
            'downtime_reasons' => $this->owned(DowntimeReason::class, $tenant)->active()->orderBy('code')->get(self::REASON_FIELDS),
            'active_downtime' => $this->owned(ProductionDowntime::class, $tenant)
                ->where('line_id', $station->line_id)->whereNull('ended_at')->latest('id')
                ->first(['id', 'started_at', 'downtime_reason_id']),
        ]);
    }

    public function summary(AndonDowntimeRequest $request): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $open = $this->tenantIssues($tenant)->open();
        $urgent = (clone $open)->whereIn('issue_type_id', $this->owned(IssueType::class, $tenant)
            ->whereIn('severity', ['HIGH', 'CRITICAL'])->select('id'));
        $stops = $this->owned(ProductionDowntime::class, $tenant);
        $now = now();
        $today = $now->copy()->startOfDay();
        // Count only the part of each stop overlapping today, including open stops.
        $minutes = (clone $stops)->where('started_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $today))
            ->get(['started_at', 'ended_at'])
            ->sum(fn ($row) => max(0, $row->started_at->max($today)->diffInMinutes(($row->ended_at ?? $now)->min($now))));

        return $this->ok([
            'open_issues' => $open->count(),
            'urgent_issues' => $urgent->count(),
            'active_downtimes' => $stops->whereNull('ended_at')->count(),
            'today_minutes' => (int) $minutes,
            'can_manage' => $request->canManage(),
            'can_respond' => $request->canRespond(),
            'can_report' => $request->canReport(),
            'actor_id' => $request->user()->id,
        ]);
    }

    public function issues(AndonDowntimeRequest $request): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $query = $this->tenantIssues($tenant);
        if ($line = $request->validated('line_id')) {
            $this->owned(Line::class, $tenant)->findOrFail($line);
            $query->whereIn('work_order_id', $this->owned(WorkOrder::class, $tenant)->where('line_id', $line)->select('id'));
        }
        match ($request->validated('status', 'all')) {
            'open' => $query->open(),
            'resolved' => $query->status(Issue::STATUS_RESOLVED),
            'closed' => $query->status(Issue::STATUS_CLOSED),
            default => null,
        };

        $page = $query->with([
            'workOrder' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant)->select('id', 'order_no', 'line_id'),
            'issueType' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant)->select(self::TYPE_FIELDS),
        ])->latest('reported_at')->latest('id')->paginate(25);

        return $this->ok($page->getCollection()->map(fn ($issue) => [
            ...$issue->only(['id', 'title', 'description', 'status', 'reported_at', 'resolution_notes']),
            'order_no' => $issue->workOrder?->order_no,
            'line_id' => $issue->workOrder?->line_id,
            'type_name' => $issue->issueType?->name,
            'severity' => $issue->issueType?->severity,
        ]), meta: [
            ...$this->listMeta($page, $tenant),
            'work_orders' => $this->orders($tenant)->latest('id')->get(['id', 'order_no', 'line_id']),
        ]);
    }

    private function listMeta(LengthAwarePaginator $page, ?int $tenant): array
    {
        return [
            'page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
            'lines' => $this->owned(Line::class, $tenant)->orderBy('code')->get(['id', 'code', 'name', 'is_active']),
        ];
    }

    public function report(AndonDowntimeRequest $request, IssueService $service): JsonResponse
    {
        return DB::transaction(function () use ($request, $service) {
            $actor = $request->user();
            $station = $this->station($request);
            $order = $this->orders($actor->tenant_id)
                ->when($station, fn ($q) => $q->where('line_id', $station->line_id))
                ->lockForUpdate()->findOrFail($request->validated('work_order_id'));
            $type = $this->owned(IssueType::class, $actor->tenant_id)->lockForUpdate()->findOrFail($request->validated('issue_type_id'));
            if (! $type->is_active) {
                return $this->fail('INACTIVE', '问题类型已停用，请重新选择。');
            }
            $issue = $service->createIssue([
                ...$request->validated(),
                'work_order_id' => $order->id,
                'reported_by_id' => $actor->id,
                'blocks_work_order' => $type->is_blocking,
            ]);

            MesRealtimeBroadcaster::notify($actor->tenant_id, ['andon', 'wallboard'], 'issue_created', $issue->id);

            return $this->ok($issue->only(['id', 'title', 'status', 'reported_by_id', 'work_order_id']), status: 201);
        }, 3);
    }

    public function transition(AndonDowntimeRequest $request, IssueService $service, int $issue): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $record = $this->tenantIssues($tenant)->findOrFail($issue);
        if ($record->blocks_line && $record->production_downtime_id) {
            $this->owned(ProductionDowntime::class, $tenant)->findOrFail($record->production_downtime_id);
        }
        try {
            // IssueService locks the work order before the issue when resolving.
            $updated = match ($request->route()->getName()) {
                'mes.andon.acknowledge' => $service->acknowledgeIssue($record, $request->user()->id),
                'mes.andon.resolve' => $service->resolveIssue($record, $request->validated('resolution_notes')),
                'mes.andon.close' => $service->closeIssue($record),
            };
        } catch (\InvalidArgumentException) {
            return $this->fail('STATE', '当前异常状态不允许此操作，请刷新后重试。');
        } catch (\DomainException) {
            return $request->routeIs('mes.andon.close')
                ? $this->fail('CAPA', '请先核验所有整改动作，再关闭异常。')
                : $this->fail('STATE', '当前异常状态不允许执行该操作。');
        }

        MesRealtimeBroadcaster::notify($tenant, ['andon', 'wallboard'], 'issue_updated', $updated->id);

        return $this->ok($updated->only(['id', 'status', 'resolution_notes']));
    }

    public function actions(AndonDowntimeRequest $request, int $issue): JsonResponse
    {
        $record = $this->tenantIssues($request->user()->tenant_id)->findOrFail($issue);

        return $this->ok($record->actions()->orderBy('id')->get(self::ACTION_FIELDS));
    }

    public function addAction(AndonDowntimeRequest $request, IssueActionService $service, int $issue): JsonResponse
    {
        return DB::transaction(function () use ($request, $service, $issue) {
            $record = $this->tenantIssues($request->user()->tenant_id)->lockForUpdate()->findOrFail($issue);
            if ($record->status === Issue::STATUS_CLOSED) {
                return $this->fail('STATE', '已关闭的异常不能新增整改动作。');
            }

            $action = $service->create($record, $request->validated());
            MesRealtimeBroadcaster::notify($request->user()->tenant_id, ['andon', 'wallboard'], 'issue_action_updated', $action->id);

            return $this->ok($action->only(self::ACTION_FIELDS), status: 201);
        }, 3);
    }

    public function transitionAction(AndonDowntimeRequest $request, IssueActionService $service, int $action): JsonResponse
    {
        return DB::transaction(function () use ($request, $service, $action) {
            $actor = $request->user();
            $record = IssueAction::whereIn('issue_id', $this->tenantIssues($actor->tenant_id)->select('id'))
                ->lockForUpdate()->findOrFail($action);
            if ($request->routeIs('mes.andon.actions.verify') && (int) $record->completed_by_id === $actor->id) {
                return $this->fail('SELF_VERIFY', '整改动作必须由完成者以外的人员核验。');
            }
            if ($request->routeIs('mes.andon.actions.complete') && $record->status !== IssueAction::STATUS_IN_PROGRESS) {
                return $this->fail('STATE', '只能完成进行中的整改动作。');
            }
            try {
                $updated = match ($request->route()->getName()) {
                    'mes.andon.actions.start' => $service->start($record),
                    'mes.andon.actions.complete' => $service->complete($record, $actor, $request->validated('notes')),
                    'mes.andon.actions.verify' => $service->verify($record, $actor),
                };
            } catch (\DomainException) {
                return $this->fail('STATE', '当前整改状态不允许此操作。');
            }

            MesRealtimeBroadcaster::notify($actor->tenant_id, ['andon', 'wallboard'], 'issue_action_updated', $updated->id);

            return $this->ok($updated->only(self::ACTION_FIELDS));
        }, 3);
    }

    public function downtimes(AndonDowntimeRequest $request): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $query = $this->owned(ProductionDowntime::class, $tenant);
        if ($line = $request->validated('line_id')) {
            $this->owned(Line::class, $tenant)->findOrFail($line);
            $query->where('line_id', $line);
        }
        $page = $query->with([
            'reason' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant)->select('id', 'name'),
            'workstation' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant)->select('id', 'name'),
        ])->orderByRaw('CASE WHEN ended_at IS NULL THEN 0 ELSE 1 END')->latest('started_at')->latest('id')->paginate(25);

        return $this->ok($page->getCollection()->map(fn ($row) => [
            ...$row->only(['id', 'line_id', 'started_at', 'ended_at', 'notes']),
            'reason_name' => $row->reason?->name,
            'station_name' => $row->workstation?->name,
            'duration_minutes' => $row->duration_minutes ?? (int) max(0, $row->started_at->diffInMinutes($row->ended_at ?? now())),
        ]), meta: [
            ...$this->listMeta($page, $tenant),
            'workstations' => $this->owned(Workstation::class, $tenant)->active()->orderBy('code')->get(['id', 'line_id', 'name']),
        ]);
    }

    public function start(AndonDowntimeRequest $request, DowntimeService $service): JsonResponse
    {
        return DB::transaction(function () use ($request, $service) {
            $actor = $request->user();
            $tenant = $actor->tenant_id;
            $station = $this->station($request);
            $lineId = $station?->line_id ?? $request->validated('line_id');
            $line = $this->owned(Line::class, $tenant)->active()->lockForUpdate()->findOrFail($lineId);
            if ($this->owned(ProductionDowntime::class, $tenant)->where('line_id', $line->id)->whereNull('ended_at')->exists()) {
                return $this->fail('ACTIVE', '该产线当前已有进行中的停机记录。');
            }
            $stationId = $station?->id ?? $request->validated('workstation_id');
            if ($stationId) {
                $this->owned(Workstation::class, $tenant)->active()->where('line_id', $line->id)->lockForUpdate()->findOrFail($stationId);
            }
            $reason = $this->owned(DowntimeReason::class, $tenant)->lockForUpdate()->findOrFail($request->validated('downtime_reason_id'));
            if (! $reason->is_active) {
                return $this->fail('INACTIVE', '停机原因已停用，请重新选择。');
            }
            $stop = $service->start($line, $reason->id, $actor, $stationId, $request->validated('notes'));

            MesRealtimeBroadcaster::notify($tenant, ['andon', 'wallboard'], 'downtime_started', $stop->id);

            return $this->ok($stop->only(['id', 'line_id', 'workstation_id', 'reported_by', 'started_at', 'ended_at']), status: 201);
        }, 3);
    }

    public function stop(AndonDowntimeRequest $request, DowntimeService $service, int $downtime): JsonResponse
    {
        return DB::transaction(function () use ($request, $service, $downtime) {
            $tenant = $request->user()->tenant_id;
            $station = $this->station($request);
            $stop = $this->owned(ProductionDowntime::class, $tenant)
                ->when($station, fn ($q) => $q->where('line_id', $station->line_id))
                ->lockForUpdate()->findOrFail($downtime);
            if (! $stop->isActive()) {
                return $this->fail('ENDED', '该停线记录已结束。');
            }
            if ($this->tenantIssues($tenant)->open()->where('production_downtime_id', $stop->id)->where('blocks_line', true)->exists()) {
                return $this->fail('BLOCKED', '请先解决阻断产线的异常。');
            }

            $ended = $service->stop($stop);
            MesRealtimeBroadcaster::notify($tenant, ['andon', 'wallboard'], 'downtime_stopped', $ended->id);

            return $this->ok($ended->only(['id', 'ended_at', 'duration_minutes']));
        }, 3);
    }

    public function dictionary(AndonDowntimeRequest $request): JsonResponse
    {
        $type = $request->routeIs('mes.andon.types.*');
        $rows = $this->owned($type ? IssueType::class : DowntimeReason::class, $request->user()->tenant_id);

        return $this->ok($rows->orderBy('code')->get($type ? self::TYPE_FIELDS : self::REASON_FIELDS));
    }

    public function save(AndonDowntimeRequest $request, ?int $id = null): JsonResponse
    {
        try {
            return DB::transaction(function () use ($request, $id) {
                $type = $request->routeIs('mes.andon.types.*');
                $tenant = $request->user()->tenant_id;
                $rows = $this->owned($type ? IssueType::class : DowntimeReason::class, $tenant);
                $record = $id ? $rows->lockForUpdate()->findOrFail($id) : $rows->make(['tenant_id' => $tenant]);
                if ($request->isMethod('delete')) {
                    // Include archived orders and inbound inspections with no order.
                    // For those inspections only the locked type establishes ownership.
                    $used = $type
                        ? $record->issues()->withTrashed()->where(fn ($issues) => $issues
                            ->whereHas('workOrder', fn ($orders) => $orders->withTrashed()
                                ->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant))
                            ->orWhereNull('work_order_id'))->exists()
                        : $this->owned(ProductionDowntime::class, $tenant)->where('downtime_reason_id', $id)->exists();
                    if ($used) {
                        return $this->fail('IN_USE', '该条目已被引用，无法删除，请改为停用。');
                    }
                    $record->delete();

                    return $this->ok(['id' => $id, 'deleted' => true]);
                }
                if (! $id) {
                    $record->is_active = true;
                    if ($type) {
                        $record->is_blocking = false;
                    }
                }
                if ($request->routeIs('mes.andon.*.toggle')) {
                    $record->is_active = ! $record->is_active;
                } else {
                    $record->fill($request->validated());
                }
                $record->save();

                return $this->ok($record->only($type ? self::TYPE_FIELDS : self::REASON_FIELDS), status: $id ? 200 : 201);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => '编码已存在，请使用其他编码。']);
        }
    }
}
