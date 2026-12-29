<?php

namespace App\Http\Requests\Api\Mes\Execution;

use Closure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpFoundation\Response;

class ExecutionCsrf
{
    public const STATION_EXPIRED = '工位页面会话已过期，请刷新页面后重新扫描。';

    public function handle(Request $request, Closure $next): Response
    {
        try {
            return app(ValidateCsrfToken::class)->handle($request, $next);
        } catch (TokenMismatchException) {
            return ExecutionJson::error('CSRF_MISMATCH', $request->is('station-terminal/*')
                ? self::STATION_EXPIRED : '页面会话已过期，请刷新后重试。', 419);
        }
    }
}
