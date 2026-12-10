<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use Illuminate\Validation\Rule;

class WorkstationRequest extends EngineeringRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('capability_ids') && ! $this->has('execution_capability_ids')) {
            $this->merge(['execution_capability_ids' => $this->input('capability_ids')]);
            $this->offsetUnset('capability_ids');
        }
    }

    public function rules(): array
    {
        $actor = $this->user();
        abort_if($this->has('craft_bindings') && ! Execution::can($actor, Execution::SUPERVISE), 403);
        $required = $this->requiredOnCreateRules();
        $station = $this->route('workstation');

        return [
            'line_id' => $this->routeIs('mes.engineering.workstations.store')
                ? ['required', 'integer', $this->activeTenantReference('lines')]
                : 'missing',
            'code' => [...$required, 'string', 'max:50', $this->uniqueCode('workstations', $station?->id)],
            'name' => [...$required, 'string', 'max:255'],
            'is_active' => 'sometimes|boolean',
            'workstation_type_id' => ['nullable', 'integer', WorkstationType::referenceRule($actor->tenant_id, true, $station?->workstation_type_id)],
            'execution_capability_ids' => 'sometimes|array|list|max:100',
            'execution_capability_ids.*' => ['required', 'integer', 'distinct', WorkstationType::referenceRule($actor->tenant_id, true)],
            'execution_capacity' => 'sometimes|required|integer|between:1,1000',
            'craft_bindings' => $station ? 'sometimes|array|list|max:100' : 'missing',
            'craft_bindings.*' => 'array:qualification_id,craft_ids',
            'craft_bindings.*.qualification_id' => ['required', 'integer', 'distinct', Rule::exists('execution_qualifications', 'id')->where('workstation_id', $station?->id)],
            'craft_bindings.*.craft_ids' => 'present|array|list|max:100',
            'craft_bindings.*.craft_ids.*' => ['required', 'integer', Rule::exists('execution_crafts', 'id')->where('tenant_key', $actor->tenant_id ?? 0)],
        ];
    }
}
