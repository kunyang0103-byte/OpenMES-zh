<?php

namespace App\Http\Controllers\Api\Mes\Warehouse;

use App\Enums\ScheduledOperationStatus;
use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Warehouse\SchedulePlannerRequest;
use App\Models\MaintenanceEvent;
use App\Models\MaintenanceSchedule;
use App\Models\ScheduleChangeLog;
use App\Models\ScheduledOperation;
use App\Models\Shift;
use App\Models\WorkOrder;
use App\Models\WorkOrderPlacement;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use App\Services\Material\MaterialAllocationService;
use App\Services\Schedule\BoardCells;
use App\Services\Schedule\Finite\ResourceCalendar;
use App\Services\Schedule\SchedulePlannerService;
use App\Sync\MesRealtimeBroadcaster;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SchedulePlannerController extends Controller
{
    use RespondsWithMesJson;

    private const BACKLOG_LIMIT = 1000;

    private const STATUSES = [...WorkOrder::ACTIVE_STATUSES, WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_CHANGE_HOLD];

    private const LOCKED = '该工单已锁版下达，不能跨产线拖拽调整；请前往工单控制发起在制变更申请，或仅调整本产线排程时段。';

    public function __construct(private readonly SchedulePlannerService $planner) {}

    // Occupancy follows the target resource even when the primary line is outside the planner's scope.
    private function tenantOrders(?int $tenantId): Builder
    {
        return WorkOrder::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId)
            ->whereIn('status', self::STATUSES);
    }

    private function orders(SchedulePlannerRequest $request): Builder
    {
        $actor = $request->user();

        return WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)
            ->whereIn('status', self::STATUSES)
            ->where(fn ($q) => $q->whereNull('line_id')->orWhereIn('line_id', $request->accessibleLines()->keys()));
    }

    private function lines(SchedulePlannerRequest $request): Collection
    {
        $lines = $request->accessibleLines();

        return $request->filled('line_id') ? $lines->only([$request->integer('line_id')]) : $lines;
    }

    private function stations(SchedulePlannerRequest $request, Collection $lines): Collection
    {
        return Workstation::where('tenant_id', $request->user()->tenant_id)->whereIn('line_id', $lines->keys())
            ->where('is_active', true)->orderBy('name')->get()->keyBy('id');
    }

    private function shifts(Collection $lines): Collection
    {
        return Shift::active()->where(fn ($q) => $q->whereNull('line_id')->orWhereIn('line_id', $lines->keys()))
            ->get()->filter(fn ($s) => $s->lineIds() === null || $lines->keys()->intersect($s->lineIds())->isNotEmpty())->values();
    }

    // All ranges are half-open. The legacy end_date is an inclusive calendar date.
    private function rangedOrders(Builder $orders, Collection $lines, Carbon $start, Carbon $end): Builder
    {
        $coarse = fn ($q) => $q->whereIn('line_id', $lines->keys())->where('due_date', '<', $end)
            ->where(fn ($span) => $span->where('due_date', '>=', $start)->orWhere('end_date', '>=', $start->toDateString()));

        return $orders->with(['extraPlacements' => $coarse])
            ->where(fn ($q) => $q->where(fn ($primary) => $primary->whereIn('line_id', $lines->keys())
                ->where('planned_start_at', '<', $end)
                ->where(fn ($span) => $span->where('planned_start_at', '>=', $start)
                    ->orWhere('planned_end_at', '>', $start)
                    ->orWhere(fn ($partial) => $partial->whereNull('planned_end_at')->where('end_date', '>=', $start->toDateString()))))
                ->orWhere(fn ($due) => $due->whereNull('planned_start_at')->where($coarse))
                ->orWhereHas('extraPlacements', $coarse));
    }

    private function orderRow(WorkOrder $order): array
    {
        return [
            ...$order->only(['id', 'order_no', 'line_id', 'execution_release_id', 'status', 'planned_qty', 'priority']),
            'product_name' => $order->productType?->name,
            'planned_start_at' => $order->planned_start_at?->toIso8601String(),
            'planned_end_at' => $order->planned_end_at?->toIso8601String(),
            'due_date' => $order->due_date?->toDateString(),
            'end_date' => $order->end_date?->toDateString(),
        ];
    }

    public function board(SchedulePlannerRequest $request, MaterialAllocationService $allocation): JsonResponse
    {
        $mode = $request->validated('view_mode', 'weekly');
        $anchor = Carbon::parse($request->validated('start_date'))->startOfDay();
        $start = match ($mode) {
            'daily' => $anchor,
            'monthly' => $anchor->startOfMonth(),
            default => $anchor->startOfWeek(Carbon::MONDAY),
        };
        $unit = match ($mode) {
            'daily' => 'day',
            'monthly' => 'month',
            default => 'week',
        };
        $end = $start->copy()->addUnit($unit);
        $lines = $this->lines($request);
        $columns = [
            'id', 'order_no', 'execution_release_id', 'status', 'planned_qty', 'priority', 'product_type_id',
            ...WorkOrder::PLACEMENT_FIELDS, 'process_snapshot->bom as board_bom',
        ];
        $orders = $this->rangedOrders($this->orders($request), $lines, $start, $end)
            ->with('productType:id,name')->byPriority()->orderBy('id')->get($columns);
        $backlog = $this->orders($request)->with('productType:id,name')
            ->whereNull('planned_start_at')->whereNull('due_date')
            ->where(fn ($q) => $q->whereIn('line_id', $lines->keys())->orWhereNull('line_id'))
            ->byPriority()->orderBy('id')->limit(self::BACKLOG_LIMIT + 1)->get($columns);
        $backlogTruncated = $backlog->count() > self::BACKLOG_LIMIT;
        $backlog = $backlog->take(self::BACKLOG_LIMIT);
        $boardOrders = $orders->merge($backlog);
        foreach ($boardOrders as $order) {
            $order->process_snapshot = ['bom' => json_decode($order->board_bom ?? '[]', true)];
        }
        $shortages = $allocation->shortagesForWorkOrders($boardOrders);
        $row = fn ($order) => $this->orderRow($order) + ['has_material_shortage' => ! empty($shortages[$order->id])];
        $stations = $this->stations($request, $lines);
        [$events, $schedules] = $this->maintenance($lines, $stations, $start, $end);
        $lineRow = fn ($line) => $line->only(['id', 'name', 'code']);

        return $this->ok([
            'can_edit' => $request->canEdit(),
            'view_mode' => $mode,
            'range_start' => $start->toDateString(),
            'range_end' => $end->copy()->subDay()->toDateString(),
            'nav_prev' => $start->copy()->subUnit($unit)->toDateString(),
            'nav_next' => $end->toDateString(),
            'lines' => $lines->map($lineRow)->values(),
            'all_lines' => $request->accessibleLines()->map($lineRow)->values(),
            'shifts' => $this->shifts($lines)->map(fn ($s) => $s->only(['id', 'line_id', 'name', 'start_time', 'end_time'])),
            'work_orders' => $orders->map(fn ($order) => $row($order) + [
                'placements' => $this->planner->placementSnapshot($order)['placements'],
            ]),
            'backlog_truncated' => $backlogTruncated,
            'backlog_orders' => $backlog->map($row),
            'maintenance_events' => $events->map(fn ($event) => [
                ...$event->only(['id', 'workstation_id', 'title', 'event_type', 'status']),
                'line_id' => $event->line_id ?? $stations->get($event->workstation_id)?->line_id,
                'scheduled_at' => $event->scheduled_at->toIso8601String(),
                'scheduled_end_at' => ($event->scheduled_end_at ?? $event->scheduled_at->copy()->addHour())->toIso8601String(),
            ])->values(),
            'maintenance_schedules' => $schedules->map(fn ($s) => $s->only(['id', 'line_id', 'workstation_id', 'name', 'event_type'])),
        ]);
    }

    private function maintenance(Collection $lines, Collection $stations, Carbon $start, Carbon $end): array
    {
        // Require both references to be in scope when a record carries both.
        $scope = fn ($q) => $q->where(fn ($line) => $line->whereIn('line_id', $lines->keys())
            ->where(fn ($ws) => $ws->whereNull('workstation_id')->orWhereIn('workstation_id', $stations->keys())))
            ->orWhere(fn ($ws) => $ws->whereNull('line_id')->whereIn('workstation_id', $stations->keys()));
        $events = MaintenanceEvent::where($scope)->whereIn('status', ['pending', 'in_progress'])
            ->where('scheduled_at', '<', $end)
            ->where(fn ($q) => $q->where('scheduled_end_at', '>', $start)
                ->orWhere(fn ($open) => $open->whereNull('scheduled_end_at')->where('scheduled_at', '>', $start->copy()->subHour())))
            ->orderBy('scheduled_at')->get();
        $schedules = MaintenanceSchedule::where($scope)->where('is_active', true)->get();
        foreach ($schedules as $schedule) {
            if (! $schedule->next_due_at) {
                continue;
            }
            $at = $schedule->next_due_at->copy();
            if ($schedule->preferred_time) {
                $at->setTimeFromTimeString($schedule->preferred_time);
            }
            $interval = max(1, $schedule->interval_value);
            [$unit, $step] = match ($schedule->frequency) {
                'daily' => ['day', $interval],
                'weekly' => ['week', $interval],
                'monthly' => ['month', $interval],
                'quarterly' => ['month', 3 * $interval],
                'annually' => ['year', $interval],
                default => [null, 0],
            };
            if ($unit && $at->lt($start)) {
                $at->addUnit($unit, max(0, (int) floor($at->diffInUnit($unit, $start) / $step) - 1) * $step);
            }
            $existing = $events->where('schedule_id', $schedule->id)->keyBy(fn ($event) => $event->scheduled_at->toDateString());
            while ($at->lt($end)) {
                if ($at->copy()->addHour()->gt($start) && ! $existing->has($at->toDateString())) {
                    $events->push(new MaintenanceEvent([
                        ...$schedule->only(['line_id', 'workstation_id', 'event_type']),
                        'schedule_id' => $schedule->id, 'title' => $schedule->name, 'status' => 'pending',
                        'scheduled_at' => $at, 'scheduled_end_at' => $at->copy()->addHour(),
                    ]));
                }
                if (! $unit) {
                    break;
                }
                $at->addUnit($unit, $step);
            }
        }

        return [$events, $schedules];
    }

    private function history(SchedulePlannerRequest $request): Builder
    {
        $actor = $request->user();

        return ScheduleChangeLog::whereHas('workOrder', fn ($q) => $q->withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $actor->tenant_id)->forUser($actor)
            ->where(fn ($line) => $line->whereNull('line_id')->orWhereIn('line_id', $request->accessibleLines()->keys())));
    }

    private function visibleSnapshot(SchedulePlannerRequest $request, array $snapshot): bool
    {
        $ids = collect($snapshot['placements'] ?? [])->pluck('line_id')->push($snapshot['line_id'] ?? null);

        return $ids->every(fn ($id) => $id === null || $request->accessibleLines()->has($id));
    }

    public function changes(SchedulePlannerRequest $request): JsonResponse
    {
        $changes = $this->history($request)->with(['workOrder:id,order_no', 'user' => fn ($q) => $q
            ->where('tenant_id', $request->user()->tenant_id)->select('id', 'name')])
            ->latest('id')->limit($request->integer('limit', 50))->get()
            ->filter(fn ($log) => $this->visibleSnapshot($request, $log->before) && $this->visibleSnapshot($request, $log->after))
            ->map(fn ($log) => [
                ...$log->only(['id', 'work_order_id', 'action', 'before', 'after']),
                'order_no' => $log->workOrder?->order_no,
                'user' => $log->user?->name,
                'created_at' => $log->created_at->toIso8601String(),
                'undone_at' => $log->undone_at?->toIso8601String(),
            ])->values();

        return $this->ok($changes);
    }

    public function updateOrder(SchedulePlannerRequest $request, int $workOrder): JsonResponse
    {
        return $this->write($request, $workOrder);
    }

    public function resizeOrder(SchedulePlannerRequest $request, int $workOrder): JsonResponse
    {
        return $this->write($request, $workOrder);
    }

    public function undo(SchedulePlannerRequest $request, int $change): JsonResponse
    {
        return $this->write($request, null, $change);
    }

    private function write(SchedulePlannerRequest $request, ?int $orderId, ?int $changeId = null): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        try {
            return DB::transaction(function () use ($request, $orderId, $changeId, $tenantId) {
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['finite-schedule:'.($tenantId ?? 0)]);
                }
                $orderId ??= $this->history($request)->findOrFail($changeId)->work_order_id;
                $order = $this->orders($request)->lockForUpdate()->findOrFail($orderId);
                $log = $changeId ? $this->history($request)->where('work_order_id', $orderId)->lockForUpdate()->findOrFail($changeId) : null;
                $before = $this->snapshot($order);
                abort_unless($this->visibleSnapshot($request, $before), 404);
                $input = $request->validated();
                if ($log) {
                    abort_unless($this->visibleSnapshot($request, $log->before) && $this->visibleSnapshot($request, $log->after), 404);
                    if ($log->undone_at || $log->after != Arr::only($before, array_keys($log->after))) {
                        throw new DomainException('该变更已撤销或工单排程已更新，请刷新后重试。');
                    }
                    $input = $log->before + ['extra_placements' => $log->before['placements'] ?? []];
                }
                $attributes = Arr::only($input, [...WorkOrder::PLACEMENT_FIELDS, 'priority']);
                foreach (['planned_start_at', 'planned_end_at'] as $field) {
                    if (isset($attributes[$field])) {
                        $attributes[$field] = Carbon::parse($attributes[$field])->setTimezone(config('app.timezone'));
                    }
                }
                $order->fill($attributes);
                $segments = $input['extra_placements'] ?? null;
                if ($order->execution_release_id !== null && ($order->isDirty('line_id')
                    || collect($segments)->contains(fn ($row) => (int) $row['line_id'] !== (int) $order->line_id))) {
                    throw ValidationException::withMessages(['line_id' => self::LOCKED]);
                }
                $start = $order->planned_start_at;
                $end = $order->planned_end_at;
                if ($end && (! $start || $end->lte($start))) {
                    throw ValidationException::withMessages(['planned_end_at' => '计划结束时间必须晚于开始时间。']);
                }
                $day = $start ?? $order->due_date;
                if ($day && $order->end_date && $order->end_date->lt($day->copy()->startOfDay())) {
                    throw ValidationException::withMessages(['end_date' => '结束日期不能早于排程起始日期。']);
                }
                if ($request->validated('force_conflict') !== true && $this->conflicts($request, $order, $segments)) {
                    return response()->json([
                        'ok' => false, 'code' => 'SCHEDULE_CONFLICT', 'conflict' => true,
                        'message' => '该时段与同产线的另一张工单重叠，请调整时段或确认强制排入。',
                    ], 409);
                }

                // Save through the execution guards, without the legacy planner's implicit batch creation.
                $order->save();
                if ($segments !== null && $segments != $before['placements']) {
                    $this->syncSegments($order, $segments);
                }
                $after = $this->snapshot($order);
                $change = null;
                if ($log || $before != $after) {
                    $log?->update(['undone_at' => now()]);
                    $change = ScheduleChangeLog::create([
                        'work_order_id' => $order->id, 'user_id' => $request->user()->id,
                        'action' => $log ? 'undo' : 'reschedule', 'before' => $before, 'after' => $after,
                    ]);
                    MesRealtimeBroadcaster::notify($tenantId, ['orders', 'wallboard'], 'schedule_updated', $order->id);
                }

                return $this->ok(['work_order_id' => $order->id, 'change_log_id' => $change?->id, 'conflict' => false]);
            }, 3);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $message = Arr::flatten($errors)[0] ?? '排程调整失败，请核对工单状态和时段。';
            if (! preg_match('/\p{Han}/u', $message)) {
                $message = isset($errors['planned_start_at']) ? '已开工的工单不能推迟到将来。' : '排程调整失败，请核对工单状态和时段。';
                $errors = [array_key_first($errors) ?? '_' => [$message]];
            }

            return $this->fail('', $message, 422, $errors);
        } catch (DomainException $e) {
            return $this->fail('', preg_match('/\p{Han}/u', $e->getMessage()) ? $e->getMessage() : '当前工单状态不允许调整排程。');
        }
    }

    private function snapshot(WorkOrder $order): array
    {
        return $this->planner->placementSnapshot($order) + ['priority' => $order->priority];
    }

    private function syncSegments(WorkOrder $order, array $segments): void
    {
        $existing = $order->extraPlacements->keyBy('id');
        $keep = [];
        foreach ($segments as $row) {
            $values = Arr::only($row, ['line_id', 'due_date', 'shift_number', 'end_date', 'end_shift_number']);
            if (isset($row['id'])) {
                $segment = $existing->get($row['id']);
                if (! $segment) {
                    throw new DomainException('附加排程不存在或不属于本工单。');
                }
                $segment->update($values);
            } else {
                $segment = $order->extraPlacements()->create($values);
            }
            $keep[] = $segment->id;
        }
        $order->extraPlacements()->whereNotIn('id', $keep)->delete();
        $order->unsetRelation('extraPlacements');
    }

    private function operations(?int $tenantId): Builder
    {
        return ScheduledOperation::committed()->where('tenant_id', $tenantId)
            ->whereIn('status', [ScheduledOperationStatus::Scheduled->value, ScheduledOperationStatus::ScheduledLate->value])
            ->whereNotNull('planned_start_at')->whereNotNull('planned_end_at')
            ->whereIn('work_order_id', $this->tenantOrders($tenantId)->select('id'));
    }

    private function placedOrderIds(Builder $operations, array $orderIds): Collection
    {
        return collect($orderIds)->chunk(500)
            ->flatMap(fn ($ids) => (clone $operations)->whereIn('work_order_id', $ids)->distinct()->pluck('work_order_id'))
            ->flip();
    }

    private function primaryWindows(WorkOrder $order, array $columns): array
    {
        if ($order->hasMinutePlanning()) {
            return $this->planner->orderMinuteWindows($order, $columns);
        }
        if (! $order->due_date && ! $order->planned_start_at) {
            return [];
        }
        $segment = new WorkOrderPlacement($order->only(['shift_number', 'end_date', 'end_shift_number']));
        $segment->due_date = $order->planned_start_at ?? $order->due_date;
        $segment->setRelation('workOrder', $order);

        return $this->planner->placementWindows($segment, $columns);
    }

    private function conflicts(SchedulePlannerRequest $request, WorkOrder $order, ?array $segments): bool
    {
        $tenantId = $request->user()->tenant_id;
        $lines = $request->accessibleLines();
        $columns = BoardCells::columns($this->shifts($lines));
        $windows = [];
        if ($order->line_id && $order->isDirty(WorkOrder::PLACEMENT_FIELDS)) {
            $windows[$order->line_id] = $this->primaryWindows($order, $columns);
        }
        foreach ($segments ?? [] as $row) {
            $segment = new WorkOrderPlacement(Arr::except($row, 'id'));
            $segment->setRelation('workOrder', $order);
            foreach ($this->planner->placementWindows($segment, $columns) as $window) {
                $windows[$segment->line_id][] = $window;
            }
        }
        foreach ($windows as $lineId => $spans) {
            if (! $spans) {
                continue;
            }
            $from = min(array_column($spans, 0));
            $to = max(array_column($spans, 1));
            $ops = $this->operations($tenantId)->where('work_order_id', '!=', $order->id);
            $others = (clone $ops)->where(fn ($q) => $q->where('line_id', $lineId)
                ->orWhereHas('workstation', fn ($ws) => $ws->where('line_id', $lineId)))
                ->where('planned_start_at', '<', $to)->where('planned_end_at', '>', $from)
                ->get()->map(fn ($op) => [$op->planned_start_at, $op->planned_end_at])->all();
            $orders = $this->rangedOrders($this->tenantOrders($tenantId), $lines->only([$lineId]), $from->copy()->subDay()->startOfDay(), $to)
                ->whereKeyNot($order->id)->get();
            $committed = $this->placedOrderIds($ops, $orders->modelKeys());
            foreach ($orders as $other) {
                if ($other->line_id == $lineId && ! $committed->has($other->id)) {
                    array_push($others, ...$this->primaryWindows($other, $columns));
                }
                foreach ($other->extraPlacements as $segment) {
                    $segment->setRelation('workOrder', $other);
                    array_push($others, ...$this->planner->placementWindows($segment, $columns));
                }
            }
            foreach ($spans as [$start, $end]) {
                foreach ($others as [$a, $b]) {
                    if ($start->lt($b) && $end->gt($a)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function capacity(SchedulePlannerRequest $request): JsonResponse
    {
        $axis = $request->validated('axis', 'line');
        $grain = $request->validated('granularity', 'day');
        $start = Carbon::parse($request->validated('start_date'))->startOfDay();
        if ($grain === 'week') {
            $start->startOfWeek(Carbon::MONDAY);
        }
        $count = $grain === 'week' ? $request->integer('weeks', 8) : $request->integer('days', 14);
        $end = $start->copy()->addUnit($grain, $count);
        $buckets = [];
        for ($day = $start->copy(); $day->lt($end); $day->addUnit($grain)) {
            $date = $day->format('m-d');
            $buckets[] = [
                'key' => $day->toDateString(),
                'start' => $day->toDateString(),
                'end' => $day->copy()->addUnit($grain)->subDay()->toDateString(),
                'label' => $grain === 'week' ? '第 '.$day->isoWeek()." 周 ($date)"
                    : $date.' 周'.['日', '一', '二', '三', '四', '五', '六'][$day->dayOfWeek],
            ];
        }
        [$resources] = $this->loadCells($request, $axis, $start, $end, $buckets);

        return $this->ok([
            'axis' => $axis, 'granularity' => $grain,
            'range_start' => $start->toDateString(), 'range_end' => $end->copy()->subDay()->toDateString(),
            'nav_prev' => $start->copy()->subUnit($grain, $count)->toDateString(), 'nav_next' => $end->toDateString(),
            'grid' => ['granularity' => $grain, 'buckets' => $buckets, 'resources' => $resources],
        ]);
    }

    public function cellOrders(SchedulePlannerRequest $request): JsonResponse
    {
        $start = Carbon::parse($request->validated('start'));
        $end = Carbon::parse($request->validated('end'))->addDay();
        if ($end->gt($start->copy()->addWeek())) {
            return $this->fail('', '单元格日期范围不能超过一周。');
        }
        [, $orders] = $this->loadCells($request, 'line', $start, $end, [[
            'key' => $start->toDateString(), 'start' => $start->toDateString(), 'end' => $request->validated('end'),
        ]], true);

        return $this->ok(['orders' => $orders]);
    }

    // The matrix and drill-down share one calculation with an explicitly scoped calendar.
    private function loadCells(SchedulePlannerRequest $request, string $axis, Carbon $start, Carbon $end, array $buckets, bool $details = false): array
    {
        $tenantId = $request->user()->tenant_id;
        $lines = $this->lines($request);
        $stations = $this->stations($request, $lines);
        [$events] = $this->maintenance($lines, $stations, $start, $end);
        $calendar = new ResourceCalendar(ResourceCalendar::toMinutes($start), ResourceCalendar::toMinutes($end), $this->shifts($lines), $events);
        $committed = $this->operations($tenantId);
        $operations = (clone $committed)->where('planned_start_at', '<', $end)->where('planned_end_at', '>', $start)
            ->where(fn ($q) => $q->whereIn('workstation_id', $stations->keys())
                ->orWhere(fn ($line) => $line->whereNull('workstation_id')->whereIn('line_id', $lines->keys())))
            ->get();
        $byResource = $operations->groupBy(fn ($op) => $axis === 'workstation' ? $op->workstation_id
            : ($stations->get($op->workstation_id)?->line_id ?? $op->line_id));
        $placements = [];
        if ($axis === 'line') {
            $orders = $this->rangedOrders($this->tenantOrders($tenantId), $lines, $start, $end)->with('batches.steps')->get();
            $placed = $this->placedOrderIds($committed, $orders->modelKeys());
            foreach ($orders as $order) {
                if ($lines->has($order->line_id) && ! $placed->has($order->id)) {
                    $placements[$order->line_id][] = [$order, $order];
                }
                foreach ($order->extraPlacements as $segment) {
                    $placements[$segment->line_id][] = [$order, $segment];
                }
            }
        }
        $resources = [];
        $rows = [];
        foreach ($axis === 'line' ? $lines : $stations as $resource) {
            $line = $axis === 'line' ? $resource : $lines->get($resource->line_id);
            $factor = $line->planningEfficiencyFactor();
            $windows = $calendar->windows($line->id, $axis === 'line' ? null : $resource->id);
            $cells = [];
            foreach ($buckets as $bucket) {
                $from = ResourceCalendar::toMinutes(Carbon::parse($bucket['start']));
                $to = ResourceCalendar::toMinutes(Carbon::parse($bucket['end'])->addDay());
                $calendarMinutes = ResourceCalendar::workingMinutesBetween($windows, $from, $to);
                $available = $calendarMinutes * $factor;
                $minutes = $unknown = [];
                foreach ($byResource->get($resource->id, []) as $op) {
                    $occupied = ResourceCalendar::workingMinutesBetween(
                        $calendar->windows($line->id, $op->workstation_id),
                        max($from, ResourceCalendar::toMinutes($op->planned_start_at)),
                        min($to, ResourceCalendar::toMinutes($op->planned_end_at)),
                    );
                    if ($occupied > 0) {
                        $minutes[$op->work_order_id] = ($minutes[$op->work_order_id] ?? 0) + $occupied * $factor;
                    }
                }
                foreach ($placements[$resource->id] ?? [] as [$order, $segment]) {
                    $duration = $this->placementMinutes($order, $segment, $from, $to);
                    if ($duration === null) {
                        $unknown[$order->id] = true;
                    } elseif ($duration > 0) {
                        $minutes[$order->id] = ($minutes[$order->id] ?? 0) + $duration;
                    }
                }
                $planned = array_sum($minutes);
                $cells[$bucket['key']] = [
                    'calendar_h' => round($calendarMinutes / 60, 1), 'available_h' => round($available / 60, 1),
                    'planned_h' => round($planned / 60, 1), 'unestimated_count' => count($unknown),
                    'load_pct' => $available > 0 ? (int) round($planned / $available * 100) : null,
                ];
                if ($details) {
                    $contributors = $this->orders($request)->with('productType:id,name')->whereKey(array_keys($minutes + $unknown))->get();
                    $rows = $contributors->map(fn ($order) => $this->orderRow($order) + [
                        'hours' => round(($minutes[$order->id] ?? 0) / 60, 1),
                        'unestimated' => isset($unknown[$order->id]),
                    ]);
                }
            }
            $resources[] = [
                'id' => $resource->id, 'name' => $resource->name, 'line_id' => $line->id,
                'code' => $axis === 'line' ? $line->code : $line->name,
                'planning_efficiency_pct' => round($factor * 100, 2), 'cells' => $cells,
            ];
        }

        return [$resources, $rows];
    }

    private function placementMinutes(WorkOrder $order, WorkOrder|WorkOrderPlacement $segment, int $from, int $to): ?int
    {
        if ($segment === $order && $order->hasMinutePlanning() && $order->planned_end_at->gt($order->planned_start_at)) {
            return max(0, min($to, ResourceCalendar::toMinutes($order->planned_end_at))
                - max($from, ResourceCalendar::toMinutes($order->planned_start_at)));
        }
        $date = $segment === $order ? ($order->planned_start_at ?? $order->due_date) : $segment->due_date;
        if (! $date || ResourceCalendar::toMinutes($date) < $from || ResourceCalendar::toMinutes($date) >= $to) {
            return 0;
        }

        return $segment === $order && $order->hasMinutePlanning() ? null : $order->estimatedDurationMinutes();
    }
}
