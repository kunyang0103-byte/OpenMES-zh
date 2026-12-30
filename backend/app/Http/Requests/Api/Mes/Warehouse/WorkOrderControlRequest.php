<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use App\Enums\ChangeEffectivePoint;
use App\Enums\ChangeRequestStatus;
use App\Enums\ChangeRequestType;
use App\Enums\RevisionLifecycle;
use App\Enums\WorkOrderStopType;
use App\Models\ProductType;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Rules\VisibleToCaller;
use App\Scopes\TenantScope;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class WorkOrderControlRequest extends FormRequest
{
    private ?WorkOrder $order = null;

    private ?WorkOrderChangeRequest $change = null;

    private ?bool $supervisionAllowed = null;

    private ?bool $editAllowed = null;

    private ?bool $approvalAllowed = null;

    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || $actor->force_password_change || $actor->isWorkstationAccount() || $actor->hasRole(ShippedUnitTrace::ROLE)) {
            return false;
        }

        return match ($this->route()->getActionMethod()) {
            'control', 'changeRequests', 'showChangeRequest' => $this->canEdit() || $this->canApprove()
                || $actor->checkPermissionTo('view work orders') || $actor->checkPermissionTo('create work orders'),
            'approveChangeRequest', 'rejectChangeRequest', 'applyChangeRequest' => $this->canApprove(),
            'stop', 'resume', 'storeChangeRequest', 'updateChangeRequest', 'submitChangeRequest', 'cancelChangeRequest' => $this->canEdit(),
            default => false,
        };
    }

    public function supervises(): bool
    {
        return $this->supervisionAllowed ??= $this->user()->hasAnyRole(['Admin', 'Supervisor']) || Execution::can($this->user(), Execution::SUPERVISE);
    }

    public function canEdit(): bool
    {
        return $this->editAllowed ??= $this->supervises() || $this->user()->checkPermissionTo('edit work orders');
    }

    public function canApprove(): bool
    {
        return $this->approvalAllowed ??= $this->supervises() || $this->user()->checkPermissionTo('approve work order changes');
    }

    private function restrictedToAssignedLines(): bool
    {
        return ! $this->user()->hasAnyRole(['Admin', 'Supervisor']);
    }

    public function changes(): Builder
    {
        $tenant = $this->user()->tenant_id;

        return WorkOrderChangeRequest::where('tenant_id', $tenant)
            ->whereHas('workOrder', fn ($query) => $query->withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenant)
                ->when($this->restrictedToAssignedLines(), fn ($orders) => $orders->forUser($this->user())));
    }

    public function change(): WorkOrderChangeRequest
    {
        return $this->change ??= $this->changes()->findOrFail($this->route('changeRequest'));
    }

    public function order(): WorkOrder
    {
        return $this->order ??= WorkOrder::where('tenant_id', $this->user()->tenant_id)
            ->when($this->restrictedToAssignedLines(), fn ($orders) => $orders->forUser($this->user()))
            ->findOrFail($this->route('workOrder') ?? $this->change()->work_order_id);
    }

    public function rules(): array
    {
        $action = $this->route()->getActionMethod();
        if ($this->route('workOrder')) {
            $this->order();
        }
        if ($this->route('changeRequest')) {
            $change = $this->change();
            if (in_array($action, ['approveChangeRequest', 'rejectChangeRequest'], true)
                && (int) $change->requested_by_id === $this->user()->id) {
                throw ValidationException::withMessages(['change_request' => '变更申请人不能自行审批，请由其他有权限人员审批。']);
            }
        }

        return match ($action) {
            'changeRequests' => [
                'status' => ['nullable', Rule::enum(ChangeRequestStatus::class)],
                'page' => 'sometimes|integer|between:1,2147483647',
                'per_page' => 'sometimes|integer|between:1,100',
            ],
            'stop' => [
                'type' => ['required', Rule::enum(WorkOrderStopType::class)],
                'reason' => 'required|string|max:2000',
                'requires_change' => 'sometimes|boolean',
            ],
            'resume' => [
                'notes' => 'nullable|string|max:2000',
                'change_request_id' => ['bail', 'nullable', 'integer', 'between:1,9007199254740991',
                    Rule::exists('work_order_change_requests', 'id')->where('tenant_id', $this->user()->tenant_id)
                        ->where('work_order_id', $this->order()->id)],
            ],
            'storeChangeRequest' => $this->draftRules(true),
            'updateChangeRequest' => $this->draftRules(false),
            'rejectChangeRequest' => ['reason' => 'required|string|max:5000'],
            'applyChangeRequest' => [
                'implementation_notes' => 'nullable|string|max:5000',
                'effective_from' => ['sometimes', Rule::enum(ChangeEffectivePoint::class)],
            ],
            default => [],
        };
    }

    private function draftRules(bool $creating): array
    {
        $tenant = $this->user()->tenant_id;
        $product = $this->order()->product_type_id;
        $required = $creating ? 'required' : 'sometimes|required';
        $id = ['bail', 'integer', 'between:1,9007199254740991'];

        return [
            // Only integrations originate cancellations. The human create service always creates CHANGE.
            'type' => ['sometimes', Rule::in([ChangeRequestType::Change->value])],
            'title' => $required.'|string|max:255',
            'reason' => $required.'|string|max:5000',
            'effective_from' => ['sometimes', Rule::enum(ChangeEffectivePoint::class)],
            'proposed' => $required.'|array:'.implode(',', WorkOrderChangeRequest::CHANGEABLE_FIELDS),
            'proposed.planned_qty' => 'sometimes|numeric|decimal:0,2|between:0.01,99999999.99',
            'proposed.due_date' => 'sometimes|nullable|date_format:Y-m-d',
            'proposed.description' => 'sometimes|nullable|string|max:5000',
            'proposed.production_notes' => 'sometimes|nullable|string|max:5000',
            'proposed.line_id' => ['sometimes', $this->restrictedToAssignedLines() ? 'required' : 'nullable', ...$id,
                new VisibleToCaller(fn () => TenantScope::linesFor($tenant, $this->user()))],
            'proposed.product_revision_id' => ['sometimes', 'nullable', ...$id,
                Rule::exists('product_revisions', 'id')->whereNull('deleted_at')->where('product_type_id', $product)
                    ->where('lifecycle_status', RevisionLifecycle::Released->value)
                    ->where(fn ($query) => $query->whereIn('product_type_id', ProductType::where('tenant_id', $tenant)->select('id')))],
            'proposed.bom_template_ids' => 'sometimes|array|list|max:100',
            'proposed.bom_template_ids.*' => [...$id, 'distinct',
                Rule::exists('process_templates', 'id')->whereNull('deleted_at')
                    ->where('tenant_id', $tenant)->where('product_type_id', $product)],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->isMethodSafe()) {
                return;
            }
            $fields = array_diff(array_keys($this->all()), ['_token']);
            foreach (array_diff($fields, array_keys($validator->getRules())) as $field) {
                $validator->errors()->add($field, '不支持此字段。');
            }
            if ($this->route()->getActionMethod() === 'updateChangeRequest' && ! array_diff($fields, ['type'])) {
                $validator->errors()->add('_', '请至少提供一项需要更新的内容。');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'type.*' => $this->route()->getActionMethod() === 'stop' ? '请选择有效的暂停类型。' : '请选择有效的变更类型，取消工单申请由外部系统发起。',
            'reason.*' => '请填写原因并确认长度符合要求。',
            'requires_change.*' => '请选择是否需要变更审批。',
            'notes.*' => '恢复备注须为 2000 字以内的文本。',
            'change_request_id.*' => '请选择属于本工单的变更单。',
            'title.*' => '请填写 255 字以内的变更标题。',
            'proposed.*' => '请至少填写一项允许变更的内容。',
            'proposed.planned_qty.*' => '计划数量须为正数，最多八位整数和两位小数。',
            'proposed.due_date.*' => '请填写有效的交期。',
            'proposed.line_id.*' => '请选择当前工厂的产线。',
            'proposed.product_revision_id.*' => '请选择当前产品的有效版本。',
            'proposed.bom_template_ids.*.*' => '物料清单模板无效或重复。',
            'proposed.bom_template_ids.*' => '物料清单模板列表无效。',
            'proposed.description.*' => '说明须为 5000 字以内的文本。',
            'proposed.production_notes.*' => '生产备注须为 5000 字以内的文本。',
            'implementation_notes.*' => '实施备注须为 5000 字以内的文本。',
            'effective_from.*' => '请选择有效的生效时点。',
            'status.*' => '请选择有效的变更单状态。',
            'page.*' => '页码无效。',
            'per_page.*' => '每页条数须为 1 到 100 的整数。',
        ];
    }
}
