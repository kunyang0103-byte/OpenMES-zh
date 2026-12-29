<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TokenAndChallengeSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function account(): array
    {
        $password = Str::random(32);
        $code = Str::random(10);
        $user = User::factory()->operator()->create([
            'password' => Hash::make($password),
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => Crypt::encryptString((new Google2FA)->generateSecretKey()),
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode([Hash::make($code)])),
        ]);

        return [$user, ['username' => $user->username, 'password' => $password], $code];
    }

    public function test_password_alone_never_issues_a_token_for_a_confirmed_account(): void
    {
        [$user, $login] = $this->account();
        $this->postJson('/api/auth/login', $login)->assertUnprocessable()
            ->assertJsonValidationErrors('username')->assertJsonMissingPath('data.token');
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNull($user->fresh()->last_login_at);
    }

    public function test_confirmation_timestamp_alone_still_requires_a_challenge(): void
    {
        [$user, $login] = $this->account();
        $user->update(['two_factor_enabled' => false]);
        $this->postJson('/api/auth/login', $login)->assertUnprocessable()->assertJsonMissingPath('data.token');
        $this->post('/login', $login)->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_retrying_password_or_pin_discards_all_keys_of_the_previous_challenge(): void
    {
        $this->freezeTime();
        [$user, $login] = $this->account();
        $pin = (string) random_int(100000, 999999);
        $user->update(['pin' => Hash::make($pin), 'two_factor_enabled' => false]);
        DB::table('system_settings')->updateOrInsert(['key' => 'pin_login_enabled'], ['value' => 'true']);
        foreach (['/login' => $login + ['remember' => true], '/login/pin' => ['username' => $user->username, 'pin' => $pin]] as $path => $data) {
            $this->post($path, $data)->assertRedirect(route('two-factor.challenge'))
                ->assertSessionHas('2fa_user_id', $user->id)->assertSessionHas('2fa_remember', $path === '/login')
                ->assertSessionHas('2fa_password_hash', hash('sha256', $user->password))
                ->assertSessionHas('2fa_expires_at', now()->addMinutes(10)->timestamp);
            $this->postJson($path, ['username' => Str::random(30)] + $data)->assertUnprocessable()
                ->assertSessionMissing('2fa_user_id')->assertSessionMissing('2fa_remember')
                ->assertSessionMissing('2fa_password_hash')->assertSessionMissing('2fa_expires_at');
            $this->assertGuest();
        }
    }

    public function test_cookie_session_cannot_be_exchanged_for_a_bearer_token(): void
    {
        $user = User::factory()->operator()->create();
        $this->actingAs($user)->postJson('/api/auth/refresh')->assertStatus(400)->assertJsonMissingPath('data.token');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_token_rotation_cannot_gain_new_abilities_or_replay_an_old_token(): void
    {
        $user = User::factory()->operator()->create();
        $original = $user->createToken('limited', ['orders:list']);
        $this->withToken($original->plainTextToken);
        $new = $this->postJson('/api/auth/refresh')->assertOk()->json('data.token');
        $this->assertSame(['orders:list'], PersonalAccessToken::findToken($new)->abilities);
        $this->assertNull(PersonalAccessToken::findToken($original->plainTextToken));
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/refresh')->assertUnauthorized();
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_stale_challenges_expire_and_do_not_spend_a_recovery_code(): void
    {
        [$user, $login, $code] = $this->account();
        $this->post('/login', $login)->assertRedirect(route('two-factor.challenge'));
        $this->travel(10)->minutes();
        $this->post('/2fa/challenge', ['recovery_code' => $code])->assertRedirect(route('login'))->assertSessionMissing('2fa_user_id');
        $this->assertGuest();

        $this->post('/login', $login)->assertRedirect(route('two-factor.challenge'));
        $user->update(['password' => Hash::make(Str::random(32))]);
        $this->post('/2fa/challenge', ['recovery_code' => $code])->assertRedirect(route('login'))->assertSessionMissing('2fa_user_id');
        $this->assertGuest();
        $this->assertCount(1, json_decode(Crypt::decryptString($user->fresh()->two_factor_recovery_codes)));
    }

    public function test_pin_challenge_and_password_challenge_cannot_reuse_a_recovery_code(): void
    {
        [$user, $login, $code] = $this->account();
        $pin = (string) random_int(100000, 999999);
        $user->update(['pin' => Hash::make($pin)]);
        DB::table('system_settings')->updateOrInsert(['key' => 'pin_login_enabled'], ['value' => 'true']);
        $this->post('/login/pin', ['username' => $user->username, 'pin' => $pin])->assertRedirect(route('two-factor.challenge'));
        $this->post('/2fa/challenge', ['recovery_code' => $code])->assertRedirect()->assertSessionMissing('2fa_password_hash');
        $this->assertAuthenticatedAs($user);
        $this->assertSame([], json_decode(Crypt::decryptString($user->fresh()->two_factor_recovery_codes)));
        $this->post('/logout');
        $this->post('/login', $login)->assertRedirect(route('two-factor.challenge'));
        $this->post('/2fa/challenge', ['recovery_code' => $code])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    public function test_setup_rejects_invalid_code_and_throttles_attempts(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/settings/two-factor/confirm', ['code' => 'bad'])->assertUnprocessable();
        }
        $this->postJson('/settings/two-factor/confirm', ['code' => 'bad'])->assertTooManyRequests();
    }
}
