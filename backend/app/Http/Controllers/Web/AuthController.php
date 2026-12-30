<?php

namespace App\Http\Controllers\Web;

use App\Extension\HookRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\PinLoginRequest;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\CredentialAuthenticator;
use App\Services\Execution\EngineeringWorkspace;
use App\Services\Execution\OperatorHandoff;
use App\Services\Production\OperatorScreens;
use App\Services\Production\OperatorWorkspace;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\LoginPin;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AuthController extends Controller
{
    public function __construct(
        protected AuthService $authService
    ) {}

    /**
     * Show the login form.
     */
    public function showLoginForm()
    {
        $pinEnabled = json_decode(
            DB::table('system_settings')->where('key', 'pin_login_enabled')->value('value') ?? 'false',
            true
        ) === true;

        $regEnabled = json_decode(
            DB::table('system_settings')->where('key', 'allow_registration')->value('value') ?? 'false',
            true
        ) === true;

        return Inertia::render('auth/Login', [
            'pinEnabled' => $pinEnabled,
            'regEnabled' => $regEnabled,
            'sharedStationLogin' => app(OperatorHandoff::class)->pending(request()),
            // What a module adds around the form: above it and below it. No
            // context, because nobody is signed in yet. `{}` when none.
            'hooks' => app(HookRegistry::class)->renderMany([
                'display.auth.login.before',
                'display.auth.login.after',
            ]),
        ]);
    }

    /**
     * Handle login request.
     */
    public function login(Request $request)
    {
        TwoFactorChallengeController::clear($request);
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);
        $remember = ! app(OperatorHandoff::class)->pending($request) && $request->filled('remember');

        $keys = $this->loginKeys($request, 'password', 10);
        $user = app(CredentialAuthenticator::class)->authenticate($request->input('username'), $request->input('password'));
        if (! $user) {
            $this->recordFailure($keys);
            event(new Failed('web', null, ['username' => (string) $request->input('username')]));
            throw ValidationException::withMessages([
                'username' => [__('The provided credentials are incorrect.')],
            ]);
        }

        return $this->startLogin($request, $user, $remember, $keys);
    }

    /**
     * Handle PIN login request.
     */
    public function loginWithPin(PinLoginRequest $request)
    {
        TwoFactorChallengeController::clear($request);
        $keys = $this->loginKeys($request, 'pin', 5);
        if (! LoginPin::enabled()) {
            throw ValidationException::withMessages(['pin' => [__('PIN login is not enabled.')]]);
        }

        $user = User::where('username', $request->input('username'))->first();
        if (! $user?->canLoginWorkbench() || ! $user->pin || ! Hash::check($request->input('pin'), $user->pin)) {
            $this->recordFailure($keys);
            throw ValidationException::withMessages(['username' => [__('Invalid username or PIN.')]]);
        }

        return $this->startLogin($request, $user, false, $keys);
    }

    private function loginKeys(Request $request, string $method, int $limit): array
    {
        $account = sha1(mb_strtolower(trim($request->input('username'))));
        $limits = [
            "mes-{$method}:".$request->ip().':'.$account => $limit,
            "mes-{$method}-acct:".$account => $limit * 3,
        ];
        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                abort(429, '尝试次数过多，请稍后重试。', ['Retry-After' => max(1, RateLimiter::availableIn($key))]);
            }
        }

        return array_keys($limits);
    }

    private function recordFailure(array $keys): void
    {
        foreach ($keys as $key) {
            RateLimiter::hit($key, 60);
        }
    }

    private function startLogin(Request $request, User $verified, bool $remember, array $keys)
    {
        $user = DB::transaction(function () use ($request, $verified, $remember) {
            $user = User::whereKey($verified->id)->lockForUpdate()->first();
            if (! app(CredentialAuthenticator::class)->stillValid($verified, $user)
                || ($request instanceof PinLoginRequest && ($verified->pin !== $user->pin || ! LoginPin::enabled()))) {
                throw ValidationException::withMessages(['username' => ['账号或凭据已失效，请重新登录。']]);
            }

            if ($user->two_factor_enabled || $user->two_factor_confirmed_at !== null) {
                TwoFactorChallengeController::begin($request, $user, $remember);

                return null;
            }

            Auth::login($user, $remember);
            $request->session()->regenerate();
            $user->update(['last_login_at' => now()]);

            return $user;
        });

        foreach ($keys as $key) {
            RateLimiter::clear($key);
        }
        if (! $user) {
            return redirect()->route('two-factor.challenge');
        }

        if ($user->force_password_change) {
            return redirect()->route('change-password')
                ->with('error', __('You must change your password before continuing.'));
        }

        return $this->redirectToDashboard();
    }

    /**
     * Show the change password form (forced password change flow).
     */
    public function showChangePasswordForm()
    {
        return Inertia::render('auth/ChangePassword', [
            'forceChange' => (bool) auth()->user()?->force_password_change,
        ]);
    }

    /**
     * Handle password change request.
     */
    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|confirmed',
        ]);

        try {
            $this->authService->changePassword(
                auth()->user(),
                $request->input('current_password'),
                $request->input('new_password')
            );

            return redirect()->route(app(OperatorHandoff::class)->pending($request) ? 'operator.handoff.resume' : 'operator.select-line')
                ->with('success', __('Password changed successfully.'));
        } catch (ValidationException $e) {
            return back()
                ->withErrors($e->errors())
                ->withInput();
        }
    }

    /**
     * Handle logout request.
     */
    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('success', __('You have been logged out successfully.'));
    }

    /**
     * Send the user back to the page that sent them to the login form, or to
     * their role's dashboard when there was none.
     *
     * The auth middleware remembers the URL a guest asked for (url.intended);
     * without honouring it a shared link to a work order or a settings page
     * opened the dashboard after signing in. The onboarding wizard still
     * comes first for an admin, since nothing else works before it is done.
     */
    protected function redirectToDashboard()
    {
        $user = auth()->user();

        if ($user->hasRole('Admin') && OnboardingController::shouldShowWizard()) {
            return redirect()->route('onboarding.index');
        }

        if (app(OperatorHandoff::class)->pending(request()) && $user->hasAnyRole(['Operator', 'Supervisor', 'Admin'])) {
            return redirect()->route('operator.handoff.resume');
        }

        return redirect()->intended($this->dashboardUrl($user));
    }

    /**
     * The landing page for this user's role.
     */
    protected function dashboardUrl($user): string
    {
        if ($user->hasRole('Admin')) {
            return route('admin.dashboard');
        }

        if ($engineeringHome = EngineeringWorkspace::homeRoute($user)) {
            return route($engineeringHome);
        }

        if ($desk = app(OperatorWorkspace::class)->deskHomeUrl(request(), $user)) {
            return $desk;
        }

        if ($user->hasRole('Supervisor')) {
            return route('supervisor.dashboard');
        }

        if ($user->hasRole(ShippedUnitTrace::ROLE)) {
            return route('after-sales.index');
        }

        // Workstation accounts skip line selection and open on their bench's
        // first screen - a packing bench on packing, not on a queue it has no tab for.
        if ($user->account_type === 'workstation' && $user->workstation_id) {
            $workstation = $user->workstation;
            if ($workstation?->line_id) {
                session(['selected_line_id' => $workstation->line_id, 'selected_workstation_id' => $workstation->id]);
                $screens = app(OperatorScreens::class);
                $route = $screens->landingRoute($screens->for($user, $workstation), $workstation->line?->default_operator_view ?? 'queue');

                return route($route, ['line' => $workstation->line_id]);
            }
        }

        if ($user->hasRole('Operator')) {
            return route('operator.select-line');
        }

        // Accounts without a legacy web role (e.g., AD-synced users awaiting role assignment)
        // land cleanly in the MES workbench settings page instead of hitting 403 on operator routes.
        return '/mes/settings';
    }
}
