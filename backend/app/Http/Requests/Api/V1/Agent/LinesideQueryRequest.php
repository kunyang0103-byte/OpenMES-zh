<?php

namespace App\Http\Requests\Api\V1\Agent;

use App\Http\Requests\Api\Mes\Execution\LinesideRequest;

class LinesideQueryRequest extends LinesideRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('warehouse_id')) {
            $this->mergeIfMissing(['lineside_warehouse_id' => $this->input('warehouse_id')]);
        }
        if (in_array($this->input('high_value'), ['true', 'false'], true)) {
            $this->merge(['high_value' => $this->boolean('high_value')]);
        }
    }

    public function rules(): array
    {
        return parent::rules() + ['warehouse_id' => 'sometimes|same:lineside_warehouse_id'];
    }

    public function messages(): array
    {
        return parent::messages() + ['warehouse_id.same' => '请提供一致的线边仓编号。'];
    }
}
