<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Inspection;
use App\Models\InspectionPlan;
use App\Models\Material;
use App\Services\Execution\Execution;
use App\Services\Quality\ReceivingSamplingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ReceivingSamplingController extends Controller
{
    public function publish(Request $request, ReceivingSamplingService $service)
    {
        Execution::authorize($request->user(), Execution::QUALITY);
        $data = $request->validate(['plan_id' => 'required|integer', 'revision' => 'nullable|string|max:80', 'sip_ref' => 'required|string|max:120',
            'aql' => 'required|string|max:40', 'bands' => 'required|array|min:1', 'bands.*.min' => 'required|integer|min:1', 'bands.*.max' => 'required|integer|min:1',
            'bands.*.size' => 'required|integer|min:1', 'bands.*.accept' => 'required|integer|min:0', 'bands.*.reject' => 'required|integer|min:1',
            'photo' => 'required|boolean']);
        $plan = InspectionPlan::findOrFail($data['plan_id']);
        $material = Material::where('tenant_id', $request->user()->tenant_id)->findOrFail($plan->material_id);
        $service->publish($material, $plan, $data['revision'] ?? '', $data['sip_ref'], $data['aql'], $data['bands'], (bool) $data['photo'], $request->user());

        return back()->with('success', '已发布该物料版本的抽样标准。');
    }

    public function record(Request $request, Inspection $inspection, ReceivingSamplingService $service)
    {
        $this->authorize('recordResult', $inspection);
        $data = $request->validate(['sampled_qty' => 'required|integer|min:1', 'defective_qty' => 'required|integer|min:0', 'defect_category' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:1200', 'photo' => 'nullable|image|max:8192']);
        $service->record($inspection, $data, $request->file('photo'), $request->user());

        return back()->with('success', '抽样结果已登记。');
    }

    public function photo(Request $request, Inspection $inspection, ReceivingSamplingService $service)
    {
        $this->authorize('view', $inspection);
        abort_unless($inspection->tenant_id === $request->user()->tenant_id, 404);
        $s = $service->sample($inspection->id);
        abort_unless($s?->evidence_path, 404);

        return Storage::disk('local')->download($s->evidence_path);
    }
}
