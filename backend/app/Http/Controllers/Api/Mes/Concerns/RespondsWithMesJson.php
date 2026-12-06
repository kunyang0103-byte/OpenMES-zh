<?php

namespace App\Http\Controllers\Api\Mes\Concerns;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

trait RespondsWithMesJson
{
    protected function ok(mixed $data, ?string $message = null, array $meta = [], int $status = 200): JsonResponse
    {
        $body = ['ok' => true, 'data' => $data];
        if ($message !== null) {
            $body['message'] = $message;
        }
        if ($meta !== []) {
            $body['meta'] = $meta;
        }

        return response()->json($body, $status);
    }

    protected function fail(string $code, string $message, int $status = 422, ?array $errors = null): JsonResponse
    {
        $body = ['ok' => false, 'message' => $message];
        if ($status !== 422) {
            $body['code'] = $code;
        }
        if ($status === 403) {
            $body['required_permissions'] = [];
        }
        if ($errors !== null || $status === 422) {
            $body['errors'] = $errors ?? ['_' => [$message]];
        }

        return response()->json($body, $status);
    }

    protected function page(LengthAwarePaginator $page, callable $present): JsonResponse
    {
        return $this->ok($page->getCollection()->map($present)->values(), meta: [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ]);
    }
}
