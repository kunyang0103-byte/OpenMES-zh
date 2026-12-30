<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Services\Auth\WorkbenchSession;
use App\Services\Logistics\ShipmentLoadingException;
use App\Services\Traceability\BindingException;
use App\Services\Traceability\ShippedUnitTrace;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ExecutionJson
{
    public function handle(Request $request, Closure $next, string $mode): Response
    {
        $request->headers->set('Accept', 'application/json');

        try {
            if ($mode === 'personal') {
                $actor = $request->user('web');
                if (! $actor || WorkbenchSession::invalidateIfLoginDisabled($request, $actor) || $request->session()->has('2fa_user_id')) {
                    return self::error('UNAUTHENTICATED', __('Authentication is required.'), 401)->header('Cache-Control', 'private, no-store');
                }
                if ($actor->isWorkstationAccount() || $actor->force_password_change
                    || ($actor->hasRole(ShippedUnitTrace::ROLE) && ! $request->routeIs('after-sales.*'))) {
                    return self::error('FORBIDDEN', __('You are not authorized to perform this action.'), 403, ['required_permissions' => []])
                        ->header('Cache-Control', 'private, no-store');
                }
            } elseif ($mode === 'mobile') {
                if (! preg_match('/\A[a-f0-9]{64}\z/', (string) $request->header('X-Inspection-Token'))) {
                    return self::error('UNAUTHENTICATED', __('Authentication is required.'), 401)->header('Cache-Control', 'private, no-store');
                }
            }
            $response = $mode === 'mobile' ? $next($request)
                : app(AuthenticateSession::class)->handle($request, $next);
        } catch (AuthenticationException) {
            $response = self::error('UNAUTHENTICATED', __('Authentication is required.'), 401);
        } catch (UniqueConstraintViolationException) {
            $response = self::error('STATE_CONFLICT', __('This identifier is already assigned.'), 409);
        } catch (BindingException|ShipmentLoadingException|\DomainException $exception) {
            $response = self::error('STATE_CONFLICT', $exception->getMessage(), 409);
        } catch (\Throwable $exception) {
            if (! ExecutionReceipt::isDeadlock($exception)) {
                throw $exception;
            }
            $response = self::error('STATE_CONFLICT', '并发操作冲突，请重试。', 409);
        }

        $status = $response->getStatusCode();
        if ($status >= 300) {
            $body = $response instanceof JsonResponse ? $response->getData(true) : [];
            $exception = $response->exception ?? null;
            $status = $exception instanceof TokenMismatchException || $response->isRedirection() ? 419 : $status;
            if (ExecutionReceipt::isDeadlock($exception)) {
                $response = self::error('STATE_CONFLICT', '并发操作冲突，请重试。', 409);
            } elseif ($exception instanceof BindingException || $exception instanceof ShipmentLoadingException || $exception instanceof \DomainException) {
                $response = self::error('STATE_CONFLICT', $exception->getMessage(), 409);
            } elseif ($exception instanceof UniqueConstraintViolationException) {
                $response = self::error('STATE_CONFLICT', __('This identifier is already assigned.'), 409);
            } elseif (($body['ok'] ?? null) !== false) {
                if ($status === 422 && isset($body['errors']['quality_credential'], $request['quality_credential'])
                    && $exception instanceof ValidationException) {
                    $status = 401;
                } elseif ($status === 422 && isset($body['errors']['quality_challenge'], $request['quality_challenge'])
                    && $exception instanceof ValidationException) {
                    $status = 409;
                }
                $code = match ($status) {
                    401 => 'UNAUTHENTICATED',
                    403 => 'FORBIDDEN',
                    404 => 'NOT_FOUND',
                    409 => match (true) {
                        isset($body['errors']['quality_challenge']) => 'STALE_SIGNATURE',
                        $request->is('station-terminal/inline/*') && ! $request->attributes->has('stationTerminal') => 'STALE_STATION',
                        default => 'STATE_CONFLICT',
                    },
                    410 => 'GRANT_EXPIRED',
                    419 => 'CSRF_MISMATCH',
                    422, 413 => 'VALIDATION_FAILED',
                    429 => 'RATE_LIMITED',
                    default => 'SERVER_ERROR',
                };
                $message = match ($status) {
                    401 => $body['errors']['quality_credential'][0] ?? __('Authentication is required.'),
                    403 => is_string($body['message'] ?? null) && preg_match('/\p{Han}/u', $body['message'])
                        ? $body['message'] : __('You are not authorized to perform this action.'),
                    404 => __('Resource not found.'),
                    419 => __('Your session has expired. Refresh the CSRF token.'),
                    500 => __('The server could not complete the request.'),
                    default => $body['message'] ?? Response::$statusTexts[$status] ?? __('The request failed.'),
                };
                $fields = match ($status) {
                    401 => isset($body['errors']['quality_credential']) ? ['errors' => ['quality_credential' => $body['errors']['quality_credential']]] : [],
                    403 => ['required_permissions' => []],
                    422 => ['errors' => $body['errors'] ?? ['_' => [$message]]],
                    429 => ['retry_after' => (int) $response->headers->get('Retry-After', 60)],
                    default => [],
                };
                $response = self::error($code, $message, $status, $fields)
                    ->withHeaders($response->headers->all('retry-after') ? ['Retry-After' => $response->headers->get('Retry-After')] : []);
            }
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public static function success(mixed $data = null, int $status = 200, ?array $meta = null): JsonResponse
    {
        $body = ['ok' => true, 'data' => $data];
        if ($meta !== null) {
            $body['meta'] = $meta;
        }

        return response()->json($body, $status);
    }

    public static function page(LengthAwarePaginator $page): JsonResponse
    {
        return self::success($page->items(), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public static function error(string $code, string $message, int $status, array $fields = []): JsonResponse
    {
        return response()->json(['ok' => false, 'code' => $code, 'message' => $message, ...$fields], $status);
    }
}
