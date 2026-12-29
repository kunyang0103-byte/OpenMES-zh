<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RedirectMesBrowserEntry;
use App\Http\Requests\StationTerminalBindingRequest;
use App\Models\StationBadge;
use App\Models\StationTerminal;
use App\Models\User;
use App\Services\Execution\StationBadgeAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class StationTerminalController extends Controller
{
    public function __construct(private StationBadgeAccess $badges) {}

    public function index(Request $request): Response
    {
        $admin = $request->user();
        abort_if($admin->isWorkstationAccount(), 403);
        $bindings = StationTerminal::where('tenant_id', $admin->tenant_id)->whereNotNull('token_hash')
            ->where('bound_at', '>', now()->subDays(StationBadgeAccess::BINDING_DAYS))
            ->orderBy('id')->get(['workstation_id', 'bound_at'])->groupBy('workstation_id');
        $thisBrowser = $this->badges->binding($request->cookie(StationBadgeAccess::COOKIE))
            ->where('tenant_id', $admin->tenant_id)->value('workstation_id');
        $badges = StationBadge::where('tenant_id', $admin->tenant_id)->whereNotNull('fingerprint')
            ->get(['user_id', 'updated_at'])->keyBy('user_id');
        $stations = $this->badges->stations($admin->tenant_id)->with('line:id,name')->orderBy('code')->get();

        return Inertia::render('admin/station-terminals/Index', [
            'stations' => $stations->map(fn ($station) => [
                ...$station->only('id', 'code', 'name'),
                'line' => $station->line->name,
                'bound_at' => $bindings->get($station->id)?->first()->bound_at?->toIso8601String(),
                'bound_count' => $bindings->get($station->id)?->count() ?? 0,
            ]),
            'orphanedBindings' => $bindings->keys()->diff($stations->modelKeys())->values(),
            'thisBrowserStation' => $thisBrowser !== null ? (int) $thisBrowser : null,
            'workers' => User::where('tenant_id', $admin->tenant_id)
                ->where(fn ($users) => $users->whereIn('id', $badges->keys())
                    ->orWhere($this->badges->rosterCandidates(...)))
                ->with(['worker' => fn ($worker) => $worker->where('tenant_id', $admin->tenant_id)->select('id', 'code')])
                ->orderBy('name')->get()->map(fn (User $user) => [
                    ...$user->only('id', 'name', 'username'),
                    'personnel_code' => $user->worker?->code,
                    'eligible' => $this->badges->canIssue($user),
                    'assigned' => $badges->has($user->id),
                ]),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function bind(StationTerminalBindingRequest $request, int $station): RedirectResponse
    {
        $token = $this->badges->bind($request->user(), $station, $request->cookie(StationBadgeAccess::COOKIE),
            $request->boolean('replace'), $request->validated('label'));

        // Pair from the actual station browser. Leave it in the scan screen with
        // a device cookie and a fresh guest web session after the admin exits.
        Auth::guard('web')->logout();
        $locale = $request->session()->get('locale');
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($locale) {
            $request->session()->put('locale', $locale);
        }

        return redirect(RedirectMesBrowserEntry::browserUrl($request, url('/station-terminal')))->withCookie(cookie(
            name: StationBadgeAccess::COOKIE, value: $token, minutes: 60 * 24 * StationBadgeAccess::BINDING_DAYS,
            path: config('session.path', '/') ?: '/',
            secure: $request->isSecure() || (bool) config('session.secure'), httpOnly: true, sameSite: 'strict',
        ));
    }

    public function unbind(Request $request, int $station): RedirectResponse
    {
        $thisBrowser = $this->badges->binding($request->cookie(StationBadgeAccess::COOKIE))
            ->where('tenant_id', $request->user()->tenant_id)->where('workstation_id', $station)->exists();
        $this->badges->unbind($request->user(), $station);
        $result = back()->with('success', '已解绑工位终端。');

        return $thisBrowser
            ? $result->withCookie(cookie()->forget(StationBadgeAccess::COOKIE, config('session.path', '/') ?: '/'))
            : $result;
    }

    public function assign(Request $request, int $user): JsonResponse
    {
        $data = $request->validate([
            'badge_code' => ['required_without:generate', 'prohibited_if:generate,true', ...StationBadgeAccess::CODE_RULES],
            'generate' => ['sometimes', 'accepted'],
        ]);
        $generated = ! empty($data['generate']);
        $code = $generated ? 'MES-'.strtoupper(bin2hex(random_bytes(16))) : $data['badge_code'];
        $this->badges->assign($request->user(), $user, $code);

        return response()->json(['issued_code' => $generated ? $code : null], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function revoke(Request $request, int $user): RedirectResponse
    {
        $this->badges->revoke($request->user(), $user);

        return back()->with('success', '已停用工牌。');
    }
}
