<?php

namespace App\Http\Requests\Api\Mes\Engineering;

class ProductRequest extends EngineeringRequest
{
    public function attributes(): array
    {
        return [
            'code' => '产品编码', 'name' => '产品名称', 'description' => '产品说明',
            'unit_of_measure' => '计量单位', 'is_active' => '启用状态',
        ];
    }

    public function rules(): array
    {
        $required = $this->requiredOnCreateRules();

        return [
            'code' => [...$required, 'string', 'max:50', $this->uniqueCode('product_types', $this->route('product')?->id)],
            'name' => [...$required, 'string', 'max:255'],
            'description' => 'nullable|string',
            'unit_of_measure' => 'nullable|string|max:20',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
