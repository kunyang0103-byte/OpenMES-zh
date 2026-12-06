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
        $state = DB::transaction(function () use ($request, $personal) {
            $terminal = $this->badges->binding($request->cookie(StationBadgeAccess::COOKIE))->lockForUpdate()->first();
            if (! $terminal || ! $this->badges->station($terminal)) {
                return $this->badges->state(null, null);
            }

            return $this->badges->state($terminal, $personal ? null : $this->badges->currentUser($terminal));
        });

        return $this->respond([...$state, 'personal_login' => $personal]);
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
