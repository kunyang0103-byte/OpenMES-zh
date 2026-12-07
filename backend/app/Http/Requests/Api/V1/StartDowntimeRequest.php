<?php

namespace App\Http\Requests\Api\V1;

use App\Models\DowntimeReason;
use App\Rules\VisibleToCaller;
use Illuminate\Foundation\Http\FormRequest;

class StartDowntimeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'line_id' => ['bail', 'required', 'integer', VisibleToCaller::line()],
            'workstation_id' => ['bail', 'nullable', 'integer', VisibleToCaller::workstation()],
            'downtime_reason_id' => ['bail', 'required', 'integer',
                new VisibleToCaller(fn () => DowntimeReason::availableTo($this->user()->tenant_id)),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
