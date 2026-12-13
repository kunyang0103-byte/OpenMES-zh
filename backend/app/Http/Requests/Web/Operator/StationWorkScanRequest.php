<?php

namespace App\Http\Requests\Web\Operator;

use App\Support\UnitSerialisation;
use Illuminate\Foundation\Http\FormRequest;

class StationWorkScanRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH],
            'operation' => 'required|uuid',
            'unit' => 'sometimes|integer|min:1',
            'substitute_approval_id' => 'sometimes|nullable|integer|min:1',
            'step' => 'required_with:unit|integer|min:1',
            'cycle' => 'required_with:unit|integer|min:1',
            'release' => 'required_with:unit|integer|min:1',
            'selected_step' => 'sometimes|integer|min:1',
            'selected_cycle' => 'required_with:selected_step|integer|min:1',
            'selected_release' => 'required_with:selected_step|integer|min:1',
        ];
    }
}
