<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use App\Http\Controllers\Api\Mes\Warehouse\OpeningStockController;
use App\Models\StockDocument;
use App\Services\Auth\WorkbenchSession;
use App\Services\Traceability\ShippedUnitTrace;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class WarehouseRequestMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');
        Auth::shouldUse('web');

        try {
            $response = $this->authenticated($request, $next);
        } catch (AuthenticationException) {
            $response = self::error(401, 'UNAUTHENTICATED', '请先登录后再操作。');
        } catch (TokenMismatchException) {
            $response = self::error(419, 'CSRF_MISMATCH', '页面会话已过期，请刷新后重试。');
        }

        if ($response->getStatusCode() >= 400 || $response->isRedirection()) {
            $response = $this->normalize($response);
        } elseif ($response instanceof JsonResponse && $request->route()?->getControllerClass() === OpeningStockController::class
            && in_array($request->route()->getActionMethod(), ['index', 'confirm'], true)) {
            $this->includeOpeningDocumentNumbers($request, $response);
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function includeOpeningDocumentNumbers(Request $request, JsonResponse $response): void
    {
        $payload = $response->getData();
        $rows = $payload->data->counts ?? [$payload->data];
        $ids = array_filter(array_column($rows, 'stock_document_id'));
        if ($ids === []) {
            return;
        }

        $numbers = StockDocument::withTrashed()->where('tenant_id', $request->user()->tenant_id)
            ->whereIn('id', $ids)->pluck('document_no', 'id');
        foreach ($rows as $row) {
            $row->document_no = $numbers->get($row->stock_document_id ?? null);
        }
        $response->setData($payload);
    }

    private function authenticated(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        if (! $actor || WorkbenchSession::invalidateIfLoginDisabled($request, $actor)) {
            return self::error(401, 'UNAUTHENTICATED', '请先登录后再操作。');
        }

        // Keep the web session and CSRF checks inside the JSON boundary.
        return app(AuthenticateSession::class)->handle($request, function (Request $request) use ($actor, $next) {
            if ($actor->force_password_change || $actor->hasRole(ShippedUnitTrace::ROLE) || $actor->isWorkstationAccount()) {
                return self::error(403, 'FORBIDDEN', '当前账号无权访问计划或仓储功能。');
            }

            return app(ValidateCsrfToken::class)->handle($request, $next);
        });
    }

    private function normalize(Response $response): JsonResponse
    {
        $body = json_decode((string) $response->getContent(), true);
        if (is_array($body) && ($body['ok'] ?? null) === false) {
            return $response;
        }

        return match ($response->getStatusCode()) {
            401 => self::error(401, 'UNAUTHENTICATED', '请先登录后再操作。'),
            403 => self::error(403, 'FORBIDDEN', '您没有执行此操作的权限。'),
            404 => self::error(404, 'NOT_FOUND', '未找到请求的记录或资源。'),
            409 => self::error(409, 'STATE_CONFLICT', '当前数据状态已变更或存在冲突，请刷新后重试。'),
            419 => self::error(419, 'CSRF_MISMATCH', '页面会话已过期，请刷新后重试。'),
            422 => self::error(422, 'VALIDATION_FAILED', $body['message'] ?? '提交的数据格式或内容无效。', [
                'errors' => $body['errors'] ?? ['_' => [$body['message'] ?? '提交的数据格式或内容无效。']],
            ]),
            default => self::error(500, 'SERVER_ERROR', '请求处理失败，请稍后重试。'),
        };
    }

    public static function error(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        if ($status === 403) {
            $extra['required_permissions'] ??= [];
        }

        return response()->json(['ok' => false, 'code' => $code, 'message' => $message, ...$extra], $status);
    }

    public static function success(mixed $data, int $status = 200, array $meta = []): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $data, ...($meta ? ['meta' => $meta] : [])], $status);
    }

    public static function page(LengthAwarePaginator $page, callable $present, array $meta = []): JsonResponse
    {
        return self::success($page->getCollection()->map($present)->values(), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'last_page' => $page->lastPage(), ...$meta,
        ]);
    }
}
