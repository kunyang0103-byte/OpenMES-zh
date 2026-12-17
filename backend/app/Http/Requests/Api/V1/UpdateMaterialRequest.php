<?php

namespace App\Http\Requests\Api\V1;

use App\Models\MaterialType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMaterialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        return [
            'tracking_reason.string' => '变更原因须为文字。',
            'tracking_reason.max' => '变更原因不能超过 500 个字符。',
            'confirm_impact.boolean' => '影响确认须为布尔值。',
            'tracking_type.in' => '追溯方式须为无需追溯、批次或序列号。',
        ];
    }

    public function rules(): array
    {
        return [
            'code' => ['sometimes', 'string', 'max:50', Rule::unique('materials', 'code')->ignore($this->route('material'))],
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'material_type_id' => ['sometimes', 'integer', MaterialType::referenceRule($this->user()->tenant_id)],
            'unit_of_measure' => ['sometimes', 'string', 'max:20'],
            'tracking_type' => ['sometimes', 'string', 'in:none,batch,serial'],
            'tracking_reason' => ['nullable', 'string', 'max:500'],
            'confirm_impact' => ['nullable', 'boolean'],
            // Make-or-buy: a manufactured material is a subassembly that BOM
            // explosion descends into via its producing template.
            'is_manufactured' => ['nullable', 'boolean'],
            'producing_process_template_id' => ['nullable', 'integer', 'exists:process_templates,id'],
            'default_scrap_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'extra_data' => ['nullable', 'array'],
            'external_code' => ['nullable', 'string', 'max:100'],
            'external_system' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
