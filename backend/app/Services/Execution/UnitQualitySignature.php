<?php

namespace App\Services\Execution;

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

    public const ACTIONS = ['fqc', 'clear-hold', QualityDispositionService::ACTION];

    public const PRIVATE_FIELDS = ['quality_credential', 'quality_challenge'];

    public function prepare(Request $request, User $actor, array $subject, array $payload): array
    {
        $expires = now()->addSeconds(self::LIFETIME_SECONDS);
        $context = $this->context($request, $actor, $subject, $payload);

        return [
            'challenge' => Crypt::encryptString(Execution::json([
                'context' => $context,
                'id' => (string) Str::ulid(),
                'expires' => $expires->timestamp,
            ])),
            'expires_at' => $expires->toIso8601String(),
            'methods' => $actor->pin ? ['pin', 'password'] : ['password'],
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
        $key = 'inspection-badge:'.$actor->id;
        $this->limitAttempts($key);
        $signer = app(StationBadgeAccess::class)->signingUser($actor->tenant_id, $code);
        if (! $signer) {
            throw ValidationException::withMessages(['badge_code' => 'Badge verification failed.']);
        }
        RateLimiter::clear($key);

        return $signer;
    }

    public function verifyInspectionCredential(User $actor, int $signerId, string $method, string $credential): User
    {
        $delegated = $signerId !== $actor->id;
        $key = 'inspection-credential:'.$actor->id;
        if ($delegated) {
            $this->limitAttempts($key);
        }
        $signer = User::where('tenant_id', $actor->tenant_id)->find($signerId);
        if (! $signer || ! $signer->isUserAccount() || $signer->force_password_change) {
            throw ValidationException::withMessages(['quality_credential' => 'Signature credential verification failed.']);
        }
        $this->verifyCredential($signer, $method, $credential);
        if ($delegated) {
            RateLimiter::clear($key);
        }

        return $signer;
    }

    private function verifyCredential(User $actor, string $method, string $credential): void
    {
        $key = 'quality-signature:'.$actor->id;
        $this->limitAttempts($key);
        $stored = $method === 'pin' ? $actor->pin : $actor->getAuthPassword();
        if (! $stored || ! password_verify($credential, $stored)) {
            throw ValidationException::withMessages(['quality_credential' => '个人凭据核验未通过。']);
        }
        RateLimiter::clear($key);
    }

    private function limitAttempts(string $key): void
    {
        if (RateLimiter::hit($key, self::LIMIT_SECONDS) > self::ATTEMPTS) {
            throw ValidationException::withMessages(['quality_credential' => '核验尝试次数过多，请稍后重试。'])->status(429);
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
