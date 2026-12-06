<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\AuthRequest;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\Auth\AuthService;
use App\Services\Execution\EngineeringWorkspace;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\InspectionPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

class AuthController extends Controller
{
    use RespondsWithMesJson;

    private const CHALLENGE = 'mes_auth_challenge';

    private const PASSWORD_PROOF = 'mes_password_proof';

    public function csrf(Request $request): JsonResponse
    {
        return $this->ok(['csrf_token' => $request->session()->token(), 'pin_enabled' => $this->pinEnabled()]);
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
        $user = User::where('username', $data['username'])->first()
            ?? User::where('email', $data['username'])->first();
        abort_unless($user && Hash::check($data['password'], $user->password), 401);
        if (Hash::needsRehash($user->password)) {
            $user->update(['password' => Hash::make($data['password'])]);
        }

        return $this->startLogin($request, $user, $badges, (bool) ($data['remember'] ?? false), true);
    }

    public function pin(AuthRequest $request, StationBadgeAccess $badges): JsonResponse
    {
        $this->requireGuest($request);
        abort_unless($this->pinEnabled(), 403);
        $data = $request->validated();
        $user = User::where('username', $data['username'])->first();
        abort_unless($user?->pin && Hash::check($data['pin'], $user->pin), 401);

        return $this->startLogin($request, $user, $badges, false, false);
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

        $user = DB::transaction(function () use ($pending, $data) {
            $user = User::whereKey($pending['user_id'])->lockForUpdate()->first();
            abort_unless($user?->two_factor_enabled && $user->two_factor_secret
                && hash_equals($pending['password_hash'], hash('sha256', $user->password)), 401);

            if (isset($data['code'])) {
                abort_unless((new Google2FA)->verifyKey(Crypt::decryptString($user->two_factor_secret), $data['code'], 1), 401);

                return $user;
            }

            $codes = $user->two_factor_recovery_codes
                ? json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true, flags: JSON_THROW_ON_ERROR)
                : [];
            foreach ($codes as $index => $hash) {
                if (Hash::check($data['recovery_code'], $hash)) {
                    unset($codes[$index]);
                    $user->update(['two_factor_recovery_codes' => Crypt::encryptString(json_encode(array_values($codes), JSON_THROW_ON_ERROR))]);

                    return $user;
                }
            }
            abort(401);
        }, 3);

        return $this->completeLogin($request, $user, $badges, $pending['remember'], $pending['password_verified']);
    }

    public function changePassword(AuthRequest $request, AuthService $auth, StationBadgeAccess $badges): JsonResponse
    {
        $data = $request->validated();
        $actor = $request->user();
        DB::transaction(function () use ($request, $data, $actor, $auth) {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            if (isset($data['current_password'])) {
                $auth->changePassword($user, $data['current_password'], $data['new_password']);
            } else {
                $proof = $request->session()->get(self::PASSWORD_PROOF);
                if (! $user->force_password_change || ! $proof || $proof['expires'] <= now()->timestamp
                    || ! hash_equals($proof['hash'], hash('sha256', $user->password))) {
                    throw ValidationException::withMessages(['current_password' => 'Enter your current password.']);
                }
                $user->update(['password' => Hash::make($data['new_password']), 'force_password_change' => false]);
                $user->tokens()->delete();
            }
            $actor->setRawAttributes($user->getAttributes(), true);
        }, 3);

        $request->session()->forget(self::PASSWORD_PROOF);
        $request->session()->regenerate(true);

        return $this->ok([...$this->session($request, $actor, $badges), 'csrf_token' => $request->session()->token()]);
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

    private function pinEnabled(): bool
    {
        return json_decode(DB::table('system_settings')->where('key', 'pin_login_enabled')->value('value') ?? 'false', true) === true;
    }

    private function startLogin(Request $request, User $user, StationBadgeAccess $badges, bool $remember, bool $passwordVerified): JsonResponse
    {
        if (! $user->two_factor_enabled) {
            return $this->completeLogin($request, $user, $badges, $remember, $passwordVerified);
        }

        $request->session()->regenerate(true);
        $request->session()->put(self::CHALLENGE, [
            'user_id' => $user->id, 'remember' => $remember, 'password_verified' => $passwordVerified,
            'password_hash' => hash('sha256', $user->password), 'expires' => now()->addMinutes(5)->timestamp,
        ]);

        return $this->ok([
            'state' => 'two_factor_required', 'session' => null, 'requires_2fa' => true,
            'csrf_token' => $request->session()->token(),
        ]);
    }

    private function completeLogin(Request $request, User $user, StationBadgeAccess $badges, bool $remember, bool $passwordVerified): JsonResponse
    {
        $request->session()->forget([self::CHALLENGE, self::PASSWORD_PROOF, '2fa_user_id', '2fa_remember']);
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate(true);
        $user->update(['last_login_at' => now()]);
        if ($user->force_password_change && $passwordVerified) {
            $request->session()->put(self::PASSWORD_PROOF, [
                'hash' => hash('sha256', $user->password), 'expires' => now()->addMinutes(5)->timestamp,
            ]);
        }
        $session = $this->session($request, $user, $badges);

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
            $user->hasRole('Admin') => '/mes',
            EngineeringWorkspace::homeRoute($user) !== null => '/mes/engineering/products',
            $user->checkPermissionTo(InspectionPermissions::RECEIVE) => '/mes/warehouse/receiving',
            Execution::can($user, Execution::SHIP) => '/mes/shipping',
            $user->hasRole('Supervisor'), Execution::can($user, Execution::SUPERVISE) => '/mes/wallboard',
            WorkOrderPlanService::canPlan($user) => '/mes/planning',
            Execution::can($user, Execution::QUALITY), Execution::can($user, Execution::FINAL),
            $user->checkPermissionTo(InspectionPermissions::PERFORM), $user->checkPermissionTo(InspectionPermissions::DISPOSITION) => '/mes/quality',
            Execution::can($user, Execution::ENGINEER) => '/mes/engineering/products',
            $user->isWorkstationAccount(), $user->hasRole('Operator') => '/mes/terminal',
            default => '/mes',
        };
        $terminal = $badges->binding($request->cookie(StationBadgeAccess::COOKIE))->where('tenant_id', $user->tenant_id)->first();
        $binding = $terminal ? $badges->station($terminal)?->only('id', 'code', 'name', 'line_id') : null;
        $data = [
            ...$user->only('id', 'name', 'username', 'email', 'tenant_id'),
            'tenant_name' => $user->tenant?->name,
            'roles' => $user->getRoleNames()->sort()->values()->all(),
            'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values()->all(),
            'assigned_lines' => $user->lines()->withoutGlobalScope(TenantScope::class)->where('lines.tenant_id', $user->tenant_id)
                ->orderBy('lines.id')->get(['lines.id', 'lines.code', 'lines.name']),
            'is_after_sales' => $afterSales,
            'requires_password_change' => (bool) $user->force_password_change,
            'force_password_change' => (bool) $user->force_password_change,
            'two_factor_enabled' => (bool) $user->two_factor_enabled,
            'default_home' => $home,
            'default_path' => $home,
            'default_ui' => config('execution.default_ui'),
            'locale' => app()->getLocale(),
            'station_binding' => $binding,
        ];

        return [...$data, 'user' => $data];
    }
}
