<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Concerns\StaysOnList;
use App\Http\Controllers\Controller;
use App\Models\Line;
use App\Models\WorkstationType;
use Illuminate\Http\Request;
use Inertia\Inertia;

class WorkstationTypeController extends Controller
{
    use StaysOnList;

    public function index(Request $request)
    {
        $user = $request->user();
        $types = WorkstationType::availableTo($user->tenant_id)->withCount([
            'workstations' => fn ($query) => $query->whereHas('line', fn ($lines) => $lines->where('tenant_id', $user->tenant_id)),
        ])->get();

        return Inertia::render('admin/workstation-types/Index', [
            'types' => $types->map(fn ($type) => $type->only('id', 'code', 'name', 'description', 'is_active', 'workstations_count') + [
                'shared' => $type->tenant_key === null,
                'canEdit' => $user->can('editCapability', $type),
            ]),
            'canDelete' => $user->can('administerDirectory', WorkstationType::class),
        ]);
    }

    /**
     * Show the form for creating a new workstation type.
     */
    public function create(Request $request)
    {
        return Inertia::render('admin/workstation-types/Create', [
            'stationReturn' => $this->stationReturn($request),
        ]);
    }

    /**
     * Store a newly created workstation type.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $tenantKey = $user->tenant_id ?? ($user->can('administerDirectory', WorkstationType::class) ? null : 0);
        $type = new WorkstationType($this->attributes($request, $tenantKey));
        $type->tenant_key = $tenantKey;
        $type->save();

        $destination = $this->stationReturn($request)['url'] ?? route('admin.workstation-types.index');

        return $this->saved($request, redirect($destination), 'Workstation type created successfully.');
    }

    /**
     * Show the form for editing a workstation type.
     */
    public function edit(WorkstationType $workstationType)
    {
        $this->authorize('editCapability', $workstationType);

        return Inertia::render('admin/workstation-types/Edit', [
            'workstationType' => $workstationType->only('id', 'code', 'name', 'description', 'is_active'),
        ]);
    }

    /**
     * Update the specified workstation type.
     */
    public function update(Request $request, WorkstationType $workstationType)
    {
        $this->authorize('editCapability', $workstationType);
        $workstationType->update($this->attributes($request, $workstationType->tenant_key, $workstationType->id));

        return $this->saved($request, redirect()->route('admin.workstation-types.index'), 'Workstation type updated successfully.');
    }

    /**
     * Remove the specified workstation type.
     */
    public function destroy(WorkstationType $workstationType)
    {
        abort_unless($workstationType->isOwnedBy(auth()->user()->tenant_id), 403);

        if ($workstationType->workstations()->count() > 0) {
            return redirect()->route('admin.workstation-types.index')
                ->with('error', 'Cannot delete workstation type with existing workstations. Deactivate it instead.');
        }

        if ($workstationType->tools()->count() > 0) {
            return redirect()->route('admin.workstation-types.index')
                ->with('error', 'Cannot delete workstation type with associated tools. Deactivate it instead.');
        }

        try {
            $workstationType->delete();
        } catch (\Illuminate\Database\QueryException $e) {
            return redirect()->route('admin.workstation-types.index')
                ->with('error', 'Cannot delete: this workstation type is still referenced elsewhere. Deactivate it instead.');
        }

        return redirect()->route('admin.workstation-types.index')
            ->with('success', 'Workstation type deleted successfully.');
    }

    /**
     * Toggle workstation type active status.
     */
    public function toggleActive(WorkstationType $workstationType)
    {
        $this->authorize('editCapability', $workstationType);
        $workstationType->update(['is_active' => ! $workstationType->is_active]);

        $status = $workstationType->is_active ? 'activated' : 'deactivated';

        return redirect()->route('admin.workstation-types.index')
            ->with('success', "Workstation type {$status} successfully.");
    }

    private function attributes(Request $request, ?int $tenantKey, ?int $id = null): array
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', WorkstationType::uniqueCode($tenantKey, $id)],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'is_active' => 'boolean',
        ]);
        $validated['is_active'] = $request->boolean('is_active', $id === null);

        return $validated;
    }

    private function stationReturn(Request $request): ?array
    {
        $actor = $request->user();
        $lineId = filter_var($request->input('return_line_id'), FILTER_VALIDATE_INT);
        if (! $lineId || ! ($actor->can('configureEngineering', Line::class) || $actor->can('administerProduction', Line::class))) {
            return null;
        }

        $line = Line::where('tenant_id', $actor->tenant_id)->find($lineId);
        if (! $line) {
            return null;
        }

        $stationId = filter_var($request->input('return_workstation_id'), FILTER_VALIDATE_INT);
        $station = $stationId ? $line->workstations()->find($stationId) : null;
        $url = $station ? route('admin.lines.workstations.edit', [$line, $station]) : route('admin.lines.workstations.create', $line);

        return ['line' => $line->id, 'workstation' => $station?->id, 'url' => $url];
    }
}
