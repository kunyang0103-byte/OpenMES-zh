<?php

namespace App\Services\Execution;

use App\Models\StationTerminal;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class UnitQualitySignature
{
    private const LIFETIME_SECONDS = 120;

    private const ATTEMPTS = 5;

    private const LIMIT_SECONDS = 300;

    private const SECONDARY_VERIFICATION = 'verifiedSecondaryCredential';

    public const ACTIONS = ['fqc', 'clear-hold', QualityDispositionService::ACTION];

    public const PRIVATE_FIELDS = ['quality_credential', 'quality_challenge'];

    public function prepare(Request $request, User $actor, array $subject, array $payload): array
    {
        $expires = now()->addSeconds(self::LIFETIME_SECONDS);
        $context = $this->context($request, $actor, $subject, $payload);
        $this->assertSignerAvailable($actor);
        $methods = $this->inspectionMethods($actor);
        Execution::require($methods !== [], '尚未设置车间签名 PIN，且未开通工作台登录，请联系管理员。');

        return [
            'challenge' => Crypt::encryptString(Execution::json([
                'context' => $context,
                'id' => (string) Str::ulid(),
                'expires' => $expires->timestamp,
            ])),
            'expires_at' => $expires->toIso8601String(),
            'methods' => $methods,
        ];
    }

    /** Record a signature in the same transaction as the corresponding quality event. */
    public function record(Request $request, User $actor, array $subject, array $payload, bool $allowNew = true): ?string
    {
        $input = Validator::make($request->isJson() ? $request->json()->all() : $request->request->all(), [
            'quality_challenge' => 'required|string|max:4096',
            'quality_method' => 'required|in:pin,password',
            'quality_credential' => 'required|string|max:512',
        ], [
            'quality_challenge.required' => '请发起本人签字核验。',
            'quality_method.required' => '请选择个人 PIN 或密码。',
            'quality_credential.required' => '请输入个人 PIN 或密码。',
        ])->validate();

        $context = $this->context($request, $actor, $subject, $payload);
        try {
            $challenge = json_decode(Crypt::decryptString($input['quality_challenge']), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $challenge = null;
        }
        if (! is_array($challenge) || ($challenge['context'] ?? null) !== $context
            || ! isset($challenge['id'], $challenge['expires']) || $challenge['expires'] <= now()->timestamp) {
            throw ValidationException::withMessages(['quality_challenge' => '签字核验已过期或签字内容有变动，请重新发起。']);
        }
        $id = $challenge['id'];
        if (DB::table('execution_signatures')->where('id', $id)->exists()) {
            return null;
        }
        Execution::require($allowNew, '业务状态已变动，请重新核对。');

        $method = $input['quality_method'];
        $this->verifyCredential($actor, $method, $input['quality_credential']);

        DB::table('execution_signatures')->insert([
            'id' => $id,
            'user_id' => $actor->id,
            ...$subject,
            'method' => $method,
            'payload_digest' => $context['payload'],
            'verified_at' => now(),
        ]);

        return $id;
    }

    public function verifyBadge(User $actor, string $code): User
    {
        return $this->limited('inspection-badge:'.$actor->id, function () use ($actor, $code) {
            $badges = app(StationBadgeAccess::class);
            $signer = $badges->signingUser($actor->tenant_id, $code);
            if (! $signer) {
                throw ValidationException::withMessages(['badge_code' => $badges->isPrivilegedBadgeHolder($actor->tenant_id, $code)
                    ? '管理员或主管账号不支持仅刷工牌核验，请切换为「个人 PIN」或「个人密码」签到。'
                    : '工牌核验未通过。']);
            }

            return $signer;
        });
    }

    public function verifyInspectionCredential(User $actor, int $signerId, string $method, string $credential): User
    {
        $verify = fn () => $this->inspectionSigner($actor, $signerId, $method, $credential);

        return $signerId === $actor->id ? $verify() : $this->limited('inspection-credential:'.$actor->id, $verify);
    }

    public function verifyResolvedInspectionCredential(User $actor, callable $resolveSignerId, string $method, string $credential): User
    {
        return $this->limited('inspection-credential:'.$actor->id, function () use ($actor, $resolveSignerId, $method, $credential) {
            return $this->inspectionSigner($actor, (int) $resolveSignerId(), $method, $credential);
        });
    }

    private function inspectionSigner(User $actor, int $signerId, string $method, string $credential): User
    {
        $signer = User::where('tenant_id', $actor->tenant_id)->find($signerId);
        if (! $signer || ! $signer->isUserAccount() || $signer->force_password_change) {
            throw ValidationException::withMessages(['quality_credential' => '签名凭据核验未通过。']);
        }
        // signInspection resolves a new verifier for the supervisor. Reuse only this request's exact verification.
        $secondary = $signerId === $actor->id && request()->routeIs('station-terminal.secondary-sign.execute');
        if ($secondary && request()->attributes->has(self::SECONDARY_VERIFICATION)) {
            $this->assertSecondaryCredential($signer, $method, $credential);

            return $signer;
        }
        $this->verifyCredential($signer, $method, $credential);
        if ($secondary) {
            request()->attributes->set(self::SECONDARY_VERIFICATION, $this->secondaryCredentialStamp($signer, $method, $credential));
        }

        return $signer;
    }

    public function assertSecondaryCredential(User $signer, string $method, string $credential): void
    {
        $this->assertSignerAvailable($signer, $method);
        $verified = request()->attributes->get(self::SECONDARY_VERIFICATION);
        abort_unless(is_string($verified) && in_array($method, $this->inspectionMethods($signer), true)
            && hash_equals($verified, $this->secondaryCredentialStamp($signer, $method, $credential)),
            409, '次签凭据已变化，请重新核验身份。');
    }

    private function secondaryCredentialStamp(User $signer, string $method, string $credential): string
    {
        $stored = $method === 'pin' ? $signer->pin : $signer->getAuthPassword();

        return hash_hmac('sha256', Execution::json([$signer->tenant_id, $signer->id, $method, $stored, $credential]), (string) config('app.key'));
    }

    private function inspectionMethods(User $signer): array
    {
        if ($signer->ad_disabled) {
            return [];
        }
        $methods = [];
        if (filled($signer->pin)) {
            $methods[] = 'pin';
        }
        if ($signer->canLoginWorkbench() && ! $signer->isAdUser()) {
            $methods[] = 'password';
        }

        return $methods;
    }

    public static function badgeStamp(User $signer, bool $lookup = true): array
    {
        $badge = $signer->relationLoaded('stationBadge') ? $signer->stationBadge : null;
        if (! $badge && $lookup) {
            $badge = $signer->stationBadge()->where('tenant_id', $signer->tenant_id)->where('worker_id', $signer->worker_id)
                ->whereNotNull('fingerprint')->first();
        }

        return ['badge_id' => $badge?->id, 'badge_issued_version' => $badge?->issued_version];
    }

    private function primaryContext(StationTerminal $terminal): array
    {
        return ['terminal_id' => $terminal->id, 'station_id' => $terminal->workstation_id, 'revision' => $terminal->revision,
            'primary_operator_id' => $terminal->active_user_id,
            'primary_session_hash' => $terminal->session_id ? hash('sha256', $terminal->session_id) : null];
    }

    public function prepareSecondary(StationTerminal $terminal, User $signer, array $focus): array
    {
        $this->assertSignerAvailable($signer);
        $methods = $this->inspectionMethods($signer);
        Execution::require($methods !== [], '次签人尚未设置车间签名 PIN，且未开通工作台登录，请联系管理员。');
        $expires = now()->addSeconds(self::LIFETIME_SECONDS);
        $challenge = [...$this->primaryContext($terminal), ...$focus, ...self::badgeStamp($signer, lookup: false),
            'signer_id' => $signer->id, 'id' => (string) Str::ulid(), 'expires_at' => $expires->timestamp];

        return ['challenge' => Crypt::encryptString(Execution::json($challenge)), 'methods' => $methods,
            'signer_id' => $signer->id, 'signer_name' => $signer->name, 'expires_at' => $expires->toIso8601String()];
    }

    public function secondaryChallenge(StationTerminal $terminal, array $data): array
    {
        try {
            $challenge = json_decode(Crypt::decryptString($data['challenge']), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $challenge = null;
        }
        abort_unless(isset($challenge['id'], $challenge['signer_id'], $challenge['kind'], $challenge['expires_at'])
            && $challenge['expires_at'] > now()->timestamp, 409, '次签核验已过期，请重新核验身份。');
        foreach ($this->primaryContext($terminal) as $key => $value) {
            abort_unless(array_key_exists($key, $challenge) && $challenge[$key] === $value, 409, '终端或主操作人已变化，请重新核验身份。');
        }
        foreach (['unit_id', 'step', 'cycle', 'release', 'action_id'] as $key) {
            abort_if(isset($data[$key]) && (string) $data[$key] !== (string) $challenge[$key], 409, '次签对象已变化，请重新核验身份。');
        }

        return $challenge;
    }

    public function prepareTerminalInspection(StationTerminal $terminal, User $operator, User $signer, array $subject): array
    {
        $this->assertSignerAvailable($signer);
        $methods = $this->inspectionMethods($signer);
        if ($methods === []) {
            throw ValidationException::withMessages(['quality_method' => '该互检员尚未设置车间签名 PIN，请管理员或主管在「系统设置 → 车间工人与工牌」为其配置 4–8 位签名 PIN 后再互检。']);
        }
        $expires = now()->addSeconds(self::LIFETIME_SECONDS);

        return [
            'challenge' => Crypt::encryptString(Execution::json([
                'context' => $this->terminalInspectionContext($terminal, $operator, $signer, $subject),
                'expires' => $expires->timestamp,
            ])),
            'signer_name' => $signer->name,
            'expires_at' => $expires->toIso8601String(),
            'methods' => $methods,
        ];
    }

    public function verifyTerminalInspection(StationTerminal $terminal, User $operator, User $signer, array $subject, array $credentials): void
    {
        $method = $credentials['quality_method'] ?? null;
        if (! in_array($method, ['pin', 'password'], true) || empty($credentials['quality_credential'])) {
            throw ValidationException::withMessages(['quality_method' => 'Enter the mutual checker’s PIN or password.']);
        }
        $context = $this->terminalInspectionContext($terminal, $operator, $signer, $subject);
        try {
            $challenge = json_decode(Crypt::decryptString($credentials['quality_challenge'] ?? ''), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $challenge = null;
        }
        abort_unless(($challenge['context'] ?? null) === $context && ($challenge['expires'] ?? 0) > now()->timestamp, 409,
            'The signing challenge has expired or the inspection or station session has changed.');
        $this->verifyInspectionCredential($operator, $signer->id, $method, $credentials['quality_credential']);
    }

    private function terminalInspectionContext(StationTerminal $terminal, User $operator, User $signer, array $subject): array
    {
        abort_unless($terminal->session_id && (int) $terminal->active_user_id === $operator->id
            && $terminal->tenant_id === $operator->tenant_id && $signer->tenant_id === $operator->tenant_id
            && ($signer->id !== $operator->id || ($subject['role'] ?? null) === 'mutual'), 403);

        return ['terminal' => $terminal->id, 'session' => hash('sha256', $terminal->session_id),
            ...self::badgeStamp($signer), 'operator' => $operator->id, 'signer' => $signer->id, 'tenant' => $operator->tenant_id, 'subject' => $subject];
    }

    private function assertSignerAvailable(User $signer, ?string $method = null): void
    {
        if ($signer->ad_disabled) {
            throw ValidationException::withMessages(['quality_credential' => '该集团 AD 账号已停用，无法执行签核。']);
        }
        if ($signer->isAdUser() && ($method === 'password' || blank($signer->pin))) {
            throw ValidationException::withMessages(['quality_credential' => '集团 AD 账号进行车间签核请使用个人 PIN 码；如尚未设置，请先在「系统设置 → 账号安全」使用集团域密码设置 PIN 码。']);
        }
    }

    private function verifyCredential(User $actor, string $method, string $credential): void
    {
        // Signing runs inside production transactions. Only verify locally stored hashes here.
        $this->assertSignerAvailable($actor, $method);
        if (! in_array($method, $this->inspectionMethods($actor), true)) {
            throw ValidationException::withMessages(['quality_credential' => '签名凭据核验未通过。']);
        }
        $this->limited('quality-signature:'.$actor->id, function () use ($actor, $method, $credential) {
            $stored = $method === 'pin' ? $actor->pin : $actor->getAuthPassword();
            if (! $stored || ! password_verify($credential, $stored)) {
                throw ValidationException::withMessages(['quality_credential' => '个人凭据核验未通过。']);
            }
        });
    }

    private function limited(string $key, callable $verify): mixed
    {
        try {
            if (RateLimiter::hit($key, self::LIMIT_SECONDS) > self::ATTEMPTS) {
                throw ValidationException::withMessages(['quality_credential' => '核验尝试次数过多，请稍后重试。'])->status(429);
            }
            $result = $verify();
        } catch (ValidationException $error) {
            $store = config('cache.limiter') ?: config('cache.default');
            if (config("cache.stores.$store.driver") === 'database'
                && DB::connection(config("cache.stores.$store.connection")) === DB::connection()) {
                $this->retainAttemptOnRollback($key);
            }
            throw $error;
        }
        RateLimiter::clear($key);

        return $result;
    }

    private function retainAttemptOnRollback(string $key): void
    {
        // A rejected signature can roll back both a service savepoint and the outer command receipt.
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(function () use ($key) {
                RateLimiter::hit($key, self::LIMIT_SECONDS);
                $this->retainAttemptOnRollback($key);
            });
        }
    }

    private function context(Request $request, User $actor, array $subject, array $payload): array
    {
        abort_unless($actor->isUserAccount() && ! $actor->force_password_change && $request->user()?->id === $actor->id, 403);
        $token = $request->user()?->currentAccessToken();
        $binding = $token instanceof PersonalAccessToken
            ? 'token:'.$token->getKey().':'.$token->token
            : ($request->hasSession() ? 'session:'.$request->session()->getId() : null);
        abort_unless($binding !== null, 403);

        return [
            'user' => $actor->id,
            'tenant' => $actor->tenant_id,
            'binding' => hash('sha256', $binding),
            'subject' => $subject,
            'payload' => hash('sha256', Execution::json($payload)),
        ];
    }
}
