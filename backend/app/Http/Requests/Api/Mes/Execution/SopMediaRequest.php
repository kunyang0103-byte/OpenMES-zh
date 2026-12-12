<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Services\Execution\Execution;

class SopMediaRequest extends ExecutionRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || ! parent::authorize()) {
            return false;
        }

        $order = Execution::order((int) $this->route('workOrder'), $actor, lock: false);

        return $actor->can('view', $order) || Execution::can($actor, Execution::QUALITY);
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'unit_id' => 'nullable|integer|min:1',
            'thumb' => 'sometimes|boolean',
        ];
    }
}
