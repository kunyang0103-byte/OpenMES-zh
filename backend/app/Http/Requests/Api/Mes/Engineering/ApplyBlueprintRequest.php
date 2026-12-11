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

    public function rules(): array
    {
        return [
            'blueprint' => 'required|string|max:64|in:'.implode(',', RouteBlueprintLibrary::IDS),
            'line_id' => 'nullable|integer|min:1',
        ];
    }
}
