<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\Execution;
use App\Support\TabRegistry;

class MaterialBatchTrackingImpactRequest extends MaterialMasterRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && (Execution::can($actor, Execution::ENGINEER) || $actor->can(TabRegistry::permission('materials')));
    }

    protected function writeRules(): array
    {
        return [
            'material_ids' => 'required|array|min:1|max:200',
            'material_ids.*' => 'required|integer|distinct|min:1',
            'tracking_type' => 'required|string|in:none,batch,serial',
        ];
    }

    public function attributes(): array
    {
        return ['material_ids' => '所选物料', 'material_ids.*' => '物料编号', 'tracking_type' => '追溯方式'];
    }

    public function messages(): array
    {
        return [
            'material_ids.required' => '请至少选择一种物料。',
            'material_ids.array' => '所选物料须为数组。',
            'material_ids.min' => '请至少选择一种物料。',
            'material_ids.max' => '一次最多选择 200 种物料。',
            'material_ids.*.required' => '物料编号不能为空。',
            'material_ids.*.integer' => '物料编号须为正整数。',
            'material_ids.*.distinct' => '请勿重复选择同一物料。',
            'material_ids.*.min' => '物料编号须为正整数。',
            'tracking_type.required' => '请选择追溯方式。',
            'tracking_type.string' => '追溯方式格式不正确。',
            'tracking_type.in' => '追溯方式须为无需追溯、批次或序列号。',
        ];
    }
}
