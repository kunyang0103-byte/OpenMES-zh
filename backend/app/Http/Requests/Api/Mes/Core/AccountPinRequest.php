<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Support\LoginPin;

class AccountPinRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ! $user->isWorkstationAccount() && (! $this->has('pin_login_enabled') || $user->hasRole('Admin'));
    }

    public function rules(): array
    {
        return $this->isMethodSafe() ? [] : [
            'current_password' => ['required', 'string', 'max:512'],
            'pin' => $this->has('pin_login_enabled') ? ['missing'] : ['present', 'nullable', 'string', LoginPin::FORMAT],
            'pin_login_enabled' => ['sometimes', 'required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['pin.regex' => 'PIN 码须为 4–8 位数字。'];
    }
}
