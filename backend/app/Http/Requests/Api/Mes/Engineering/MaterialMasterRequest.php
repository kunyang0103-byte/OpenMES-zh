<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\Material;
use App\Models\MaterialType;
use App\Models\UnitAlias;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

class MaterialMasterRequest extends ListRequest
{
    public function authorize(): bool
    {
        // Reject out-of-scope IDs before returning any field or uniqueness errors.
        foreach (['material' => Material::class, 'materialType' => MaterialType::class, 'unitAlias' => UnitAlias::class] as $key => $model) {
            if ($id = $this->route($key)) {
                $model::where('tenant_id', $this->user()->tenant_id)->findOrFail($id, ['id']);
            }
        }

        return true;
    }

    public function rules(): array
    {
        if ($this->isMethod('GET') || $this->isMethod('HEAD')) {
            return Arr::only(parent::rules(), ['q', 'page', 'per_page']);
        }

        if ($this->isMethod('DELETE') || ($this->isMethod('POST') && $this->route('material'))) {
            return [];
        }

        return $this->writeRules();
    }

    protected function writeRules(): array
    {
        return [
            'code' => ['bail', 'sometimes', 'required', 'string', 'max:50', $this->uniqueCode('materials', (int) $this->route('material'))],
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'unit_of_measure' => 'sometimes|nullable|string|max:20',
            'tracking_type' => 'sometimes|string|in:none,batch,serial',
            'default_intake_mode' => 'sometimes|nullable|string|in:ordinary,quality',
            'default_scrap_percentage' => 'bail|sometimes|numeric|decimal:0,2|between:0,100',
            'material_type_id' => ['bail', 'nullable', 'integer', 'min:1', MaterialType::referenceRule($this->user()->tenant_id)],
            'is_active' => 'sometimes|boolean',
        ];
    }

    public function attributes(): array
    {
        return [
            'q' => '搜索内容', 'page' => '页码', 'per_page' => '每页条数',
            'code' => '编码', 'name' => '名称', 'description' => '规格说明',
            'unit_of_measure' => '计量单位', 'tracking_type' => '追踪方式',
            'default_intake_mode' => '默认来料质检',
            'default_scrap_percentage' => '默认损耗率', 'material_type_id' => '物料分类',
            'is_active' => '启用状态', 'alias' => '单位别名', 'unit' => '标准单位',
        ];
    }

    public function messages(): array
    {
        return [
            'code.unique' => '该物料编码已存在。',
            'default_scrap_percentage.decimal' => '默认损耗率最多保留两位小数。',
            'default_scrap_percentage.between' => '默认损耗率须在 0 到 100 之间。',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            foreach (array_diff(array_keys($this->all()), array_keys($validator->getRules())) as $field) {
                $validator->errors()->add($field, '不支持此字段。');
            }
            if (($this->isMethod('PATCH') || $this->isMethod('PUT')) && $this->all() === []) {
                $validator->errors()->add('_', '请至少填写一个要更新的字段。');
            }
        }];
    }
}
