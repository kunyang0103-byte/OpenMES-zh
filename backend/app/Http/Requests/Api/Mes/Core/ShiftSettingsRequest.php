<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Validation\Validator;

class ShiftSettingsRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || $actor->isWorkstationAccount() || $actor->force_password_change || $actor->hasRole(ShippedUnitTrace::ROLE)) {
            return false;
        }

        if ($this->routeIs('mes.core.corrections.reject')) {
            return Execution::can($actor, Execution::SUPERVISE);
        }

        return $this->canManage() || ($this->routeIs('mes.core.settings.shifts.index')
            && ($actor->hasRole('Supervisor') || Execution::can($actor, Execution::SUPERVISE)));
    }

    public function canManage(): bool
    {
        return $this->user()->hasRole('Admin') || $this->user()->checkPermissionTo('manage system settings');
    }

    public function rules(): array
    {
        if ($this->routeIs('mes.core.corrections.reject')) {
            return ['note' => 'required|string|max:1000'];
        }
        if ($this->routeIs('mes.core.settings.shifts.index')) {
            return [
                ...$this->pageRules(),
                'scope' => 'sometimes|in:all,global,line',
                'line_id' => 'sometimes|integer|min:1',
                'is_active' => 'sometimes|in:0,1,true,false',
            ];
        }
        if (! $this->routeIs('mes.core.settings.shifts.store', 'mes.core.settings.shifts.update')) {
            return [];
        }

        $required = $this->routeIs('mes.core.settings.shifts.update') ? ['sometimes', 'required'] : ['required'];

        return [
            'name' => [...$required, 'string', 'max:50'],
            'code' => [...$required, 'string', 'max:10'],
            'start_time' => [...$required, 'date_format:H:i'],
            'end_time' => [...$required, 'date_format:H:i', 'different:start_time'],
            'line_id' => 'nullable|integer|min:1',
            'days_of_week' => 'nullable|array|list|min:1|max:7',
            'days_of_week.*' => 'integer|between:1,7|distinct',
            'sort_order' => 'nullable|integer|min:0|max:32767',
            'is_active' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => '请填写班次名称。',
            'name.string' => '班次名称必须为文本。',
            'name.max' => '班次名称不能超过 50 个字符。',
            'code.required' => '请填写班次编码。',
            'code.string' => '班次编码必须为文本。',
            'code.max' => '班次编码不能超过 10 个字符。',
            'start_time.required' => '请选择开始时间。',
            'note.required' => '请填写驳回原因。',
            'note.string' => '驳回原因必须为文本。',
            'note.max' => '驳回原因不能超过 1000 个字符。',
            'end_time.different' => '开始时间和结束时间不能相同。',
            'end_time.required' => '请选择结束时间。',
            'start_time.date_format' => '开始时间须使用时分格式，例如 08:00。',
            'end_time.date_format' => '结束时间须使用时分格式，例如 20:00。',
            'line_id.*' => '请选择有效的产线。',
            'days_of_week.*.integer' => '生效星期必须为整数。',
            'days_of_week.*.between' => '生效星期必须在周一至周日之间。',
            'days_of_week.*.distinct' => '生效星期不能重复。',
            'days_of_week.*' => '请从周一至周日中至少选择一天。',
            'sort_order.*' => '排序号必须为 0 至 32767 的整数。',
            'is_active.*' => '请选择有效的启用状态。',
            'scope.*' => '请选择有效的适用范围。',
            'page.*' => '页码无效。',
            'per_page.*' => '每页条数必须为 1 至 100 的整数。',
            'q.*' => '搜索内容必须为 120 个字符以内的文本。',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        if ($this->isMethodSafe()) {
            return;
        }

        $validator->after(function (Validator $validator): void {
            $fields = array_diff(array_keys($this->all()), $this->transportFields());
            $accepted = array_keys($validator->getRules());
            foreach (array_diff($fields, $accepted) as $field) {
                $validator->errors()->add($field, '不支持此字段。');
            }
            if ($this->routeIs('mes.core.settings.shifts.update') && ! array_intersect($fields, $accepted)) {
                $validator->errors()->add('_', '请至少提供一个需要更新的字段。');
            }
        });
    }
}
