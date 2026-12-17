<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\RouteDesignInput;
use Illuminate\Validation\Validator;

class OperationRequest extends EngineeringRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(RouteDesignInput::operation($this->all(), $this->user()->tenant_id));
    }

    public function attributes(): array
    {
        return [
            'name' => '模板名称', 'step' => '工序',
        ];
    }

    public function rules(): array
    {
        return ['name' => 'required|string|max:120', 'step' => 'required|array'];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator) {
            if ($validator->errors()->isEmpty()) {
                $this->checkRouteReferences($validator, [$this->input('step')], 'step');
            }
        }];
    }
}
