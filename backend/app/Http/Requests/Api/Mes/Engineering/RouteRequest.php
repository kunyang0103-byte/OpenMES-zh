<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\Line;
use App\Services\Execution\RouteDesignInput;
use Illuminate\Validation\Validator;

class RouteRequest extends EngineeringRequest
{
    public const REQUEST_ID = '[A-Za-z0-9][A-Za-z0-9._-]{0,63}';

    private const TOKEN = ['required', 'string', 'regex:/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i'];

    public function attributes(): array
    {
        return [
            'version' => '路线版本', 'token' => '草稿凭证', 'request_id' => '保存请求标识',
            'design' => '路线设计', 'sync_template_bom' => '同步模板物料清单', 'fingerprint' => '质量指纹',
            'options' => '产品选配项', 'options.*' => '选配值',
        ];
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'show' => ['version' => 'sometimes|integer|between:0,2147483647'],
            'start' => ['version' => 'nullable|integer|between:1,2147483647'],
            'save' => [
                'token' => self::TOKEN, 'request_id' => ['sometimes', 'required', 'string', 'regex:/^'.self::REQUEST_ID.'$/D'],
                'design' => 'required|array', 'sync_template_bom' => 'sometimes|boolean',
            ],
            'approve' => ['token' => self::TOKEN, 'fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/']],
            'validateDesign' => ['design' => 'required|array'],
            'simulate' => ['design' => 'required|array', 'options' => 'sometimes|array|max:12', 'options.*' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/']],
            default => ['token' => self::TOKEN],
        };
    }

    public function messages(): array
    {
        return ['sync_template_bom.boolean' => '请选择是否同步到模板 BOM。'];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || ! $this->has('design')) {
                return;
            }
            try {
                $design = RouteDesignInput::route($this->input('design'), $this->user()->tenant_id);
                foreach (array_diff(array_keys($this->input('design')), array_keys($design)) as $field) {
                    $validator->errors()->add('design.'.$field, '不支持此字段。');
                }
                if (isset($design['line_id']) && ! Line::where('tenant_id', $this->user()->tenant_id)->whereKey($design['line_id'])->exists()) {
                    $validator->errors()->add('design.line_id', '请选择本组织内的产线。');
                }
                $this->checkRouteReferences($validator, $design['steps'] ?? [], 'design.steps', $design['bom'] ?? []);
            } catch (\Illuminate\Validation\ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add('design.'.$field, $message);
                    }
                }
            }
        }];
    }
}
