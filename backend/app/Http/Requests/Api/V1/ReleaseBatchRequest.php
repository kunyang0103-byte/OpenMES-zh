<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Batch;
use App\Services\Lot\BatchReleaseService;
use Illuminate\Foundation\Http\FormRequest;

class ReleaseBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && BatchReleaseService::mayRelease($user)
            && $user->can('view', BatchReleaseService::workOrderFor($this->route('batch'), $user));
    }

    public function rules(): array
    {
        return [
            'release_type' => ['required', 'string', 'in:'.Batch::RELEASE_FOR_PRODUCTION.','.Batch::RELEASE_FOR_SALE],
        ];
    }
}
