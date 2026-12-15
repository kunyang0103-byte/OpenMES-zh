<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use App\Services\Execution\Execution;
use App\Support\InspectionPermissions;

class MaterialSerialSupplementRequest extends WarehouseRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor->hasAnyRole(['Admin', 'Warehouse Manager']) || Execution::can($actor, InspectionPermissions::RECEIVE);
    }

    public function rules(): array
    {
        $serial = 'required|string|max:100|distinct:strict';

        return match ($this->route()->getActionMethod()) {
            'store' => [
                'serials' => 'required_without:auto_generate_count|prohibits:auto_generate_count|array|list|min:1|max:500',
                'serials.*' => $serial,
                'auto_generate_count' => 'required_without:serials|integer|between:1,500',
                'external_source' => 'nullable|string|max:100',
                'delivery_note_no' => 'nullable|string|max:100',
            ],
            'labels' => ['serials' => 'sometimes|array|list|min:1|max:500', 'serials.*' => $serial],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'serials.prohibits' => '请在手工补录和自动生成中选择一种方式。',
            'serials.required_without' => '请填写零件序列号或自动生成数量。',
            'serials.*.*' => '请填写不重复的零件序列号，每个最多 100 个字符。',
            'serials.*' => '请按列表提交 1 至 500 个零件序列号。',
            'auto_generate_count.*' => '自动生成数量须为 1 至 500 的整数。',
            'external_source.*' => '外部来源须为不超过 100 个字符的文本。',
            'delivery_note_no.*' => '送货单号须为不超过 100 个字符的文本。',
        ];
    }
}
