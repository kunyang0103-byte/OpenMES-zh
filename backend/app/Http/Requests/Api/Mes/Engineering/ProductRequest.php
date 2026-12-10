<?php

namespace App\Http\Requests\Api\Mes\Engineering;

class ProductRequest extends EngineeringRequest
{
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
