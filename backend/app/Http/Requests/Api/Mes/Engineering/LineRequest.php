<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\Line;
use App\Models\Warehouse;
use Illuminate\Validation\Rule;

class LineRequest extends EngineeringRequest
{
    public function attributes(): array
    {
        return [
            'code' => '产线编码', 'name' => '产线名称', 'description' => '产线说明',
            'warehouse_id' => '原料仓库', 'is_active' => '启用状态',
            'planning_efficiency_pct' => '计划效率', 'product_type_ids' => '适用产品',
            'product_type_ids.*' => '产品编号',
        ];
    }

    public function rules(): array
    {
        if ($this->routeIs('mes.engineering.lines.product-types')) {
            return [
                'product_type_ids' => 'present|array|list|max:1000',
                'product_type_ids.*' => ['required', 'integer', 'distinct', $this->activeTenantReference('product_types')],
            ];
        }
        abort_if($this->has('planning_efficiency_pct') && ! $this->user()->can('administerProduction', Line::class), 403);
        $required = $this->requiredOnCreateRules();

        return [
            'code' => [...$required, 'string', 'max:50', $this->uniqueCode('lines', $this->route('line')?->id)],
            'name' => [...$required, 'string', 'max:255'],
            'description' => 'nullable|string',
            'warehouse_id' => [
                'nullable',
                'integer',
                Rule::exists('warehouses', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->whereIn('kind', [Warehouse::KIND_RAW_MATERIAL, Warehouse::KIND_MIXED])
                    ->where(fn ($query) => $this->user()->tenant_id !== null
                        ? $query->where('tenant_id', $this->user()->tenant_id)
                        : $query->whereNull('tenant_id')),
            ],
            'is_active' => 'sometimes|boolean',
            'planning_efficiency_pct' => 'nullable|numeric|between:1,100',
        ];
    }

    public function messages(): array
    {
        return [
            'warehouse_id.*' => '请选择本组织已启用的原料仓或混合仓，或留空表示全厂共享。',
        ];
    }
}
