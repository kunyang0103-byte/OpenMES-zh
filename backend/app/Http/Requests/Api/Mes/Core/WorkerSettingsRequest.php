<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Support\WorkbenchPermissions;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class WorkerSettingsRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || $actor->isWorkstationAccount() || $actor->force_password_change) {
            return false;
        }

        return $actor->hasRole('Admin')
            || ($this->routeIs('mes.core.settings.crafts.presets') && Execution::can($actor, Execution::ENGINEER))
            || ($this->routeIs('mes.core.settings.workers', 'mes.core.settings.crafts.presets')
                && ($actor->hasRole('Supervisor') || Execution::can($actor, Execution::SUPERVISE)));
    }

    protected function prepareForValidation(): void
    {
        if ($this->routeIs('mes.core.settings.workers.create')) {
            $this->merge($this->normalizeCodes($this->only('employee_code', 'badge_code')));
        } elseif ($this->routeIs('mes.core.settings.workers.batch')) {
            $rows = $this->input('workers');
            if (is_array($rows) && array_is_list($rows) && count($rows) <= 200) {
                $this->merge(['workers' => array_map(fn ($row) => is_array($row) ? $this->normalizeCodes($row) : $row, $rows)]);
            }
        }
    }

    private function normalizeCodes(array $row): array
    {
        // Trim separators only. A control character must still reach the validator.
        if (is_string($row['employee_code'] ?? null)) {
            $row['employee_code'] = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $row['employee_code']);
        }
        if (is_string($row['badge_code'] ?? null) && preg_match('/\A\p{Z}*\z/u', $row['badge_code'])) {
            $row['badge_code'] = null;
        }

        return $row;
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'workers' => [
                ...$this->pageRules(),
                'line_id' => 'sometimes|integer|min:1',
                'craft_id' => 'sometimes|integer|min:1',
                'badge_status' => 'sometimes|in:assigned,unassigned',
            ],
            'createWorker' => [...$this->assignmentRules(), ...$this->identityRules(), 'issue_badge' => 'sometimes|boolean'],
            'batchCreateWorkers' => $this->batchRules(),
            'updateWorker' => [...$this->assignmentRules(lineRequirement: 'sometimes'), 'name' => 'sometimes|required|string|max:255'],
            'batchUpdateWorkers' => [
                'user_ids' => 'required|array|list|min:1|max:200', 'user_ids.*' => 'integer|min:1|distinct',
                'line_mode' => ($this->filled('craft_mode') ? 'sometimes|' : '').'required|in:add,remove,replace',
                'line_ids' => $this->filled('line_mode') ? 'present|array|list|max:1000' : 'missing',
                'line_ids.*' => 'integer|min:1|distinct',
                'craft_mode' => ($this->filled('line_mode') ? 'sometimes|' : '').'required|in:add,remove,replace',
                'craft_ids' => $this->filled('craft_mode') ? 'present|array|list|max:200' : 'missing',
                'craft_ids.*' => 'integer|min:1|distinct',
            ],
            'enableWorkbenchLogin' => [
                'password' => ['required', 'string', 'max:512', Password::defaults()],
                'force_password_change' => 'sometimes|boolean',
                'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255', Rule::unique('users', 'email')->withoutTrashed()->ignore((int) $this->route('user'))],
                'role_ids' => 'sometimes|array|list|max:100', 'role_ids.*' => 'integer|min:1|distinct',
                'workbench_permissions' => 'sometimes|array|list|max:100',
                'workbench_permissions.*' => ['string', 'distinct', Rule::in(WorkbenchPermissions::ALL)],
            ],
            default => [],
        };
    }

    private function identityRules(string $prefix = ''): array
    {
        return [
            $prefix.'employee_code' => ['bail', 'required', 'string', 'max:50', 'regex:/\A[^\p{C}]+\z/u',
                Rule::unique('users', 'username')->withoutTrashed(), Rule::unique('workers', 'code')->withoutTrashed()],
            $prefix.'name' => 'required|string|max:255',
            $prefix.'badge_code' => [Rule::requiredIf($this->input($prefix.'badge_code') !== null), 'nullable', ...StationBadgeAccess::CODE_RULES],
        ];
    }

    private function assignmentRules(string $prefix = '', string $lineRequirement = 'required|min:1'): array
    {
        return [
            $prefix.'line_ids' => $lineRequirement.'|array|list|max:1000',
            $prefix.'line_ids.*' => 'integer|min:1|distinct',
            $prefix.'craft_ids' => 'sometimes|array|list|max:200',
            $prefix.'craft_ids.*' => 'integer|min:1|distinct',
            $prefix.'pin' => ['sometimes', 'nullable', 'string', 'regex:/\A[0-9]{4,8}\z/'],
            $prefix.'clear_pin' => 'sometimes|boolean',
            $prefix.'can_operate_station' => 'sometimes|boolean',
            $prefix.'can_material_sign' => 'sometimes|boolean',
        ];
    }

    private function batchRules(): array
    {
        $rules = [
            ...$this->assignmentRules(), 'issue_badge' => 'sometimes|boolean',
            'default_pin' => ['sometimes', 'nullable', 'string', 'regex:/\A[0-9]{4,8}\z/'],
            'workers' => 'required|array|list|min:1|max:200',
        ];
        $rows = $this->input('workers');
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 200) {
            return $rules;
        }

        foreach (array_keys($rows) as $index) {
            $prefix = "workers.$index.";
            $rules += [
                "workers.$index" => 'required|array:employee_code,name,badge_code,craft_ids,line_ids,can_operate_station,can_material_sign,pin,clear_pin',
                ...$this->identityRules($prefix),
                ...$this->assignmentRules($prefix, 'sometimes|required|min:1'),
            ];
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);
        if (! $this->routeIs('mes.core.settings.workers.batch')) {
            return;
        }

        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('workers')) {
                return;
            }

            $employees = $badges = [];
            foreach ($this->input('workers') as $index => $row) {
                $employee = $row['employee_code'] ?? null;
                $badge = $row['badge_code'] ?? $employee;
                $duplicateEmployee = false;
                if (is_string($employee) && $employee !== '') {
                    $duplicateEmployee = isset($employees[$employee]);
                    if ($duplicateEmployee) {
                        $validator->errors()->add("workers.$index.employee_code", '该工号在本批次中重复。');
                    }
                    $employees[$employee] = true;
                }
                if ($this->boolean('issue_badge', true) && is_string($badge) && $badge !== '') {
                    if (isset($badges[$badge]) && (isset($row['badge_code']) || ! $duplicateEmployee)) {
                        $validator->errors()->add("workers.$index.badge_code", '该工牌码在本批次中重复。');
                    }
                    $badges[$badge] = true;
                }
            }
        });
    }

    public function attributes(): array
    {
        $attributes = [
            'pin' => '车间签名 PIN', 'clear_pin' => '清除签名 PIN', 'default_pin' => '默认签名 PIN',
            'name' => '姓名', 'employee_code' => '工号', 'badge_code' => '工牌码',
            'line_ids' => '所属产线', 'line_ids.*' => '产线编号', 'craft_ids' => '特殊技能', 'craft_ids.*' => '特殊技能编号',
            'can_operate_station' => '工位作业', 'can_material_sign' => '物料签收',
        ];

        return $attributes + collect($attributes)->mapWithKeys(fn ($label, $key) => ['workers.*.'.$key => $label])->all() + [
            'workers' => '工人列表', 'workers.*' => '工人资料', 'user_ids' => '所选工人', 'issue_badge' => '立即启用工牌',
            'line_mode' => '产线调整方式', 'craft_mode' => '特殊技能调整方式', 'workbench_permissions' => '工作台权限',
        ];
    }
}
