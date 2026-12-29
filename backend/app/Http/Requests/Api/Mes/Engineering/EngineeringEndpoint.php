<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\BomItem;
use App\Models\Line;
use App\Models\ProcessSegment;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Auth\WorkbenchSession;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\RouteSignOffRequired;
use App\Services\Execution\RouteStepCollaborationPolicy;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\TabRegistry;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Authenticate engineering endpoints with the web session and return JSON errors. */
class EngineeringEndpoint
{
    public function handle(Request $request, Closure $next, string $grant = 'engineer'): Response
    {
        $request->headers->set('Accept', 'application/json');

        try {
            $actor = $request->user('web');
            if (! $actor || WorkbenchSession::invalidateIfLoginDisabled($request, $actor)) {
                return self::error(401, 'UNAUTHENTICATED', 'Authentication required.');
            }

            $response = app(AuthenticateSession::class)->handle($request, function (Request $request) use ($actor, $grant, $next) {
                abort_if($actor->force_password_change, 403, 'Change your password before continuing.');
                abort_if($actor->isWorkstationAccount() || $actor->hasRole(ShippedUnitTrace::ROLE), 403);
                $engineer = Execution::can($actor, Execution::ENGINEER);
                $quality = Execution::can($actor, Execution::QUALITY);
                $production = $actor->can('administerProduction', Line::class);
                $materials = $actor->can(TabRegistry::permission('materials'));
                $productEngineering = $actor->can(TabRegistry::permission('product_engineering'));
                if ($request->routeIs('mes.engineering.documents.*')) {
                    $grant = 'documents';
                }
                $allowed = match ($grant) {
                    'documents' => EngineeringDocumentRequest::permitted($actor, $request->isMethodSafe()),
                    'read' => $engineer || $quality || $production,
                    'route-snapshot' => $engineer || $quality,
                    'route-media' => $engineer || $quality || $production || $actor->hasAnyPermission(Execution::ROUTE_EDIT_GRANTS),
                    'material-read' => $engineer || $quality || $materials,
                    'materials' => $engineer || $materials,
                    'product-engineering' => $engineer || $productEngineering,
                    'route' => $engineer || $quality || $actor->hasAnyPermission(Execution::ROUTE_EDIT_GRANTS),
                    'route-save' => $engineer || $actor->hasAnyPermission(Execution::ROUTE_EDIT_GRANTS),
                    'quality' => $quality,
                    'production' => $production,
                    'configure' => $engineer || $production,
                    'capability-read' => $engineer || $quality || $production || $actor->can('administerDirectory', WorkstationType::class),
                    'capability' => $engineer || $actor->can('administerDirectory', WorkstationType::class),
                    default => $engineer,
                };
                if (! $allowed) {
                    $required = match ($grant) {
                        'documents' => EngineeringDocumentRequest::permissions($request->isMethodSafe()),
                        'read' => [Execution::ENGINEER, Execution::QUALITY, 'tab:production'],
                        'route-snapshot' => [Execution::ENGINEER, Execution::QUALITY],
                        'route-media' => [Execution::ENGINEER, Execution::QUALITY, 'tab:production', ...Execution::ROUTE_EDIT_GRANTS],
                        'material-read' => [Execution::ENGINEER, Execution::QUALITY, 'tab:materials'],
                        'materials' => [Execution::ENGINEER, 'tab:materials'],
                        'product-engineering' => [Execution::ENGINEER, 'tab:product_engineering'],
                        'route' => [Execution::ENGINEER, Execution::QUALITY, ...Execution::ROUTE_EDIT_GRANTS],
                        'route-save' => [Execution::ENGINEER, ...Execution::ROUTE_EDIT_GRANTS],
                        'quality' => [Execution::QUALITY],
                        'production' => ['tab:production'],
                        'configure' => [Execution::ENGINEER, 'tab:production'],
                        'capability-read' => [Execution::ENGINEER, Execution::QUALITY, 'tab:production', 'tab:structure'],
                        'capability' => [Execution::ENGINEER, 'tab:structure'],
                        default => [Execution::ENGINEER],
                    };

                    return self::error(403, 'FORBIDDEN', 'Permission denied.', ['required_permissions' => $required]);
                }

                return app(ValidateCsrfToken::class)->handle($request, function (Request $request) use ($actor, $next, $grant, $engineer) {
                    $this->bind($request, $actor->tenant_id);
                    if ($grant === 'route-save' && ! $engineer) {
                        $draft = RouteDesignService::versions($request->route('revision')->id)->where('version', 0)->first();
                        abort_unless($draft, 403, '请等待工艺工程师先创建草稿。');
                        // Leave stale tokens to the existing 409 conflict response.
                        if ($draft->edit_token === $request->input('token') && is_array($request->input('design'))) {
                            RouteStepCollaborationPolicy::assertFields(RouteStepCollaborationPolicy::scopes($actor),
                                RouteDesignService::definition($draft), $request->input('design'));
                        }
                    }

                    return $next($request);
                });
            });
            // Laravel may render a controller exception inside the routing
            // pipeline before returning to middleware. Normalize that exception
            // alongside failures thrown by session, CSRF and scoped binding.
            if (($response->exception ?? null) instanceof Throwable) {
                return $this->renderFailure($response->exception);
            }

            return $response;
        } catch (Throwable $exception) {
            return $this->renderFailure($exception, reportUnexpected: true);
        }
    }

