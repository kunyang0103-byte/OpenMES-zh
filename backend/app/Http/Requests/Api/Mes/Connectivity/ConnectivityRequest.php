<?php

namespace App\Http\Requests\Api\Mes\Connectivity;

use App\Http\Requests\Api\Mes\Core\CoreRequest;
use App\Models\TopicMapping;
use App\Models\WorkstationState;
use App\Services\Connectivity\MqttMessageParser;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\WebhookUrlGuard;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ConnectivityRequest extends CoreRequest
{
    public const PARAMETERS = [
        'url', 'method', 'step_id_path', 'batch_id_path', 'step_number', 'step_order', 'step_number_path', 'step_order_path',
        'result', 'result_path', 'qty_path', 'qty_increment', 'increment', 'increment_path', 'also_count_work_order',
        'event_id_path', 'timestamp_path', 'issue_type_id', 'issue_type_id_path', 'work_order_id', 'work_order_no', 'work_order_no_path',
        'description', 'description_path', 'title', 'title_path', 'line_id', 'line_id_path', 'line_code', 'line_code_path',
        'workstation_id', 'workstation_id_path', 'status', 'status_path', 'status_id', 'status_id_path', 'status_name', 'status_name_path',
        'status_code', 'status_code_path', 'order_id', 'order_id_path', 'order_no', 'order_no_path',
    ];

    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || ! $actor->canLoginWorkbench() || $actor->isWorkstationAccount() || $actor->force_password_change || $actor->hasRole(ShippedUnitTrace::ROLE)) {
            return false;
        }

        if ($this->routeIs('mes.connectivity.gateway-tokens.*')) {
            return $actor->hasRole('Admin');
        }

        return $this->canManage() || ($this->routeIs('mes.connectivity.options', 'mes.connectivity.counters.*', 'mes.connectivity.monitor.*')
            && ($actor->hasRole('Supervisor') || Execution::can($actor, Execution::SUPERVISE) || $actor->checkPermissionTo('tab:machine_counters')));
    }

    public function canManage(): bool
    {
        $actor = $this->user();

        return $actor->hasRole('Admin') || $actor->checkPermissionTo('manage system settings') || $actor->checkPermissionTo('tab:connectivity');
    }

    protected function prepareForValidation(): void
    {
        if (! $this->isJson() || $this->route()->getActionMethod() !== 'saveConnection') {
            return;
        }
        // TrimStrings must not change secrets or normalise invalid host input.
        $raw = json_decode($this->getContent(), true);
        foreach (['mqtt' => 'broker_host', 'modbus' => 'host', 'opcua' => 'endpoint_url'] as $protocol => $host) {
            $section = $this->input($protocol);
            if (! is_array($section)) {
                continue;
            }
            foreach ([$host, 'password', 'client_key'] as $key) {
                if (is_string($raw[$protocol][$key] ?? null)) {
                    $section[$key] = $raw[$protocol][$key];
                }
            }
            $this->merge([$protocol => $section]);
        }
    }

    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes|required';
        $note = 'required|string|max:1000';

        return match ($this->route()->getActionMethod()) {
            'saveConnection' => $this->connectionRules($required),
            'saveTopic' => [
                'topic_pattern' => $required.'|string|max:500', 'payload_format' => 'in:json,plain,csv,hex',
                'description' => 'nullable|string|max:500', 'is_active' => 'boolean',
            ],
            'saveMapping' => [
                'action_type' => [$required === 'required' ? 'required' : 'sometimes', Rule::in(array_keys(TopicMapping::ACTION_LABELS))],
                'action_params' => 'nullable|array:'.implode(',', self::PARAMETERS),
                'action_params.*' => [function ($key, $value, $fail) {
                    if (is_array($value)) {
                        $fail('动作参数值须为文本、数值或开关。');
                    }
                }],
                'action_params.method' => 'nullable|string|in:GET,POST,PUT,PATCH,DELETE,get,post,put,patch,delete',
                'action_params.url' => 'nullable|string|max:2000',
                'action_params.line_id' => 'nullable|integer|min:1', 'action_params.workstation_id' => 'nullable|integer|min:1',
                'action_params.order_id' => 'nullable|integer|min:1', 'action_params.work_order_id' => 'nullable|integer|min:1',
                'action_params.issue_type_id' => 'nullable|integer|min:1', 'action_params.status_id' => 'nullable|integer|min:1',
                'description' => 'nullable|string|max:255', 'field_path' => 'nullable|string|max:255',
                'condition_expr' => ['nullable', 'string', 'max:255', 'regex:'.MqttMessageParser::CONDITION_PATTERN],
                'priority' => 'integer|between:1,9999', 'is_active' => 'boolean',
            ],
            'saveTag' => [
                'name' => $required.'|string|max:100', 'address' => $required.'|string|max:255',
                'signal_type' => $required.'|in:state,good_count,reject_count,cycle_complete,telemetry,alarm',
                'data_type' => 'in:int16,uint16,int32,uint32,float32,bool,string', 'register_type' => 'nullable|in:holding,input,coil,discrete',
                'workstation_id' => 'nullable|integer|min:1', 'unit' => 'nullable|string|max:20', 'is_active' => 'boolean',
                'transform' => 'nullable|array:scale,offset,value_map', 'transform.scale' => 'numeric',
                'transform.offset' => 'numeric', 'transform.value_map' => 'array|max:256',
                'transform.value_map.*' => 'string|max:100',
            ],
            'register' => ['source_type' => 'required|in:tag,mapping', 'source_id' => 'required|integer|min:1'],
            'configure' => [
                'mode' => 'required|in:cumulative,increment,pulse', 'kind' => 'required|in:good,reject,total',
                'workstation_id' => 'required|integer|min:1', 'batch_step_id' => 'nullable|integer|min:1', 'note' => $note,
            ],
            'reset' => ['note' => $note],
            'review' => ['decision' => 'required|in:dismiss,apply', 'batch_step_id' => 'required_if:decision,apply|nullable|integer|min:1', 'note' => $note],
            'simulate' => ['value' => 'required|numeric|between:0,999999999999.99', 'timestamp' => 'nullable|date', 'event_id' => 'nullable|string|max:160'],
            'state' => ['state' => ['required', Rule::in(WorkstationState::STATES)], 'note' => 'nullable|string|max:500'],
            'storeGatewayToken' => ['name' => 'required|string|max:100'],
            'readings', 'messages' => $this->pageRules(),
            default => [],
        };
    }

    private function connectionRules(string $required): array
    {
        $host = function ($attribute, $value, $fail) {
            if (! is_string($value) || preg_match('/[\p{C}\s]/u', $value)) {
                return $fail('设备地址不能包含空白或控制字符。');
            }
            if ($attribute === 'opcua.endpoint_url') {
                $url = parse_url($value);
                if (($url['scheme'] ?? null) !== 'opc.tcp' || ! isset($url['host']) || isset($url['user'])
                    || isset($url['query']) || isset($url['fragment']) || ($url['port'] ?? 4840) < 1 || str_contains($value, '\\')) {
                    return $fail('请输入有效的 opc.tcp:// 设备地址。');
                }
                $value = $url['host'];
            }
            if (str_starts_with($value, '[') && str_ends_with($value, ']')) {
                $value = substr($value, 1, -1);
                if (! filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    return $fail('方括号内须为有效的 IPv6 地址。');
                }
            }
            if (filter_var($value, FILTER_VALIDATE_IP)) {
                if (WebhookUrlGuard::isAlwaysBlocked($value)) {
                    $fail('该设备地址属于受限网段。');
                }

                return;
            }
            $name = strtolower(rtrim($value, '.'));
            if (! filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*$/', $name)
                || str_ends_with($name, '.localhost')
                || in_array($name, ['localhost', 'localhost.localdomain', 'metadata', 'metadata.google.internal', 'metadata.goog', 'instance-data'], true)) {
                $fail('请输入有效的设备主机名或 IP 地址。');
            }
        };
        $rules = [
            'name' => $required.'|string|max:100', 'protocol' => $required.'|in:mqtt,modbus,opcua',
            'line_id' => 'nullable|integer|min:1', 'description' => 'nullable|string|max:500', 'is_active' => 'boolean',
        ];
        $credentials = ['username' => 'nullable|string|max:100', 'password' => 'nullable|string|max:255', 'clear_password' => 'boolean'];
        $port = 'integer|between:1,32767';
        $interval = 'integer|between:100,60000';
        $sections = [
            'mqtt' => $credentials + [
                'broker_host' => ['bail', 'string', 'max:255', $host], 'broker_port' => $port, 'client_id' => 'nullable|string|max:100',
                'use_tls' => 'boolean', 'ca_cert' => 'nullable|string|max:32768', 'clear_ca_cert' => 'boolean', 'keep_alive_seconds' => 'integer|between:5,3600',
                'qos_default' => 'integer|between:0,2', 'clean_session' => 'boolean', 'connect_timeout' => 'integer|between:1,120',
                'reconnect_delay_seconds' => 'integer|between:1,300',
            ],
            'modbus' => [
                'host' => ['bail', 'string', 'max:255', $host], 'port' => $port, 'unit_id' => 'integer|between:0,255',
                'poll_interval_ms' => $interval, 'timeout_seconds' => 'integer|between:1,60', 'byte_order' => 'in:big,little',
                'word_order' => 'in:big,little', 'max_registers_per_read' => 'integer|between:1,125',
            ],
            'opcua' => $credentials + [
                'endpoint_url' => ['bail', 'string', 'max:500', $host], 'auth_mode' => 'in:anonymous,username,certificate',
                'security_policy' => 'in:None,Basic256Sha256', 'security_mode' => 'in:None,Sign,SignAndEncrypt',
                'client_cert' => 'nullable|string|max:32768', 'clear_client_cert' => 'boolean',
                'client_key' => 'nullable|string|max:32768',
                'clear_client_key' => 'boolean', 'publishing_interval_ms' => $interval,
            ],
        ];
        foreach ($sections as $name => $fields) {
            $prefix = $this->isMethod('POST') ? 'required_if:protocol,'.$name.'|' : '';
            $rules[$name] = $prefix.'array:'.implode(',', array_keys($fields));
            foreach ($fields as $key => $rule) {
                if (is_array($rule)) {
                    array_unshift($rule, $this->isMethod('POST') ? 'required_if:protocol,'.$name : 'sometimes');
                    if (! $this->isMethod('POST')) {
                        $rule[] = 'required';
                    }
                }
                $rules[$name.'.'.$key] = $rule;
            }
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        if (! $this->isMethodSafe()) {
            $validator->after(function (Validator $validator) {
                foreach (array_diff(array_keys($this->all()), array_keys($validator->getRules()), $this->transportFields()) as $field) {
                    $validator->errors()->add($field, '不支持此字段。');
                }
            });
        }
    }

    public function messages(): array
    {
        return [
            'mqtt.broker_port.*' => '消息服务器端口必须为 1 至 32767 的整数。',
            'modbus.port.*' => '设备端口必须为 1 至 32767 的整数。',
            'condition_expr.regex' => '条件表达式须使用类似 value > 0 的格式。',
            'required' => '请填写必填项。', 'required_if' => '请补充所选配置的必填项。', 'integer' => '请输入整数。',
            'boolean' => '请选择有效的开关状态。', 'string' => '请输入文本。', 'in' => '请选择有效选项。',
            'array' => '配置结构或字段无效。', 'date' => '请输入有效日期。', 'numeric' => '请输入数值。',
            'max' => '输入超过允许上限。', 'min' => '输入低于允许下限。', 'between' => '输入超出允许范围。',
        ];
    }
}
