<?php

namespace App\Http\Controllers\Web;

use App\Extension\HookRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\PinLoginRequest;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Execution\EngineeringWorkspace;
use App\Services\Execution\OperatorHandoff;
use App\Services\Production\OperatorScreens;
use App\Services\Production\OperatorWorkspace;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);
        $remember = ! app(OperatorHandoff::class)->pending($request) && $request->filled('remember');

        TwoFactorChallengeController::clear($request);

        // Attempt authentication
        if (! Auth::attemptWhen([
            'username' => $request->input('username'),
            'password' => $request->input('password'),
        ], fn (User $user) => $user->canLoginWorkbench(), $remember)) {
            Auth::logout();
            throw ValidationException::withMessages([
                'username' => [__('The provided credentials are incorrect.')],
            ]);
        }

        $user = auth()->user();

        // If 2FA is enabled, log back out and hand off to the challenge page
        // (the React auth/TwoFactorChallenge flow completes the login).
        if ($user->two_factor_enabled || $user->two_factor_confirmed_at !== null) {
            Auth::logout();
            TwoFactorChallengeController::begin($request, $user, $remember);

            return redirect()->route('two-factor.challenge');
        }

        // Regenerate session to prevent session fixation
        $request->session()->regenerate();

        // Update last login
        $user->update(['last_login_at' => now()]);

        // Check if user needs to change password
        if ($user->force_password_change) {
            return redirect()->route('change-password')
                ->with('error', __('You must change your password before continuing.'));
        }

        // Redirect to appropriate dashboard based on role
        return $this->redirectToDashboard();
    }

    /**
     * Handle PIN login request.
     */
    public function loginWithPin(PinLoginRequest $request)
    {
        TwoFactorChallengeController::clear($request);
        $pinEnabled = json_decode(
            DB::table('system_settings')->where('key', 'pin_login_enabled')->value('value') ?? 'false',
            true
        );

        if (! $pinEnabled) {
            throw ValidationException::withMessages([
                'pin' => [__('PIN login is not enabled.')],
            ]);
        }

        $user = User::where('username', $request->input('username'))->first();

        if ($user && ! $user->canLoginWorkbench()) {
            Auth::logout();
            throw ValidationException::withMessages(['username' => __('Invalid username or PIN.')]);
        }

        if (! $user || empty($user->pin) || ! Hash::check($request->input('pin'), $user->pin)) {
            throw ValidationException::withMessages([
                'username' => [__('Invalid username or PIN.')],
            ]);
        }

        // If 2FA is enabled, hand off to the challenge before establishing the
        // session (mirrors login()). PIN login has no "remember me".
        if ($user->two_factor_enabled || $user->two_factor_confirmed_at !== null) {
            TwoFactorChallengeController::begin($request, $user, false);

            return redirect()->route('two-factor.challenge');
        }

        Auth::login($user, false);

        $request->session()->regenerate();

        $user->update(['last_login_at' => now()]);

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

        // Operators always land on line selection — their primary screen. Any
        // admin tabs they've been granted are reached from there via the "Panel"
        // link (OperatorLayout), and the panel sidebar lists "Lines" first so
        // they can always get back.
        return route('operator.select-line');
    }
}
