<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use App\Services\Execution\Execution;
use App\Services\Execution\WorkOrderPlanService;

class PlanningRequest extends WarehouseRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return match ($this->route()->getActionMethod()) {
            'options', 'orders' => WorkOrderPlanService::canPlan($actor) || Execution::can($actor, 'view work orders'),
            default => WorkOrderPlanService::canPlan($actor),
        };
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'options' => [],
            'salesLines' => ['order_no' => 'required|string|max:80', 'revision_id' => 'nullable|'.self::ID],
            'orders' => [...self::LIST, 'line_id' => 'nullable|'.self::ID, 'revision_id' => 'nullable|'.self::ID,
                'sales_line_id' => 'nullable|'.self::ID, 'status' => 'nullable|string|max:30'],
            'store' => [
                'order_no' => 'required_without:plan_ref|string|max:100',
                'plan_ref' => 'required_without:order_no|string|max:100',
                'revision_id' => 'required|'.self::ID,
                'line_id' => 'required_without:splits|prohibits:splits|'.self::ID,
                'quantity' => 'required_without:splits|prohibits:splits|integer|min:1|max:999999',
                'splits' => 'sometimes|required|array|list|max:100',
                'splits.*' => 'required|array:line_id,quantity',
                'splits.*.line_id' => 'required|distinct|'.self::ID,
                'splits.*.quantity' => 'required|integer|min:1|max:999999',
                'sales_line_id' => 'nullable|'.self::ID,
                'sales_order' => 'nullable|string|max:80',
                'planned_start_at' => 'nullable|string|date|max:40',
            ],
            'reduce' => [...$this->adjustmentRules(), 'new_target' => 'required|integer|min:0|max:999999'],
            'cancel' => $this->adjustmentRules(),
        };
    }

    public function after(): array
    {
        return [...parent::after(), function (\Illuminate\Validation\Validator $validator): void {
            if ($this->route()->getActionMethod() === 'store' && $this->filled(['order_no', 'plan_ref'])
                && $this->input('order_no') !== $this->input('plan_ref')) {
                $validator->errors()->add('plan_ref', 'The plan reference must match the work order number.');
            }
        }];
    }

    private function adjustmentRules(): array
    {
        return ['request_key' => 'required|string|max:64', 'reason' => 'required|string|max:1500'];
    }
}
