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
        return ['serial' => [$this->routeIs('after-sales.index') ? 'nullable' : 'required', 'string', 'max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH]];
    }
}
