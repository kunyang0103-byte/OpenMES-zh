<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\Execution;
use App\Services\Execution\RouteBlueprintLibrary;

class ApplyBlueprintRequest extends EngineeringRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && Execution::can($actor, Execution::ENGINEER);
    }

    public function attributes(): array
    {
        return [
            'blueprint' => '工艺蓝图', 'line_id' => '默认产线', 'edit_token' => '草稿编辑凭证',
        ];
    }

    public function rules(): array
    {
        return [
            'blueprint' => 'required|string|max:64|in:'.implode(',', RouteBlueprintLibrary::IDS),
            'line_id' => 'nullable|integer|min:1',
            'edit_token' => ['sometimes', 'required', 'string', 'regex:/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i'],
        ];
    }
}
