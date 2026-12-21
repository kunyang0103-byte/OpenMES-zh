<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\MaterialType;

class MaterialRequest extends EngineeringRequest
{
    public function attributes(): array
    {
        return [
            'code' => '物料编码', 'name' => '物料名称', 'description' => '规格说明',
            'unit_of_measure' => '计量单位', 'tracking_type' => '追溯方式',
            'is_manufactured' => '自制半成品', 'producing_process_template_id' => '对应生产工艺模板',
            'default_intake_mode' => '默认来料质检',
            'default_scrap_percentage' => '默认损耗率', 'is_active' => '启用状态',
            'material_type_id' => '物料分类',
        ];
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50', $this->uniqueCode('materials')],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'unit_of_measure' => 'nullable|string|max:20',
            'tracking_type' => 'sometimes|in:none,batch,serial',
            'is_manufactured' => 'sometimes|boolean',
            'producing_process_template_id' => 'sometimes|nullable|integer|min:1',
            'default_intake_mode' => 'sometimes|nullable|string|in:ordinary,quality',
            'default_scrap_percentage' => 'sometimes|numeric|decimal:0,2|between:0,100',
            'is_active' => 'sometimes|boolean',
            'material_type_id' => ['nullable', 'integer', MaterialType::referenceRule($this->user()->tenant_id)],
        ];
    }
}
