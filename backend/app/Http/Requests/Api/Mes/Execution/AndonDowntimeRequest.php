<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Enums\DowntimeKind;
use App\Models\IssueAction;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AndonDowntimeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || $actor->isWorkstationAccount() || $actor->force_password_change || $actor->hasRole(ShippedUnitTrace::ROLE)) {
            return false;
        }
        if ($this->inline()) {
            abort_unless(filled($this->header('X-Station-Session')), 401);

            return $actor->isUserAccount() && $actor->is($this->attributes->get('stationBadgeUser'))
                && Execution::can($actor, Execution::OPERATE);
        }
        if ($this->isMethodSafe()) {
            return $this->canReport() || $this->canManage();
        }
        if ($this->routeIs('mes.andon.types.*', 'mes.andon.reasons.*')) {
            return $this->canManage();
        }

        return $this->routeIs('mes.andon.report', 'mes.andon.start', 'mes.andon.stop')
            ? $this->canReport() : $this->canRespond();
    }

    public function inline(): bool
    {
        return $this->routeIs('mes-inline.andon.*');
    }

    public function canRespond(): bool
    {
        return $this->user()->hasAnyRole(['Admin', 'Supervisor'])
            || Execution::can($this->user(), Execution::SUPERVISE)
            || Execution::can($this->user(), Execution::QUALITY);
    }

    public function canReport(): bool
    {
        return $this->canRespond() || Execution::can($this->user(), Execution::OPERATE);
    }

    public function canManage(): bool
    {
        return $this->user()->hasRole('Admin') || $this->user()->checkPermissionTo('manage system settings');
    }

    public function rules(): array
    {
        $id = 'required|integer|min:1|max:9999999999999999';
        $text = 'nullable|string|max:2000';
        $title = 'required|string|max:255';
        $list = ['line_id' => 'sometimes|'.$id, 'page' => 'sometimes|integer|between:1,2147483647'];

        return match (true) {
            $this->routeIs('mes.andon.issues') => [...$list, 'status' => 'sometimes|in:open,resolved,closed,all'],
            $this->routeIs('mes.andon.downtimes') => $list,
            $this->routeIs('*.andon.report') => [
                'work_order_id' => $id, 'issue_type_id' => $id, 'title' => $title, 'description' => $text,
            ],
            $this->routeIs('mes.andon.resolve') => ['resolution_notes' => $text],
            $this->routeIs('mes.andon.actions.add') => [
                'type' => ['required', Rule::in(IssueAction::TYPES)], 'title' => $title, 'description' => $text,
                'due_date' => 'nullable|date_format:Y-m-d',
            ],
            $this->routeIs('mes.andon.actions.complete') => ['notes' => $text],
            $this->routeIs('*.andon.start') => [
                ...($this->inline() ? [] : ['line_id' => $id, 'workstation_id' => 'nullable|integer|min:1|max:9999999999999999']),
                'downtime_reason_id' => $id, 'notes' => 'nullable|string|max:1000',
            ],
            $this->routeIs('mes.andon.*.store', 'mes.andon.*.update') => $this->dictionaryRules(),
            default => [],
        };
    }

    private function dictionaryRules(): array
    {
        $type = $this->routeIs('mes.andon.types.*');
        $required = $this->isMethod('post') ? 'required' : 'sometimes|required';

        return [
            'code' => $required.'|string|max:'.($type ? 50 : 30),
            'name' => $required.'|string|max:100',
            'is_active' => 'sometimes|boolean',
            ...($type ? [
                'severity' => $required.'|in:LOW,MEDIUM,HIGH,CRITICAL',
                'is_blocking' => 'sometimes|boolean',
            ] : ['kind' => [...explode('|', $required), Rule::enum(DowntimeKind::class)]]),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $fields = array_diff(array_keys($this->all()), ['_token']);
            $allowed = array_keys($validator->getRules());
            foreach (array_diff($fields, $allowed) as $field) {
                $validator->errors()->add($field, '不支持此字段。');
            }
            if ($this->routeIs('mes.andon.*.update') && ! array_intersect($fields, $allowed)) {
                $validator->errors()->add('_', '请提供需要修改的字段。');
            }
        });
    }

    public function messages(): array
    {
        return [
            'required' => '请填写或选择:attribute。',
            'integer' => ':attribute必须是整数。',
            'min' => ':attribute不能小于:min。',
            'max' => ':attribute超出允许的上限（:max）。',
            'string' => ':attribute必须为文本。',
            'in' => '请选择有效的:attribute。',
            'kind.*' => '请选择有效的停机类别。',
            'boolean' => ':attribute只能选择是或否。',
            'date_format' => '请选择有效的截止日期。',
            'between' => '页码超出范围。',
        ];
    }

    public function attributes(): array
    {
        return [
            'line_id' => '产线', 'workstation_id' => '工位', 'work_order_id' => '工单',
            'issue_type_id' => '问题类型', 'downtime_reason_id' => '停机原因', 'page' => '页码',
            'status' => '状态', 'title' => '标题', 'description' => '描述', 'notes' => '备注',
            'resolution_notes' => '解决说明', 'type' => '整改类别', 'due_date' => '截止日期',
            'code' => '编码', 'name' => '名称', 'severity' => '严重程度', 'kind' => '停机类别',
            'is_active' => '是否启用', 'is_blocking' => '是否阻断工单',
        ];
    }
}
