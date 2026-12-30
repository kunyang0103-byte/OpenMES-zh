<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\NormalizesOptionalEmail;
use App\Models\Worker;
use App\Rules\VisibleToCaller;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    use NormalizesOptionalEmail;

    public function authorize(): bool
    {
        return true; // policy enforced in controller
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'regex:/^[\p{L}\p{N}\s\.\-\']+$/u'],
            'username' => ['required', 'string', 'max:255', 'unique:users,username'],
            'email' => ['nullable', 'string', 'email', 'max:255', Rule::unique('users', 'email')->withoutTrashed()],
            'password' => ['required', 'string', Password::defaults()],
            'account_type' => ['required', 'in:user,workstation'],
            'role' => ['required_if:account_type,user', 'nullable', Rule::in(['Operator', 'Supervisor', 'Admin'])],
            'workstation_id' => ['bail', 'nullable', 'integer', VisibleToCaller::workstation(), 'required_if:account_type,workstation'],
            'worker_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => Worker::query()), Rule::unique('users', 'worker_id')->whereNull('deleted_at')],
            'force_password_change' => ['nullable', 'boolean'],
            'line_ids' => ['nullable', 'array'],
            'line_ids.*' => ['bail', 'integer', 'distinct', VisibleToCaller::line()],
        ];
    }

    public function messages(): array
    {
        return [
            'name.regex' => '姓名只能包含字母、数字、空格、点、连字符和撇号。',
            'worker_id.unique' => '该员工已有用户账号。',
        ];
    }
}
