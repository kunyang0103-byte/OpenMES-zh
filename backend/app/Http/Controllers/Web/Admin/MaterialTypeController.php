<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Concerns\StaysOnList;
use App\Http\Controllers\Controller;
use App\Models\InspectionPlan;
use App\Models\MaterialType;
use App\Scopes\TenantScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class MaterialTypeController extends Controller
{
    use StaysOnList;

    /**
     * Display a listing of material types. Rows live-sync via the
     * `material_types` shape; only the material counts (cross-table) come as a prop.
     */
    public function index(Request $request)
    {
        $counts = MaterialType::where('tenant_id', $request->user()->tenant_id)->withCount('materials')
            ->get(['id'])
            ->mapWithKeys(fn ($t) => [$t->id => $t->materials_count]);

        return Inertia::render('admin/material-types/Index', [
            'counts' => $counts,
        ]);
    }

    /**
     * Show the form for creating a new material type.
     */
    public function create()
    {
        return Inertia::render('admin/material-types/Create');
    }

    /**
     * Store a newly created material type.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('material_types', 'code')->where('tenant_id', $request->user()->tenant_id)],
            'name' => 'required|string|max:100',
        ]);

        MaterialType::create($validated);

        return $this->saved($request, redirect()->route('admin.material-types.index'), __('Material type created successfully.'));
    }

    /**
     * Show the form for editing a material type.
     */
    public function edit(MaterialType $materialType)
    {
        abort_unless($materialType->tenant_id === auth()->user()->tenant_id, 403);

        return Inertia::render('admin/material-types/Edit', [
            'materialType' => $materialType->only('id', 'code', 'name'),
        ]);
    }

    /**
     * Update the specified material type.
     */
    public function update(Request $request, MaterialType $materialType)
    {
        abort_unless($materialType->tenant_id === $request->user()->tenant_id, 403);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('material_types', 'code')
                ->where('tenant_id', $materialType->tenant_id)->ignore($materialType->id)],
            'name' => 'required|string|max:100',
        ]);

        $materialType->update($validated);

        return $this->saved($request, redirect()->route('admin.material-types.index'), __('Material type updated successfully.'));
    }

    /**
     * Remove the specified material type.
     */
    public function destroy(MaterialType $materialType)
    {
        abort_unless($materialType->tenant_id === auth()->user()->tenant_id, 403);

        $deleted = DB::transaction(function () use ($materialType) {
            $type = MaterialType::where('tenant_id', $materialType->tenant_id)->whereKey($materialType->id)->lockForUpdate()->firstOrFail();
            $materials = $type->materials()->withoutGlobalScope(TenantScope::class)->withTrashed();
            $foreignPlans = InspectionPlan::withoutGlobalScope(TenantScope::class)->withTrashed()->where('material_type_id', $type->id);

            if ($type->tenant_id === null) {
                // Shared categories can still be in use across organizations.
                if ($materials->exists() || $foreignPlans->whereNotNull('tenant_id')->exists()) {
                    return false;
                }
            } else {
                if ((clone $materials)->where('tenant_id', $type->tenant_id)->exists()) {
                    return false;
                }

                // Detach invalid references left by the old unscoped validators.
                $foreign = fn ($rows) => $rows->where('tenant_id', '!=', $type->tenant_id)->orWhereNull('tenant_id');
                $materials->where($foreign)->update(['material_type_id' => null]);
                // An invalid category filter must not turn into a generic, active plan.
                $foreignPlans->where($foreign)->update(['material_type_id' => null, 'is_active' => false]);
            }

            return $type->delete();
        }, 3);

        if (! $deleted) {
            return redirect()->route('admin.material-types.index')
                ->with('error', __('Cannot delete a material type assigned to materials. Reassign those materials first.'));
        }

        return redirect()->route('admin.material-types.index')
            ->with('success', __('Material type deleted successfully.'));
    }
}
