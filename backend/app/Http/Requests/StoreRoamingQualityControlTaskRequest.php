<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Manually raising a roaming quality control. The `exists` rules already
 * exclude soft-deleted rows via SoftDeleteAwarePresenceVerifier.
 */
class StoreRoamingQualityControlTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route is gated by the supervisor/admin middleware
    }

    public function rules(): array
    {
        return [
            'quality_control_trigger_id' => ['required', 'integer', 'min:1'],
            'line_id' => ['nullable', 'integer', 'min:1'],
            'workstation_id' => ['nullable', 'integer', 'min:1'],
            'work_order_id' => ['nullable', 'integer', 'min:1'],
            'batch_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
