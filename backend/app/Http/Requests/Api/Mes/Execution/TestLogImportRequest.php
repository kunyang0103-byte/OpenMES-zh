<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Core\CoreRequest;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Validation\Validator;

class TestLogImportRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && ! $actor->isWorkstationAccount() && ! $actor->force_password_change
            && ! $actor->hasRole(ShippedUnitTrace::ROLE) && Execution::can($actor, Execution::DEVICE);
    }

    protected function prepareForValidation(): void
    {
        // Preserve indentation and blank lines removed by TrimStrings.
        if ($this->isJson()) {
            $raw = json_decode($this->getContent(), true)['jsonl'] ?? null;
            if (is_string($raw)) {
                $this->merge(['jsonl' => $raw]);
            }
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (array_diff(array_keys($this->all()), array_keys($validator->getRules()), $this->transportFields())) {
                $validator->errors()->add('jsonl', '请求包含不支持的字段。');
            }
        });
    }

    public function rules(): array
    {
        return [
            'station_id' => 'required|integer|min:1',
            'unit_id' => 'nullable|integer|min:1',
            'step' => 'nullable|integer|min:1',
            'file' => 'required_without:jsonl|file|max:10240',
            'jsonl' => 'required_without:file|string|max:2097152',
        ];
    }

    public function messages(): array
    {
        return [
            'station_id.required' => '请选择测试工位。',
            '*.integer' => '工位、单台和工序编号须为整数。',
            '*.min' => '编号必须大于零。',
            '*.required_without' => '请上传日志文件或粘贴日志内容。',
            'file.file' => '请上传有效的日志文件。',
            'file.max' => '日志文件不能超过 10 MB。',
            'jsonl.string' => '日志内容须为文本。',
            'jsonl.max' => '粘贴内容不能超过 2097152 个字符。',
        ];
    }
}
