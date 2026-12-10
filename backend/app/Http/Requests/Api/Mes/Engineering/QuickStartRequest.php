<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\RouteBlueprintLibrary;

class QuickStartRequest extends EngineeringRequest
{
    public function rules(): array
    {
        return [
            'code' => 'required|string|max:50',
            'name' => 'required|string|max:255',
            'unit_of_measure' => 'nullable|string|max:20',
            'description' => 'nullable|string',
            'revision_code' => 'required|string|max:50',
            'template_name' => 'nullable|string|max:255',
            'blueprint' => 'nullable|string|max:64|in:'.implode(',', RouteBlueprintLibrary::IDS),
            'line_id' => 'nullable|integer|min:1',
            'reuse_existing_product' => 'sometimes|boolean',
        ];
    }
}
