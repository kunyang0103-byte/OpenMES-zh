<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ProductType;
use App\Models\Subassembly;
use App\Models\WorkOrder;
use App\Rules\VisibleToCaller;
use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubassemblyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Subassembly::class);

        $query = $this->visible()->with('productType');
        if (! $request->boolean('include_inactive')) {
            $query->where('is_active', true);
        }
        if ($ptId = $request->query('product_type_id')) {
            $query->where('product_type_id', $ptId);
        }

        return response()->json(['data' => $query->orderBy('name')->get()]);
    }

    public function show(Subassembly $subassembly): JsonResponse
    {
        $this->visible()->findOrFail($subassembly->id);
        $this->authorize('view', $subassembly);
        $subassembly->load('productType');

        return response()->json(['data' => $subassembly]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Subassembly::class);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:subassemblies,code'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'product_type_id' => ['bail', $request->user()->tenant_id === null ? 'nullable' : 'required', 'integer',
                new VisibleToCaller(fn () => ProductType::query())],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $data['is_active'] = $data['is_active'] ?? true;
        $s = Subassembly::create($data);

        return response()->json(['message' => 'Subassembly created', 'data' => $s->load('productType')], 201);
    }

    public function update(Request $request, Subassembly $subassembly): JsonResponse
    {
        $this->visible()->findOrFail($subassembly->id);
        $this->authorize('update', $subassembly);
        $data = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('subassemblies', 'code')->ignore($subassembly->id)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'product_type_id' => ['sometimes', 'bail', $request->user()->tenant_id === null ? 'nullable' : 'required', 'integer',
                new VisibleToCaller(fn () => ProductType::query())],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $subassembly->update($data);

        return response()->json(['message' => 'Subassembly updated', 'data' => $subassembly->fresh()]);
    }

    public function destroy(Subassembly $subassembly): JsonResponse
    {
        $this->visible()->findOrFail($subassembly->id);
        $this->authorize('delete', $subassembly);
        $subassembly->delete();

        return response()->json(['message' => 'Subassembly deleted']);
    }

    private function visible(): Builder
    {
        $actor = request()->user();

        return Subassembly::where(fn ($q) => $q->whereHas('productType', fn ($product) => $product
            ->when(! $actor->hasAnyRole(['Admin', 'Supervisor']), fn ($p) => $p->where(fn ($scope) => $scope
                ->whereHas('lines', fn ($lines) => $lines->whereIn('lines.id', TenantScope::linesFor($actor->tenant_id, $actor)->select('id')))
                ->orWhereIn('id', WorkOrder::forUser($actor)->select('product_type_id')))))
            ->when($actor->tenant_id === null, fn ($q) => $q->orWhereNull('product_type_id')));
    }
}
