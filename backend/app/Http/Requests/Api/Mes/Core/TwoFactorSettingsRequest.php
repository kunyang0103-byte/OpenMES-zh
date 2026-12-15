<?php

namespace App\Http\Requests\Api\Mes\Core;

use Illuminate\Foundation\Http\FormRequest;

class TwoFactorSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ! $this->user()->isWorkstationAccount();
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'confirm' => ['code' => 'required|string|digits:6'],
            'regenerateRecoveryCodes', 'disable' => ['current_password' => 'required|string|max:512'],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'code.required' => '请输入动态验证码。',
            'code.string' => '请输入 6 位数字验证码。',
            'code.digits' => '请输入 6 位数字验证码。',
            'current_password.required' => '请输入当前密码。',
            'current_password.string' => '当前密码格式无效。',
            'current_password.max' => '当前密码不能超过 512 个字符。',
        ];
    }
}
