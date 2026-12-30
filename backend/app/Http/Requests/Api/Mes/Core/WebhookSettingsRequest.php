<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Models\Webhook;
use App\Rules\SafeWebhookUrl;
use App\Rules\WebhookAllowlistEntry;
use App\Scopes\TenantScope;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\WebhookEventRegistry;
use App\Support\WebhookNetworkAllowlist;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class WebhookSettingsRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user || $user->isWorkstationAccount() || $user->force_password_change
            || $user->hasAnyRole(['Supervisor', 'Operator', 'Workstation', ShippedUnitTrace::ROLE])) {
            return false;
        }

        if ($this->routeIs('mes.core.settings.webhooks.allowlist')) {
            return $user->hasRole('Admin') && $user->tenant_id === null;
        }

        return $user->hasRole('Admin') || $user->checkPermissionTo('manage system settings');
    }

    protected function prepareForValidation(): void
    {
        if ($this->routeIs('mes.core.settings.webhooks.allowlist') && is_array($entries = $this->input('entries'))) {
            $this->merge(['entries' => array_values(array_filter(
                array_map(fn ($entry) => is_string($entry) ? strtolower(trim($entry)) : $entry, $entries),
                fn ($entry) => $entry !== null && $entry !== '',
            ))]);
        }

        if ($this->routeIs('mes.core.settings.webhooks.store', 'mes.core.settings.webhooks.update')) {
            foreach (['name', 'url'] as $field) {
                if (is_string($value = $this->input($field))) {
                    $this->merge([$field => trim($value)]);
                }
            }
            if ($this->input('headers') === []) {
                $this->merge(['headers' => null]);
            }
        }
    }

    public function rules(): array
    {
        if ($this->routeIs('mes.core.settings.webhooks.index')) {
            return $this->pageRules();
        }
        if ($this->routeIs('mes.core.settings.webhooks.deliveries')) {
            return [...$this->pageRules(), 'status' => 'sometimes|nullable|in:pending,delivering,success,failed'];
        }
        if ($this->routeIs('mes.core.settings.webhooks.allowlist')) {
            return [
                'entries' => ['present', 'array', 'max:'.WebhookNetworkAllowlist::MAX_ENTRIES],
                'entries.*' => ['required', 'string', 'max:253', 'distinct', new WebhookAllowlistEntry],
            ];
        }
        if (! $this->routeIs('mes.core.settings.webhooks.store', 'mes.core.settings.webhooks.update')) {
            return [];
        }

        $tenantId = $this->user()->tenant_id;
        $webhookId = $this->route('webhook');
        if ($webhookId !== null) {
            Webhook::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId)->findOrFail($webhookId, ['id']);
        }

        return [
            'name' => ['bail', 'required', 'string', 'max:150', Rule::unique('webhooks', 'name')
                ->where(fn ($query) => $query->where('tenant_id', $tenantId))
                ->whereNull('deleted_at')->ignore($webhookId)],
            'url' => ['bail', 'required', 'string', 'max:2048', new SafeWebhookUrl],
            'events' => ['required', 'array', 'list', 'min:1'],
            'events.*' => [Rule::in(WebhookEventRegistry::keys())],
            'secret' => ['nullable', 'string', 'min:16', 'max:255'],
            'headers' => ['nullable', 'array', 'max:20'],
            'headers.*' => ['nullable', 'string', 'max:1024', 'not_regex:/[\x00-\x08\x0a-\x1f\x7f]/'],
            'is_active' => ['nullable', 'boolean'],
            'legacy_signature' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);
        if ($this->isMethodSafe()) {
            return;
        }
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), array_keys($validator->getRules()), $this->transportFields()) as $field) {
                $validator->errors()->forget($field)->add($field, '不支持此字段。');
            }
            $headers = $this->input('headers');
            if (! is_array($headers)) {
                return;
            }
            if ($this->isJson()) {
                $original = json_decode($this->getContent(), true)['headers'] ?? [];
                foreach ((array) $original as $rawValue) {
                    if (is_string($rawValue) && preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $rawValue)) {
                        $validator->errors()->add('headers', '请求头值不能包含换行符或其他控制字符。');

                        return;
                    }
                }
            }
            foreach ($headers as $name => $value) {
                $lower = strtolower(str_replace('_', '-', (string) $name));
                if (! preg_match('/^[A-Za-z0-9-]{1,100}$/D', (string) $name)) {
                    $validator->errors()->add('headers', '请求头名称只能包含英文字母、数字和短横线，长度为 1 至 100 个字符。');
                    break;
                }
                if (in_array($lower, ['host', 'content-length', 'content-type', 'transfer-encoding', 'connection',
                    'keep-alive', 'upgrade', 'te', 'trailer', 'proxy-authorization', 'proxy-authenticate', 'proxy-connection'], true)
                    || str_starts_with($lower, 'x-openmes-')) {
                    $validator->errors()->add('headers', '请求头名称或值无效，不能覆盖传输或签名请求头。');
                    break;
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'page.*' => '页码无效。',
            'per_page.*' => '每页条数必须为 1 至 100 的整数。',
            'q.*' => '搜索内容必须为 120 个字符以内的文本。',
            'status.in' => '请选择有效的投递状态。',
            'name.unique' => '该 Webhook 名称已存在。',
            'events.required' => '请至少选择一个订阅事件。',
            'events.*.in' => '请选择有效的订阅事件。',
            'entries.present' => '请提交内网白名单，清空时请提交空列表。',
            'entries.max' => '白名单最多允许 :max 条记录。',
            'entries.*.distinct' => '白名单条目不能重复。',
            'headers.max' => '自定义请求头最多允许 20 条。',
            'headers.*.not_regex' => '请求头值不能包含换行符。',
            'required' => '请填写:attribute。',
            'string' => ':attribute必须是文本。',
            'array' => ':attribute必须是数组。',
            'list' => ':attribute必须是列表。',
            'min.string' => ':attribute至少需要 :min 个字符。',
            'max.string' => ':attribute不能超过 :max 个字符。',
            'boolean' => '请选择有效的:attribute。',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'Webhook 名称', 'url' => '回调地址', 'events' => '订阅事件', 'secret' => '签名密钥',
            'headers' => '自定义请求头', 'headers.*' => '请求头值', 'is_active' => '启用状态',
            'legacy_signature' => '旧版签名选项', 'entries' => '内网白名单', 'entries.*' => '白名单条目',
        ];
    }
}
