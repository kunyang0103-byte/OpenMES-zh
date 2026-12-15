<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

abstract class WarehouseRequest extends FormRequest
{
    protected const ID = 'integer|min:1|max:9007199254740991';

    protected const QUANTITY = 'numeric|decimal:0,4|min:0.0001|max:999999999999.9999';

    protected const NONNEGATIVE_QUANTITY = 'numeric|decimal:0,4|min:0|max:999999999999.9999';

    protected const LIST = [
        'q' => 'nullable|string|max:120',
        'page' => 'sometimes|integer|min:1|max:2147483647',
        'per_page' => 'sometimes|integer|min:1|max:100',
    ];

    protected function prepareForValidation(): void
    {
        if ($this->isMethodSafe()) {
            foreach ($this->rules() as $field => $rules) {
                $value = $this->query($field);
                if (in_array('boolean', explode('|', $rules), true) && in_array($value, ['true', 'false'], true)) {
                    $this->query->set($field, $value === 'true');
                }
            }
        }
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->isMethodSafe()) {
                return;
            }

            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add($field, 'This field is not accepted.');
            }
        }];
    }

    public function perPage(): int
    {
        return (int) $this->validated('per_page', 25);
    }

    public function pageNumber(): int
    {
        return (int) $this->validated('page', 1);
    }
}
