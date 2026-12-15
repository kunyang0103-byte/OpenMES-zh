<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Models\ExecutionDefectCode;
use App\Services\Execution\Execution;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DefectCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor?->isUserAccount() || $actor->force_password_change) {
            return false;
        }

        return $actor->hasRole('Admin') || Execution::can($actor, Execution::QUALITY)
            || Execution::can($actor, Execution::SUPERVISE)
            || ($this->isMethodSafe() && ($actor->hasRole('Supervisor')
                || Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::ENGINEER)));
    }

    public function rules(): array
    {
        $category = Rule::in(ExecutionDefectCode::CATEGORIES);
        $severity = Rule::in(ExecutionDefectCode::SEVERITIES);
        if ($this->isMethodSafe()) {
            return [
                'q' => 'sometimes|nullable|string|max:120',
                'category' => ['sometimes', $category],
                'severity' => ['sometimes', $severity],
                'is_active' => 'sometimes|boolean',
            ];
        }
        if ($this->isMethod('DELETE')) {
            return [];
        }

        $unique = Rule::unique('execution_defect_codes', 'code')->where('tenant_key', $this->user()->tenant_id ?? 0)->withoutTrashed();
        $required = ['required'];
        if ($this->route('defectCode') !== null) {
            $unique->ignore((int) $this->route('defectCode'));
            $required = ['sometimes', 'required'];
        }

        return [
            'code' => ['bail', ...$required, 'string', 'max:40', 'regex:/\A[^\p{C}\s]+\z/u', $unique],
            'name' => [...$required, 'string', 'max:120'],
            'category' => [...$required, $category],
            'severity' => ['sometimes', 'required', $severity],
            'is_active' => 'sometimes|boolean',
            'sort_order' => 'sometimes|integer|between:0,2147483647',
        ];
    }

    public function messages(): array
    {
        return [
            'code.unique' => '该缺陷编码已存在。',
            'code.*' => '请填写不含空格的缺陷编码，最多 40 个字符。',
            'name.*' => '请填写缺陷名称，最多 120 个字符。',
            'category.*' => '请选择有效的缺陷分类。',
            'severity.*' => '请选择有效的严重程度。',
            'is_active.*' => '请选择是否启用该缺陷编码。',
            'sort_order.*' => '排序值须为 0 至 2147483647 之间的整数。',
            'q.*' => '搜索内容最多 120 个字符。',
        ];
    }
}
