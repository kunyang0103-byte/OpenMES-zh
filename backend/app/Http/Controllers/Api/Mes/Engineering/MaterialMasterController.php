<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Http\Requests\Api\Mes\Engineering\MaterialBatchTrackingRequest;
use App\Http\Requests\Api\Mes\Engineering\MaterialMasterRequest;
use App\Http\Requests\Api\Mes\Engineering\MaterialTypeRequest;
use App\Http\Requests\Api\Mes\Engineering\UnitAliasRequest;
use App\Models\InspectionPlan;
use App\Models\Material;
use App\Models\MaterialType;
use App\Models\ProductType;
use App\Models\UnitAlias;
use App\Scopes\TenantScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MaterialMasterController extends Controller
{
    public function batchTracking(MaterialBatchTrackingRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $ids = $request->validated('material_ids');
        $tracking = $request->validated('tracking_type');

        return DB::transaction(function () use ($tenantId, $ids, $tracking) {
            // Acquire overlapping selections in a consistent order before changing any row.
            $materials = Material::where('tenant_id', $tenantId)->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->get();
            if ($materials->count() !== count($ids)) {
                throw ValidationException::withMessages(['material_ids' => '部分物料不存在或不可用，请刷新后重新选择。']);
            }

            foreach ($materials as $material) {
                if ($material->tracking_type !== $tracking) {
                    $material->update(['tracking_type' => $tracking]);
                }
            }

            return Api::ok([
                'updated_count' => $materials->count(),
                'tracking_type' => $tracking,
                'items' => $materials->map($this->material(...))->all(),
            ]);
        });
    }

    public function updateMaterial(MaterialMasterRequest $request, int $material): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validated();

        return $this->writeUnique('code', '该物料编码已存在。', function () use ($tenantId, $material, $data) {
            $row = Material::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($material);
            if (array_key_exists('unit_of_measure', $data) && blank($data['unit_of_measure'])) {
                $data['unit_of_measure'] = $row->unit_of_measure ?: 'pcs';
            }
            if (isset($data['material_type_id'])) {
                // Keep a concurrent hard delete from invalidating the validated reference.
                $type = MaterialType::availableTo($tenantId)->sharedLock()->find($data['material_type_id']);
                if (! $type) {
                    throw ValidationException::withMessages(['material_type_id' => '所选物料分类已不可用。']);
                }
            }
            $row->update($data);

            return Api::ok($this->material($row));
        });
    }

    public function toggleMaterial(MaterialMasterRequest $request, int $material): JsonResponse
    {
        return DB::transaction(function () use ($request, $material) {
            $row = Material::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($material);
            $row->update(['is_active' => ! $row->is_active]);

            return Api::ok($this->material($row));
        });
    }

    public function destroyMaterial(MaterialMasterRequest $request, int $material): JsonResponse
    {
        return DB::transaction(function () use ($request, $material) {
            $row = Material::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($material);
            if ($row->bomItems()->exists()) {
                throw ValidationException::withMessages(['material' => '该物料仍被 BOM 明细引用，无法删除，请改为停用。']);
            }
            if ($row->lots()->where('quantity_available', '>', 0)->exists()) {
                throw ValidationException::withMessages(['material' => '该物料仍有可用库存批次，无法删除。']);
            }
            $row->delete();

            return Api::ok(['id' => $material, 'deleted' => true]);
        });
    }

    public function materialTypes(MaterialTypeRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $query = MaterialType::availableTo($tenantId)->orderBy('code')->orderBy('id');

        return Api::page(
            $request->paginate($request->filter($query, active: false)),
            fn (MaterialType $type) => $this->materialType($type, $tenantId),
        );
    }

    public function storeMaterialType(MaterialTypeRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        return $this->writeUnique('code', '该物料分类编码已存在。', function () use ($request, $tenantId) {
            $type = MaterialType::create([...$request->validated(), 'tenant_id' => $tenantId]);

            return Api::ok($this->materialType($type, $tenantId), 201);
        });
    }

    public function updateMaterialType(MaterialTypeRequest $request, int $materialType): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        return $this->writeUnique('code', '该物料分类编码已存在。', function () use ($request, $tenantId, $materialType) {
            $type = MaterialType::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($materialType);
            $type->update($request->validated());

            return Api::ok($this->materialType($type, $tenantId));
        });
    }

    public function destroyMaterialType(MaterialTypeRequest $request, int $materialType): JsonResponse
    {
        return DB::transaction(function () use ($request, $materialType) {
            $type = MaterialType::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($materialType);

            // Shared types may be used by other tenants. Hard deletion would violate
            // the material FK or cascade into inspection plans, including trashed rows.
            if ($type->materials()->withoutGlobalScope(TenantScope::class)->withTrashed()->exists()
                || InspectionPlan::withoutGlobalScope(TenantScope::class)->withTrashed()->where('material_type_id', $type->id)->exists()) {
                throw ValidationException::withMessages(['material_type_id' => '该分类仍被物料或检验计划引用（含回收站记录），无法删除。']);
            }
            $type->delete();

            return Api::ok(['id' => $materialType, 'deleted' => true]);
        });
    }

    public function unitAliases(UnitAliasRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $query = UnitAlias::where('tenant_id', $tenantId)->select(['id', 'alias', 'unit'])->orderBy('alias')->orderBy('id');
        if ($request->filled('q')) {
            $term = '%'.$request->validated('q').'%';
            $query->where(fn ($rows) => $rows->whereLike('alias', $term)->orWhereLike('unit', $term));
        }
        $page = $request->paginate($query);

        return Api::ok($page->items(), extra: [
            'meta' => [...Api::pagination($page), 'known_units' => $this->knownUnits($tenantId)],
        ]);
    }

    public function storeUnitAlias(UnitAliasRequest $request): JsonResponse
    {
        return $this->writeUnique('alias', '该单位别名已存在。', function () use ($request) {
            $alias = UnitAlias::create([...$request->validated(), 'tenant_id' => $request->user()->tenant_id]);

            return Api::ok($alias->only('id', 'alias', 'unit'), 201);
        });
    }

    public function updateUnitAlias(UnitAliasRequest $request, int $unitAlias): JsonResponse
    {
        return $this->writeUnique('alias', '该单位别名已存在。', function () use ($request, $unitAlias) {
            $alias = UnitAlias::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($unitAlias);
            $alias->update($request->validated());

            return Api::ok($alias->only('id', 'alias', 'unit'));
        });
    }

    public function destroyUnitAlias(UnitAliasRequest $request, int $unitAlias): JsonResponse
    {
        return DB::transaction(function () use ($request, $unitAlias) {
            $alias = UnitAlias::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($unitAlias);
            $alias->delete();

            return Api::ok(['id' => $unitAlias, 'deleted' => true]);
        });
    }

    private function material(Material $material): array
    {
        return $material->only(
            'id', 'code', 'name', 'description', 'material_type_id', 'unit_of_measure',
            'tracking_type', 'default_intake_mode', 'default_scrap_percentage', 'is_active',
        );
    }

    private function materialType(MaterialType $type, ?int $tenantId): array
    {
        return $type->only('id', 'code', 'name') + ['read_only' => $type->tenant_id !== $tenantId];
    }

    private function knownUnits(?int $tenantId): array
    {
        return UnitAlias::where('tenant_id', $tenantId)->distinct()->pluck('unit')
            ->merge(Material::where('tenant_id', $tenantId)->distinct()->pluck('unit_of_measure'))
            ->merge(ProductType::where('tenant_id', $tenantId)->distinct()->pluck('unit_of_measure'))
            ->filter(fn ($unit) => is_string($unit) && trim($unit) !== '')
            ->map(fn (string $unit) => trim($unit))
            ->unique(fn (string $unit) => mb_strtolower($unit))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    private function writeUnique(string $field, string $message, callable $write): JsonResponse
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
