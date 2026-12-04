<?php

namespace App\Http\Requests;

use App\Models\Line;
use App\Models\WorkstationType;
use App\Services\CustomFieldService;
use App\Services\Production\OperatorScreens;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Creating a workstation on a line (admin → line → workstations). */
class StoreWorkstationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // The named route is authorized by TabAccessMiddleware.
    }

    public function rules(): array
    {
        $basic = [
            'code' => ['required', 'string', 'max:50', 'unique:workstations,code'],
            'name' => ['required', 'string', 'max:255'],
            'workstation_type' => ['nullable', 'string', 'max:100'],
            'workstation_type_id' => self::primaryTypeRules($this->route('line')->tenant_id),
            'is_active' => ['boolean'],
            ...self::executionRules($this->route('line')->tenant_id),
        ];

        return $this->user()->can('administerProduction', Line::class)
            ? array_merge($basic, self::operatorScreenRules(), app(CustomFieldService::class)->rules('workstation'))
            : $basic;
    }

    public function attributes(): array
    {
        return app(CustomFieldService::class)->attributeNames('workstation');
    }

    /** Null or an empty list = screens follow the routing; a list pins them. */
    public static function operatorScreenRules(): array
    {
        return [
            'operator_screens' => ['nullable', 'array'],
            'operator_screens.*' => ['string', Rule::in(OperatorScreens::ALL)],
            'unit_label_actions' => ['nullable', 'array'],
            'unit_label_actions.*' => ['string', Rule::in(\App\Support\UnitLabelActions::ALL)],
        ];
    }

    public static function executionRules(?int $tenantId): array
    {
        return [
            'execution_capacity' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000'],
            'execution_capability_ids' => ['sometimes', 'array'],
            'execution_capability_ids.*' => ['required', 'integer', 'distinct',
                WorkstationType::referenceRule($tenantId, active: true)],
        ];
    }

    public static function primaryTypeRules(?int $tenantId, ?int $currentId = null): array
    {
        return ['nullable', 'integer', WorkstationType::referenceRule($tenantId, active: true, currentId: $currentId)];
    }
}
