<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\BomItem;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BomItemRequest extends EngineeringRequest
{
    public const MESSAGES = ['supply_mode.in' => '请选择有效的供料方式。'];

    public const AMOUNTS = [
        'quantity_per_unit' => 'required|numeric|decimal:0,4|gt:0|lt:100000000',
        'scrap_percentage' => 'nullable|numeric|decimal:0,2|between:0,100',
        'sort_order' => 'sometimes|integer|between:0,2147483647',
        'notes' => 'nullable|string|max:1000|not_regex:/\x00/',
    ];

    public const FIELDS = [
        'material_id' => '物料', 'product_type_id' => '子产品', 'quantity_per_unit' => '单台用量',
        'scrap_percentage' => '损耗率', 'sort_order' => '排序', 'notes' => '备注',
        'template_step_id' => '模板工序', 'per' => '用量基准', 'consumed_at' => '消耗时点',
        'supply_mode' => '供料方式',
    ];

    public function attributes(): array
    {
        return self::FIELDS;
    }

    public function rules(): array
    {
        $template = $this->route('template');
        $item = $this->route('item');
        $unique = fn (string $column) => Rule::unique('bom_items', $column)->withoutTrashed()
            ->where('process_template_id', $template->id)->ignore($item?->id);

        return [
            ...self::AMOUNTS,
            'quantity_per_unit' => $item ? 'sometimes|'.self::AMOUNTS['quantity_per_unit'] : self::AMOUNTS['quantity_per_unit'],
            'material_id' => ['nullable', 'integer', $this->activeTenantReference('materials'), $unique('material_id')],
            'product_type_id' => ['nullable', 'integer', Rule::notIn([$template->product_type_id]), $this->activeTenantReference('product_types'), $unique('product_type_id')],
            'template_step_id' => ['nullable', 'integer', Rule::exists('template_steps', 'id')->withoutTrashed()->where('process_template_id', $template->id)],
            'per' => ['sometimes', Rule::in(BomItem::PER)],
            'consumed_at' => 'nullable|in:start,during,end',
            'supply_mode' => ['nullable', Rule::in(BomItem::SUPPLY_MODES)],
        ];
    }

    public function messages(): array
    {
        return self::MESSAGES;
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $data = $validator->validated();
            $item = $this->route('item');
            if ($item && ! array_key_exists('material_id', $data) && ! array_key_exists('product_type_id', $data)) {
                return;
            }
            if (isset($data['material_id']) === isset($data['product_type_id'])) {
                $validator->errors()->add('material_id', '请在物料和子产品中选择一项。');
            }
        }];
    }
}
