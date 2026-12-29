<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Http\Requests\Concerns\NormalizesOptionalEmail;
use App\Models\ExecutionErpSyncRun;
use App\Models\LabelTemplate;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Support\WorkbenchPermissions;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class SettingsRequest extends CoreRequest
{
    use NormalizesOptionalEmail {
        prepareForValidation as private normalizeEmail;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeEmail();
        if (! $this->routeIs('mes.core.settings.user-batch-create')) {
            return;
        }

        $default = $this->input('default_password');
        if (is_string($default) && Str::trim($default) === '') {
            $this->merge(['default_password' => null]);
        }
        $rows = $this->input('users');
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 200) {
            return;
        }
        foreach ($rows as &$row) {
            if (is_array($row) && is_string($row['email'] ?? null)) {
                $row['email'] = self::nullableEmail($row['email']);
            }
            if (is_array($row) && is_string($row['password'] ?? null) && Str::trim($row['password']) === '') {
                $row['password'] = null;
            }
        }
        unset($row);
        $this->merge(['users' => $rows]);
    }

    public function attributes(): array
    {
        return [
            'default_password' => '统一初始密码',
            'access_mode' => '登录方式',
            'action' => '审计动作',
            'workbench_login_enabled' => '工作台登录',
            'workbench_permissions' => '工作台权限',
            'workbench_permissions.*' => '工作台权限',
            'execution_grants' => '执行权限',
            'permissions' => '权限',
            'craft_ids' => '小能力',
            'capability_pack_ids' => '岗位能力包',
            'users.*.name' => '姓名',
            'users.*.username' => '登录账号',
            'users.*.email' => '邮箱',
            'users.*.password' => '独立密码',
            'users.*.workbench_permissions' => '工作台权限',
            'users.*.workbench_permissions.*' => '工作台权限',
            'users.*.execution_grants' => '执行权限',
            'users.*.permissions' => '权限',
            'users.*.craft_ids' => '小能力',
            'users.*.capability_pack_ids' => '岗位能力包',
        ];
    }

    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && ! $actor->isWorkstationAccount() && $actor->hasRole('Admin');
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'mes.core.settings.terminals', 'mes.core.settings.station-terminals' => [
                ...$this->pageRules(), 'line_id' => 'sometimes|integer|min:1', 'bound' => 'sometimes|in:0,1,true,false',
            ],
            'mes.core.settings.user-badges' => [
                ...$this->pageRules(), 'assigned' => 'sometimes|in:0,1,true,false',
            ],
            'mes.core.settings.bind', 'mes.core.settings.station-bind' => [
                'replace' => 'sometimes|boolean', 'label' => 'nullable|string|max:80',
                'replace_terminal_id' => 'sometimes|nullable|integer|min:1',
            ],
            'mes.core.settings.unbind', 'mes.core.settings.station-unbind' => ['terminal_id' => 'sometimes|nullable|integer|min:1'],
            'mes.core.settings.badge', 'mes.core.settings.user-badge' => [
                'badge_code' => ['required_without:generate', 'prohibits:generate', ...StationBadgeAccess::CODE_RULES],
                'generate' => ['sometimes', 'accepted'],
            ],
            'mes.core.settings.users' => [
                ...$this->pageRules(), 'account_type' => 'sometimes|in:user,workstation',
                'access_mode' => 'sometimes|in:workbench,badge_only,workstation,all',
                'role' => 'sometimes|string|max:100', 'line_id' => 'sometimes|integer|min:1',
            ],
            'mes.core.settings.user-create', 'mes.core.settings.user-update' => $this->profileRules(),
            'mes.core.settings.user-batch-create' => $this->batchRules(),
            'mes.core.settings.user-roles' => [
                'role_ids' => 'present|array|list|max:100', 'role_ids.*' => 'integer|min:1|distinct',
            ],
            'mes.core.settings.label-templates' => [
                ...$this->pageRules(), 'type' => ['sometimes', Rule::in(array_keys(LabelTemplate::TYPES))],
                'is_active' => 'sometimes|in:0,1,true,false',
            ],
            'mes.core.settings.audit-logs' => [
                ...$this->pageRules(), 'entity_type' => 'sometimes|string|max:100',
                'entity_id' => 'sometimes|integer|min:1', 'user_id' => 'sometimes|integer|min:1',
                'action' => ['sometimes', 'string', 'max:50', 'regex:/\A[a-zA-Z][a-zA-Z0-9_.-]*\z/'],
                'start_date' => 'sometimes|date_format:Y-m-d',
                'end_date' => 'sometimes|date_format:Y-m-d|after_or_equal:start_date',
            ],
            'mes.core.settings.erp-trigger' => ['source' => ['sometimes', 'string', Rule::in(ExecutionErpSyncRun::SCOPES)]],
            'mes.core.settings.erp-job' => [],
            'mes.core.settings.roles' => $this->pageRules(),
            default => [],
        };
    }

    private function profileRules(): array
    {
        $create = $this->routeIs('mes.core.settings.user-create');
        $required = $create ? ['required'] : ['sometimes', 'required'];
        $username = Rule::unique('users')->withoutTrashed();
        $email = Rule::unique('users')->withoutTrashed();
        if (! $create) {
            $id = (int) $this->route('user');
            $username->ignore($id);
            $email->ignore($id);
        }

        return [
            ...$this->accountRules(),
            'name' => [...$required, 'string', 'max:255'],
            'username' => [...$required, 'string', 'max:50', $username],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255', $email],
            'account_type' => [...$required, 'in:user,workstation'],
            'password' => [$create ? 'required' : 'nullable', 'string', 'max:512', Password::defaults()],
            ...($create ? [] : ['workbench_login_enabled' => 'sometimes|boolean']),
            'worker_id' => 'nullable|integer|min:1',
        ];
    }

    private function batchRules(): array
    {
        $defaults = $this->accountRules();
        $fields = array_filter(array_keys($defaults), fn ($key) => ! str_contains($key, '.'));
        $rules = [
            ...$defaults,
            'default_password' => ['nullable', 'string', 'max:512', Password::defaults()],
            'users' => 'required|array|list|min:1|max:200',
        ];
        $rows = $this->input('users');
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 200) {
            return $rules;
        }

        foreach (array_keys($rows) as $index) {
            $path = "users.$index";
            $rules += [
                $path => 'required|array:'.implode(',', [...$fields, 'name', 'username', 'email', 'password']),
                "$path.name" => ['required', 'string', 'max:255'],
                "$path.username" => ['required', 'string', 'max:50', Rule::unique('users', 'username')->withoutTrashed()],
                "$path.email" => ['nullable', 'string', 'email', 'max:255', Rule::unique('users', 'email')->withoutTrashed()],
                "$path.password" => ['required_without:default_password', 'nullable', 'string', 'max:512', Password::defaults()],
                ...$this->accountRules("$path."),
            ];
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);
        if (! $this->routeIs('mes.core.settings.user-batch-create')) {
            return;
        }

        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('users')) {
                return;
            }
            $seen = ['username' => [], 'email' => []];
            foreach ($this->input('users', []) as $index => $row) {
                foreach ($seen as $field => &$values) {
                    $value = $row[$field] ?? null;
                    if (! is_string($value) || $value === '') {
                        continue;
                    }
                    $value = $field === 'email' ? mb_strtolower($value) : $value;
                    if (isset($values[$value])) {
                        $validator->errors()->add("users.$index.$field", $field === 'email' ? '邮箱在本批次中重复。' : '登录账号在本批次中重复。');
                    }
                    $values[$value] = true;
                }
                unset($values);
            }
        });
    }

    private function accountRules(string $prefix = ''): array
    {
        return [
            $prefix.'account_type' => 'sometimes|in:user,workstation',
            $prefix.'workstation_id' => 'nullable|integer|min:1',
            $prefix.'line_ids' => 'sometimes|array|list|max:1000',
            $prefix.'line_ids.*' => 'integer|min:1|distinct',
            $prefix.'craft_ids' => 'sometimes|array|list|max:200',
            $prefix.'craft_ids.*' => 'integer|min:1|distinct',
            $prefix.'capability_pack_ids' => 'sometimes|array|list|max:50',
            $prefix.'capability_pack_ids.*' => 'integer|min:1|distinct',
            $prefix.'force_password_change' => 'sometimes|boolean',
            $prefix.'role_ids' => "sometimes|array|list|max:100|prohibits:{$prefix}roles,{$prefix}role",
            $prefix.'role_ids.*' => 'integer|min:1|distinct',
            $prefix.'roles' => "sometimes|array|list|max:100|prohibits:{$prefix}role_ids,{$prefix}role",
            $prefix.'roles.*' => 'string|max:100|distinct',
            $prefix.'role' => "sometimes|nullable|string|max:100|prohibits:{$prefix}role_ids,{$prefix}roles",
            $prefix.'workbench_permissions' => "sometimes|array|list|missing_with:{$prefix}execution_grants,{$prefix}permissions",
            $prefix.'workbench_permissions.*' => ['string', 'distinct', Rule::in(WorkbenchPermissions::ALL)],
            $prefix.'execution_grants' => "sometimes|array|list|prohibits:{$prefix}permissions",
            $prefix.'execution_grants.*' => ['string', 'distinct', Rule::in(Execution::GRANTS)],
            $prefix.'permissions' => "sometimes|array|list|prohibits:{$prefix}execution_grants",
            $prefix.'permissions.*' => ['string', 'distinct', Rule::in(Execution::GRANTS)],
        ];
    }
}
