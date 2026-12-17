<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Models\LotSequence;
use App\Rules\ValidLotPattern;
use App\Services\Execution\Execution;
use App\Services\Lot\LotPatternFormatter;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\TabRegistry;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class LotSequenceRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && $actor->isUserAccount() && ! $actor->force_password_change
            && ! $actor->hasRole(ShippedUnitTrace::ROLE)
            && ($actor->hasRole('Admin')
                || Execution::can($actor, Execution::ENGINEER)
                || $actor->can(TabRegistry::permission('production')));
    }

    public function rules(): array
    {
        $purpose = Rule::in(LotSequence::PURPOSES);
        $resetPeriod = Rule::in(LotSequence::RESET_PERIODS);
        $scope = [
            'product_type_id' => ['nullable', 'integer', 'min:1', 'prohibited_if:purpose,material_serial'],
            'material_id' => ['nullable', 'integer', 'min:1', 'prohibited_unless:purpose,material_serial'],
        ];
        // A filter can omit the purpose. A partial update inherits it from the locked rule.
        if (! $this->filled('purpose') && $this->routeIs('mes.core.settings.lot-sequences.index', 'mes.core.settings.lot-sequences.update')) {
            $scope['material_id'] = ['nullable', 'integer', 'min:1', 'prohibits:product_type_id'];
        }
        $pattern = ['nullable', 'string', 'max:100', new ValidLotPattern('zh-CN')];
        $prefix = ['nullable', 'string', 'max:20'];
        $suffix = ['nullable', 'string', 'max:20'];
        $padSize = ['integer', 'min:1', 'max:10'];
        $nextNumber = ['integer', 'min:1', 'max:999999999999'];

        return match ($this->route()?->getName()) {
            'mes.core.settings.lot-sequences.index' => [
                ...$this->pageRules(),
                'purpose' => ['sometimes', 'nullable', $purpose],
                ...$scope,
                'scope' => ['sometimes', 'nullable', Rule::in(['all', 'global', 'product', 'material'])],
            ],
            'mes.core.settings.lot-sequences.preview' => [
                'project_code' => 'sometimes|nullable|string|max:100',
                'pattern' => $pattern,
                'prefix' => ['required_without:pattern', ...$prefix],
                'suffix' => $suffix,
                'pad_size' => ['nullable', ...$padSize],
                'year_prefix' => ['nullable', 'boolean'],
                'next_number' => ['nullable', ...$nextNumber],
                'purpose' => ['nullable', $purpose],
                ...$scope,
            ],
            'mes.core.settings.lot-sequences.store' => [
                'name' => ['required', 'string', 'max:50'],
                ...$scope,
                'purpose' => ['nullable', $purpose],
                'pattern' => $pattern,
                'prefix' => ['required_without:pattern', ...$prefix],
                'suffix' => $suffix,
                'pad_size' => ['nullable', ...$padSize],
                'next_number' => ['nullable', ...$nextNumber],
                'year_prefix' => ['nullable', 'boolean'],
                'reset_period' => ['nullable', $resetPeriod],
            ],
            'mes.core.settings.lot-sequences.update' => [
                'name' => ['sometimes', 'required', 'string', 'max:50'],
                ...$scope,
                'purpose' => ['sometimes', 'required', $purpose],
                'pattern' => ['sometimes', ...$pattern],
                'prefix' => ['sometimes', ...$prefix],
                'suffix' => ['sometimes', ...$suffix],
                'pad_size' => ['sometimes', 'required', ...$padSize],
                'next_number' => ['sometimes', 'required', ...$nextNumber],
                'year_prefix' => ['sometimes', 'boolean'],
                'reset_period' => ['sometimes', 'required', $resetPeriod],
            ],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'name.required' => '请填写规则名称。',
            'name.string' => '规则名称必须为文本。',
            'name.max' => '规则名称不能超过 50 个字符。',
            'product_type_id.integer' => '请选择有效的产品。',
            'product_type_id.min' => '请选择有效的产品。',
            'product_type_id.prohibited_if' => '原料核心件序列号规则不能指定产品。',
            'material_id.integer' => '请选择有效的物料。',
            'material_id.min' => '请选择有效的物料。',
            'material_id.prohibited_unless' => '只有原料核心件序列号规则可以指定物料。',
            'material_id.prohibits' => '不能同时指定产品和物料。',
            'pattern.string' => '编码模板必须为文本。',
            'pattern.max' => '编码模板不能超过 100 个字符。',
            'project_code.*' => '预览项目号必须为 100 个字符以内的文本。',
            'prefix.required_without' => '请填写前缀，或输入包含 [seq] 的编码模板。',
            'prefix.string' => '前缀必须为文本。',
            'prefix.max' => '前缀不能超过 20 个字符。',
            'suffix.string' => '后缀必须为文本。',
            'suffix.max' => '后缀不能超过 20 个字符。',
            'pad_size.*' => '流水位数必须为 1 至 10 的整数。',
            'next_number.*' => '下一序号必须为 1 至 999999999999 的整数。',
            'year_prefix.boolean' => '请选择是否包含四位年份。',
            'purpose.in' => '请选择有效的发号类型。',
            'purpose.required' => '请选择发号类型。',
            'reset_period.in' => '请选择有效的计数重置周期。',
            'reset_period.required' => '请选择计数重置周期。',
            'scope.in' => '请选择有效的适用范围。',
            'page.*' => '页码无效。',
            'per_page.*' => '每页条数必须为 1 至 100 的整数。',
            'q.*' => '搜索内容必须为 120 个字符以内的文本。',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        if ($this->input('purpose') === LotSequence::PURPOSE_MATERIAL_SERIAL && is_string($this->input('pattern'))
            && LotPatternFormatter::usesToken($this->input('pattern'), 'project')) {
            $validator->after(fn (Validator $validator) => $validator->errors()->add('pattern', LotSequence::MATERIAL_PROJECT_ERROR));
        }

        if ($this->routeIs('mes.core.settings.lot-sequences.update')
            && array_diff_key($this->all(), array_flip($this->transportFields())) === []) {
            $validator->after(fn (Validator $validator) => $validator->errors()->add('_', '请至少提供一个需要更新的字段。'));
        }
    }
}
