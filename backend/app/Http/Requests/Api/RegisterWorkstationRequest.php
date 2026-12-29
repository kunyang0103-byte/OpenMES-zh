<?php

namespace App\Http\Requests\Api;

use App\Models\Line;
use App\Rules\VisibleToCaller;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a workstation client self-registration / heartbeat payload.
 *
 * The endpoint is unauthenticated by design (a freshly installed station only
 * knows the MAIN IP, no token) and lives on the trusted LAN; it is rate limited
 * at the route. The device_uuid is the client-generated stable identity.
 */
class RegisterWorkstationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'device_uuid' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/D'],
            // Station name: letters, digits, spaces and - . _ (e.g. "Assembly-1").
            'name' => ['required', 'string', 'max:150', 'regex:/^[\p{L}\p{N} ._-]+$/u'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'app_version' => ['nullable', 'string', 'max:30'],
            // Anonymous enrollment has no tenant identity. Only standalone installations
            // can resolve a line here. All other line IDs get the same validation error.
            'line_id' => ['bail', 'nullable', 'integer', 'min:1', new VisibleToCaller(
                fn () => Line::whereNull('tenant_id')->where('is_active', true)
                    ->whereNotExists(Line::withoutGlobalScopes()->whereNotNull('tenant_id')->select('id')->toBase())
            )],
            'ip_address' => ['nullable', 'ip'],
        ];
    }
}
