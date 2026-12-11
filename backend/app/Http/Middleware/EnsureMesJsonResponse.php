<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMesJsonResponse
{
    use RespondsWithMesJson;

    public static function appliesTo(Request $request): bool
    {
        return $request->is('api/mes/v1', 'api/mes/v1/*', 'station-terminal/inline', 'station-terminal/inline/*');
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::appliesTo($request)) {
            return $next($request);
        }

        $request->headers->set('Accept', 'application/json');
        $request->headers->remove('X-Inertia');
        $response = $next($request);
        $status = $response->getStatusCode();

        $redirected = $status >= 300 && $status < 400;
        if ($redirected) {
            $location = $response->headers->get('Location', '');
            $status = str_contains($location, 'change-password') ? 403
                : (str_contains($location, 'login') ? 401 : 500);
        }

        if ($status >= 400) {
            $body = str_contains($response->headers->get('Content-Type', ''), 'json')
                ? json_decode((string) $response->getContent(), true)
                : null;
            if ($redirected || ($body['ok'] ?? null) !== false) {
                $passwordChangeRequired = $status === 403 && ($redirected
                    || ($body['force_password_change'] ?? false) === true
                    || ($body['requires_password_change'] ?? false) === true);
                $normalized = match ($status) {
                    401 => $this->fail('UNAUTHENTICATED', __('Authentication is required or the credentials are invalid.'), 401),
                    403 => $this->fail('FORBIDDEN', $passwordChangeRequired
                        ? __('You must change your password before continuing.') : __('You do not have access to this resource.'), 403),
                    404 => $this->fail('NOT_FOUND', __('Resource not found.'), 404),
                    405 => $this->fail('METHOD_NOT_ALLOWED', __('The method is not allowed.'), 405),
                    409 => $this->fail('STATE_CONFLICT', __('The resource is in a conflicting state.'), 409),
                    419 => $this->fail('CSRF_MISMATCH', __('The session token expired. Refresh and try again.'), 419),
                    422 => $this->fail('', __('The submitted data is invalid.'), 422, $body['errors'] ?? null),
                    429 => $this->fail('RATE_LIMITED', __('Too many attempts. Try again later.'), 429),
                    413 => $this->fail('PAYLOAD_TOO_LARGE', __('The uploaded data is too large.'), 413),
                    default => $this->fail('SERVER_ERROR', __('The request could not be completed.'), $status),
                };
                foreach ($response->headers->getCookies() as $cookie) {
                    $normalized->headers->setCookie($cookie);
                }
                foreach (['Allow', 'Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'] as $header) {
                    if ($response->headers->has($header)) {
                        $normalized->headers->set($header, $response->headers->get($header));
                    }
                }
                if ($status === 429) {
                    $normalized->setData([...$normalized->getData(true), 'retry_after' => (int) $response->headers->get('Retry-After', 60)]);
                }
                if ($passwordChangeRequired) {
                    $normalized->setData([...$normalized->getData(true), 'force_password_change' => true]);
                }
                $response = $normalized;
            }
        }

        $response->headers->remove('Location');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
