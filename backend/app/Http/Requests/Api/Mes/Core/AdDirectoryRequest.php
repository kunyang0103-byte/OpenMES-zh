<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Models\Line;
use App\Services\Ad\AdConfigData;
use App\Services\Ad\AdDirectoryService;
use App\Support\WorkbenchPermissions;
use Cron\CronExpression;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AdDirectoryRequest extends CoreRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('Admin') === true && ! $this->user()->isWorkstationAccount();
    }

    public function rules(): array
    {
        $role = ['bail', 'required', 'string', 'max:100', 'not_regex:/\\x00/', Rule::notIn(['Admin', 'After Sales']),
            Rule::exists('roles', 'name')->where('guard_name', 'web')];
        $permission = ['required', 'string', Rule::in(WorkbenchPermissions::ALL)];

        return match ($this->route()->getActionMethod()) {
            'save', 'test', 'browseOus' => [
                'login_access_policy' => 'sometimes|required|string|in:all,dept_whitelist',
                'allowed_dept_prefixes' => 'sometimes|array|list|max:200',
                'allowed_dept_prefixes.*' => ['nullable', 'string', 'max:512', 'not_regex:/\\x00/'],
                ...array_fill_keys(AdConfigData::FLAGS, ['sometimes', 'boolean']),
                'server' => 'sometimes|nullable|string|max:255',
                'port' => 'sometimes|nullable|integer|between:1,65535',
                'tls_server_name' => 'sometimes|nullable|string|max:253',
                'ca_file' => ['sometimes', 'bail', Rule::prohibitedIf($this->user()?->tenant_id !== null), 'nullable', 'string', 'max:512'],
                'ca_cert_pem' => 'sometimes|nullable|string|max:1048576',
                'clear_ca_cert_pem' => 'sometimes|boolean',
                'base_dn' => 'sometimes|nullable|string|max:512',
                'sync_base_dn' => 'sometimes|nullable|string|max:512',
                'bind_dn' => 'sometimes|nullable|string|max:512',
                'bind_password' => 'sometimes|nullable|string|max:4096',
                'strip_ou_prefix' => 'sometimes|nullable|string|max:255',
                'sync_cron' => ['sometimes', 'bail', 'required', 'string', 'max:64', function ($field, $value, $fail) {
                    if (count(preg_split('/\s+/', $value)) !== 5 || ! CronExpression::isValidExpression($value)) {
                        $fail('请填写有效的五段 Cron 表达式。');
                    }
                }],
                'default_role_name' => ['sometimes', ...$role],
                'default_workbench_permissions' => 'sometimes|array|list|max:100',
                'default_workbench_permissions.*' => $permission,
                'default_line_assignment' => 'sometimes|required|in:none,all_lines,selected_lines',
                'default_line_ids' => 'sometimes|array|list|max:1000',
                'default_line_ids.*' => 'required|integer:strict|min:1',
                'role_mapping_rules' => 'sometimes|array|list|max:100',
                'role_mapping_rules.*' => 'required|array:name,dept_prefix,title_keywords,role_name,workbench_permissions,line_ids',
                'role_mapping_rules.*.name' => ['required', 'string', 'max:100', 'not_regex:/\\x00/'],
                'role_mapping_rules.*.dept_prefix' => ['nullable', 'string', 'max:512', 'not_regex:/\\x00/'],
                'role_mapping_rules.*.title_keywords' => 'sometimes|array|list|max:30',
                'role_mapping_rules.*.title_keywords.*' => ['nullable', 'string', 'max:100', 'not_regex:/\\x00/'],
                'role_mapping_rules.*.role_name' => $role,
                'role_mapping_rules.*.workbench_permissions' => 'sometimes|array|list|max:100',
                'role_mapping_rules.*.workbench_permissions.*' => $permission,
                'role_mapping_rules.*.line_ids' => 'sometimes|array|list|max:1000',
                'role_mapping_rules.*.line_ids.*' => 'required|integer:strict|min:1',
            ],
            'applyRoleRules' => ['include_customized' => 'sometimes|boolean'],
            'users' => [
                ...$this->pageRules(),
                'status' => 'sometimes|in:all,active,ad_disabled,login_enabled,login_disabled,whitelisted,outside_whitelist,override',
                'dept' => 'sometimes|nullable|string|max:512',
            ],
            'runs' => array_diff_key($this->pageRules(), ['q' => true]),
            'update' => [
                'workbench_login_enabled' => 'sometimes|boolean',
                'reset_rights_to_rules' => 'sometimes|boolean',
                'workbench_permissions' => 'sometimes|array|list|max:100',
                'workbench_permissions.*' => [...$permission, 'distinct'],
                'ad_login_override' => 'sometimes|nullable|string|in:allow,deny',
                'ad_login_override_reason' => ['sometimes', 'nullable', 'string', 'max:255', 'not_regex:/\\x00/'],
                'role_ids' => 'sometimes|array|list|max:100',
                'role_ids.*' => 'integer|min:1|distinct',
                'roles' => 'sometimes|array|list|max:100',
                'roles.*' => 'string|max:100|distinct',
                'line_ids' => 'sometimes|array|list|max:1000',
                'line_ids.*' => 'integer|min:1|distinct',
            ],
            default => [],
        };
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);
        $validator->after(function (Validator $validator) {
            if ($this->isMethodSafe()) {
                foreach (array_diff(array_keys($this->all()), array_keys($validator->getRules())) as $field) {
                    $validator->errors()->add($field, '不允许提交此字段。');
                }
            }
            if ($this->routeIs('mes.ad.update')) {
                $manual = $this->hasAny(['roles', 'role_ids', 'line_ids', 'workbench_permissions']);
                if ($manual && $this->has('reset_rights_to_rules')) {
                    $validator->errors()->add('reset_rights_to_rules', '恢复按规则分配时不能同时手动指定角色、权限或产线。');
                }
                if (! $manual && ! $this->boolean('reset_rights_to_rules') && ! $this->hasAny(['workbench_login_enabled', 'ad_login_override'])) {
                    $validator->errors()->add('user', '请选择要修改的登录、角色或产线设置。');
                }
                if ($this->has('ad_login_override_reason') && ! $this->has('ad_login_override')) {
                    $validator->errors()->add('ad_login_override_reason', '填写例外原因时请同时选择工作台登录策略。');
                }
                if ($this->has(['roles', 'role_ids'])) {
                    $validator->errors()->add('roles', '请仅提交一种角色选择方式。');
                }
            }
            if (! $validator->errors()->any() && $this->routeIs('mes.ad.save', 'mes.ad.test', 'mes.ad.ous')) {
                $this->validateMappings($validator);
            }
            if ($this->boolean('clear_ca_cert_pem') && $this->filled('ca_cert_pem')) {
                $validator->errors()->add('ca_cert_pem', '清空证书时不能同时提交新证书。');
            }
        });
    }

    private function validateMappings(Validator $validator): void
    {
        $fields = ['default_line_ids' => $this->input('default_line_ids', [])];
        foreach ($this->input('role_mapping_rules', []) as $index => $rule) {
            if (! AdDirectoryService::normalizeDeptPrefixes([$rule['dept_prefix'] ?? ''])
                && ! array_filter($rule['title_keywords'] ?? [], fn ($value) => filled($value))) {
                $validator->errors()->add("role_mapping_rules.$index.dept_prefix", '请至少填写一个部门前缀或岗位关键字。');
            }
            $fields["role_mapping_rules.$index.line_ids"] = $rule['line_ids'] ?? [];
        }
        if (! array_filter($fields)) {
            return;
        }
        $valid = Line::where('tenant_id', $this->user()->tenant_id)->where('is_active', true)->pluck('id')->all();
        foreach ($fields as $field => $ids) {
            if (array_diff($ids, $valid)) {
                $validator->errors()->add($field, '只能选择本租户已启用的产线。');
            }
        }
    }

    public function attributes(): array
    {
        return [
            'is_enabled' => '启用状态', 'server' => '服务器地址', 'port' => '端口', 'use_starttls' => '加密协议',
            'tls_server_name' => '证书主机名', 'ca_file' => '证书路径', 'ca_cert_pem' => 'CA 证书',
            'clear_ca_cert_pem' => '清空证书选项', 'base_dn' => '查询根', 'sync_base_dn' => '同步范围',
            'bind_dn' => '只读账号', 'bind_password' => '只读账号密码', 'require_employee_id' => '工号过滤选项',
            'strip_ou_prefix' => '部门路径前缀', 'auto_sync_enabled' => '自动同步开关', 'sync_cron' => '同步周期',
            'login_access_policy' => '登录准入范围', 'allowed_dept_prefixes' => '部门白名单',
            'allowed_dept_prefixes.*' => '部门路径', 'ad_login_override' => '个人登录例外', 'ad_login_override_reason' => '例外原因',
            'include_customized' => '包含手动调整人员', 'reset_rights_to_rules' => '恢复按规则分配',
            'default_workbench_permissions' => '默认工作台权限', 'default_workbench_permissions.*' => '默认工作台权限',
            'default_line_assignment' => '默认产线分配方式', 'default_line_ids' => '默认产线', 'default_line_ids.*' => '默认产线编号',
            'role_mapping_rules' => '角色映射规则', 'role_mapping_rules.*' => '角色映射规则',
            'role_mapping_rules.*.name' => '规则名称', 'role_mapping_rules.*.role_name' => '目标角色',
            'role_mapping_rules.*.dept_prefix' => '部门前缀', 'role_mapping_rules.*.title_keywords' => '岗位关键字',
            'role_mapping_rules.*.title_keywords.*' => '岗位关键字', 'role_mapping_rules.*.line_ids' => '规则产线',
            'role_mapping_rules.*.line_ids.*' => '规则产线编号', 'role_mapping_rules.*.workbench_permissions' => '规则工作台权限',
            'role_mapping_rules.*.workbench_permissions.*' => '规则工作台权限',
            'workbench_permissions' => '工作台权限', 'workbench_permissions.*' => '工作台权限',
            'default_role_name' => '默认系统角色', 'default_workbench_login_enabled' => '默认登录权限',
            'link_existing_by_employee_no' => '工号关联选项', 'workbench_login_enabled' => '工作台登录权限',
            'q' => '搜索条件', 'status' => '人员状态', 'dept' => '部门路径', 'page' => '页码', 'per_page' => '每页条数',
            'role_ids' => '角色编号', 'role_ids.*' => '角色编号', 'roles' => '角色', 'roles.*' => '角色',
            'line_ids' => '产线编号', 'line_ids.*' => '产线编号',
        ];
    }

    public function messages(): array
    {
        return [
            'ca_file.prohibited' => '仅单机平台管理员可配置服务器证书文件路径，请改用 PEM 证书内容。',
            'role_mapping_rules.*.role_name.not_in' => '映射规则不能授予管理员或售后角色。',
            'role_mapping_rules.*.role_name.exists' => '目标角色不存在。',
            'default_role_name.not_in' => '新员工默认角色不能是管理员或售后。',
            'default_role_name.exists' => '所选默认角色不存在。',
            'port.between' => '端口须在 1 至 65535 之间。',
        ];
    }
}
