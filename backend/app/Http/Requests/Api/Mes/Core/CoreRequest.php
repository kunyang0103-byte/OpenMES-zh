<?php

namespace App\Http\Requests\Api\Mes\Core;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

abstract class CoreRequest extends FormRequest
{
    public function withValidator(Validator $validator): void
    {
        if ($this->isMethodSafe()) {
            return;
        }

        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), array_keys($validator->getRules()), $this->transportFields()) as $field) {
                $validator->errors()->add($field, 'This field is not accepted.');
            }
        });
    }

    protected function transportFields(): array
    {
        return ['_token'];
    }

    protected function pageRules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'between:1,2147483647'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }
}
