<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BatchStep;
use App\Models\Shift;
use App\Rules\VisibleToCaller;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateScrapEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $entry = $this->route('scrapEntry');

        return $this->user()?->can('update', $entry) && $entry->workOrder()->forUser($this->user())->exists();
    }

    public function rules(): array
    {
        return [
            'scrap_reason_id' => ['sometimes', 'integer', Rule::exists('scrap_reasons', 'id')->where('is_active', true)],
            'quantity' => ['sometimes', 'numeric', 'min:0.01', 'max:99999999'],
            'batch_step_id' => ['sometimes', 'bail', 'nullable', 'integer', new VisibleToCaller(fn () => BatchStep::whereHas('batch',
                fn ($q) => $q->where('work_order_id', $this->route('scrapEntry')->work_order_id)))],
            'shift_id' => ['sometimes', 'bail', 'nullable', 'integer', new VisibleToCaller(fn () => Shift::where(
                fn ($q) => $q->whereNull('line_id')->orWhere('line_id', $this->route('scrapEntry')->workOrder->line_id)))],
            'notes' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
