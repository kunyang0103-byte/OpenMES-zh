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

    public static function mount(Request $request): string
    {
        // Symfony includes X-Forwarded-Prefix only for trusted proxies.
        $prefix = rtrim($request->getBaseUrl() ?: (string) config('session.path'), '/');

        return preg_match('#^(/[a-zA-Z0-9_-]+)+$#D', $prefix) ? $prefix : '';
    }

    public static function browserUrl(Request $request, string $url): string
    {
        // Laravel already signed the exact URL it will receive. A gateway
        // without a prefix header strips the browser-only mount before validation.
        $prefix = self::mount($request);
        $origin = $request->getSchemeAndHttpHost();
        if ($prefix === '' || $request->getBaseUrl() || ! str_starts_with($url, $origin.'/')
            || str_starts_with($url, $origin.$prefix.'/')) {
            return $url;
        }

        return $origin.$prefix.substr($url, strlen($origin));
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (config('execution.default_ui') === 'mes' && $request->isMethod('GET')) {
            $path = $request->path();
            if ($path === '/' && is_file(storage_path('installed'))) {
                return redirect(self::browserUrl($request, url('/mes')));
            }
            if ($request->acceptsHtml() && ! $request->expectsJson()) {
                $destination = match ($path) {
                    'login' => '/mes/login',
                    'station-terminal' => '/mes/terminal',
                    default => self::ALIASES[$path] ?? null,
                };
                if ($destination !== null) {
                    return redirect(self::browserUrl($request, url($destination)));
                }
            }
        }

        return $next($request);
    }
}
