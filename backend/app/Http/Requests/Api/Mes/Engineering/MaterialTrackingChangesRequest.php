<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use Illuminate\Support\Arr;

class MaterialTrackingChangesRequest extends MaterialMasterRequest
{
    public function rules(): array
    {
        return Arr::only(parent::rules(), ['page', 'per_page']);
    }

    public function messages(): array
    {
        return [
            'page.integer' => '页码须为正整数。',
            'page.min' => '页码须为正整数。',
            'page.max' => '页码过大。',
            'per_page.integer' => '每页条数须为整数。',
            'per_page.between' => '每页条数须为 1 至 100。',
        ];
    }
}
