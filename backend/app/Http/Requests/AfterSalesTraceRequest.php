<?php

namespace App\Http\Requests;

use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\UnitSerialisation;
use Illuminate\Foundation\Http\FormRequest;

class AfterSalesTraceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Execution::can($this->user(), ShippedUnitTrace::PERMISSION);
    }

    public function rules(): array
    {
        $rules = ['serial' => [$this->routeIs('after-sales.index') ? 'nullable' : 'required', 'string', 'max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH]];
        if ($this->routeIs('after-sales.mes.factory-test-report')) {
            $rules['disposition'] = 'sometimes|string|in:inline,attachment';
        }

        return $rules;
    }
}
