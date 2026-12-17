<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\RouteDesignInput;

class RouteSopMediaRequest extends EngineeringRequest
{
    public function attributes(): array
    {
        return [
            'step_id' => '工序代码', 'photo' => '作业指导图片', 'caption' => '图片说明', 'sort_order' => '排序',
            'media_ids' => '关联图片', 'media_ids.*' => '图片编号',
        ];
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'step_id' => ['sometimes', 'required', RouteDesignInput::KEY],
                'media_ids' => 'sometimes|array|list|max:20',
                'media_ids.*' => 'required|integer|min:1',
            ],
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
