<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\StandardActions;
use Illuminate\Validation\Rule;

class ActionRequest extends EngineeringRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->route('segment') && ! $this->has('code')) {
            $this->merge(['code' => $this->route('segment')->code]);
        }
    }

    public function attributes(): array
    {
        return [
            'code' => '动作编码', 'name' => '动作名称', 'kind' => '动作类型', 'description' => '动作说明',
            'parameters' => '动作参数', 'parameters.text' => '指导内容', 'parameters.label' => '记录项',
            'parameters.title' => '检验表标题', 'parameters.sign_policy' => '签名策略',
            'parameters.self_role' => '自检角色', 'parameters.mutual_role' => '互检角色',
            'parameters.mutual_craft' => '互检技能', 'parameters.mutual_reauth' => '互检认证',
            'parameters.supervisor_sign' => '主管签认', 'parameters.rescan' => '回扫要求',
            'parameters.items' => '检验项目', 'parameters.items.*' => '检验项',
            'parameters.items.*.id' => '检验项标识', 'parameters.items.*.label' => '检验项名称',
            'parameters.items.*.type' => '检验项类型', 'parameters.items.*.unit' => '计量单位',
            'parameters.items.*.min' => '下限', 'parameters.items.*.max' => '上限',
            'parameters.items.*.min_inclusive' => '含下限',
            'parameters.items.*.max_inclusive' => '含上限', 'parameters.items.*.nominal' => '标称值',
            'parameters.items.*.tolerance' => '公差', 'parameters.items.*.standard' => '检验标准',
            'parameters.items.*.method' => '检验方法', 'parameters.items.*.category' => '过程分类',
            'parameters.items.*.ipqc_verify' => '专检复核',
            'parameters.items.*.precision' => '小数位数', 'parameters.items.*.options' => '枚举选项',
            'parameters.items.*.options.*' => '枚举值', 'parameters.items.*.ok_values' => '合格选项',
            'parameters.items.*.ok_values.*' => '合格值', 'parameters.items.*.required' => '必填状态',
            'parameters.items.*.photo_policy' => '拍照要求',
            'parameters.items.*.sign_policy' => '签名策略',
        ];
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'name' => 'required|string|max:120',
            'kind' => ['required', Rule::in(array_keys(StandardActions::EXECUTORS))],
            'description' => 'nullable|string|max:1000',
            ...StandardActions::parameterRules('parameters'),
        ];
    }
}
