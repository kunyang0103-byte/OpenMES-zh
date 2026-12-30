<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MaintenanceEvent;
use App\Models\MaintenanceSchedule;
use App\Models\Tool;
use App\Models\Workstation;
use App\Rules\VisibleToCaller;
use App\Scopes\TenantScope;
use App\Services\Maintenance\GenerateMaintenanceEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * API mirror of Web/Admin/MaintenanceScheduleController — recurring schedules
 * that auto-generate MaintenanceEvents via the GenerateMaintenanceEvents
 * service. Admin-only at the route layer (see routes/api.php).
 */
class MaintenanceScheduleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = $this->visibleSchedules()
            ->with(['tool', 'line', 'workstation', 'assignedTo'])
            ->orderBy('is_active', 'desc')
            ->orderBy('next_due_at');

        if ($search = $request->query('search')) {
            $query->where('name', 'like', "%{$search}%");
        }
        if ($frequency = $request->query('frequency')) {
            $query->where('frequency', $frequency);
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $perPage = max(1, min((int) $request->query('per_page', 25), 100));
        $page = $query->paginate($perPage);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(MaintenanceSchedule $maintenanceSchedule): JsonResponse
    {
        $this->visibleSchedules()->findOrFail($maintenanceSchedule->id);
        $maintenanceSchedule->load(['tool', 'line', 'workstation', 'assignedTo', 'costSource']);

        return response()->json(['data' => $maintenanceSchedule]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatePayload($request);
        $validated['created_by_id'] = $request->user()?->id;
        $validated['is_active'] = $request->boolean('is_active', true);

        $schedule = MaintenanceSchedule::create($validated);
        $schedule->load(['tool', 'line', 'workstation', 'assignedTo']);

        return response()->json(['data' => $schedule], 201);
    }

    public function update(Request $request, MaintenanceSchedule $maintenanceSchedule): JsonResponse
    {
        $this->visibleSchedules()->findOrFail($maintenanceSchedule->id);
        $validated = $this->validatePayload($request);
        $validated['is_active'] = $request->boolean('is_active', false);

        $maintenanceSchedule->update($validated);
        $maintenanceSchedule->load(['tool', 'line', 'workstation', 'assignedTo']);

        return response()->json(['data' => $maintenanceSchedule]);
    }

    public function destroy(MaintenanceSchedule $maintenanceSchedule): JsonResponse
    {
        $this->visibleSchedules()->findOrFail($maintenanceSchedule->id);
        $maintenanceSchedule->delete();

        return response()->json(['message' => 'Maintenance schedule deleted']);
    }

    /**
     * Force-generate one event for this schedule immediately. Idempotent via
     * a (schedule_id, scheduled_at) existence check — calling twice in the
     * same cycle returns 409 instead of creating a duplicate.
     */
    public function generateNow(MaintenanceSchedule $maintenanceSchedule, GenerateMaintenanceEvents $service): JsonResponse
    {
        $this->visibleSchedules()->findOrFail($maintenanceSchedule->id);
        if (! $maintenanceSchedule->is_active) {
            return response()->json(['message' => 'Cannot generate an event from an inactive schedule.'], 422);
        }

        $exists = MaintenanceEvent::query()
            ->where('schedule_id', $maintenanceSchedule->id)
            ->where('scheduled_at', $maintenanceSchedule->next_due_at)
            ->exists();

        if ($exists) {
            return response()->json(['message' => 'An event for this cycle already exists.'], 409);
        }

        if ($maintenanceSchedule->next_due_at && $maintenanceSchedule->next_due_at->isFuture()) {
            $maintenanceSchedule->forceFill(['next_due_at' => now()])->save();
        }

        $created = $service->run($maintenanceSchedule->id);

        return response()->json(['data' => ['generated' => $created]]);
    }

    /** Shared validation — mirrors the web controller exactly. */
    private function validatePayload(Request $request): array
    {
        $actor = $request->user();
        $lines = TenantScope::linesFor($actor->tenant_id, $actor);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'tool_id' => ['bail', 'nullable', 'required_without_all:line_id,workstation_id', 'integer',
                new VisibleToCaller(fn () => Tool::where(fn ($q) => $q->whereHas('workstationType')
                    ->when($actor->tenant_id === null, fn ($q) => $q->orWhereNull('workstation_type_id'))))],
            'line_id' => ['bail', 'nullable', 'required_without_all:tool_id,workstation_id', 'integer',
                new VisibleToCaller(fn () => clone $lines)],
            'workstation_id' => ['bail', 'nullable', 'required_without_all:tool_id,line_id', 'integer',
                new VisibleToCaller(fn () => Workstation::whereIn('line_id', (clone $lines)->select('id'))
                    ->when($request->filled('line_id'), fn ($q) => $q->where('line_id', $request->integer('line_id'))))],
            'event_type' => 'required|string|in:planned,corrective,inspection',
            'assigned_to_id' => ['bail', 'nullable', 'integer', Rule::exists('users', 'id')->where('tenant_id', $actor->tenant_id)->withoutTrashed()],
            'cost_source_id' => 'nullable|exists:cost_sources,id',
            'frequency' => 'required|string|in:'.implode(',', MaintenanceSchedule::FREQUENCIES),
            'interval_value' => 'required|integer|min:1',
            'preferred_time' => 'nullable|date_format:H:i',
            'lead_time_days' => 'nullable|integer|min:0|max:30',
            'next_due_at' => 'required|date',
        ], [
            'tool_id.required_without_all' => 'Select at least one of: Tool, Line, or Workstation.',
            'line_id.required_without_all' => 'Select at least one of: Tool, Line, or Workstation.',
            'workstation_id.required_without_all' => 'Select at least one of: Tool, Line, or Workstation.',
        ]);
        if (isset($data['line_id'], $data['workstation_id'])
            && ! Workstation::where('line_id', $data['line_id'])->whereKey($data['workstation_id'])->exists()) {
            throw ValidationException::withMessages(['workstation_id' => '工位不属于所选产线。']);
        }
        if (! isset($data['line_id']) && ! isset($data['workstation_id'])
            && (! TenantScope::unrestrictedLines($actor) || ($actor->tenant_id !== null && ! Tool::whereKey($data['tool_id'])
                ->whereHas('workstationType', fn ($q) => $q->where('tenant_key', $actor->tenant_id))->exists()))) {
            throw ValidationException::withMessages(['line_id' => '请选择有权限的产线、工位或本组织工装。']);
        }

        return $data;
    }

    private function visibleSchedules(): Builder
    {
        $actor = request()->user();
        $tenant = $actor->tenant_id;
        $lines = TenantScope::linesFor($tenant, $actor)->select('id');
        $query = MaintenanceSchedule::where(fn ($q) => $q->whereNull('line_id')->orWhereIn('line_id', $lines))
            ->where(fn ($q) => $q->whereNull('workstation_id')->orWhereHas('workstation',
                fn ($station) => $station->where('tenant_id', $tenant)->whereIn('line_id', $lines)))
            ->where(fn ($q) => $q->whereNull('assigned_to_id')->orWhereHas('assignedTo', fn ($u) => $u->withTrashed()->where('tenant_id', $tenant)))
            ->where(fn ($q) => $q->whereNull('created_by_id')->orWhereHas('createdBy', fn ($u) => $u->withTrashed()->where('tenant_id', $tenant)))
            ->where(fn ($q) => $q->whereNull('tool_id')->orWhereHas('tool', fn ($tool) => $tool->where(fn ($t) => $t
                ->whereHas('workstationType')->when($tenant === null, fn ($t) => $t->orWhereNull('workstation_type_id')))));
        $unrestricted = TenantScope::unrestrictedLines($actor);
        if (! $unrestricted || $tenant !== null) {
            $query->where(fn ($q) => $q->whereNotNull('line_id')->orWhereNotNull('workstation_id')
                ->when($unrestricted, fn ($q) => $q->orWhereHas('tool.workstationType', fn ($type) => $type->where('tenant_key', $tenant))));
        }

        return $query;
    }
}
