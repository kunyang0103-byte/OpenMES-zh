<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Models\LabelTemplate;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\TabRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class LabelTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || $actor->isWorkstationAccount() || $actor->hasRole(ShippedUnitTrace::ROLE)) {
            return false;
        }

        return $this->canManage() || ($this->routeIs('*.options', '*.preview')
            && ($actor->hasRole('Supervisor') || Execution::can($actor, Execution::ENGINEER)
                || $actor->can(TabRegistry::permission('production'))));
    }

    public function canManage(): bool
    {
        return $this->user()->hasRole('Admin') || $this->user()->can('manage system settings');
    }

    public function validationData(): array
    {
        $data = $this->all();
        if (array_key_exists('fields', $data) && ! array_key_exists('fields_config', $data)) {
            $data['fields_config'] = $data['fields'];
            unset($data['fields']);
        }

        return $data;
    }

    public function rules(): array
    {
        if (! $this->routeIs('*.store', '*.update', '*.preview-draft')) {
            return [];
        }

        $draft = $this->routeIs('*.preview-draft');
        $type = $this->input('type');
        $fields = LabelTemplate::fieldsForType(is_string($type) ? $type : '');

        return [
            'name' => [$draft ? 'nullable' : 'required', 'string', 'max:100'],
            'type' => ['required', 'string', Rule::in(array_keys(LabelTemplate::TYPES))],
            'size' => ['required', 'string', Rule::in(array_keys(LabelTemplate::SIZES))],
            'barcode_format' => ['required', 'string', Rule::in(array_keys(LabelTemplate::BARCODE_FORMATS))],
            'fields_config' => ['nullable', 'array:'.implode(',', $fields)],
            'fields_config.*' => ['boolean'],
            ...($draft ? [] : ['is_default' => 'sometimes|boolean', 'is_active' => 'sometimes|boolean']),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        if ($this->isMethodSafe()) {
            return;
        }

        $validator->after(function (Validator $validator) {
            foreach (array_diff(array_keys($validator->getData()), array_keys($validator->getRules()), ['_token']) as $key) {
                $validator->errors()->add($key, '不支持该参数，请检查提交内容。');
            }
            if ($this->boolean('is_default') && $this->has('is_active') && ! $this->boolean('is_active')) {
                $validator->errors()->add('is_active', '默认模板必须处于启用状态');
            }
        });
    }

    public function messages(): array
    {
        return [
            'name.required' => '请填写模板名称。',
            'name.string' => '模板名称必须为文本。',
            'name.max' => '模板名称不能超过 100 个字符。',
            'type.*' => '请选择有效的标签类型。',
            'size.*' => '请选择有效的标签尺寸。',
            'barcode_format.*' => '请选择有效的条码格式。',
            'fields_config.array' => '打印字段配置无效或包含此标签类型不支持的字段。',
            'fields_config.*.boolean' => '打印字段开关必须为布尔值。',
            'is_default.boolean' => '默认模板开关必须为布尔值。',
            'is_active.boolean' => '启用开关必须为布尔值。',
        ];
    }

    public function templateData(): array
    {
        $data = $this->validated();
        if (! array_key_exists('fields_config', $data) && $this->routeIs('*.update')) {
            return $data;
        }

        $fields = $data['fields_config'] ?? LabelTemplate::defaultFieldsFor($data['type']);
        $data['fields_config'] = [];
        foreach (LabelTemplate::fieldsForType($data['type']) as $key) {
            $data['fields_config'][$key] = (bool) ($fields[$key] ?? false);
        }

        return $data;
    }
}
