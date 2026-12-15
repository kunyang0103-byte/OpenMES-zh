<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use Illuminate\Validation\Rule;

class MaterialTypeRequest extends MaterialMasterRequest
{
    protected function writeRules(): array
    {
        $required = $this->requiredOnCreateRules();
        $unique = Rule::unique('material_types', 'code')->where('tenant_id', $this->user()->tenant_id)
            ->ignore($this->route('materialType'));

        return [
            'code' => ['bail', ...$required, 'string', 'max:30', $unique],
            'name' => [...$required, 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return ['code.unique' => '该物料分类编码已存在。'];
    }
}
