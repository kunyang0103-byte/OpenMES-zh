<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Batch;
use App\Models\Material;
use App\Models\SerialUnit;
use App\Models\WorkOrder;
use App\Rules\VisibleToCaller;
use App\Support\UnitSerialisation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Registering a serialised unit through the API; identifier rules come from the plant's settings. */
class StoreSerialUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route is behind auth:sanctum + role middleware.
    }

    protected function prepareForValidation(): void
    {
        $settings = app(UnitSerialisation::class);
        $this->merge([
            'serial_no' => $settings->normalize($this->input('serial_no')),
            'psn' => $settings->normalize($this->input('psn')),
        ]);
    }

    public function rules(): array
    {
        $settings = app(UnitSerialisation::class);

        return [
            // A unit may be registered on its process serial alone; the SN follows.
            'serial_no' => ['required_without:psn', 'nullable', ...array_slice($settings->serialRules(), 1)],
            'psn' => array_merge($settings->psnRules(), $settings->get('unit_psn_unique')
                ? [Rule::unique('serial_units', 'psn')->where('tenant_id', $this->user()->tenant_id)] : []),
            'work_order_id' => ['bail', 'nullable', 'integer',
                new VisibleToCaller(fn () => WorkOrder::forUser($this->user()))],
            'batch_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => Batch::whereHas('workOrder',
                fn ($q) => $q->forUser($this->user())->when($this->filled('work_order_id'),
                    fn ($order) => $order->whereKey($this->integer('work_order_id')))))],
            'material_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => Material::query())],
            'status' => ['nullable', Rule::in(SerialUnit::STATUSES)],
        ];
    }
}
