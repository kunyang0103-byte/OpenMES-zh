<?php

namespace App\Http\Requests\Api\Mes\Engineering;

class ProductSubassemblyTreeRequest extends EngineeringRequest
{
    public function rules(): array
    {
        return [
            'revision_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:2147483647'],
        ];
    }

    public function attributes(): array
    {
        return [
            'revision_id' => '产品版本',
        ];
    }
}
