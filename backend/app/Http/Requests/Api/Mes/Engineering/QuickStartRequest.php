<?php

namespace App\Http\Requests\Api\Mes\Engineering;

class QuickStartRequest extends EngineeringRequest
{
    public function rules(): array
    {
        return [
            'code' => 'required|string|max:50',
            'name' => 'required|string|max:255',
            'unit_of_measure' => 'nullable|string|max:20',
            'description' => 'nullable|string',
            'revision_code' => 'required|string|max:50',
            'template_name' => 'nullable|string|max:255',
            'blueprint' => 'nullable|string|max:64',
            'reuse_existing_product' => 'sometimes|boolean',
        ];
    }
}
