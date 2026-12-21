<?php

namespace App\Http\Requests\Operator;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StationMaterialBatchSignRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'operation' => 'required|uuid',
            'voucher_id' => 'required_without:transfer_ids|integer|min:1|max:9007199254740991',
            'transfer_ids' => 'sometimes|required|array|list|min:1|max:500',
            'transfer_ids.*' => 'required|integer|distinct|min:1|max:9007199254740991',
        ];
    }

    public function messages(): array
    {
        return [
            'operation.*' => '请提供有效的签收操作编号。',
            'voucher_id.*' => '请选择发料单或勾选待签收批次。',
            'transfer_ids.*.*' => '批次编号须为不重复的正整数。',
            'transfer_ids.*' => '请勾选 1 至 500 个待签收批次。',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['operation', 'voucher_id', 'transfer_ids']) as $field) {
                $validator->errors()->add($field, '不允许提交此字段。');
            }
        }];
    }
}
