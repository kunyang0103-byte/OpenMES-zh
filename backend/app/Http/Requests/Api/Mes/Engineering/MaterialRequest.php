<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use Illuminate\Validation\Rule;

class MaterialRequest extends EngineeringRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50', $this->uniqueCode('materials')->where('tenant_id', $this->user()->tenant_id)],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'unit_of_measure' => 'nullable|string|max:20',
            'tracking_type' => 'sometimes|in:none,batch,serial',
            'default_scrap_percentage' => 'sometimes|numeric|decimal:0,2|between:0,100',
            'is_active' => 'sometimes|boolean',
            'material_type_id' => ['nullable', 'integer', Rule::exists('material_types', 'id')->where('tenant_id', $this->user()->tenant_id)],
        ];
    }
}
