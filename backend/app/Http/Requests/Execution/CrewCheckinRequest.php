<?php

namespace App\Http\Requests\Execution;

use Illuminate\Foundation\Http\FormRequest;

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
            'user_id' => 'required_if:method,pin,password|integer|min:1',
            'credential' => 'required_if:method,pin,password|string|max:512',
            'role' => 'sometimes|in:assistant,guardian',
        ];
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
