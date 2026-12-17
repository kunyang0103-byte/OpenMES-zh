<?php

namespace App\Http\Requests\Api\Mes\Engineering;

class MaterialTrackingImpactRequest extends MaterialMasterRequest
{
    public function rules(): array
    {
        return ['to' => ['required', 'string', 'in:none,batch,serial']];
    }

    public function messages(): array
    {
        return [
            'to.required' => '请选择目标追溯方式。',
            'to.string' => '目标追溯方式格式不正确。',
            'to.in' => '目标追溯方式须为无需追溯、批次或序列号。',
        ];
    }
}
