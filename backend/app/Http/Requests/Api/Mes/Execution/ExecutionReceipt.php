<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ShippingCommandAccess;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExecutionReceipt
{
    public function __construct(private ExecutionReplayAuthorization $authorization) {}

    /** Only decoded bytes cross the transaction boundary. The receipt still fingerprints the original upload. */
    public static function prepareEvidence(Request $request): void
    {
        $badPart = $request->routeIs('mes-execution.bad-part-evidence-upload', 'mes-inline.bad-part-evidence-upload');
        $file = $request->file('photo') ?? ($badPart ? $request->file('file') : null);
        try {
            $photo = app(ProcessInspectionService::class)->preparePhoto($file);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['photo' => '请上传可解码且尺寸合规、不超过 10 MB 的 JPEG、PNG 或 WebP 照片。']);
        }
        $request->attributes->set('inspectionPhotoUpload', $photo);
    }

    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }
        ShippingCommandAccess::authorizeCommand($request);
        if ($request->routeIs('mes-execution.evidence-upload', 'mes-execution.bad-part-evidence-upload')) {
            if ($request->routeIs('mes-execution.bad-part-evidence-upload')) {
                abort_unless(BadPartEvidenceRequest::createFrom($request)->authorize(), 403);
            }
            self::prepareEvidence($request);
        }

        $key = $request->header('Idempotency-Key') ?? $request->input('operation');
        if ($key === null) {
            return $this->commitSuccess(fn () => $next($request));
        }
        abort_unless(ExecutionRequest::allowsQualityCommand($request), 403);
        if (! is_string($key) || ! Str::isUuid($key)) {
            $message = '请求编号无效，请刷新后重试。';

            return ExecutionJson::error('VALIDATION_FAILED', $message, 422, [
                'errors' => ['operation' => [$message]],
            ]);
        }

        $actor = $request->user();
        $scope = implode(':', [$request->method(), $request->path(), $request->attributes->get('stationTerminal')?->session_id, strtolower($key)]);
        $uuid = substr(hash('sha256', $scope), 0, 32);
        $identity = [
            'tenant_key' => $actor->tenant_id ?? 0, 'actor_id' => $actor->id,
            'operation_id' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($uuid, 4)),
        ];
        $digest = hash_hmac('sha256', json_encode($this->canonicalize($request->all()), JSON_THROW_ON_ERROR), (string) config('app.key'));

        return $this->commitSuccess(function () use ($identity, $digest, $request, $next) {
            DB::table('station_operations')->insertOrIgnore([...$identity, 'fingerprint' => $digest]);
            $receipt = DB::table('station_operations')->where($identity)->lockForUpdate()->firstOrFail();
            if (! hash_equals($receipt->fingerprint, $digest)) {
                return ExecutionJson::error('IDEMPOTENCY_MISMATCH', 'This command UUID was used for different input.', 409);
            }
            if ($receipt->recorded_at) {
                $saved = json_decode(Crypt::decryptString($receipt->destination), true, flags: JSON_THROW_ON_ERROR);
                $body = $this->authorization->authorize(app(ExecutionRequest::class), $saved);

                return response()->json($body, $saved['status']);
            }

            $response = $next($request);
            if ($response instanceof JsonResponse && $response->isSuccessful()) {
                DB::table('station_operations')->where($identity)->update([
                    'destination' => Crypt::encryptString(json_encode([
                        'body' => $response->getData(true), 'status' => $response->getStatusCode(),
                        'access' => $this->authorization->accessStamp($request->user()),
                    ], JSON_THROW_ON_ERROR)),
                    'recorded_at' => now(),
                ]);
            }

            return $response;
        });
    }

    private function commitSuccess(Closure $operation): mixed
    {
        $depth = DB::transactionLevel();
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->attempt($operation, $depth);
            } catch (\Throwable $error) {
                // A PostgreSQL deadlock aborts the whole transaction, including savepoints.
                if ($depth !== 0 || $attempt >= 3 || ! self::isDeadlock($error)) {
                    throw $error;
                }
                usleep(random_int(1000, 5000) * $attempt);
            }
        }
    }

    public static function isDeadlock(?\Throwable $error): bool
    {
        for (; $error; $error = $error->getPrevious()) {
            if ($error instanceof DeadlockException || $error->getCode() === '40P01'
                || ($error instanceof \PDOException && ($error->errorInfo[0] ?? null) === '40P01')) {
                return true;
            }
        }

        return false;
    }

    private function attempt(Closure $operation, int $depth): mixed
    {
        DB::beginTransaction();
        try {
            $response = $operation();
            // Laravel may render an exception into a response inside the
            // routing pipeline. A failed response must roll back its writes.
            if (self::isDeadlock($response->exception ?? null)) {
                throw $response->exception;
            }
            if ($response->isSuccessful()) {
                DB::commit();
            } else {
                DB::rollBack($depth);
            }

            return $response;
        } catch (\Throwable $exception) {
            DB::rollBack($depth);

            throw $exception;
        }
    }

    private function canonicalize(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values);
        }

        return array_map(function ($value) {
            if ($value instanceof UploadedFile) {
                return ['name' => $value->getClientOriginalName(), 'sha256' => $value->isValid() ? hash_file('sha256', $value->getRealPath()) : null];
            }

            return is_array($value) ? $this->canonicalize($value) : $value;
        }, $values);
    }
}
