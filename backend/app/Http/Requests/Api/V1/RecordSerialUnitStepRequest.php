<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BatchStep;
use App\Models\Workstation;
use App\Rules\VisibleToCaller;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One processing event on a serialised unit: where, what was measured, and the verdict. */
class RecordSerialUnitStepRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route is behind auth:sanctum + role middleware.
    }

    public function rules(): array
    {
        return [
            'batch_step_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => BatchStep::whereHas('batch',
                fn ($q) => $q->where('work_order_id', $this->route('serialUnit')->work_order_id)
                    ->whereHas('workOrder', fn ($order) => $order->forUser($this->user()))))],
            'workstation_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => Workstation::whereIn('line_id',
                TenantScope::linesFor($this->user()->tenant_id, $this->user())->select('id')))],
            'parameters' => ['nullable', 'array'],
            'result' => ['nullable', Rule::in(['pass', 'fail', 'rework'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
