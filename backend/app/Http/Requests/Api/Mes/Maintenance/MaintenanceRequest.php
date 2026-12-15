<?php

namespace App\Http\Requests\Api\Mes\Maintenance;

use App\Http\Requests\Api\Mes\Core\CoreRequest;
use App\Models\Line;
use App\Models\MaintenanceEvent;
use App\Models\MaintenanceSchedule;
use App\Models\Tool;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class MaintenanceRequest extends CoreRequest
{
    private const TYPE_ERROR = '多租户模式下请选择本组织专属工位类型，以隔离工装/仪器台账。';

    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || $actor->isWorkstationAccount() || $actor->force_password_change || $actor->hasRole(ShippedUnitTrace::ROLE)) {
            return false;
        }

        return $this->canManage() || ($this->isMethodSafe() && Execution::can($actor, Execution::QUALITY));
    }

    public function canManage(): bool
    {
        $actor = $this->user();

        return $actor->hasAnyRole(['Admin', 'Supervisor'])
            || Execution::can($actor, Execution::ENGINEER)
            || Execution::can($actor, Execution::SUPERVISE)
            || $actor->checkPermissionTo('manage system settings');
    }

    public function rules(): array
    {
        if ($this->routeIs('mes.maintenance.*.index')) {
            return $this->pageRules() + ($this->routeIs('mes.maintenance.events.index')
                ? ['status' => 'sometimes|in:pending,in_progress,completed,cancelled'] : []);
        }

        if ($this->routeIs('mes.maintenance.events.complete')) {
            return [
                'resolution_notes' => 'nullable|string|max:2000',
                'actual_cost' => 'nullable|numeric|decimal:0,2|between:0,9999999999.99',
                'next_service_at' => 'nullable|date',
            ];
        }

        if (! $this->routeIs('mes.maintenance.*.store', 'mes.maintenance.*.update')) {
            return [];
        }

        $required = $this->isMethod('post') ? 'required' : 'sometimes|required';
        $reference = 'nullable|integer|between:1,9999999999999999';
        if ($this->routeIs('mes.maintenance.tools.*')) {
            return [
                'code' => $required.'|string|max:50',
                'name' => $required.'|string|max:255',
                'description' => 'nullable|string|max:2000',
                'workstation_type_id' => $this->user()->tenant_id === null ? $reference : $required.'|integer|between:1,9999999999999999',
                'status' => 'sometimes|in:available,in_use,maintenance,retired',
                'next_service_at' => 'nullable|date',
            ];
        }

        $shared = [
            'tool_id' => $reference,
            'line_id' => $reference,
            'workstation_id' => $reference,
            'assigned_to_id' => $reference,
            'event_type' => 'sometimes|in:planned,corrective,inspection',
            'description' => 'nullable|string|max:2000',
        ];
        if ($this->routeIs('mes.maintenance.schedules.*')) {
            return $shared + [
                'name' => $required.'|string|max:255',
                'frequency' => [...explode('|', $required), Rule::in(MaintenanceSchedule::FREQUENCIES)],
                'interval_value' => 'sometimes|integer|between:1,3650',
                'lead_time_days' => 'sometimes|integer|between:0,90',
                'next_due_at' => $required.'|date',
                'is_active' => 'sometimes|boolean',
            ];
        }

        return $shared + [
            'title' => $required.'|string|max:255',
            'scheduled_at' => $required.'|date',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        if ($this->isMethodSafe()) {
            return;
        }

        $validator->after(function (Validator $validator) {
            $accepted = array_keys($validator->getRules());
            $fields = array_diff(array_keys($this->all()), $this->transportFields());
            foreach (array_diff($fields, $accepted) as $field) {
                $validator->errors()->add($field, '不支持此字段。');
            }
            if ($this->routeIs('mes.maintenance.*.update') && ! array_intersect($fields, $accepted)) {
                $validator->errors()->add('_', '请至少提供一个需要更新的字段。');
            }
        });
    }

    public function messages(): array
    {
        return [
            'workstation_type_id.required' => self::TYPE_ERROR,
            'interval_value.*' => '周期间隔须为 1 至 3650 的整数。',
            'lead_time_days.*' => '提前天数须为 0 至 90 的整数。',
            'actual_cost.*' => '实际费用须在 0 至 9999999999.99 之间，最多保留两位小数。',
            'required' => '请填写:attribute。',
            'date' => '请填写有效的:attribute。',
            'string' => ':attribute须为文本。',
            'max.string' => ':attribute不能超过 :max 个字符。',
            'integer' => '请选择有效的:attribute。',
            'between.numeric' => ':attribute超出允许范围。',
            'boolean' => '请选择有效的启用状态。',
            'in' => '请选择有效的:attribute。',
        ];
    }

    public function attributes(): array
    {
        return [
            'page' => '页码', 'per_page' => '每页条数', 'q' => '搜索内容',
            'name' => '名称', 'title' => '工单标题', 'code' => '编码', 'description' => '说明',
            'workstation_type_id' => '工位类型', 'status' => '状态', 'next_service_at' => '下次校准日期',
            'tool_id' => '工装或仪器', 'line_id' => '产线', 'workstation_id' => '工位',
            'assigned_to_id' => '负责人', 'event_type' => '维保类型', 'frequency' => '周期频率',
            'next_due_at' => '下次到期时间', 'scheduled_at' => '计划执行时间', 'resolution_notes' => '处理说明',
        ];
    }

    public function types(): Builder
    {
        return WorkstationType::where('tenant_key', $this->user()->tenant_id ?? 0);
    }

    public function tools(): Builder
    {
        return Tool::where(function (Builder $tools) {
            $tools->whereIn('workstation_type_id', $this->types()->select('id'));
            if ($this->user()->tenant_id === null) {
                $tools->orWhereNull('workstation_type_id');
            }
        });
    }

    public function lines(): Builder
    {
        return Line::where('tenant_id', $this->user()->tenant_id);
    }

    public function workstations(): Builder
    {
        return Workstation::where('tenant_id', $this->user()->tenant_id);
    }

    public function assignees(): Builder
    {
        return User::where('tenant_id', $this->user()->tenant_id)->where('account_type', 'user')
            ->where('workbench_login_enabled', true)
            ->whereDoesntHave('roles', fn ($roles) => $roles->where('name', ShippedUnitTrace::ROLE));
    }

    private function references(): array
    {
        return [
            'tool_id' => $this->tools(), 'line_id' => $this->lines(),
            'workstation_id' => $this->workstations(), 'assigned_to_id' => $this->assignees(),
        ];
    }

    // Legacy records can have several targets. Every non-null link must agree on ownership.
    public function scoped(Builder $records, bool $forGeneration = false): Builder
    {
        $records->where(fn ($query) => $query->whereNotNull('tool_id')
            ->orWhereNotNull('line_id')->orWhereNotNull('workstation_id'));

        $links = $this->references();
        if (! $forGeneration) {
            // Retain ownership of historical records even after a target or assignee is deleted.
            $links['assigned_to_id'] = User::where('tenant_id', $this->user()->tenant_id);
            foreach ($links as $link) {
                $link->withTrashed();
            }
        }
        foreach ($links as $key => $query) {
            $records->where(fn ($rows) => $rows->whereNull($key)->orWhereIn($key, $query->select('id')));
        }

        return $records;
    }

    public function lockType(Tool $tool): void
    {
        if ($tool->workstation_type_id === null && $this->user()->tenant_id === null) {
            return;
        }
        if (! $this->types()->lockForUpdate()->find($tool->workstation_type_id)) {
            throw ValidationException::withMessages(['workstation_type_id' => $this->user()->tenant_id === null
                ? '请选择本工厂的工位类型。' : self::TYPE_ERROR]);
        }
    }

    // Validate the merged row under lock so a PATCH cannot remove the last target.
    public function lockTargets(MaintenanceSchedule|MaintenanceEvent $row): void
    {
        if (! $row->tool_id && ! $row->line_id && ! $row->workstation_id) {
            throw ValidationException::withMessages(['tool_id' => '请至少选择一项工装或仪器、产线、工位。']);
        }
        foreach ($this->references() as $key => $query) {
            if ($row->{$key} !== null && ! $query->lockForUpdate()->find($row->{$key})) {
                throw ValidationException::withMessages([$key => '请选择本组织可用的'.$this->attributes()[$key].'。']);
            }
        }
    }
}
