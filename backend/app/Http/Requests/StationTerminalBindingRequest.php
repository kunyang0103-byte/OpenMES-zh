<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StationTerminalBindingRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'replace' => 'sometimes|boolean',
            'label' => 'nullable|string|max:80',
        ];
    }
}
