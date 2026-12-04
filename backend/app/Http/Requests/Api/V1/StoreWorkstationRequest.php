<?php

namespace App\Http\Requests\Api\V1;

use App\Models\WorkstationType;
use Illuminate\Foundation\Http\FormRequest;

class StoreWorkstationRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless($this->route('line')->tenant_id === $this->user()->tenant_id, 404);

        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50', 'unique:workstations,code'],
            'name' => ['required', 'string', 'max:255'],
            'workstation_type' => ['nullable', 'string', 'max:100'],
            'workstation_type_id' => ['nullable', 'integer', WorkstationType::referenceRule($this->route('line')->tenant_id)],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
