<?php

namespace App\Http\Middleware;

use App\Enums\ApiTokenScope;
use App\Models\MachineConnection;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authorize external machine gateway requests before Form Request validation.
 * Requires either an explicit gateway token ability or the Admin role, and
 * verifies the targeted MachineConnection belongs to the caller's tenant.
 */
class EnsureMachineGatewayAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $gateway = $token instanceof PersonalAccessToken
            && in_array(ApiTokenScope::GATEWAY_ABILITY, (array) $token->abilities, true);

        abort_unless($user && ($gateway || $user->hasRole('Admin')), 403, '仅网关令牌或管理员可访问设备网关。');

        $connection = $request->route('machineConnection');
        abort_unless($connection instanceof MachineConnection && $connection->tenant_id === $user->tenant_id, 404);

        return $next($request);
    }
}
