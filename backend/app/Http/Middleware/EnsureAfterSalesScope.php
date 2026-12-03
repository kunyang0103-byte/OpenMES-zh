<?php

namespace App\Http\Middleware;

use App\Services\Traceability\ShippedUnitTrace;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Keep dedicated after-sales accounts out of the general authenticated reads and writes. */
class EnsureAfterSalesScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        if (! $actor?->hasRole(ShippedUnitTrace::ROLE)) {
            return $next($request);
        }

        if ($request->is('/') || $request->routeIs('after-sales.*', 'logout', 'settings.change-password',
            'settings.update-password', 'change-password', 'locale.switch', 'login', 'two-factor.*')
            || $request->is('api/auth/logout', 'api/auth/change-password')) {
            return $next($request);
        }

        abort(403);
    }
}
