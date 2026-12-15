<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\UnitAlias;
use App\Support\Units\UnitNormalizer;
use Illuminate\Validation\Validator;

class UnitAliasRequest extends MaterialMasterRequest
{
    protected function writeRules(): array
    {
        $unit = ['bail', ...$this->requiredOnCreateRules(), 'string', 'max:20', 'regex:/^[\pL\pN][\pL\pN .\/%²³°µ_-]*$/u'];

        return ['alias' => $unit, 'unit' => $unit];
    }

    public function messages(): array
    {
        return ['regex' => ':attribute 格式无效，请以字母、汉字或数字开头。'];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator) {
            if (! $this->has('alias') || $validator->errors()->has('alias')) {
                return;
            }

            $taken = UnitAlias::where('tenant_id', $this->user()->tenant_id)
                ->where('alias_normalized', UnitNormalizer::key($this->input('alias')))
                ->when($this->route('unitAlias'), fn ($query, $id) => $query->whereKeyNot($id))
                ->exists();
            if ($taken) {
                $validator->errors()->add('alias', '该单位别名已存在。');
            }
        }];
    }
}
