<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Execution\EngineeringWorkspace;
use App\Services\Execution\OperatorHandoff;
use App\Services\Production\OperatorWorkspace;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TwoFactorChallengeController extends Controller
{
    public static function begin(Request $request, User $user, bool $remember): void
    {
        $request->session()->regenerate();
        $request->session()->put([
            '2fa_user_id' => $user->id,
            '2fa_remember' => $remember,
            '2fa_password_hash' => hash('sha256', $user->password),
            '2fa_expires_at' => now()->addMinutes(10)->timestamp,
        ]);
    }

    public static function clear(Request $request): void
    {
        $request->session()->forget(['2fa_user_id', '2fa_remember', '2fa_password_hash', '2fa_expires_at']);
    }

    private function validChallenge(Request $request, ?User $user): bool
    {
        return ! $request->user() && $user?->canLoginWorkbench()
            && ($user->two_factor_enabled || $user->two_factor_confirmed_at !== null)
            && $request->session()->get('2fa_expires_at', 0) > now()->timestamp
            && hash_equals(hash('sha256', $user->password), (string) $request->session()->get('2fa_password_hash'));
    }

    public function show(Request $request)
    {
        if (! $this->validChallenge($request, User::find($request->session()->get('2fa_user_id')))) {
            self::clear($request);

            return redirect()->route('login');
        }

        return Inertia::render('auth/TwoFactorChallenge');
    }

    public function verify(Request $request)
    {
        $request->validate([
            'code' => 'nullable|string|digits:6',
            'recovery_code' => 'nullable|string|max:128',
        ]);

        $userId = $request->session()->get('2fa_user_id');
        $remember = $request->session()->get('2fa_remember', false);

        if (! $userId) {
            return redirect()->route('login');
        }

        // Rate limit: 5 attempts per minute
        $key = '2fa-challenge:'.$userId;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                'code' => __('Too many attempts. Please wait :seconds seconds.', ['seconds' => $seconds]),
            ]);
        }

        RateLimiter::hit($key, 60);
        $verified = DB::transaction(function () use ($request, $userId, $remember) {
            $user = User::whereKey($userId)->lockForUpdate()->first();
            if (! $this->validChallenge($request, $user)) {
                return null;
            }

            if ($request->filled('code')) {
                return $user->two_factor_secret && (new Google2FA)->verifyKey(
                    Crypt::decryptString($user->two_factor_secret), $request->input('code'), 1
                ) ? $this->completeLogin($request, $user, $remember) : false;
            }

            if ($request->filled('recovery_code') && $user->two_factor_recovery_codes) {
                $codes = json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true, flags: JSON_THROW_ON_ERROR);
                foreach ($codes as $index => $hash) {
                    if (Hash::check($request->input('recovery_code'), $hash)) {
                        unset($codes[$index]);
                        $user->update([
                            'two_factor_recovery_codes' => Crypt::encryptString(json_encode(array_values($codes), JSON_THROW_ON_ERROR)),
                        ]);

                        return $this->completeLogin($request, $user, $remember);
                    }
                }
            }

            return false;
        });

        if ($verified === null) {
            self::clear($request);

            return redirect()->route('login');
        }
        if (! $verified) {
            return back()->withErrors($request->filled('recovery_code')
                ? ['recovery_code' => '恢复码无效。']
                : ['code' => '请输入有效的动态验证码或恢复码。']);
        }

        RateLimiter::clear($key);

        return $verified;
    }

    /**
     * Complete login after 2FA verification.
     */
    protected function completeLogin(Request $request, User $user, bool $remember)
    {
        self::clear($request);

        Auth::login($user, $remember);
        $request->session()->regenerate();
        $user->update(['last_login_at' => now()]);

        if ($user->force_password_change) {
            return redirect()->route('change-password')
                ->with('error', __('You must change your password before continuing.'));
        }

        if ($user->hasRole(ShippedUnitTrace::ROLE)) {
            $intended = $request->session()->pull('url.intended');

            return redirect()->to($this->afterSalesDestination($request, $intended) ?? route('after-sales.index'));
        }

        if (app(OperatorHandoff::class)->pending($request) && $user->hasAnyRole(['Operator', 'Supervisor', 'Admin'])) {
            return redirect()->route('operator.handoff.resume');
        }

        // Redirect based on role (same logic as AuthController), back to the
        // page that asked for the login when there was one.
        if ($user->hasRole('Admin')) {
            if (OnboardingController::shouldShowWizard()) {
                return redirect()->route('onboarding.index');
            }

            return redirect()->intended(route('admin.dashboard'));
        }

        if ($engineeringHome = EngineeringWorkspace::homeRoute($user)) {
            return redirect()->intended(route($engineeringHome));
        }

        if ($desk = app(OperatorWorkspace::class)->deskHomeUrl($request, $user)) {
            return redirect()->intended($desk);
        }

        if ($user->hasRole('Supervisor')) {
            return redirect()->intended(route('supervisor.dashboard'));
        }

        if ($user->account_type === 'workstation' && $user->workstation_id) {
            $lineId = $user->workstation?->line_id;
            if ($lineId) {
                return redirect()->intended(route('operator.queue', ['line' => $lineId]));
            }
        }

        return redirect()->intended(route('operator.select-line'));
    }

    private function afterSalesDestination(Request $request, mixed $intended): ?string
    {
        if (! is_string($intended) || preg_match('/[\x00-\x20\x7f\\\\]/', $intended)) {
            return null;
        }

        $parts = parse_url($intended);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = $request->getScheme();
        if (isset($parts['scheme']) || isset($parts['host'])) {
            if (strtolower($parts['scheme'] ?? '') !== $scheme
                || strcasecmp($parts['host'] ?? '', $request->getHost()) !== 0
                || ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)) !== (int) $request->getPort()) {
                return null;
            }
        }

        $path = $parts['path'] ?? '';
        $decoded = rawurldecode($path);
        if (! str_starts_with($path, '/') || str_starts_with($decoded, '//')
            || preg_match('~[\x00-\x20\x7f\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $decoded)) {
            return null;
        }

        $destination = $request->getSchemeAndHttpHost().$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
        try {
            $route = Route::getRoutes()->match(Request::create($destination, 'GET'));
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return null;
        }

        return $route->named('after-sales.*') ? $destination : null;
    }
}
