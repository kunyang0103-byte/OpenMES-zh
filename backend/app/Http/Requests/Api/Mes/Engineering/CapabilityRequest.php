<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\WorkstationType;

class CapabilityRequest extends EngineeringRequest
{
    public function attributes(): array
    {
        return [
            'code' => '能力编码', 'name' => '能力名称', 'description' => '能力说明', 'is_active' => '启用状态',
        ];
    }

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
