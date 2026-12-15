<?php

namespace App\Http\Middleware;

use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\StationBadgeAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateStationBadge
{
    public function __construct(private StationBadgeAccess $badges) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()) {
            return response()->json(['message' => '请先退出个人登录，然后在工位刷卡。'], 403);
        }

        $photo = null;
        if ($request->routeIs('station-terminal.action') && $request->input('kind') === 'inspection_photo') {
            $binding = $this->badges->binding($request->cookie(StationBadgeAccess::COOKIE))->first();
            if ($binding?->active_user_id && $binding->session_id === $request->header('X-Station-Session')
                && $this->badges->station($binding) && $this->badges->currentUser($binding, persist: false)) {
                $photo = app(ProcessInspectionService::class)->preparePhoto($request->file('photo'));
                $request->attributes->set('inspectionPhotoUpload', $photo);
            }
        }

        $media = $request->isMethodSafe() && $request->routeIs(
            'station-terminal.sop-media', 'station-terminal.reference-photo', 'mes-inline.evidence', 'mes-inline.engineering-documents.*',
        );
        $secondary = $request->routeIs('station-terminal.secondary-sign.*');
        $perform = function () use ($request, $next, $media, $secondary) {
            $lock = ! $media && ! $secondary;
            $terminal = $this->badges->binding($request->cookie(StationBadgeAccess::COOKIE))
                ->when($lock, fn ($query) => $query->lockForUpdate())->first();
            if (! $terminal || ! $this->badges->station($terminal)) {
                return response()->json(['message' => '此浏览器尚未绑定有效工位。'], 403);
            }
            $actor = $this->badges->currentUser($terminal, persist: ! $media && ! $secondary);
            if (! $actor && (! $secondary || $terminal->active_user_id !== null)) {
                return response()->json(['message' => '请在工位刷本人卡。'], 401);
            }

            $writing = ! $request->isMethodSafe();
            if (($media && ! filled($terminal->session_id))
                || (($writing || $media || $request->hasHeader('X-Station-Session')) && $request->header('X-Station-Session') !== $terminal->session_id)) {
                return response()->json(['message' => '工位人员已变化，请重新确认当前作业。'], 409);
            }

            $request->attributes->set('stationTerminal', $terminal);
            $request->attributes->set('stationBadgeUser', $actor);
            $defaultGuard = Auth::getDefaultDriver();
            Auth::shouldUse('station-badge');
            try {
                $response = $next($request);
                if ($writing && ! $secondary && $response->isSuccessful()) {
                    $this->badges->refresh($terminal, $actor);
                }
                $response->headers->set('Cache-Control', 'private, no-store');

                return $response;
            } finally {
                Auth::guard('station-badge')->forgetUser();
                Auth::shouldUse($defaultGuard);
            }
        };

        // Keep secondary identification and credential attempts outside the work transaction.
        if ($media || $secondary) {
            return $perform();
        }

        return $photo ? $photo->transaction($perform) : DB::transaction($perform);
    }
}
