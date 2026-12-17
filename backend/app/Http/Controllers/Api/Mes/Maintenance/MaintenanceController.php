<?php

namespace App\Http\Controllers\Api\Mes\Maintenance;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Maintenance\MaintenanceRequest;
use App\Models\MaintenanceEvent;
use App\Models\MaintenanceSchedule;
use App\Models\Tool;
use App\Support\CurrencyRegistry;
use App\Sync\MesRealtimeBroadcaster;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MaintenanceController
{
    use RespondsWithMesJson;

    private const OPEN = [MaintenanceEvent::STATUS_PENDING, MaintenanceEvent::STATUS_IN_PROGRESS];

    public function options(MaintenanceRequest $request): JsonResponse
    {
        return $this->ok([
            'can_manage' => $request->canManage(),
            'requires_type' => $request->user()->tenant_id !== null,
            'workstation_types' => $request->types()->orderBy('name')->get(['id', 'code', 'name']),
            'tools' => $request->tools()->orderBy('code')->get(['id', 'code', 'name']),
            'lines' => $request->lines()->orderBy('code')->get(['id', 'code', 'name']),
            'workstations' => $request->workstations()->orderBy('code')->get(['id', 'code', 'name']),
            'users' => $request->assignees()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function calibrationAlerts(MaintenanceRequest $request): JsonResponse
    {
        $now = now()->toImmutable();
        $alerts = $request->tools()->with('workstationType:id,name')
            ->where('status', '!=', Tool::STATUS_RETIRED)
            ->where('next_service_at', '<=', $now->addDays(7)->toDateString())
            ->orderBy('next_service_at')->orderBy('code')->get()
            ->map(fn (Tool $tool) => $this->presentTool($tool, $now));

        return $this->ok([
            'overdue_count' => $alerts->where('calibration_status', 'overdue')->count(),
            'due_soon_count' => $alerts->where('calibration_status', 'due_soon')->count(),
            'alerts' => $alerts,
        ]);
    }

    public function tools(MaintenanceRequest $request): JsonResponse
    {
        $now = now()->toImmutable();
        $rows = $request->tools()->with('workstationType:id,name')->orderBy('code');
        if ($request->filled('q')) {
            $term = '%'.$request->validated('q').'%';
            $rows->where(fn ($query) => $query->whereLike('code', $term)->orWhereLike('name', $term));
        }

        return $this->page($rows->paginate($request->validated('per_page', 25)), fn (Tool $tool) => $this->presentTool($tool, $now));
    }

    private function presentTool(Tool $tool, CarbonInterface $now): array
    {
        $date = $tool->next_service_at;

        return [
            ...$tool->only('id', 'code', 'name', 'description', 'workstation_type_id', 'status'),
            'workstation_type_name' => $tool->workstationType?->name,
            'next_service_at' => $date?->toDateString(),
            'calibration_status' => match (true) {
                $tool->status === Tool::STATUS_RETIRED || $date === null => 'unscheduled',
                $date->lt($now->startOfDay()) => 'overdue',
                $date->lte($now->copy()->addDays(7)) => 'due_soon',
                default => 'ok',
            },
        ];
    }

    public function saveTool(MaintenanceRequest $request, ?int $tool = null): JsonResponse
    {
        try {
            $row = DB::transaction(function () use ($request, $tool) {
                $row = $tool === null ? new Tool : $request->tools()->lockForUpdate()->findOrFail($tool);
                $row->fill($request->validated());
                $request->lockType($row);
                if ($row->exists && $row->isDirty('status') && $row->status !== Tool::STATUS_MAINTENANCE
                    && $row->maintenanceEvents()->where('status', MaintenanceEvent::STATUS_IN_PROGRESS)->exists()) {
                    throw ValidationException::withMessages(['status' => '请先完成或取消正在执行的维保工单。']);
                }
                $row->save();

                return $row->refresh()->load('workstationType:id,name');
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => '工装或仪器编码已存在，请使用其他编码。']);
        }

        MesRealtimeBroadcaster::notify($request->user()->tenant_id, 'maintenance', 'tool_updated', $row->id);

        return $this->ok($this->presentTool($row, now()), status: $tool === null ? 201 : 200);
    }

    public function deleteTool(MaintenanceRequest $request, int $tool): JsonResponse
    {
        return DB::transaction(function () use ($request, $tool) {
            $row = $request->tools()->lockForUpdate()->findOrFail($tool);
            if ($row->maintenanceEvents()->whereIn('status', self::OPEN)->exists()
                || MaintenanceSchedule::where('tool_id', $tool)->where('is_active', true)->exists()) {
                return $this->fail('in_use', '请先完成或取消未关闭的维保工单，并停用相关计划后再删除。');
            }
            $row->delete();

            MesRealtimeBroadcaster::notify($request->user()->tenant_id, 'maintenance', 'tool_updated', $tool);

            return $this->ok(['id' => $tool, 'deleted' => true]);
        }, 3);
    }

    public function schedules(MaintenanceRequest $request): JsonResponse
    {
        return $this->records($request, MaintenanceSchedule::query()->orderBy('next_due_at')->orderBy('id'), 'name');
    }

    public function events(MaintenanceRequest $request): JsonResponse
    {
        $rows = MaintenanceEvent::query()->latest('id');
        if ($request->filled('status')) {
            $rows->where('status', $request->validated('status'));
        }

        return $this->records($request, $rows, 'title');
    }

    private function records(MaintenanceRequest $request, Builder $rows, string $field): JsonResponse
    {
        if ($request->filled('q')) {
            $rows->whereLike($field, '%'.$request->validated('q').'%');
        }
        $page = $request->scoped($rows)->with(['tool:id,code,name', 'line:id,name', 'workstation:id,name', 'assignedTo:id,name'])
            ->paginate($request->validated('per_page', 25));

        return $this->page($page, fn ($row) => [
            ...$this->presentRecord($row),
            'tool_name' => $row->tool ? $row->tool->code.' · '.$row->tool->name : null,
            'line_name' => $row->line?->name,
            'workstation_name' => $row->workstation?->name,
            'assigned_to_name' => $row->assignedTo?->name,
        ]);
    }

    private function presentRecord(MaintenanceEvent|MaintenanceSchedule $row): array
    {
        $common = $row->only('id', 'description', 'event_type', 'tool_id', 'line_id', 'workstation_id', 'assigned_to_id');
        if ($row instanceof MaintenanceSchedule) {
            return $common + $row->only('name', 'frequency', 'interval_value', 'lead_time_days', 'is_active') + [
                'next_due_at' => $row->next_due_at->format('Y-m-d\TH:i:s'),
                'last_executed_at' => $row->last_executed_at?->toIso8601String(),
            ];
        }

        return $common + $row->only('title', 'schedule_id', 'status', 'resolution_notes', 'actual_cost', 'currency') + [
            'scheduled_at' => $row->scheduled_at?->format('Y-m-d\TH:i:s'),
            'started_at' => $row->started_at?->toIso8601String(),
            'completed_at' => $row->completed_at?->toIso8601String(),
        ];
    }

    public function saveSchedule(MaintenanceRequest $request, ?int $schedule = null): JsonResponse
    {
        return DB::transaction(function () use ($request, $schedule) {
            $row = $schedule === null ? new MaintenanceSchedule(['created_by_id' => $request->user()->id])
                : $request->scoped(MaintenanceSchedule::query())->lockForUpdate()->findOrFail($schedule);
            $row->fill($request->validated());
            $request->lockTargets($row);
            $row->save();

            MesRealtimeBroadcaster::notify($request->user()->tenant_id, 'maintenance', 'schedule_updated', $row->id);

            return $this->ok($this->presentRecord($row->refresh()), status: $schedule === null ? 201 : 200);
        }, 3);
    }

    public function toggleActive(MaintenanceRequest $request, int $schedule): JsonResponse
    {
        return DB::transaction(function () use ($request, $schedule) {
            $row = $request->scoped(MaintenanceSchedule::query())->lockForUpdate()->findOrFail($schedule);
            if (! $row->is_active) {
                $request->lockTargets($row);
            }
            $row->update(['is_active' => ! $row->is_active]);
            MesRealtimeBroadcaster::notify($request->user()->tenant_id, 'maintenance', 'schedule_updated', $row->id);

            return $this->ok($this->presentRecord($row));
        }, 3);
    }

    public function deleteSchedule(MaintenanceRequest $request, int $schedule): JsonResponse
    {
        return DB::transaction(function () use ($request, $schedule) {
            $request->scoped(MaintenanceSchedule::query())->lockForUpdate()->findOrFail($schedule)->delete();

            MesRealtimeBroadcaster::notify($request->user()->tenant_id, 'maintenance', 'schedule_updated', $schedule);

            return $this->ok(['id' => $schedule, 'deleted' => true]);
        }, 3);
    }

    public function generate(MaintenanceRequest $request): JsonResponse
    {
        $candidates = $request->scoped(MaintenanceSchedule::query(), forGeneration: true)->where('is_active', true)
            ->where('next_due_at', '<=', now()->addDays(90))->orderBy('id');
        $created = 0;
        $currency = CurrencyRegistry::current();
        foreach ($candidates->pluck('id') as $id) {
            try {
                $created += DB::transaction(function () use ($request, $candidates, $id, $currency) {
                    $schedule = (clone $candidates)->lockForUpdate()->find($id);
                    if (! $schedule?->isDue() || $schedule->events()->where(fn ($events) => $events
                        ->whereIn('status', self::OPEN)->orWhere('scheduled_at', $schedule->next_due_at))->exists()) {
                        return 0;
                    }
                    $request->lockTargets($schedule);
                    $schedule->events()->create([
                        ...$schedule->only('description', 'event_type', 'tool_id', 'line_id', 'workstation_id', 'assigned_to_id', 'cost_source_id'),
                        'title' => $schedule->name,
                        'status' => MaintenanceEvent::STATUS_PENDING,
                        'scheduled_at' => $schedule->next_due_at,
                        'currency' => $currency,
                    ]);
                    $schedule->advance();

                    return 1;
                }, 3);
            } catch (UniqueConstraintViolationException) {
                // The background generator won this cycle. Its insert also owns the advance.
                continue;
            }
        }

        if ($created > 0) {
            MesRealtimeBroadcaster::notify($request->user()->tenant_id, 'maintenance', 'schedule_updated');
        }

        return $this->ok(['generated_count' => $created], "已生成 {$created} 张维保工单。");
    }

    public function saveEvent(MaintenanceRequest $request, ?int $event = null): JsonResponse
    {
        try {
            return DB::transaction(function () use ($request, $event) {
                $row = $event === null ? new MaintenanceEvent(['status' => MaintenanceEvent::STATUS_PENDING, 'currency' => CurrencyRegistry::current()])
                    : $request->scoped(MaintenanceEvent::query())->lockForUpdate()->findOrFail($event);
                if ($row->status !== MaintenanceEvent::STATUS_PENDING) {
                    return $this->fail('invalid_state', '只能编辑待执行的维保工单。');
                }
                $row->fill($request->validated());
                $request->lockTargets($row);
                $row->save();

                MesRealtimeBroadcaster::notify($request->user()->tenant_id, 'maintenance', 'event_updated', $row->id);

                return $this->ok($this->presentRecord($row->refresh()), status: $event === null ? 201 : 200);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['scheduled_at' => '该计划在此时间已有维保工单。']);
        }
    }

    public function deleteEvent(MaintenanceRequest $request, int $event): JsonResponse
    {
        return DB::transaction(function () use ($request, $event) {
            $row = $request->scoped(MaintenanceEvent::query())->lockForUpdate()->findOrFail($event);
            if ($row->status === MaintenanceEvent::STATUS_IN_PROGRESS) {
                return $this->fail('invalid_state', '请先完成或取消执行中的维保工单。');
            }
            $row->delete();

            MesRealtimeBroadcaster::notify($request->user()->tenant_id, 'maintenance', 'event_updated', $event);

            return $this->ok(['id' => $event, 'deleted' => true]);
        }, 3);
    }

    public function start(MaintenanceRequest $request, int $event): JsonResponse
    {
        return $this->transition($request, $event, MaintenanceEvent::STATUS_IN_PROGRESS);
    }

    public function complete(MaintenanceRequest $request, int $event): JsonResponse
    {
        return $this->transition($request, $event, MaintenanceEvent::STATUS_COMPLETED);
    }

    public function cancel(MaintenanceRequest $request, int $event): JsonResponse
    {
        return $this->transition($request, $event, MaintenanceEvent::STATUS_CANCELLED);
    }

    private function transition(MaintenanceRequest $request, int $event, string $next): JsonResponse
    {
        return DB::transaction(function () use ($request, $event, $next) {
            $row = $request->scoped(MaintenanceEvent::query())->lockForUpdate()->findOrFail($event);
            $running = $row->status === MaintenanceEvent::STATUS_IN_PROGRESS;
            if (! in_array($row->status, self::OPEN, true)) {
                return $this->fail('invalid_state', '工单已关闭，无法再次操作。');
            }
            if ($next === MaintenanceEvent::STATUS_IN_PROGRESS && $running) {
                return $this->fail('invalid_state', '工单已开始执行。');
            }
            if ($next === MaintenanceEvent::STATUS_COMPLETED && ! $running) {
                return $this->fail('invalid_state', '请先开始执行工单，再登记完工。');
            }

            $tool = $row->tool_id ? $request->tools()->lockForUpdate()->findOrFail($row->tool_id) : null;
            $row->status = $next;
            if ($next === MaintenanceEvent::STATUS_IN_PROGRESS) {
                if ($tool?->status === Tool::STATUS_RETIRED) {
                    return $this->fail('retired', '该工装或仪器已退役，无法开始维保。');
                }
                $row->started_at = now();
                $tool?->update(['status' => Tool::STATUS_MAINTENANCE]);
            } elseif ($next === MaintenanceEvent::STATUS_COMPLETED) {
                $row->completed_at = now();
                $row->fill($request->safe()->only('resolution_notes', 'actual_cost'));
            }
            $row->save();

            if ($tool && $running) {
                $calibrated = $next === MaintenanceEvent::STATUS_COMPLETED && $request->filled('next_service_at');
                if ($calibrated) {
                    $tool->next_service_at = $request->validated('next_service_at');
                }
                if (($tool->status === Tool::STATUS_MAINTENANCE || $calibrated) && $tool->status !== Tool::STATUS_RETIRED
                    && ! $tool->maintenanceEvents()->where('status', MaintenanceEvent::STATUS_IN_PROGRESS)->exists()) {
                    $tool->status = Tool::STATUS_AVAILABLE;
                }
                if ($tool->isDirty()) {
                    $tool->save();
                }
            }

            MesRealtimeBroadcaster::notify($request->user()->tenant_id, 'maintenance', 'event_updated', $row->id);

            return $this->ok($this->presentRecord($row));
        }, 3);
    }
}
