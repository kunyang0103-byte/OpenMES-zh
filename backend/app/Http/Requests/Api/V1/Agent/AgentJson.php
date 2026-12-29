<?php

namespace App\Http\Requests\Api\V1\Agent;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Traits\Localizable;
use Symfony\Component\HttpFoundation\Response;

class AgentJson
{
    use Localizable;

    public function __construct(private ExecutionJson $json) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->withLocale('zh-CN', function () use ($request, $next) {
            // Reuse the MES response envelope. The enclosed API group authenticates with Sanctum.
            $response = $this->json->handle($request, function (Request $request) use ($next) {
                if ($request->user('sanctum')?->isWorkstationAccount()) {
                    return ExecutionJson::error('FORBIDDEN', '工位账号无权使用此接口。', 403, ['required_permissions' => []]);
                }

                return $next($request);
            }, 'sanctum');
            if ($response instanceof JsonResponse && in_array($response->getStatusCode(), [409, 422], true)) {
                // ExecutionReceipt returns translation keys directly for malformed or reused UUIDs.
                $body = $response->getData(true);
                if (($body['code'] ?? null) === 'IDEMPOTENCY_MISMATCH' || isset($body['errors']['operation'])) {
                    $body['message'] = __($body['message']);
                    if (isset($body['errors']['operation'])) {
                        $body['errors']['operation'] = array_map(fn ($message) => __($message), $body['errors']['operation']);
                    }
                    $response->setData($body);
                }
            }

            return $response;
        });
    }
}
