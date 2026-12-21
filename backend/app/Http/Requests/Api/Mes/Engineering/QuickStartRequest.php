<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\ProductType;
use App\Services\Execution\RouteBlueprintLibrary;
use Illuminate\Validation\Rule;

class QuickStartRequest extends EngineeringRequest
{
    public function attributes(): array
    {
        return [
            'code' => '产品编码', 'name' => '产品名称', 'unit_of_measure' => '计量单位',
            'product_kind' => '产品属性',
            'description' => '产品说明', 'revision_code' => '版本编码', 'template_name' => '模板名称',
            'blueprint' => '工艺蓝图', 'line_id' => '默认产线', 'reuse_existing_product' => '复用已有产品',
        ];
    }

    public function rules(): array
    {
        return [
            'code' => 'required|string|max:50',
            'name' => 'required_unless:reuse_existing_product,true|nullable|string|max:255',
            'product_kind' => ['sometimes', 'string', Rule::in(ProductType::KINDS)],
            'unit_of_measure' => 'nullable|string|max:20',
            'description' => 'nullable|string',
            'revision_code' => 'required|string|max:50',
            'template_name' => 'nullable|string|max:255',
            'blueprint' => 'nullable|string|max:64|in:'.implode(',', RouteBlueprintLibrary::IDS),
            'line_id' => 'nullable|integer|min:1',
            'reuse_existing_product' => 'sometimes|boolean',
        ];
    }
}
