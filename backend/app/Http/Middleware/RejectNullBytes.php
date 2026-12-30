<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\TrimStrings;

class RejectNullBytes extends TrimStrings
{
    // Check before trimming, including fields and routes exempt from trimming.
    // Uploaded files are binary streams and are intentionally not inspected.
    public function handle($request, Closure $next)
    {
        $body = $request->isJson() ? $request->json() : $request->request;
        $field = str_contains($request->decodedPath(), "\0") ? '_'
            : ($this->invalidField($request->query->all()) ?? $this->invalidField($body->all()));
        if ($field !== null) {
            $message = '请求参数含有不允许的空字节，请检查后重试。';

            return response()->json([
                'ok' => false,
                'message' => $message,
                'errors' => [$field => [$message]],
            ], 422);
        }

        return parent::handle($request, $next);
    }

    private function invalidField(array $values, string $prefix = ''): ?string
    {
        foreach ($values as $key => $value) {
            if (str_contains((string) $key, "\0")) {
                return '_';
            }
            $field = $prefix.$key;
            if (is_string($value) && str_contains($value, "\0")) {
                return $field;
            }
            if (is_array($value) && ($nested = $this->invalidField($value, $field.'.')) !== null) {
                return $nested;
            }
        }

        return null;
    }
}
