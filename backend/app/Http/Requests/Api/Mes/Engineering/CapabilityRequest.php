<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\WorkstationType;

class CapabilityRequest extends EngineeringRequest
{
    public function rules(): array
    {
        $capability = $this->route('capability');
        $required = $this->requiredOnCreateRules();

        return [
            'code' => [...$required, 'string', 'max:50', WorkstationType::uniqueCode($this->user()->tenant_id ?? 0, $capability?->id)],
            'name' => [...$required, 'string', 'max:255'],
            'description' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
