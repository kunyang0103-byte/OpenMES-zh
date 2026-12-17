<?php

namespace App\Http\Requests\Api\Mes\Engineering;

class MaterialBatchTrackingRequest extends MaterialBatchTrackingImpactRequest
{
    protected function writeRules(): array
    {
        return [
            ...parent::writeRules(),
            'reason' => ['required', 'string', 'max:500'],
            'confirm_impact' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'reason.required' => '修改追溯方式须填写原因。',
            'reason.string' => '变更原因须为文字。',
            'reason.max' => '变更原因不能超过 500 个字符。',
            'confirm_impact.boolean' => '影响确认须为布尔值。',
        ];
    }
}
