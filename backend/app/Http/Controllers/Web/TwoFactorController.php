<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\CredentialAuthenticator;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Inertia;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorController extends Controller
{
    protected Google2FA $google2fa;

    public function __construct()
    {
        $this->google2fa = new Google2FA;
    }

    /**
     * Show 2FA setup page with QR code.
     */
    public function enable(Request $request)
    {
        $user = auth()->user();

        // Recovery codes are surfaced once, right after confirm()/regenerate()
        // redirect here (flashed to the session).
        $recoveryCodes = $request->session()->get('recoveryCodes');

        if ($user->two_factor_enabled) {
            return Inertia::render('settings/TwoFactor', [
                'enabled' => true,
                'recoveryCodes' => $recoveryCodes,
            ]);
        }

        // Generate secret (or reuse pending one from session)
        $secret = $this->pendingSecret($request);
        if (! $secret) {
            $secret = $this->google2fa->generateSecretKey();
            $request->session()->put('2fa_setup', [
                'user' => $user->id, 'secret' => $secret,
                'expires' => now()->addMinutes(10)->timestamp,
                'password_hash' => hash('sha256', $user->password),
            ]);
        }

        $qrCodeUrl = $this->google2fa->getQRCodeUrl(
            'OpenMES',
            $user->username,
            $secret
        );

        // Generate QR code image as data URI
        $result = Builder::create()
            ->writer(new PngWriter)
            ->data($qrCodeUrl)
            ->encoding(new Encoding('UTF-8'))
            ->size(250)
            ->margin(10)
            ->build();

        $qrCodeDataUri = $result->getDataUri();

        return Inertia::render('settings/TwoFactor', [
            'enabled' => false,
            'secret' => $secret,
            'qrCodeDataUri' => $qrCodeDataUri,
        ]);
    }

    /**
     * Confirm 2FA setup — validate first code.
     */
    public function confirm(Request $request)
    {
        $request->validate([
            'code' => 'required|string|digits:6',
        ]);

        $secret = $this->pendingSecret($request);
        if (! $secret) {
            return back()->withErrors(['code' => __('Setup session expired. Please start again.')]);
        }

        $valid = $this->google2fa->verifyKey($secret, $request->input('code'), 1);

        if (! $valid) {
            return back()->withErrors(['code' => __('Invalid code. Please try again.')]);
        }

        // Generate 8 recovery codes
        $recoveryCodes = collect(range(1, 8))->map(fn () => Str::random(10))->values();
        $hashedCodes = $recoveryCodes->map(fn ($c) => Hash::make($c))->toArray();

        DB::transaction(function () use ($request, $secret, $hashedCodes) {
            $user = $this->lockedUser($request);
            abort_if($user->two_factor_enabled, 409, '此账号已启用双重验证。');
            $user->update([
                'two_factor_secret' => Crypt::encryptString($secret),
                'two_factor_enabled' => true,
                'two_factor_confirmed_at' => now(),
                'two_factor_recovery_codes' => Crypt::encryptString(json_encode($hashedCodes)),
            ]);
        }, 3);

        $request->session()->forget('2fa_setup');

        // Show the recovery codes once on the 2FA page (flashed → read by enable()).
        return redirect()->route('settings.two-factor.enable')
            ->with('recoveryCodes', $recoveryCodes->all())
            ->with('success', __('Two-factor authentication enabled.'));
    }

    /**
     * Disable 2FA (requires current password).
     */
    public function disable(Request $request)
    {
        $request->validate([
            'password' => 'required|string',
        ]);

        $credentials = app(CredentialAuthenticator::class);
        if (! $credentials->verifyPassword($request->user(), $request->input('password'))) {
            return back()->withErrors(['password' => __('Incorrect password.')]);
        }

        return DB::transaction(function () use ($request, $credentials) {
            $user = $this->lockedUser($request);
            if (! $credentials->stillValid($request->user(), $user)) {
                return back()->withErrors(['password' => __('Incorrect password.')]);
            }

            $user->update([
                'two_factor_secret' => null,
                'two_factor_enabled' => false,
                'two_factor_confirmed_at' => null,
                'two_factor_recovery_codes' => null,
            ]);
            $request->session()->forget('2fa_setup');

            return redirect()->route('settings.index')
                ->with('success', __('Two-factor authentication has been disabled.'));
        }, 3);
    }

    /**
     * Regenerate recovery codes.
     */
    public function regenerateRecoveryCodes(Request $request)
    {
        $request->validate([
            'password' => 'required|string',
        ]);

        $credentials = app(CredentialAuthenticator::class);
        if (! $credentials->verifyPassword($request->user(), $request->input('password'))) {
            return back()->withErrors(['password' => __('Incorrect password.')]);
        }

        return DB::transaction(function () use ($request, $credentials) {
            $user = $this->lockedUser($request);
            if (! $credentials->stillValid($request->user(), $user)) {
                return back()->withErrors(['password' => __('Incorrect password.')]);
            }

            if (! $user->two_factor_enabled) {
                return back()->with('error', __('2FA is not enabled.'));
            }

            $recoveryCodes = collect(range(1, 8))->map(fn () => Str::random(10))->values();
            $hashedCodes = $recoveryCodes->map(fn ($c) => Hash::make($c))->toArray();

            $user->update([
                'two_factor_recovery_codes' => Crypt::encryptString(json_encode($hashedCodes)),
            ]);

            return redirect()->route('settings.two-factor.enable')
                ->with('recoveryCodes', $recoveryCodes->all())
                ->with('success', __('Recovery codes regenerated.'));
        }, 3);
    }

    private function pendingSecret(Request $request): ?string
    {
        $setup = $request->session()->get('2fa_setup');
        $user = $request->user();

        return $setup && $setup['user'] === $user->id && $setup['expires'] > now()->timestamp
            && hash_equals($setup['password_hash'], hash('sha256', $user->password)) ? $setup['secret'] : null;
    }

    private function lockedUser(Request $request): User
    {
        $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
        abort_unless(hash_equals($user->password, $request->user()->password), 403, '密码已更改，请重新登录。');

        return $user;
    }
}
