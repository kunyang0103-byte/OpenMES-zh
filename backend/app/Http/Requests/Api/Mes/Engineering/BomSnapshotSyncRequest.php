<?php

namespace App\Http\Requests\Api\Mes\Engineering;

class BomSnapshotSyncRequest extends EngineeringRequest
{
    public function attributes(): array
    {
        return [
            'source' => '快照来源', 'revision_id' => '产品版本', 'version' => '路线版本', 'mode' => '同步方式',
        ];
    }

    public function rules(): array
    {
        return [
            'source' => 'required|in:erp,trial',
            'revision_id' => 'required|integer|min:1',
            'version' => 'nullable|integer|min:0|max:2147483647',
            'mode' => 'sometimes|in:merge,replace',
        ];
    }

    public function messages(): array
    {
        return [
            'source.required' => '请选择快照来源。',
            'source.in' => '请选择 ERP 或试制路线快照。',
            'revision_id.required' => '请选择产品版本。',
            'revision_id.integer' => '产品版本编号必须为整数。',
            'revision_id.min' => '产品版本编号必须大于零。',
            'version.integer' => '路线版本号必须为整数。',
            'version.min' => '路线版本号不能为负数。',
            'version.max' => '路线版本号不能超过 2147483647。',
            'mode.in' => '请选择合并更新或全量覆盖物料行。',
        ];
    }
}
