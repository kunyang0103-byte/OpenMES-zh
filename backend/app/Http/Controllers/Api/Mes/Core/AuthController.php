<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\TwoFactorChallengeController;
use App\Http\Requests\Api\Mes\Core\AuthRequest;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\Ad\AdDirectoryService;
use App\Services\Auth\AuthService;
use App\Services\Auth\CredentialAuthenticator;
use App\Services\Auth\MesLoginDestination;
use App\Services\Execution\EngineeringWorkspace;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\InspectionPermissions;
use App\Support\LoginPin;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;

class AuthController extends Controller
{
    use RespondsWithMesJson;

    private const CHALLENGE = 'mes_auth_challenge';

    public function csrf(Request $request): JsonResponse
    {
        return $this->ok(['csrf_token' => $request->session()->token(), 'pin_enabled' => LoginPin::enabled(),
            'ad_enabled' => app(AdDirectoryService::class)->enabled($request->user()?->tenant_id ?? app(TenantContext::class)->id())]);
    }

    public function me(Request $request, StationBadgeAccess $badges): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor, 401);

        return $this->ok($this->session($request, $actor, $badges));
    }

    public function login(AuthRequest $request, StationBadgeAccess $badges): JsonResponse
    {
        $this->requireGuest($request);
        $data = $request->validated();
        $normalized = mb_strtolower(trim($data['username']));
        $acctKey = 'mes-password:'.$request->ip().':'.sha1($normalized);
        $account = 'mes-password-acct:'.sha1($normalized);
        $ipKey = 'mes-password-ip:'.$request->ip();
        if ($limited = $this->credentialLimit([$acctKey => 10, $account => 30, $ipKey => 60])) {
            return $limited;
        }

        $user = app(CredentialAuthenticator::class)->authenticate($data['username'], $data['password']);
        if (! $user) {
            RateLimiter::hit($acctKey, 60);
            RateLimiter::hit($account, 60);
            RateLimiter::hit($ipKey, 60);

            return $this->fail('UNAUTHENTICATED', '账号或密码错误。', 401);
        }
        $response = $this->startLogin($request, $user, $badges, (bool) ($data['remember'] ?? false));
        if ($response->isSuccessful()) {
            RateLimiter::clear($acctKey);
            RateLimiter::clear($account);
        }

        return $response;
    }

    public function pin(AuthRequest $request, StationBadgeAccess $badges): JsonResponse
    {
        $this->requireGuest($request);
        $data = $request->validated();
        $normalized = mb_strtolower(trim($data['username']));
        $acctKey = 'mes-pin:'.$request->ip().':'.sha1($normalized);
        $account = 'mes-pin-acct:'.sha1($normalized);
        $ipKey = 'mes-pin-ip:'.$request->ip();
        if ($limited = $this->credentialLimit([$acctKey => 5, $account => 15, $ipKey => 30])) {
            return $limited;
        }

        $user = LoginPin::enabled() ? User::where('username', $data['username'])->first() : null;
        if (! $user?->canLoginWorkbench() || ! $user->pin || ! Hash::check($data['pin'], $user->pin)) {
            RateLimiter::hit($acctKey, 60);
            RateLimiter::hit($account, 60);
            RateLimiter::hit($ipKey, 60);

            return $this->fail('UNAUTHENTICATED', 'PIN 码错误或未启用 PIN 登录。', 401);
        }
        $response = $this->startLogin($request, $user, $badges, false);
        if ($response->isSuccessful()) {
            RateLimiter::clear($acctKey);
            RateLimiter::clear($account);
        }

        return $response;
    }

    public function twoFactor(AuthRequest $request, StationBadgeAccess $badges): JsonResponse
    {
        abort_if($request->user(), 409);
        $pending = $request->session()->get(self::CHALLENGE);
        abort_unless($pending && $pending['expires'] > now()->timestamp, 401);
        $data = $request->validated();
        $key = '2fa-challenge:'.$pending['user_id'];
        if (RateLimiter::tooManyAttempts($key, 5)) {
            abort(429, '', ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        return DB::transaction(function () use ($pending, $data, $request, $badges) {
            $user = User::whereKey($pending['user_id'])->lockForUpdate()->first();
            abort_unless($user?->canLoginWorkbench() && ($user->two_factor_enabled || $user->two_factor_confirmed_at !== null)
                && $user->two_factor_secret
                && hash_equals($pending['password_hash'], hash('sha256', $user->password)), 401);

            if (isset($data['code'])) {
                abort_unless((new Google2FA)->verifyKey(Crypt::decryptString($user->two_factor_secret), $data['code'], 1), 401);

                return $this->completeLogin($request, $user, $badges, $pending['remember']);
            }

            $codes = $user->two_factor_recovery_codes
                ? json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true, flags: JSON_THROW_ON_ERROR)
                : [];
            foreach ($codes as $index => $hash) {
                if (Hash::check($data['recovery_code'], $hash)) {
                    unset($codes[$index]);
                    $user->update(['two_factor_recovery_codes' => Crypt::encryptString(json_encode(array_values($codes), JSON_THROW_ON_ERROR))]);

                    return $this->completeLogin($request, $user, $badges, $pending['remember']);
                }
            }
            abort(401);
        });
    }

    public function changePassword(AuthRequest $request, AuthService $auth, StationBadgeAccess $badges): JsonResponse
    {
        $data = $request->validated();
        $actor = $request->user();
        if ($actor->isAdUser()) {
            return $this->fail('', AuthService::AD_PASSWORD_MESSAGE, errors: ['current_password' => [AuthService::AD_PASSWORD_MESSAGE]]);
        }
        DB::transaction(function () use ($data, $actor, $auth) {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $auth->changePassword($user, $data['current_password'], $data['new_password']);
            $actor->setRawAttributes($user->getAttributes(), true);
        }, 3);

        $request->session()->regenerate(true);

        return $this->ok([...$this->session($request, $actor, $badges),
            'resume_path' => app(MesLoginDestination::class)->resolve($request, $actor),
            'csrf_token' => $request->session()->token()]);
    }

    public function logout(AuthRequest $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->ok(null, meta: ['csrf_token' => $request->session()->token()])
            ->header('X-CSRF-TOKEN', $request->session()->token());
    }

    private function requireGuest(Request $request): void
    {
        abort_if($request->user(), 409);
        $request->session()->forget(self::CHALLENGE);
    }

    private function credentialLimit(array $limits): ?JsonResponse
    {
        $retryAfter = 0;
        foreach ($limits as $key => $limit) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                $retryAfter = max(1, $retryAfter, RateLimiter::availableIn($key));
            }
        }
        if ($retryAfter === 0) {
            return null;
        }

        return response()->json([
            'ok' => false, 'code' => 'RATE_LIMITED', 'message' => __('Too many attempts. Try again later.'),
            'retry_after' => $retryAfter,
        ], 429, ['Retry-After' => $retryAfter]);
    }

    private function rememberIntended(AuthRequest $request): void
    {
        // A legacy auth redirect has already recorded the original URL.
        if (! $request->session()->has('url.intended') && $request->validated('intended') !== null) {
            $request->session()->put('url.intended', $request->validated('intended'));
        }
    }

    private function startLogin(AuthRequest $request, User $verified, StationBadgeAccess $badges, bool $remember): JsonResponse
    {
        return DB::transaction(function () use ($request, $verified, $badges, $remember) {
            $user = User::whereKey($verified->id)->lockForUpdate()->first();
            if (! app(CredentialAuthenticator::class)->stillValid($verified, $user)
                || ($request->has('pin') && ($verified->pin !== $user->pin || ! LoginPin::enabled()))) {
                return $this->fail('UNAUTHENTICATED', '账号或凭据已失效，请重新登录。', 401);
            }

            $this->rememberIntended($request);

            return $this->challengeOrLogin($request, $user, $badges, $remember);
        });
    }

    private function challengeOrLogin(Request $request, User $user, StationBadgeAccess $badges, bool $remember): JsonResponse
    {
        if (! ($user->two_factor_enabled || $user->two_factor_confirmed_at !== null)) {
            return $this->completeLogin($request, $user, $badges, $remember);
        }

        $request->session()->regenerate(true);
        $request->session()->put(self::CHALLENGE, [
            'user_id' => $user->id, 'remember' => $remember,
            'password_hash' => hash('sha256', $user->password), 'expires' => now()->addMinutes(5)->timestamp,
        ]);

        return $this->ok([
            'state' => 'two_factor_required', 'session' => null, 'requires_2fa' => true,
            'csrf_token' => $request->session()->token(),
        ]);
    }

    private function completeLogin(Request $request, User $user, StationBadgeAccess $badges, bool $remember): JsonResponse
    {
        $request->session()->forget(self::CHALLENGE);
        TwoFactorChallengeController::clear($request);
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate(true);
        $user->update(['last_login_at' => now()]);
        $session = $this->session($request, $user, $badges);
        if (! $user->force_password_change) {
            $session['resume_path'] = app(MesLoginDestination::class)->resolve($request, $user);
        }

        return $this->ok([
            'state' => $user->force_password_change ? 'password_change_required' : 'authenticated',
            'session' => $session, 'user' => $session['user'], 'requires_password_change' => $user->force_password_change,
            'csrf_token' => $request->session()->token(),
        ]);
    }

    private function session(Request $request, User $user, StationBadgeAccess $badges): array
    {
        $afterSales = $user->hasRole(ShippedUnitTrace::ROLE);
        $home = match (true) {
            $afterSales => '/mes/trace?view=after-sales',
            $user->isWorkstationAccount() => '/mes/terminal',
            $user->hasRole('Admin') => '/mes',
            EngineeringWorkspace::homeRoute($user) !== null => '/mes/engineering/products',
            $user->checkPermissionTo(InspectionPermissions::RECEIVE) => '/mes/warehouse/receiving',
            Execution::can($user, Execution::SHIP) => '/mes/shipping',
            $user->hasRole('Supervisor'), Execution::can($user, Execution::SUPERVISE) => '/mes/wallboard',
            WorkOrderPlanService::canPlan($user) => '/mes/planning',
            Execution::can($user, Execution::QUALITY), Execution::can($user, Execution::FINAL),
            $user->checkPermissionTo(InspectionPermissions::PERFORM), $user->checkPermissionTo(InspectionPermissions::DISPOSITION) => '/mes/quality',
            Execution::can($user, Execution::ENGINEER) => '/mes/engineering/products',
            Execution::can($user, Execution::MATERIAL_SIGN) && ! Execution::can($user, Execution::OPERATE) => '/mes/warehouse/issues',
            $user->hasAnyRole(['Operator', 'Tester']) && $user->can('view work orders') => '/mes/orders',
            $user->can('manage system settings') => '/mes',
            $user->hasAnyPermission(['tab:production', 'tab:product_engineering']) => '/mes/engineering/products',
            $user->can('tab:materials') => '/mes/engineering/materials',
            $user->hasAnyPermission(Execution::ROUTE_EDIT_GRANTS) => '/mes/engineering/routes',
            $user->can('tab:structure') => '/mes/engineering/lines',
            $user->hasAnyPermission(['tab:warehouse', 'warehouse.issue']) => '/mes/warehouse/issues',
            $user->hasRole('Warehouse Manager'), $user->can('warehouse.inventory') => '/mes/warehouse/inventory',
            $user->can(InspectionPermissions::CLOSE_RECEIVING) => '/mes/warehouse/receiving',
            $user->hasAnyPermission(['tab:connectivity', 'tab:machine_counters']) => '/mes/connectivity',
            $user->can('edit work orders') => '/mes/planning',
            $user->hasAnyPermission(['view work orders', 'approve work order changes']) => '/mes/orders',
            Execution::can($user, Execution::OPERATE) => '/mes/preassembly',
            Execution::can($user, Execution::DEVICE) => '/mes/terminal',
            $user->can(ShippedUnitTrace::PERMISSION) => '/mes/trace?view=after-sales',
            default => '/mes/settings',
        };
        $terminal = $badges->binding($request->cookie(StationBadgeAccess::COOKIE))->where('tenant_id', $user->tenant_id)->first();
        $binding = $terminal ? $badges->station($terminal)?->only('id', 'code', 'name', 'line_id') : null;
        $data = [
            ...$user->only('id', 'name', 'username', 'email', 'tenant_id', 'account_type'),
            'auth_source' => $user->auth_source ?? 'local',
            'employee_no' => $user->employee_no,
            'tenant_name' => $user->tenant?->name,
            'roles' => $user->getRoleNames()->sort()->values()->all(),
            'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values()->all(),
            'assigned_lines' => $user->lines()->withoutGlobalScope(TenantScope::class)->where('lines.tenant_id', $user->tenant_id)
                ->orderBy('lines.id')->get(['lines.id', 'lines.code', 'lines.name']),
            'is_after_sales' => $afterSales,
            'requires_password_change' => (bool) $user->force_password_change,
            'force_password_change' => (bool) $user->force_password_change,
            'two_factor_enabled' => $user->two_factor_enabled || $user->two_factor_confirmed_at !== null,
            'realtime_enabled' => in_array(config('broadcasting.default'), ['reverb', 'pusher'], true),
            'default_home' => $home,
            'default_path' => $home,
            'default_ui' => config('execution.default_ui'),
            'locale' => app()->getLocale(),
            'station_binding' => $binding,
            'badge_assigned' => DB::table('station_badges')->where('tenant_id', $user->tenant_id)
                ->where('user_id', $user->id)->whereNotNull('fingerprint')->exists(),
        ];

        return [...$data, 'user' => $data];
    }
}
