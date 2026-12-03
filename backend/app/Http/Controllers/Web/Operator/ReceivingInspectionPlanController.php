<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\InspectionPlan;
use App\Models\Material;
use App\Services\Execution\Execution;
use App\Services\Quality\InspectionPlanVersionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReceivingInspectionPlanController extends Controller
{
    public function __construct(private InspectionPlanVersionService $versions) {}

    public function index(Request $request): Response
    {
        $tenantId = $this->authorizeQuality($request);
        $selection = $request->validate(['material_id' => ['nullable', 'integer'], 'plan_id' => ['nullable', 'integer']]);
        $plans = InspectionPlan::where('tenant_id', $tenantId)->whereNotNull('material_id');
        $plan = isset($selection['plan_id']) ? (clone $plans)->findOrFail($selection['plan_id']) : null;
        $materialId = $plan?->material_id ?? ($selection['material_id'] ?? null);

        return Inertia::render('operator/inspections/Plans', [
            'materials' => Material::where('tenant_id', $tenantId)->active()->orderBy('code')->get(['id', 'code', 'name']),
            'plans' => $materialId ? $plans->where('material_id', $materialId)->latest('id')->get(['id', 'name', 'version', 'published_at', 'is_active']) : [],
            'materialId' => $materialId,
            'plan' => $plan ? [...$plan->only('id', 'name', 'description', 'material_id', 'version', 'published_at', 'is_active'),
                'criteria' => InspectionPlan::normalizeCriteria($plan->criteria)] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenantId = $this->authorizeQuality($request);
        $attributes = $this->attributes($request, $tenantId);
        $plan = InspectionPlan::create([...$attributes, 'tenant_id' => $tenantId, 'version' => 1, 'is_active' => false]);

        return $this->edit($plan)->with('success', '检验方案草稿已保存。');
    }

    public function update(Request $request, InspectionPlan $inspectionPlan): RedirectResponse
    {
        $tenantId = $this->authorizeQuality($request);
        abort_unless($inspectionPlan->tenant_id === $tenantId && $inspectionPlan->material_id, 404);
        $attributes = $this->attributes($request, $tenantId, $inspectionPlan->material_id);
        $plan = DB::transaction(function () use ($inspectionPlan, $attributes) {
            $plan = $this->lockedGroupMember($inspectionPlan);
            if ($plan->isPublished()) {
                return $this->versions->createNewVersion($plan, $attributes);
            }
            $plan->update($attributes);

            return $plan;
        }, 3);

        return $this->edit($plan)->with('success', '检验方案草稿已保存。');
    }

    public function publish(Request $request, InspectionPlan $inspectionPlan): RedirectResponse
    {
        $tenantId = $this->authorizeQuality($request);
        abort_unless($inspectionPlan->tenant_id === $tenantId && $inspectionPlan->material_id, 404);
        $plan = DB::transaction(function () use ($inspectionPlan) {
            $plan = $this->lockedGroupMember($inspectionPlan);
            $criteria = InspectionPlan::normalizeCriteria($plan->criteria);
            if (! collect($criteria)->contains(fn ($criterion) => $criterion['required'] ?? true)) {
                throw ValidationException::withMessages(['criteria' => '发布前至少填写一个必检项。']);
            }

            return $this->versions->publish($plan);
        }, 3);

        return $this->edit($plan)->with('success', '已发布来料检验方案。');
    }

    private function authorizeQuality(Request $request): ?int
    {
        Execution::authorize($request->user(), Execution::QUALITY);

        return $request->user()->tenant_id;
    }

    private function attributes(Request $request, ?int $tenantId, ?int $materialId = null): array
    {
        $data = $request->validate([
            'material_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'criteria' => ['present', 'array', 'list', 'max:100'],
            'criteria.*' => ['required', 'array:name,type,required,unit,spec_min,spec_max'],
            'criteria.*.name' => ['required', 'string', 'max:150'],
            'criteria.*.type' => ['required', 'in:visual,measurement,functional,pass_fail'],
            'criteria.*.required' => ['required', 'boolean'],
            'criteria.*.unit' => ['nullable', 'string', 'max:30'],
            'criteria.*.spec_min' => ['nullable', 'numeric'],
            'criteria.*.spec_max' => ['nullable', 'numeric'],
        ]);
        if (($materialId && (int) $data['material_id'] !== $materialId)
            || ! Material::where('tenant_id', $tenantId)->whereKey($data['material_id'])->active()->exists()) {
            throw ValidationException::withMessages(['material_id' => '请选择本组织有效的物料。方案版本沿用原物料。']);
        }
        foreach ($data['criteria'] as $index => $criterion) {
            if ($criterion['type'] === 'measurement' && isset($criterion['spec_min'], $criterion['spec_max'])
                && $criterion['spec_min'] > $criterion['spec_max']) {
                throw ValidationException::withMessages(["criteria.$index.spec_max" => '检项上限不能低于下限。']);
            }
        }

        return $data;
    }

    private function lockedGroupMember(InspectionPlan $plan): InspectionPlan
    {
        InspectionPlan::whereKey($plan->rootId())->lockForUpdate()->firstOrFail();

        return InspectionPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
    }

    private function edit(InspectionPlan $plan): RedirectResponse
    {
        return redirect()->route('operator.inspections.plans.index', ['plan_id' => $plan->id]);
    }
}
