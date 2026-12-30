<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreBomItemRequest;
use App\Http\Requests\Api\V1\UpdateBomItemRequest;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Services\Material\BomService;
use App\Services\Production\OperatorWorkstationSelection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BomItemController extends Controller
{
    public function __construct(private BomService $bomService) {}

    public function index(ProcessTemplate $processTemplate): JsonResponse
    {
        abort_unless(OperatorWorkstationSelection::mayViewTemplate(request()->user(), $processTemplate), 404);
        $items = $this->bomService->listForTemplate($processTemplate);

        return response()->json(['data' => $items]);
    }

    public function store(StoreBomItemRequest $request, ProcessTemplate $processTemplate): JsonResponse
    {
        abort_unless(OperatorWorkstationSelection::mayViewTemplate(request()->user(), $processTemplate), 404);
        $this->checkReferences($processTemplate, $request->validated());
        $item = $this->bomService->addItem($processTemplate, $request->validated());

        return response()->json([
            'message' => 'BOM item added',
            'data' => $item->load(['material.materialType', 'templateStep']),
        ], 201);
    }

    public function update(UpdateBomItemRequest $request, ProcessTemplate $processTemplate, BomItem $bomItem): JsonResponse
    {
        abort_unless(OperatorWorkstationSelection::mayViewTemplate(request()->user(), $processTemplate), 404);
        abort_unless($bomItem->process_template_id === $processTemplate->id, 404);
        $this->checkReferences($processTemplate, $request->validated());
        $item = $this->bomService->updateItem($bomItem, $request->validated());

        return response()->json([
            'message' => 'BOM item updated',
            'data' => $item,
        ]);
    }

    public function destroy(ProcessTemplate $processTemplate, BomItem $bomItem): JsonResponse
    {
        abort_unless(OperatorWorkstationSelection::mayViewTemplate(request()->user(), $processTemplate), 404);
        abort_unless($bomItem->process_template_id === $processTemplate->id, 404);
        $this->bomService->removeItem($bomItem);

        return response()->json(['message' => 'BOM item removed']);
    }

    public function requirements(Request $request, ProcessTemplate $processTemplate): JsonResponse
    {
        abort_unless(OperatorWorkstationSelection::mayViewTemplate(request()->user(), $processTemplate), 404);
        $request->validate(['quantity' => 'required|numeric|gt:0']);

        $requirements = $this->bomService->calculateRequirements(
            $processTemplate,
            (float) $request->query('quantity'),
        );

        return response()->json(['data' => $requirements]);
    }

    private function checkReferences(ProcessTemplate $template, array $data): void
    {
        if (isset($data['material_id']) && (! is_numeric($data['material_id']) || ! Material::where('tenant_id', $template->tenant_id)->whereKey($data['material_id'])->exists())) {
            throw ValidationException::withMessages(['material_id' => '请选择本组织的物料。']);
        }
        if (isset($data['template_step_id']) && (! is_numeric($data['template_step_id']) || ! $template->steps()->whereKey($data['template_step_id'])->exists())) {
            throw ValidationException::withMessages(['template_step_id' => '请选择本工艺模板的工序。']);
        }
    }
}
