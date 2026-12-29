<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restrict installation-wide operations (full backups, system reset, self-update)
 * to standalone platform administrators (`Admin` role with `tenant_id === null`).
 */
class EnsureStandaloneAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(
            $request->user()?->hasRole('Admin') && $request->user()->tenant_id === null,
            403,
            '仅平台管理员可以执行全站系统运维操作。',
        );

        return $next($request);
    }
}
