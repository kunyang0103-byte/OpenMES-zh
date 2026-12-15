<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Enums\ApiScope;
use App\Models\ApiKey;
use App\Scopes\TenantScope;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ApiKeySettingsRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ! $user->isWorkstationAccount() && ! $user->force_password_change
            && ! $user->hasAnyRole(['Supervisor', 'Operator', 'Workstation', ShippedUnitTrace::ROLE])
            && ($user->hasRole('Admin') || $user->checkPermissionTo('manage system settings'));
    }

    public function rules(): array
    {
        if ($this->routeIs('mes.core.settings.api-keys.index')) {
            return $this->pageRules();
        }
        if (! $this->routeIs('mes.core.settings.api-keys.store', 'mes.core.settings.api-keys.update')) {
            return [];
        }

        $tenantId = $this->user()->tenant_id;
        $expiryRules = ['bail', 'nullable', 'date'];
        $current = null;
        if ($this->route('apiKey') !== null) {
            $current = ApiKey::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId)
                ->findOrFail($this->route('apiKey'), ['id', 'expires_at'])->expires_at;
        }
        $expiry = $this->input('expires_at');
        if ($expiry !== null && (! $current || ! is_string($expiry) || strtotime($expiry) !== $current->getTimestamp())) {
            $expiryRules[] = 'after:now';
        }

        return [
            'name' => ['required', 'string', 'max:120'],
            'integration_config_id' => ['bail', 'nullable', 'integer', Rule::exists('integration_configs', 'id')
                ->where(fn ($query) => $tenantId === null ? $query->whereNull('tenant_id') : $query->where('tenant_id', $tenantId))
                ->whereNull('deleted_at')],
            'scopes' => ['required', 'array', 'list', 'min:1'],
            'scopes.*' => [Rule::in(ApiScope::values())],
            'ip_allowlist' => ['nullable', 'array', 'list', 'max:50'],
            'ip_allowlist.*' => ['required', 'string', 'ip'],
            'expires_at' => $expiryRules,
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);
        if (! $this->isMethodSafe()) {
            $validator->after(function (Validator $validator): void {
                foreach (array_diff(array_keys($this->all()), array_keys($validator->getRules()), $this->transportFields()) as $field) {
                    $validator->errors()->forget($field)->add($field, '不支持此字段。');
                }
            });
        }
    }

    public function messages(): array
    {
        return [
            'page.*' => '页码无效。',
            'per_page.*' => '每页条数必须为 1 至 100 的整数。',
            'q.*' => '搜索内容必须为 120 个字符以内的文本。',
            'name.required' => '请填写密钥名称。',
            'name.string' => '密钥名称必须为文本。',
            'name.max' => '密钥名称不能超过 120 个字符。',
            'integration_config_id.*' => '请选择当前工厂的有效 ERP 集成。',
            'scopes.required' => '请至少选择一个授权范围。',
            'scopes.*.in' => '请选择有效的授权范围。',
            'ip_allowlist.max' => 'IP 白名单最多允许 50 个地址。',
            'ip_allowlist.*.required' => 'IP 地址不能为空。',
            'ip_allowlist.*.string' => 'IP 地址必须为文本。',
            'ip_allowlist.*.ip' => '请填写有效的 IPv4 或 IPv6 地址。',
            'expires_at.date' => '请填写有效的过期时间。',
            'expires_at.after' => '过期时间必须晚于当前时间。',
            'is_active.boolean' => '请选择有效的启用状态。',
            'array' => ':attribute必须是数组。',
            'list' => ':attribute必须是列表。',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => '密钥名称', 'integration_config_id' => '关联 ERP 集成', 'scopes' => '授权范围',
            'scopes.*' => '授权范围', 'ip_allowlist' => 'IP 白名单', 'ip_allowlist.*' => 'IP 地址',
            'expires_at' => '过期时间', 'is_active' => '启用状态',
        ];
    }
}
