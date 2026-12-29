<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\TwoFactorSettingsRequest;
use App\Models\User;
use App\Services\Auth\CredentialAuthenticator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorSettingsController extends Controller
{
    use RespondsWithMesJson;

    private const SECRET = 'mes_2fa_setup_secret';

    private const OWNER = 'mes_2fa_setup_user';

    public function status(TwoFactorSettingsRequest $request): JsonResponse
    {
        $user = $request->user();
        $codes = $user->two_factor_enabled && $user->two_factor_recovery_codes
            ? json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true, flags: JSON_THROW_ON_ERROR)
            : [];

        return $this->ok([
            'enabled' => (bool) $user->two_factor_enabled,
            'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
            'recovery_codes_remaining' => count($codes),
            'pending_setup' => ! $user->two_factor_enabled && $this->pendingSecret($request) !== null,
        ]);
    }

    public function setup(TwoFactorSettingsRequest $request): JsonResponse
    {
        $user = $request->user();
        if ($user->two_factor_enabled) {
            return $this->fail('', '当前账号已启用双因素认证。');
        }

        $google2fa = new Google2FA;
        $secret = $this->pendingSecret($request) ?? $google2fa->generateSecretKey();
        $request->session()->put([self::SECRET => $secret, self::OWNER => $user->id]);

        return $this->ok([
            'secret' => $secret,
            'otpauth_url' => $google2fa->getQRCodeUrl(config('app.name', 'AxisOne Skip'), $user->username, $secret),
        ]);
    }

    public function confirm(TwoFactorSettingsRequest $request): JsonResponse
    {
        $secret = $this->pendingSecret($request);
        if (! $secret) {
            return $this->fail('', '配置会话已过期，请重新生成绑定二维码。');
        }
        if (! (new Google2FA)->verifyKey($secret, $request->validated('code'), 1)) {
            $message = '动态验证码无效，请核对设备时间后重试。';

            return $this->fail('', $message, errors: ['code' => [$message]]);
        }

        $result = DB::transaction(function () use ($request, $secret) {
            $user = $this->lockedUser($request);
            if ($user->two_factor_enabled) {
                return $this->fail('', '当前账号已启用双因素认证。');
            }

            $codes = $this->replaceCodes($user);
            $user->update([
                'two_factor_secret' => Crypt::encryptString($secret),
                'two_factor_enabled' => true,
                'two_factor_confirmed_at' => now(),
            ]);
            $request->user()->setRawAttributes($user->getAttributes(), true);

            return $this->ok([
                'enabled' => true,
                'confirmed_at' => $user->two_factor_confirmed_at->toIso8601String(),
                'recovery_codes' => $codes,
            ]);
        }, 3);

        $request->session()->forget([self::SECRET, self::OWNER]);

        return $result;
    }

    public function regenerateRecoveryCodes(TwoFactorSettingsRequest $request): JsonResponse
    {
        return $this->changeEnabledAccount($request, function (User $user) {
            $codes = $this->replaceCodes($user);
            $user->save();

            return ['recovery_codes' => $codes, 'recovery_codes_remaining' => count($codes)];
        });
    }

    public function disable(TwoFactorSettingsRequest $request): JsonResponse
    {
        $result = $this->changeEnabledAccount($request, function (User $user) {
            $user->update([
                'two_factor_secret' => null,
                'two_factor_enabled' => false,
                'two_factor_confirmed_at' => null,
                'two_factor_recovery_codes' => null,
            ]);

            return ['enabled' => false, 'confirmed_at' => null, 'recovery_codes_remaining' => 0];
        });
        if ($result->isSuccessful()) {
            $request->session()->forget([self::SECRET, self::OWNER]);
        }

        return $result;
    }

    private function pendingSecret(TwoFactorSettingsRequest $request): ?string
    {
        return $request->session()->get(self::OWNER) === $request->user()->id
            ? $request->session()->get(self::SECRET) : null;
    }

    private function lockedUser(TwoFactorSettingsRequest $request): User
    {
        $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
        abort_if($user->isWorkstationAccount(), 403);

        return $user;
    }

    private function changeEnabledAccount(TwoFactorSettingsRequest $request, callable $change): JsonResponse
    {
        $credentials = app(CredentialAuthenticator::class);
        if (! $credentials->verifyPassword($request->user(), $request->validated('current_password'))) {
            return $this->fail('', '当前密码错误。', errors: ['current_password' => ['当前密码错误。']]);
        }

        return DB::transaction(function () use ($request, $change, $credentials) {
            $user = $this->lockedUser($request);
            if (! $credentials->stillValid($request->user(), $user)) {
                return $this->fail('', '当前密码错误。', errors: ['current_password' => ['当前密码错误。']]);
            }
            if (! $user->two_factor_enabled) {
                return $this->fail('', '当前账号尚未启用双因素认证。');
            }

            $data = $change($user);
            $request->user()->setRawAttributes($user->getAttributes(), true);

            return $this->ok($data);
        }, 3);
    }

    /** 与登录校验共用加密格式。调用方在同一事务中保存账号。 */
    private function replaceCodes(User $user): array
    {
        $codes = array_map(fn () => Str::random(10), range(1, 8));
        $hashes = array_map(fn ($code) => Hash::make($code), $codes);
        $user->two_factor_recovery_codes = Crypt::encryptString(json_encode($hashes, JSON_THROW_ON_ERROR));

        return $codes;
    }
}
