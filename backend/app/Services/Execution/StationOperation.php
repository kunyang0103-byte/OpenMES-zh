<?php

namespace App\Services\Execution;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StationOperation
{
    /** Opt in only for actions whose business writes use this database transaction. */
    public function capture(Request $request, Closure $perform): JsonResponse|RedirectResponse
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null) {
            return $perform();
        }

        abort_unless(Str::isUuid($key) && $request->isJson() && $request->allFiles() === [], 400);
        $key = strtolower($key);
        $identity = $this->identity($request, $key);
        $fingerprint = hash_hmac('sha256', json_encode([
            $request->method(), $request->path(), $this->canonicalize($request->all()),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));

        return DB::transaction(function () use ($key, $identity, $fingerprint, $perform) {
            DB::table('station_operations')->insertOrIgnore([...$identity, 'fingerprint' => $fingerprint]);
            $row = DB::table('station_operations')->where($identity)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($row->fingerprint, $fingerprint), 409, '该操作编号已用于不同的提交内容。');

            if ($row->recorded_at === null) {
                $response = $perform();
                $target = parse_url($response->getTargetUrl());
                $row->destination = ($target['path'] ?? '/').(isset($target['query']) ? '?'.$target['query'] : '');
                abort_unless(Str::startsWith($row->destination, '/') && ! Str::startsWith($row->destination, '//'), 500);
                DB::table('station_operations')->where($identity)->update([
                    'destination' => $row->destination,
                    'recorded_at' => now(),
                ]);
            }

            return $this->receipt($key, $row->destination);
        });
    }

    public function show(Request $request, string $operation): JsonResponse
    {
        $key = strtolower($operation);
        $destination = DB::table('station_operations')->where($this->identity($request, $key))
            ->whereNotNull('recorded_at')->value('destination');

        return $this->receipt($key, $destination);
    }

    private function identity(Request $request, string $key): array
    {
        $actor = $request->user();
        $tenant = $actor->tenant_id ?? 0;
        $expected = $request->header('X-MES-Actor');
        abort_if($expected !== null && $expected !== $tenant.':'.$actor->id, 409, '当前登录人员与原录入人员不同，请切回原账号核对。');

        return [
            'tenant_key' => $tenant,
            'actor_id' => $actor->id,
            'operation_id' => $key,
        ];
    }

    private function receipt(string $key, ?string $destination): JsonResponse
    {
        return response()->json([
            'operation' => $key,
            'status' => $destination === null ? 'unknown' : 'recorded',
            'redirect' => $destination,
        ])->header('Cache-Control', 'no-store');
    }

    private function canonicalize(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values);
        }

        return array_map(fn ($value) => is_array($value) ? $this->canonicalize($value) : $value, $values);
    }
}
