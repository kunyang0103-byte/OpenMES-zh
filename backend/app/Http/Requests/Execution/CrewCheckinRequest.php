<?php

namespace App\Http\Requests\Execution;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CrewCheckinRequest extends FormRequest
{
    public static function fields(bool $checkIn): array
    {
        if (! $checkIn) {
            return ['user_id' => 'required|integer|min:1'];
        }

        return [
            'method' => 'required|in:badge,pin,password',
            'badge_code' => 'required_if:method,badge|string|max:100',
            'user_id' => [
                'nullable',
                Rule::when(fn ($input) => in_array($input->method, ['pin', 'password'], true), 'required_without:identifier'),
                'integer', 'min:1',
            ],
            'identifier' => 'exclude_if:method,badge|nullable|required_without:user_id|prohibits:user_id|string|max:120',
            'credential' => 'required_if:method,pin,password|string|max:512',
            'role' => 'sometimes|in:assistant,guardian',
        ];
    }

    public function attributes(): array
    {
        return ['user_id' => '协同人员', 'identifier' => '协同人员工号或用户名'];
    }

    public function rules(): array
    {
        return [
            'unit' => 'required|integer|min:1', 'step' => 'required|integer|min:1',
            'cycle' => 'sometimes|integer|min:1', 'release' => 'sometimes|integer|min:1',
            ...self::fields($this->routeIs('station-terminal.crew-checkin')),
        ];
    }
}
