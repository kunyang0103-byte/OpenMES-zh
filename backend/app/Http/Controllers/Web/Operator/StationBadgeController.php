<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Http\Requests\Web\Operator\StationBadgeScanRequest;
use App\Models\User;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationTerminalExecution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StationBadgeController extends Controller
{
    public function __construct(private StationBadgeAccess $badges) {}

    public function session(Request $request): JsonResponse
    {
        $personal = $request->user() !== null;
        $token = $request->cookie(StationBadgeAccess::COOKIE);
        $terminal = $this->badges->binding($token)->first();
        if (! $terminal || ! $this->badges->station($terminal)) {
            return $this->respond([...$this->badges->state(null, null), 'personal_login' => $personal]);
        }

        $worker = $personal ? null : $this->badges->currentUser($terminal, persist: false);
        if (! $personal && $worker === null && $terminal->active_user_id !== null) {
            // Only acquire a row lock when an expired/invalidated session must be persisted closed.
            $state = DB::transaction(function () use ($token) {
                $locked = $this->badges->binding($token)->lockForUpdate()->first();
                if (! $locked || ! $this->badges->station($locked)) {
                    return $this->badges->state(null, null);
                }

                return $this->badges->state($locked, $this->badges->currentUser($locked));
            });

            return $this->respond([...$state, 'personal_login' => false]);
        }

        return $this->respond([...$this->badges->state($terminal, $worker), 'personal_login' => $personal]);
    }

    public function csrfToken(): JsonResponse
    {
        return $this->respond(['csrf_token' => csrf_token()]);
    }

    public function scan(StationBadgeScanRequest $request): JsonResponse
    {
        $data = $request->validated();
        [$status, $state] = $this->badges->scan(
            $request->cookie(StationBadgeAccess::COOKIE), $data['code'], $data['intent'], (int) $data['revision'],
            fn (string $code, User $actor) => app(StationTerminalExecution::class)->codeMayBeWork($code, $actor),
            (string) $request->ip(),
        );

        return $this->respond($state, $status);
    }

    private function respond(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, ['Cache-Control' => 'private, no-store']);
    }
}