    private function renderFailure(Throwable $exception, bool $reportUnexpected = false): JsonResponse
    {
        try {
            throw $exception;
        } catch (AuthenticationException) {
            return self::error(401, 'UNAUTHENTICATED', 'Authentication required.');
        } catch (TokenMismatchException) {
            return self::error(419, 'CSRF_MISMATCH', 'The session token expired. Refresh it and retry.');
        } catch (RouteSignOffRequired $exception) {
            return self::error(422, 'SIGN_OFF_REQUIRED', $exception->getMessage(), ['errors' => $exception->errors()]);
        } catch (ValidationException $exception) {
            return self::error(422, 'VALIDATION_FAILED', $exception->getMessage(), ['errors' => $exception->errors()]);
        } catch (ModelNotFoundException|RecordNotFoundException) {
            return self::error(404, 'NOT_FOUND', 'Resource not found.');
        } catch (AuthorizationException) {
            return self::error(403, 'FORBIDDEN', 'Permission denied.', ['required_permissions' => []]);
        } catch (UniqueConstraintViolationException) {
            return self::error(409, 'STATE_CONFLICT', 'A resource with that identifier already exists.');
        } catch (HttpExceptionInterface $exception) {
            return match ($exception->getStatusCode()) {
                403 => self::error(403, 'FORBIDDEN', $exception->getMessage() ?: 'Permission denied.', ['required_permissions' => []]),
                404 => self::error(404, 'NOT_FOUND', 'Resource not found.'),
                default => self::error($exception->getStatusCode(), 'REQUEST_FAILED', 'The request could not be completed.'),
            };
        } catch (Throwable $exception) {
            if ($reportUnexpected) {
                report($exception);
            }

            return self::error(500, 'SERVER_ERROR', 'The request could not be completed.');
        }
    }

    private function bind(Request $request, ?int $tenantId): void
    {
        $route = $request->route();
        foreach ($route->parameters() as $name => $value) {
            if ($name === 'requestId') {
                continue;
            }
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($id === false, 404);
            if (in_array($name, ['media', 'operationTemplate', 'material', 'materialType', 'unitAlias', 'document'], true)) {
                $route->setParameter($name, $id);

                continue;
            }
            $query = match ($name) {
                'product' => ProductType::where('tenant_id', $tenantId),
                'revision' => ProductRevision::whereHas('productType', fn ($products) => $products->where('tenant_id', $tenantId)),
                'template' => ProcessTemplate::where('tenant_id', $tenantId)
                    ->whereHas('productType', fn ($products) => $products->where('tenant_id', $tenantId)),
                'item' => BomItem::where('process_template_id', $route->parameter('template')->id),
                'line' => Line::where('tenant_id', $tenantId),
                'workstation' => Workstation::whereHas('line', fn ($lines) => $lines->where('tenant_id', $tenantId)),
                'capability' => WorkstationType::availableTo($tenantId),
                'segment' => ProcessSegment::where('tenant_id', $tenantId),
            };
            $route->setParameter($name, $query->findOrFail($id));
        }
    }

    public static function ok(mixed $data = null, int $status = 200, array $extra = []): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $data, ...$extra], $status)
            ->header('Cache-Control', 'private, no-store');
    }

    public static function page(LengthAwarePaginator $page, ?callable $map = null): JsonResponse
    {
        return self::ok($map ? $page->getCollection()->map($map) : $page->items(), extra: ['meta' => self::pagination($page)]);
    }

    public static function pagination(LengthAwarePaginator $page): array
    {
        return [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'last_page' => $page->lastPage(),
        ];
    }

    public static function error(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        if (request()->routeIs('mes.engineering.documents.*')) {
            $message = match ($status) {
                401 => '请先登录。',
                403 => '无权访问该工程文档。',
                404 => '未找到工程文档或归属对象。',
                419 => '会话已过期，请刷新后重试。',
                422 => $message,
                default => '工程文档请求失败，请稍后重试。',
            };
        }

        return response()->json(['ok' => false, 'code' => $code, 'message' => $message, ...$extra], $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
