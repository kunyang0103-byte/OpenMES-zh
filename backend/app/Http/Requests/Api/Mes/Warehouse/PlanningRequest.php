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
            'updateErpBinding' => Execution::can($actor, 'edit work orders'),
            'options', 'orders' => WorkOrderPlanService::canPlan($actor) || Execution::can($actor, 'view work orders')
                || Execution::can($actor, 'edit work orders'),
            default => WorkOrderPlanService::canPlan($actor),
        };
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'options' => [],
            'orderNoPreview' => ['revision_id' => 'sometimes|nullable|'.self::ID, 'erp_project_no' => 'sometimes|nullable|string|max:100'],
            'readinessPreview' => ['revision_id' => 'required|'.self::ID, 'quantity' => 'required|integer|min:1|max:999999',
                'line_id' => 'sometimes|nullable|'.self::ID],
            'salesLines' => ['order_no' => 'required|string|max:80', 'revision_id' => 'nullable|'.self::ID],
            'orders' => [...self::LIST, 'line_id' => 'nullable|'.self::ID, 'revision_id' => 'nullable|'.self::ID,
                'sales_line_id' => 'nullable|'.self::ID, 'status' => 'nullable|string|max:30', 'active_only' => 'sometimes|boolean'],
            'updateErpBinding' => $this->bindingRules(),
            'store' => [
                ...$this->bindingRules(),
                'order_no' => 'nullable|string|max:100',
                'plan_ref' => 'nullable|string|max:100',
                'auto_generate_order_no' => 'sometimes|boolean',
                'request_key' => 'sometimes|nullable|string|max:80',
                'revision_id' => 'required|'.self::ID,
                'line_id' => 'required_without:splits|prohibits:splits|'.self::ID,
                'quantity' => 'required_without:splits|prohibits:splits|integer|min:1|max:999999',
                'splits' => 'sometimes|required|array|list|max:100',
                'splits.*' => 'required|array:line_id,quantity,erp_job_nos',
                'splits.*.erp_job_nos' => ['sometimes', 'nullable', 'array', 'max:200'],
                'splits.*.erp_job_nos.*' => ['required', 'string', 'max:100'],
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

    private function bindingRules(): array
    {
        return [
            'erp_project_no' => ['sometimes', 'nullable', 'string', 'max:100'],
            'erp_job_nos' => ['sometimes', 'nullable', 'array', 'max:200', 'prohibits:splits'],
            'erp_job_nos.*' => ['required', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return ['erp_job_nos.prohibits' => '拆分工单时，请在各拆分行填写 ERP 任务号，不可同时填写整单任务号。'];
    }

    public function after(): array
    {
        return [...parent::after(), function (\Illuminate\Validation\Validator $validator): void {
            if ($this->route()->getActionMethod() === 'store' && $this->filled(['order_no', 'plan_ref'])
                && $this->input('order_no') !== $this->input('plan_ref')) {
                $validator->errors()->add('plan_ref', '计划编号必须与工单号一致。');
            }
        }];
    }

    private function adjustmentRules(): array
    {
        return ['request_key' => 'required|string|max:64', 'reason' => 'required|string|max:1500'];
    }
}
