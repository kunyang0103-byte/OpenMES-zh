<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Http\FormRequest;

class TrashRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ! $user->isWorkstationAccount()
            && ! $user->hasAnyRole(['Supervisor', 'Operator', 'Workstation', ShippedUnitTrace::ROLE])
            && ($user->hasRole('Admin') || $user->checkPermissionTo('manage system settings'));
    }

    public function rules(): array
    {
        return $this->isMethodSafe() ? [
            'type' => 'nullable|string|max:100',
            'q' => 'nullable|string|max:120',
        ] : [];
    }

    public function messages(): array
    {
        return [
            'type.string' => '请选择有效的记录类型。',
            'type.max' => '记录类型不能超过 100 个字符。',
            'q.string' => '请输入搜索关键字。',
            'q.max' => '搜索关键字不能超过 120 个字符。',
        ];
    }
}
