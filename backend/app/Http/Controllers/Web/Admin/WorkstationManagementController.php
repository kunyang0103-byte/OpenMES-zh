<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreWorkstationRequest;
use App\Http\Requests\UpdateWorkstationRequest;
use App\Models\Line;
use App\Models\Worker;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\CustomFieldService;
use App\Services\Execution\Execution;
use App\Services\Execution\StationAssignments;
use App\Services\Production\OperatorScreens;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class WorkstationManagementController extends Controller
{
    /**
     * Display workstations for a specific line
     */
    public function index(Line $line, CustomFieldService $cf, OperatorScreens $screens)
    {
        $canAdministerProduction = Gate::allows('administerProduction', Line::class);
        $workstations = $line->workstations()
            ->with('executionCapabilities:id,is_active', 'workstationType:id,name')
            ->withCount('templateSteps')
            ->when($canAdministerProduction, fn ($query) => $query->withCount('workers'))
            ->orderBy('code')
            ->get();
        $derived = $canAdministerProduction ? $screens->derivedFor($workstations) : [];

        return Inertia::render('admin/workstations/Index', [
            'canAdministerProduction' => $canAdministerProduction,
            'canManageWorkstationTypes' => $this->canManageWorkstationTypes(),
            'workers' => $canAdministerProduction ? $this->workerOptions($line) : [],
            'executionCapabilities' => $this->executionCapabilityOptions(),
            'customFields' => $canAdministerProduction ? $cf->clientConfig('workstation') : [],
            'line' => $line->only('id', 'name', 'code'),
            'workstations' => $workstations->map(fn ($ws) => array_merge(
                $this->formData($ws, $canAdministerProduction),
                ['template_steps_count' => $ws->template_steps_count],
                $canAdministerProduction ? [
                    'workers_count' => $ws->workers_count,
                    // What the routing gives the bench, shown beside the manual choice.
                    'derived_screens' => $derived[$ws->id],
                ] : [],
            ))->values(),
        ]);
    }

    /**
     * Show the form for creating a new workstation
     */
    public function create(Line $line, CustomFieldService $cf)
    {
        $canAdministerProduction = Gate::allows('administerProduction', Line::class);

        return Inertia::render('admin/workstations/Create', [
            'canAdministerProduction' => $canAdministerProduction,
            'canManageWorkstationTypes' => $this->canManageWorkstationTypes(),
            'line' => $line->only('id', 'name', 'code'),
            'executionCapabilities' => $this->executionCapabilityOptions(),
            'customFields' => $canAdministerProduction ? $cf->clientConfig('workstation') : [],
        ]);
    }

    /**
     * Store a newly created workstation
     */
    public function store(StoreWorkstationRequest $request, Line $line, CustomFieldService $cf)
    {
        $validated = $request->validated();
        // An empty list means "follow the routing".
        if (array_key_exists('operator_screens', $validated)) {
            $validated['operator_screens'] = $validated['operator_screens'] ?: null;
        }
        if (array_key_exists('unit_label_actions', $validated)) {
            $validated['unit_label_actions'] = $validated['unit_label_actions'] ?: null;
        }

        $validated['line_id'] = $line->id;
        $validated['is_active'] = $request->boolean('is_active', true);
        unset($validated['custom_field_files']);
        if (Gate::allows('administerProduction', Line::class) && $cf->touched($request)) {
            $validated['custom_fields'] = $cf->fromRequest($request, 'workstation') ?: null;
        }

        $capabilities = $validated['execution_capability_ids'] ?? [];
        unset($validated['execution_capability_ids']);
        DB::transaction(function () use ($validated, $capabilities) {
            Workstation::create($validated)->executionCapabilities()->sync($capabilities);
        });

        return redirect()->route('admin.lines.workstations.index', $line)
            ->with('success', 'Workstation created successfully.');
    }

    /**
     * Show the form for editing a workstation
     */
    public function edit(Line $line, Workstation $workstation, CustomFieldService $cf, OperatorScreens $screens)
    {
        if ($workstation->line_id !== $line->id) {
            abort(404);
        }

        $canAdministerProduction = Gate::allows('administerProduction', Line::class);
        $form = $this->formData($workstation, $canAdministerProduction);
        if ($canAdministerProduction) {
            $form['derived_screens'] = $screens->derived($workstation);
        }

        return Inertia::render('admin/workstations/Edit', [
            'canAdministerProduction' => $canAdministerProduction,
            'canManageWorkstationTypes' => $this->canManageWorkstationTypes(),
            'line' => $line->only('id', 'name', 'code'),
            'workstation' => $form,
            'executionCapabilities' => $this->executionCapabilityOptions(),
            'customFields' => $canAdministerProduction ? $cf->clientConfig('workstation') : [],
            'workers' => $canAdministerProduction ? $this->workerOptions($line) : [],
        ]);
    }

    private function workerOptions(Line $line)
    {
        $workers = Worker::where('tenant_id', $line->tenant_id)->active()->orderBy('name')->with('workstation')
            ->when(Worker::hasModuleRelation('crew'), fn ($query) => $query->with('crew'))
            ->get();

        return $workers->map(fn ($w) => [
            'id' => $w->id,
            'name' => $w->name,
            'code' => $w->code,
            'workstation_id' => $w->workstation_id,
            'workstation_name' => $w->workstation?->name,
            'crew_name' => Worker::hasModuleRelation('crew') ? $w->crew?->name : null,
        ])->values();
    }

    private function formData(Workstation $workstation, bool $canAdministerProduction): array
    {
        $privateFields = $canAdministerProduction ? ['operator_screens', 'unit_label_actions', 'custom_fields'] : [];

        return [...$workstation->only('id', 'code', 'name', 'workstation_type', 'workstation_type_id', 'is_active', 'execution_capacity', ...$privateFields),
            'execution_capability_ids' => $workstation->executionCapabilities->filter(fn ($type) => $type->is_active)->values()->modelKeys(),
            'primary_capability' => $workstation->workstationType?->name];
    }

    private function executionCapabilityOptions()
    {
        return WorkstationType::active()->orderBy('name')->get(['id', 'name', 'code']);
    }

    private function canManageWorkstationTypes(): bool
    {
        return Gate::any(['configureCapabilities', 'administerDirectory'], WorkstationType::class);
    }

    /**
     * Update the specified workstation
     */
    public function update(UpdateWorkstationRequest $request, Line $line, Workstation $workstation, CustomFieldService $cf)
    {
        $validated = $request->validated();
        $canAdministerProduction = Gate::allows('administerProduction', Line::class);
        // An empty list means "follow the routing"; a request without the key
        // (a script editing the name) leaves the bench's choice alone.
        if (array_key_exists('operator_screens', $validated)) {
            $validated['operator_screens'] = $validated['operator_screens'] ?: null;
        }
        if (array_key_exists('unit_label_actions', $validated)) {
            $validated['unit_label_actions'] = $validated['unit_label_actions'] ?: null;
        }

        if ($request->exists('is_active') || $canAdministerProduction) {
            $validated['is_active'] = $request->boolean('is_active');
        }
        unset($validated['custom_field_files']);
        if ($canAdministerProduction && $cf->touched($request)) {
            $validated['custom_fields'] = $cf->fromRequest($request, 'workstation', $workstation->custom_fields) ?: null;
        }

        $capabilities = $validated['execution_capability_ids'] ?? null;
        $workerIds = $canAdministerProduction ? ($validated['worker_ids'] ?? []) : null;
        unset($validated['execution_capability_ids'], $validated['worker_ids']);
        DB::transaction(function () use ($line, $workstation, $validated, $capabilities, $workerIds) {
            $locked = Workstation::lockForUpdate()->findOrFail($workstation->id);
            if (isset($validated['execution_capacity']) && $validated['execution_capacity'] < $locked->execution_capacity) {
                Execution::require($validated['execution_capacity'] >= app(StationAssignments::class)->occupied($locked->id, true),
                    '新容量低于该工位当前已认领台数。');
            }
            $locked->update($validated);
            if ($capabilities !== null) {
                $locked->executionCapabilities()->sync($capabilities);
            }

            if ($workerIds !== null) {
                Worker::where('tenant_id', $line->tenant_id)->where('workstation_id', $locked->id)
                    ->whereNotIn('id', $workerIds)->update(['workstation_id' => null]);
                Worker::where('tenant_id', $line->tenant_id)->whereIn('id', $workerIds)
                    ->update(['workstation_id' => $locked->id]);
            }
        });

        return redirect()->route('admin.lines.workstations.index', $line)
            ->with('success', 'Workstation updated successfully.');
    }

    /**
     * Remove the specified workstation
     */
    public function destroy(Line $line, Workstation $workstation)
    {
        // Ensure workstation belongs to this line
        if ($workstation->line_id !== $line->id) {
            abort(404);
        }

        // Check if workstation has template steps
        if ($workstation->templateSteps()->count() > 0) {
            return redirect()->route('admin.lines.workstations.index', $line)
                ->with('error', 'Cannot delete workstation with existing template steps. Deactivate it instead.');
        }

        try {
            $workstation->delete();
        } catch (QueryException $e) {
            return redirect()->route('admin.lines.workstations.index', $line)
                ->with('error', 'Cannot delete: this workstation is still referenced elsewhere. Deactivate it instead.');
        }

        return redirect()->route('admin.lines.workstations.index', $line)
            ->with('success', 'Workstation deleted successfully.');
    }

    /**
     * Toggle workstation active status
     */
    public function toggleActive(Line $line, Workstation $workstation)
    {
        // Ensure workstation belongs to this line
        if ($workstation->line_id !== $line->id) {
            abort(404);
        }

        $workstation->update(['is_active' => ! $workstation->is_active]);

        $status = $workstation->is_active ? 'activated' : 'deactivated';

        return redirect()->route('admin.lines.workstations.index', $line)
            ->with('success', "Workstation {$status} successfully.");
    }
}
