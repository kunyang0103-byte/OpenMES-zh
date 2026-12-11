<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\RouteDesignInput;

class RouteSopMediaRequest extends EngineeringRequest
{
    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => ['step_id' => ['sometimes', 'required', RouteDesignInput::KEY]],
            'store' => [
                'photo' => 'required|file|mimetypes:image/jpeg,image/png,image/webp|max:10240',
                'step_id' => ['required', RouteDesignInput::KEY],
                'caption' => 'nullable|string|max:200',
                'sort_order' => 'nullable|integer|min:0|max:999',
            ],
            default => [],
        };
    }
}
