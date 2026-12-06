<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectMesBrowserEntry
{
    public const ALIASES = [
        'dashboard' => '/mes',
        'admin' => '/mes',
        'supervisor' => '/mes/wallboard',
        'operator' => '/mes/terminal',
        'engineering' => '/mes/engineering/products',
        'planning' => '/mes/planning',
        'warehouse' => '/mes/warehouse/issues',
        'quality' => '/mes/quality',
        'shipping' => '/mes/shipping',
        'production' => '/mes/orders',
        'wallboard' => '/mes/wallboard',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (config('execution.default_ui') === 'mes' && $request->isMethod('GET')) {
            $path = $request->path();
            if ($path === '/' && is_file(storage_path('installed'))) {
                return redirect('/mes');
            }
            if ($request->acceptsHtml() && ! $request->expectsJson()) {
                $destination = match ($path) {
                    'login' => '/mes/login',
                    'station-terminal' => '/mes/terminal',
                    default => self::ALIASES[$path] ?? null,
                };
                if ($destination !== null) {
                    return redirect($destination);
                }
            }
        }

        return $next($request);
    }
}
