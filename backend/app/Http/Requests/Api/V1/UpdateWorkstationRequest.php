<?php

namespace App\Http\Requests\Api\V1;

use App\Models\WorkstationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWorkstationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $line = $this->route('workstation')->line;
        abort_unless($line && $line->tenant_id === $this->user()->tenant_id, 404);

        return true;
    }

    public function rules(): array
    {
        $wsId = $this->route('workstation')?->id;

        return [
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('workstations', 'code')->ignore($wsId)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'workstation_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'workstation_type_id' => ['sometimes', 'nullable', 'integer', WorkstationType::referenceRule($this->route('workstation')->line?->tenant_id)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
