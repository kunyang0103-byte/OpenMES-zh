<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BatchStep;
use App\Models\Workstation;
use App\Rules\VisibleToCaller;
use App\Scopes\TenantScope;
use App\Support\UnitSerialisation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A component scanned onto a serialised unit through the API. */
class BindUnitComponentApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route is behind auth:sanctum + role middleware.
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['identifier' => app(UnitSerialisation::class)->normalize($this->input('identifier'))]);
    }

    public function rules(): array
    {
        return [
            'identifier' => ['required', 'string', 'max:100'],
            'material_id' => ['nullable', 'integer', Rule::exists('materials', 'id')->where('tenant_id', $this->user()->tenant_id)->withoutTrashed()],
            'quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999'],
            'batch_step_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => BatchStep::whereHas('batch',
                fn ($q) => $q->where('work_order_id', $this->route('serialUnit')->work_order_id)
                    ->whereHas('workOrder', fn ($order) => $order->forUser($this->user()))))],
            'workstation_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => Workstation::whereIn('line_id',
                TenantScope::linesFor($this->user()->tenant_id, $this->user())->select('id')))],
        ];
    }
}
