<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\RegisterWorkstationRequest;
use App\Models\WorkstationDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Self-service registration + heartbeat for OpenMES Workstation clients.
 *
 * Unauthenticated on purpose: a freshly installed station only has the MAIN IP.
 * Both routes are rate limited and only exposed on the LAN. The MAIN app shows
 * the resulting roster live (Admin -> Workstation devices) and derives
 * online/offline from last_seen_at.
 */
class WorkstationRegistrationController extends Controller
{
    /**
     * Register (or re-register) a device by its stable client-generated uuid.
     * Upsert keyed on device_uuid so a reinstall/restart updates in place.
     */
    public function register(RegisterWorkstationRequest $request): JsonResponse
    {
        $data = $request->validated();

        $device = DB::transaction(function () use ($data, $request) {
            $device = WorkstationDevice::firstOrCreate(
                ['device_uuid' => $data['device_uuid']],
                [
                    'name' => $data['name'],
                    'hostname' => $data['hostname'] ?? null,
                    'app_version' => $data['app_version'] ?? null,
                    'line_id' => $data['line_id'] ?? null,
                    'ip_address' => $request->ip(),
                    'last_seen_at' => now(),
                    'registered_at' => now(),
                ]
            );
            if ($device->wasRecentlyCreated) {
                return $device;
            }

            $device = WorkstationDevice::whereKey($device->id)->lockForUpdate()->firstOrFail();
            abort_unless($device->ip_address === $request->ip(), 403, '终端来源已变更，请联系管理员重新登记。');
            $this->checkBinding($device, $data);
            // A client restart must never replace an administrator's station or line assignment.
            $device->update([
                'name' => $device->line_id || $device->workstation_id || $device->user_id ? $device->name : $data['name'],
                'app_version' => $data['app_version'] ?? $device->app_version,
                'last_seen_at' => now(),
            ]);

            return $device;
        }, 3);

        return response()->json([
            'ok' => true,
            'device_id' => $device->id,
            'heartbeat_interval' => 10,
        ]);
    }

    /**
     * Refresh the heartbeat clock for an already-registered device. A device
     * unknown to the server (e.g. forgotten in the panel) is told to re-register.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_uuid' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/D'],
            'line_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $device = WorkstationDevice::where('device_uuid', $validated['device_uuid'])->first();

        if ($device === null) {
            return response()->json(['ok' => false, 'reregister' => true], 404);
        }

        abort_if(($device->line_id || $device->workstation_id || $device->user_id) && $device->ip_address !== $request->ip(),
            403, '终端来源与登记信息不符。');
        $this->checkBinding($device, $validated);
        $device->update(['last_seen_at' => now()]);

        return response()->json(['ok' => true]);
    }

    private function checkBinding(WorkstationDevice $device, array $data): void
    {
        if (array_key_exists('line_id', $data) && (string) $data['line_id'] !== (string) $device->line_id) {
            throw ValidationException::withMessages(['line_id' => '终端产线绑定不匹配，请联系管理员。']);
        }
    }
}
