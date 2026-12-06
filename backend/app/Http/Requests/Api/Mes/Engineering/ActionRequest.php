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
