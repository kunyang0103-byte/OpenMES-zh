<?php

namespace App\Http\Requests\Api\Mes\Execution;

use Closure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpFoundation\Response;

class ExecutionCsrf
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return app(ValidateCsrfToken::class)->handle($request, $next);
        } catch (TokenMismatchException) {
            return ExecutionJson::error('CSRF_MISMATCH', 'Your session has expired. Refresh the CSRF token.', 419);
        }
    }
}
