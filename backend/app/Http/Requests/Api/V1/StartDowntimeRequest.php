<?php

namespace App\Http\Requests\Api\V1;

use App\Models\DowntimeReason;
use App\Models\Workstation;
use App\Rules\VisibleToCaller;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Http\FormRequest;

class StartDowntimeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'line_id' => ['bail', 'required', 'integer', new VisibleToCaller(fn () => TenantScope::linesFor($this->user()->tenant_id, $this->user()))],
            'workstation_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => Workstation::where('line_id', $this->integer('line_id'))
                ->whereIn('line_id', TenantScope::linesFor($this->user()->tenant_id, $this->user())->select('id')))],
            'downtime_reason_id' => ['bail', 'required', 'integer',
                new VisibleToCaller(fn () => DowntimeReason::availableTo($this->user()->tenant_id)),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
