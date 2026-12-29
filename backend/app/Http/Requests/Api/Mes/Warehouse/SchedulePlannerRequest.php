<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use App\Http\Requests\Api\Mes\Core\CoreRequest;
use App\Services\Execution\Execution;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SchedulePlannerRequest extends CoreRequest
{
    private ?Collection $lines = null;

    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && ! $actor->isWorkstationAccount() && ! $actor->force_password_change
            && ! $actor->hasRole(ShippedUnitTrace::ROLE)
            && ($this->canEdit() || ($this->isMethodSafe() && $actor->checkPermissionTo('view work orders')));
    }

    public function canEdit(): bool
    {
        $actor = $this->user();

        return $actor->hasAnyRole(['Admin', 'Supervisor']) || Execution::can($actor, Execution::SUPERVISE)
            || $actor->checkPermissionTo('create work orders') || $actor->checkPermissionTo('edit work orders');
    }

    public function accessibleLines(): Collection
    {
        return $this->lines ??= app(WorkOrderPlanService::class)->availableLines($this->user())
            ->orderBy('name')->get()->toBase()->keyBy('id');
    }

    public function rules(): array
    {
        $line = ['bail', 'integer', Rule::in($this->accessibleLines()->keys()->all())];
        $window = [
            'planned_start_at' => 'sometimes|required|string|date',
            'planned_end_at' => $this->filled('planned_start_at')
                ? 'sometimes|required|string|date|after:planned_start_at'
                : 'sometimes|required|string|date',
            'end_date' => 'nullable|date_format:Y-m-d',
            'end_shift_number' => 'nullable|integer|between:1,10',
            'force_conflict' => 'sometimes|boolean:strict',
        ];
        if ($this->isMethodSafe()) {
            return [
                'line_id' => [$this->route()->getActionMethod() === 'cellOrders' ? 'required' : 'nullable', ...$line],
                'start_date' => 'sometimes|date_format:Y-m-d',
                'view_mode' => 'sometimes|in:daily,weekly,monthly',
                'axis' => 'sometimes|in:line,workstation',
                'granularity' => 'sometimes|in:day,week',
                'days' => 'sometimes|integer|between:1,90',
                'weeks' => 'sometimes|integer|between:1,26',
                'limit' => 'sometimes|integer|between:1,100',
            ] + ($this->route()->getActionMethod() === 'cellOrders' ? [
                'start' => 'required|date_format:Y-m-d',
                'end' => 'required|date_format:Y-m-d|after_or_equal:start',
            ] : []);
        }

        return match ($this->route()->getActionMethod()) {
            'updateOrder' => $window + [
                'line_id' => ['sometimes', 'required', ...$line],
                'priority' => 'sometimes|integer|between:1,5',
                'due_date' => 'nullable|date_format:Y-m-d',
                'week_number' => 'nullable|integer|between:1,53',
                'shift_number' => 'nullable|integer|between:1,10',
                'extra_placements' => 'sometimes|array|list|max:20',
                'extra_placements.*' => 'array:id,line_id,due_date,shift_number,end_date,end_shift_number',
                'extra_placements.*.id' => 'nullable|integer|min:1|distinct',
                'extra_placements.*.line_id' => ['required', ...$line],
                'extra_placements.*.due_date' => 'required|date_format:Y-m-d',
                'extra_placements.*.end_date' => 'nullable|date_format:Y-m-d|after_or_equal:extra_placements.*.due_date',
                'extra_placements.*.shift_number' => 'nullable|integer|between:1,10',
                'extra_placements.*.end_shift_number' => 'nullable|integer|between:1,10',
            ],
            'resizeOrder' => $window,
            'undo' => ['force_conflict' => $window['force_conflict']],
            default => [],
        };
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->isMethodSafe()) {
                return;
            }
            $fields = array_diff(array_keys($this->all()), $this->transportFields());
            foreach (array_diff($fields, array_keys($validator->getRules())) as $field) {
                $validator->errors()->add($field, '不支持此排程字段。');
            }
            if ($this->route()->getActionMethod() !== 'undo' && ! array_diff($fields, ['force_conflict'])) {
                $validator->errors()->add('_', '请提供需要调整的排程内容。');
            }
        });
    }

    public function messages(): array
    {
        return [
            'line_id.*' => '请选择有权访问的有效产线。',
            'start_date.*' => '请选择有效的起始日期。',
            'start.*' => '请选择有效的起始日期。',
            'end.*' => '结束日期须有效且不能早于起始日期。',
            'view_mode.*' => '请选择日视图、周视图或月视图。',
            'axis.*' => '请选择产线或工位。',
            'granularity.*' => '请选择按日或按周统计。',
            'days.*' => '天数须为 1 至 90 的整数。',
            'weeks.*' => '周数须为 1 至 26 的整数。',
            'limit.*' => '记录条数须为 1 至 100 的整数。',
            'priority.*' => '优先级须为 1 至 5 的整数。',
            'force_conflict.*' => '请确认是否强制排入。',
            'planned_start_at.*' => '请填写有效的计划开始时间。',
            'planned_end_at.after' => '计划结束时间必须晚于开始时间。',
            'planned_end_at.*' => '请填写有效的计划结束时间。',
            'due_date.*' => '请填写有效的交期。',
            'end_date.*' => '请填写有效的结束日期。',
            'week_number.*' => '周次须为 1 至 53 的整数。',
            'shift_number.*' => '开始班次须为 1 至 10 的整数。',
            'end_shift_number.*' => '结束班次须为 1 至 10 的整数。',
            'extra_placements.*.line_id.*' => '附加排程须选择有权访问的有效产线。',
            'extra_placements.*.*.*' => '请核对附加排程编号、日期范围和班次。',
            'extra_placements.*.*' => '附加排程字段无效。',
            'extra_placements.*' => '附加排程须为列表，最多 20 项。',
        ];
    }
}
