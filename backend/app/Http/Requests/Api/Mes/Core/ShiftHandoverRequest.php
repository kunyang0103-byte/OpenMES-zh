<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Scopes\TenantScope;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class ShiftHandoverRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && ! $actor->force_password_change && ! $actor->isWorkstationAccount() && ! $actor->hasRole(ShippedUnitTrace::ROLE)
            && ($actor->hasAnyRole(['Admin', 'Supervisor']) || Execution::can($actor, Execution::SUPERVISE));
    }

    public function rules(): array
    {
        return [
            'line_id' => 'nullable|integer|between:1,9007199254740991',
            ...match ($this->route()->getActionMethod()) {
                'index' => ['page' => 'sometimes|integer|between:1,2147483647', 'per_page' => 'sometimes|integer|between:1,100'],
                'store' => ['notes' => 'nullable|string|max:2000', 'window_start' => 'sometimes|date_format:Y-m-d\TH:i:sP'],
                default => [],
            },
        ];
    }

    public function lineId(): ?int
    {
        if ($this->validated('line_id') === null) {
            if ($this->route()->getActionMethod() !== 'index' && ! TenantScope::unrestrictedLines($this->user())) {
                throw ValidationException::withMessages(['line_id' => '请选择有权限的交接产线。']);
            }

            return null;
        }

        return TenantScope::linesFor($this->user()->tenant_id, $this->user())
            ->findOrFail($this->validated('line_id'))->id;
    }

    public function messages(): array
    {
        return [
            'line_id.*' => '请选择有效的产线。',
            'page.*' => '页码无效。',
            'per_page.*' => '每页条数须为 1 到 100 的整数。',
            'notes.*' => '交接备注须为 2000 字以内的文本。',
            'window_start.*' => '班次开始时间无效，请刷新预览。',
        ];
    }
}
