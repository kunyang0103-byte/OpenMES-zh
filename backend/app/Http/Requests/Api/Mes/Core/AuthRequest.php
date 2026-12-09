<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Support\LoginPin;
use Illuminate\Validation\Rules\Password;

class AuthRequest extends CoreRequest
{
    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'mes.core.auth.login' => [
                'username' => 'required|string|max:255',
                'password' => 'required|string|max:512',
                'remember' => 'sometimes|boolean',
                'intended' => 'sometimes|nullable|string|max:4096',
            ],
            'mes.core.auth.pin' => [
                'username' => 'required|string|max:255',
                'pin' => ['required', 'string', LoginPin::FORMAT],
                'intended' => 'sometimes|nullable|string|max:4096',
            ],
            'mes.core.auth.2fa' => [
                'code' => 'required_without:recovery_code|prohibits:recovery_code|string|regex:/\A[0-9]{6}\z/',
                'recovery_code' => 'required_without:code|prohibits:code|string|max:255',
            ],
            'mes.core.auth.change-password' => [
                'current_password' => 'required|string|max:512',
                'new_password' => ['required', 'string', 'max:512', 'confirmed', Password::defaults()],
                'new_password_confirmation' => 'required|string|max:512',
            ],
            default => [],
        };
    }
}
