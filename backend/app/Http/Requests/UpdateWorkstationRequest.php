<?php

namespace App\Http\Requests;

use App\Models\Line;
use App\Services\CustomFieldService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Editing a workstation, including who works at it and which operator screens it shows. */
class UpdateWorkstationRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless($this->route('workstation')->line_id === $this->route('line')->id, 404);

        return true; // The named route is authorized by TabAccessMiddleware.
    }

    public function rules(): array
    {
        $basic = [
            'code' => ['required', 'string', 'max:50', 'unique:workstations,code,'.$this->route('workstation')->id],
            'name' => ['required', 'string', 'max:255'],
            'workstation_type' => ['nullable', 'string', 'max:100'],
            'workstation_type_id' => StoreWorkstationRequest::primaryTypeRules($this->route('line')->tenant_id, $this->route('workstation')->workstation_type_id),
            'is_active' => ['boolean'],
            ...StoreWorkstationRequest::executionRules($this->route('line')->tenant_id),
        ];

        if (! $this->user()->can('administerProduction', Line::class)) {
            return $basic + ['worker_ids' => ['prohibited']];
        }

        return array_merge($basic, [
            'worker_ids' => ['nullable', 'array'],
            'worker_ids.*' => [Rule::exists('workers', 'id')->where('tenant_id', $this->route('line')->tenant_id)],
            ...StoreWorkstationRequest::operatorScreenRules(),
        ], app(CustomFieldService::class)->rules('workstation'));
    }

    public function attributes(): array
    {
        return app(CustomFieldService::class)->attributeNames('workstation');
    }
}
