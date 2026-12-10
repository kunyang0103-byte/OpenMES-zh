<?php

namespace App\Http\Requests\Api\Mes\Engineering;

class TemplateRequest extends EngineeringRequest
{
    public function rules(): array
    {
        return [
            'name' => [...$this->requiredOnCreateRules(), 'string', 'max:255'],
            'is_active' => 'sometimes|boolean',
            'version' => 'sometimes|integer|between:1,2147483647',
        ];
    }
}
