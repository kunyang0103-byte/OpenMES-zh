<?php

namespace App\Http\Requests\Api\V1;

use App\Models\WorkstationType;
use Illuminate\Foundation\Http\FormRequest;

class UpdateWorkstationTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('workstation_type'));
    }

    public function rules(): array
    {
        $type = $this->route('workstation_type');

        return [
            'code' => ['sometimes', 'required', 'string', 'max:50', WorkstationType::uniqueCode($type?->tenant_key, $type?->id)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
