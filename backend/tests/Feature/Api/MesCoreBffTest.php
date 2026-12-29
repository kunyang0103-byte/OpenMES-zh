<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionDefectCode;
use App\Models\ExecutionMaterialVoucher;
use App\Models\ExecutionShiftStaffing;
use App\Models\ExecutionUnitShortage;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Auth\MesLoginDestination;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\LoginPin;
use App\Support\TenantContext;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesCoreBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1';

    public function test_guest_errors_and_unknown_routes_are_json_for_html_clients(): void
    {
        $this->get(self::API.'/me', ['Accept' => 'text/html'])
            ->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED')->assertHeaderMissing('Location');
        $this->get(self::API.'/settings/terminals')->assertUnauthorized()->assertJsonPath('ok', false);
        $this->get(self::API.'/after-sales/inspection-evidence/1?serial=UNKNOWN', ['Accept' => 'application/octet-stream'])
            ->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED')->assertHeaderMissing('Location');
        $this->get(self::API.'/missing', ['Accept' => 'text/html'])
            ->assertNotFound()->assertJsonPath('code', 'NOT_FOUND')->assertHeaderMissing('Location');
        foreach (['me', 'engineering/inspection-presets', 'planning/options', 'warehouse/inventory/materials'] as $path) {
            $this->post(self::API.'/'.$path, headers: ['Accept' => 'text/html'])
                ->assertStatus(405)->assertJsonPath('code', 'METHOD_NOT_ALLOWED')->assertHeaderMissing('Location');
        }
        foreach ([self::API.'/auth/login', '/station-terminal/inline/test/upload'] as $url) {
            $this->call('POST', $url, server: ['CONTENT_LENGTH' => PHP_INT_MAX, 'HTTP_ACCEPT' => 'text/html'])
                ->assertStatus(413)->assertJsonPath('code', 'PAYLOAD_TOO_LARGE')->assertHeaderMissing('Location');
        }
        $this->get('/station-terminal/inline/missing', ['Accept' => 'text/html'])
            ->assertNotFound()->assertJsonPath('code', 'NOT_FOUND')->assertHeaderMissing('Location');
        $this->get('/station-terminal/inline/test/upload', ['Accept' => 'text/html'])
            ->assertStatus(405)->assertJsonPath('code', 'METHOD_NOT_ALLOWED')->assertHeader('Allow', 'POST')->assertHeaderMissing('Location');
        $this->get(self::API.'/csrf-token')->assertOk()->assertJsonStructure(['data' => ['csrf_token', 'pin_enabled']])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->post(self::API.'/auth/login', ['username' => 'unknown'])->assertUnprocessable()
            ->assertJsonValidationErrors('password')->assertHeaderMissing('Location');
        $this->postJson(self::API.'/auth/login', ['username' => 'unknown', 'password' => 'bad', 'tenant_id' => 1])
            ->assertUnprocessable()->assertJsonPath('errors.tenant_id.0', '不允许提交此字段。');
        $this->post(self::API.'/auth/login', ['username' => 'unknown', 'password' => 'bad'])->assertUnauthorized()
            ->assertJsonPath('message', '账号或密码错误。')->assertHeaderMissing('Location');
    }

    public function test_password_attempts_are_throttled_with_a_json_retry_interval(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->post(self::API.'/auth/login', ['username' => 'unknown', 'password' => 'bad'])->assertUnauthorized();
        }

        $this->post(self::API.'/auth/login', ['username' => 'unknown', 'password' => 'bad'])
            ->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED')->assertJsonStructure(['retry_after'])
            ->assertHeader('Retry-After')->assertHeaderMissing('Location');
    }

    public function test_shift_change_allows_many_distinct_password_and_pin_logins_from_one_ip(): void
    {
        $this->freezeTime();
        LoginPin::setEnabled(true);
        $users = User::factory()->count(25)->create(['pin' => Hash::make('012345')]);

        foreach ($users as $index => $user) {
            [$path, $credentials] = $index < 15 ? ['login', ['password' => 'password']] : ['pin', ['pin' => '012345']];
            $this->postJson(self::API.'/auth/'.$path, ['username' => $user->username, ...$credentials])
                ->assertOk()->assertJsonPath('data.user.id', $user->id)
                ->assertHeader('X-RateLimit-Limit', '120')->assertHeader('X-RateLimit-Remaining', (string) (119 - $index));
            $this->postJson(self::API.'/auth/logout')->assertOk();
        }
    }

    public function test_pin_failures_limit_only_the_normalized_account_on_that_ip(): void
    {
        $this->freezeTime();
        LoginPin::setEnabled(true);
        $first = User::factory()->create(['username' => 'shift-one', 'pin' => Hash::make('012345')]);
        $second = User::factory()->create(['pin' => Hash::make('012345')]);
        $path = self::API.'/auth/pin';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson($path, ['username' => $first->username, 'pin' => '123456'])->assertUnauthorized();
        }

        $this->travel(15)->seconds();
        $this->postJson($path, ['username' => ' SHIFT-ONE ', 'pin' => '012345'])
            ->assertStatus(429)->assertJsonPath('ok', false)->assertJsonPath('code', 'RATE_LIMITED')
            ->assertJsonPath('retry_after', 45)->assertHeader('Retry-After', '45');
        $this->postJson($path, ['username' => $second->username, 'pin' => '012345'])
            ->assertOk()->assertJsonPath('data.user.id', $second->id);
        $this->postJson(self::API.'/auth/logout')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->postJson($path, ['username' => $first->username, 'pin' => '012345'])
            ->assertOk()->assertJsonPath('data.user.id', $first->id);
    }

    public function test_success_resets_account_failures_for_password_and_pin(): void
    {
        $this->freezeTime();
        LoginPin::setEnabled(true);
        $user = User::factory()->create(['pin' => Hash::make('012345')]);
        foreach ([['login', 'password', 'password', 10], ['pin', 'pin', '012345', 5]] as [$method, $field, $valid, $limit]) {
            $path = self::API.'/auth/'.$method;
            $invalid = ['username' => $user->username, $field => '999999'];
            for ($attempt = 1; $attempt < $limit; $attempt++) {
                $this->postJson($path, $invalid)->assertUnauthorized();
            }
            $this->postJson($path, ['username' => $user->username, $field => $valid])->assertOk();
            $this->postJson(self::API.'/auth/logout')->assertOk();

            for ($attempt = 0; $attempt < $limit; $attempt++) {
                $this->postJson($path, $invalid)->assertUnauthorized();
            }
            $this->postJson($path, $invalid)->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED');
        }
    }

    public function test_ip_spray_limits_count_only_failed_credentials_across_distinct_accounts(): void
    {
        $this->freezeTime();
        LoginPin::setEnabled(true);
        $user = User::factory()->create(['pin' => Hash::make('012345')]);
        foreach ([['login', 'password', 'password', 60], ['pin', 'pin', '012345', 30]] as [$method, $field, $valid, $limit]) {
            $path = self::API.'/auth/'.$method;
            $credentials = ['username' => $user->username, $field => $valid];
            for ($attempt = 1; $attempt < $limit; $attempt++) {
                $this->postJson($path, ['username' => 'unknown-'.$attempt, $field => '999999'])->assertUnauthorized();
            }
            $this->postJson($path, ['username' => $user->username])->assertUnprocessable();
            $this->postJson($path, $credentials)->assertOk();
            $this->postJson(self::API.'/auth/logout')->assertOk();
            $this->postJson($path, ['username' => 'unknown-last', $field => '999999'])->assertUnauthorized();
            $this->postJson($path, $credentials)->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED')
                ->assertJsonPath('retry_after', 60)->assertHeader('Retry-After', '60');
        }
    }

    public function test_password_login_prefers_an_exact_username_and_only_falls_back_to_email_addresses(): void
    {
        $emailOwner = User::factory()->create(['email' => 'shared@example.test', 'password' => Hash::make('Email-pass-123')]);
        $usernameOwner = User::factory()->create(['username' => $emailOwner->email]);
        $legacy = User::factory()->create(['email' => 'legacy-identifier']);

        $this->postJson(self::API.'/auth/login', ['username' => $emailOwner->email, 'password' => 'Email-pass-123'])->assertUnauthorized();
        $this->postJson(self::API.'/auth/login', ['username' => $legacy->email, 'password' => 'password'])->assertUnauthorized();
        $this->postJson(self::API.'/auth/login', ['username' => $usernameOwner->username, 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.user.id', $usernameOwner->id);
    }

    public function test_csrf_mismatch_has_a_json_envelope(): void
    {
        $this->withMiddleware(ValidateCsrfToken::class);
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $this->post(self::API.'/auth/login', ['username' => 'test', 'password' => 'bad'])
            ->assertStatus(419)->assertExactJson([
                'ok' => false, 'code' => 'CSRF_MISMATCH', 'message' => 'The session token expired. Refresh and try again.',
            ])->assertHeaderMissing('Location');
    }

    public function test_personal_operators_and_testers_can_open_their_order_workspace(): void
    {
        $viewOrders = Permission::findOrCreate('view work orders', 'web');
        foreach (['Operator', 'Tester'] as $role) {
            $actor = $this->actor($role);
            $actor->givePermissionTo($viewOrders);
            if ($role === 'Tester') {
                $actor->givePermissionTo(Permission::findOrCreate(Execution::DEVICE, 'web'));
            }

            $this->postJson(self::API.'/auth/login', ['username' => $actor->username, 'password' => 'password'])
                ->assertOk()->assertJsonPath('data.session.default_path', '/mes/orders');
            $this->getJson(self::API.'/orders')->assertOk();
            $this->postJson(self::API.'/auth/logout')->assertOk();
        }
    }

    public function test_spa_login_resumes_the_saved_browser_url_and_prioritizes_first_admin_onboarding(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'onboarding_completed'], ['value' => 'true']);
        $admin = $this->actor('Admin');
        $login = ['username' => $admin->username, 'password' => 'password', 'intended' => '/mes'];
        $this->get('/settings/api-tokens?tab=all')->assertRedirect('/login')
            ->assertSessionHas('url.intended', url('/settings/api-tokens?tab=all'));
        $this->get('/login')->assertRedirect('/mes/login')->assertSessionHas('url.intended');
        $this->postJson(self::API.'/auth/login', $login)->assertOk()
            ->assertJsonPath('data.session.resume_path', '/settings/api-tokens?tab=all')->assertSessionMissing('url.intended');
        $this->postJson(self::API.'/auth/logout')->assertOk();

        config(['execution.default_ui' => 'legacy']);
        DB::table('system_settings')->updateOrInsert(['key' => 'onboarding_completed'], ['value' => 'false']);
        $this->withSession(['url.intended' => url('/settings/api-tokens')])
            ->postJson(self::API.'/auth/login', $login)->assertOk()
            ->assertJsonPath('data.session.resume_path', '/onboarding')->assertSessionMissing('url.intended');
        $this->postJson(self::API.'/auth/logout')->assertOk();

        config(['execution.default_ui' => 'mes']);
        $this->withSession(['url.intended' => url('/settings/api-tokens')])
            ->postJson(self::API.'/auth/login', $login)->assertOk()
            ->assertJsonPath('data.session.resume_path', '/settings/api-tokens')->assertSessionMissing('url.intended');
        $this->postJson(self::API.'/auth/logout')->assertOk();

        $this->postJson(self::API.'/auth/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()
            ->assertJsonPath('data.session.resume_path', null);
    }

    public function test_workspace_login_consumes_only_permitted_deep_links(): void
    {
        config(['execution.default_ui' => 'mes']);
        $resolver = app(MesLoginDestination::class);
        $request = request();
        $request->setLaravelSession(app('session.store'));
        $supervisor = $this->actor('Supervisor');
        $staff = $this->actor('Custom');
        $terminal = $this->actor('Operator', ['account_type' => 'workstation']);
        $afterSales = $this->actor(ShippedUnitTrace::ROLE);

        foreach ([
            [$supervisor, '/mes', true],
            [$supervisor, '/mes/quality?tab=analytics', true],
            [$supervisor, '/mes/maintenance', true],
            [$supervisor, '/mes/connectivity', true],
            [$staff, '/mes/settings?tab=security', true],
            [$staff, '/mes/orders', false],
            [$staff, '/mes/ipqc', false],
            [$afterSales, '/mes/settings', false],
            [$terminal, '/mes/settings', false],
            [$terminal, '/mes/terminal', true],
        ] as [$actor, $target, $allowed]) {
            $request->session()->put('url.intended', $target);
            $this->assertSame($allowed ? $target : null, $resolver->resolve($request, $actor), $target);
            $this->assertNull($resolver->resolve($request, $actor));
        }

        foreach ([
            'tab:materials' => '/mes/engineering/materials',
            'tab:product_engineering' => '/mes/engineering/products',
            'tab:structure' => '/mes/engineering/lines',
            'tab:machine_counters' => '/mes/connectivity',
            'approve work order changes' => '/mes/orders',
            'edit work orders' => '/mes/lineside',
            Execution::SUPERVISE => '/mes/quality?tab=analytics',
            Execution::QUALITY => '/mes/ipqc',
            Execution::MATERIAL_SIGN => '/mes/warehouse/issues',
            Execution::DEVICE => '/mes/terminal',
        ] as $permission => $target) {
            $staff->syncPermissions([Permission::findOrCreate($permission, 'web')]);
            $request->session()->put('url.intended', $target);
            $this->assertSame($target, $resolver->resolve($request, $staff), $permission);
        }
    }

    public function test_spa_login_only_resumes_allowed_same_origin_destinations_for_after_sales(): void
    {
        $actor = $this->actor(ShippedUnitTrace::ROLE);
        $actor->givePermissionTo(Permission::findOrCreate(ShippedUnitTrace::PERMISSION, 'web'));
        $actor->assignRole(Role::findOrCreate('Admin', 'web'));
        $login = ['username' => $actor->username, 'password' => 'password'];
        foreach ([
            [url('/mes/trace?serial=SN-100#record'), '/mes/trace?serial=SN-100#record'],
            ['/after-sales?serial=SN-100', '/after-sales?serial=SN-100'],
            ['/mes/orders', null],
            ['/mes/trace?view=internal', null],
            ['/after-sales/evidence/1?serial=UNKNOWN', null],
            ['https://foreign.example/mes/trace', null],
            ['//foreign.example/mes/trace', null],
            ['/%2Fforeign.example/mes/trace', null],
            ['/mes/trace/%2e%2e/orders', null],
        ] as [$intended, $destination]) {
            $this->postJson(self::API.'/auth/login', [...$login, 'intended' => $intended])->assertOk()
                ->assertJsonPath('data.session.resume_path', $destination)->assertSessionMissing('url.intended');
            $this->postJson(self::API.'/auth/logout')->assertOk();
        }
    }

    public function test_after_sales_recovery_login_preserves_scope_and_consumes_the_code(): void
    {
        $secret = (new Google2FA)->generateSecretKey();
        $actor = User::factory()->create([
            'two_factor_enabled' => true, 'two_factor_secret' => Crypt::encryptString($secret),
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode([Hash::make('one-time-code')], JSON_THROW_ON_ERROR)),
        ]);
        $actor->assignRole(Role::findOrCreate(ShippedUnitTrace::ROLE, 'web'));
        $actor->givePermissionTo(Permission::findOrCreate(ShippedUnitTrace::PERMISSION, 'web'));

        $csrf = $this->get(self::API.'/csrf-token')->json('data.csrf_token');
        $login = $this->postJson(self::API.'/auth/login', [
            'username' => $actor->email, 'password' => 'password', 'intended' => '/mes/trace?serial=SN-100',
        ])
            ->assertOk()->assertJsonPath('data.state', 'two_factor_required')->assertJsonPath('data.session', null);
        $this->assertNotSame($csrf, $login->json('data.csrf_token'));
        $this->get(self::API.'/me')->assertUnauthorized();
        $this->postJson(self::API.'/auth/2fa', ['recovery_code' => 'one-time-code'])->assertOk()
            ->assertJsonPath('data.session.default_path', '/mes/trace?view=after-sales')
            ->assertJsonPath('data.session.resume_path', '/mes/trace?serial=SN-100');
        $this->get(self::API.'/me')->assertOk()->assertJsonPath('data.user.id', $actor->id)->assertJsonPath('data.is_after_sales', true);
        $this->get(self::API.'/csrf-token')->assertOk();
        foreach (['home', 'engineering/products', 'planning/options', 'warehouse/bins', 'orders', 'quality/summary',
            'shipping/shipments', 'trace/search', 'wallboard', 'settings/terminals'] as $path) {
            $this->get(self::API.'/'.$path, ['Accept' => 'text/html'])
                ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN')->assertHeaderMissing('Location');
        }
        $this->get(self::API.'/after-sales/inspection-evidence/1?serial=UNKNOWN')
            ->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->assertSame('[]', Crypt::decryptString($actor->fresh()->two_factor_recovery_codes));

        $logout = $this->post(self::API.'/auth/logout')->assertOk()->assertJsonPath('data', null);
        $this->assertNotSame($login->json('data.csrf_token'), $logout->json('meta.csrf_token'));
        $this->get(self::API.'/me')->assertUnauthorized();
    }

    public function test_forced_password_change_accepts_spa_field_names_and_rotates_session(): void
    {
        $actor = $this->actor('Admin', ['force_password_change' => true]);
        $before = $this->postJson(self::API.'/auth/login', ['username' => $actor->username, 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.state', 'password_change_required')->json('data.csrf_token');
        $this->get(self::API.'/me')->assertOk()->assertJsonPath('data.force_password_change', true);
        $this->get(self::API.'/home', ['Accept' => 'text/html'])->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN')->assertJsonPath('force_password_change', true);
        foreach (['engineering/products', 'planning/orders', 'orders', 'after-sales/unit'] as $path) {
            $this->get(self::API.'/'.$path, ['Accept' => 'text/html'])
                ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN')->assertHeaderMissing('Location');
        }
        $newPassword = [
            'new_password' => 'A-different-password-12', 'new_password_confirmation' => 'A-different-password-12',
        ];
        $this->postJson(self::API.'/auth/change-password', $newPassword)->assertUnprocessable()
            ->assertJsonValidationErrors('current_password')->assertSessionMissing('_old_input.new_password');
        $this->postJson(self::API.'/auth/change-password', [...$newPassword, 'current_password' => 'incorrect'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password')->assertSessionMissing('_old_input.new_password');
        $this->assertTrue(Hash::check('password', $actor->fresh()->password));
        $this->assertTrue($actor->fresh()->force_password_change);
        $this->postJson(self::API.'/auth/change-password', [
            'current_password' => 'password', 'new_password' => 'A-different-password-12', 'new_password_confirmation' => 'mismatch',
        ])->assertUnprocessable()->assertJsonValidationErrors('new_password');
        $changed = $this->postJson(self::API.'/auth/change-password', [
            'current_password' => 'password', 'new_password' => 'A-different-password-12', 'new_password_confirmation' => 'A-different-password-12',
        ])->assertOk()->assertJsonPath('data.force_password_change', false);
        $this->assertNotSame($before, $changed->json('data.csrf_token'));
        $this->assertTrue(Hash::check('A-different-password-12', $actor->fresh()->password));
        $this->get(self::API.'/home')->assertOk()->assertJsonPath('data.active_work_orders_count', 0);
    }

    public function test_pin_requires_feature_flag_and_valid_credentials(): void
    {
        $actor = $this->actor('Operator', ['pin' => Hash::make('012345')]);
        $input = ['username' => $actor->username, 'pin' => '012345'];
        $this->postJson(self::API.'/auth/pin', $input)->assertUnauthorized()
            ->assertJsonPath('message', 'PIN 码错误或未启用 PIN 登录。')->assertHeaderMissing('Location');
        DB::table('system_settings')->updateOrInsert(['key' => 'pin_login_enabled'], ['value' => 'true']);
        $this->postJson(self::API.'/auth/pin', [...$input, 'pin' => '123456'])->assertUnauthorized()
            ->assertJsonPath('message', 'PIN 码错误或未启用 PIN 登录。')->assertHeaderMissing('Location');
        $this->postJson(self::API.'/auth/pin', $input)->assertOk()->assertJsonPath('data.user.id', $actor->id);
    }

    public function test_auth_audits_each_login_and_logout_once(): void
    {
        $actor = $this->actor('Operator');
        $this->postJson(self::API.'/auth/login', ['username' => $actor->username, 'password' => 'password'])->assertOk();
        $this->postJson(self::API.'/auth/logout')->assertOk();

        $audit = AuditLog::where('user_id', $actor->id);
        $this->assertSame(1, (clone $audit)->where('action', 'login')->count());
        $this->assertSame(1, (clone $audit)->where('action', 'logout')->count());
    }

    public function test_account_security_changes_and_disables_only_the_current_users_pin(): void
    {
        $admin = $this->actor('Admin');
        $tester = $this->actor('Tester', ['tenant_id' => $admin->tenant_id]);
        $path = self::API.'/settings/account-pin';
        $login = self::API.'/auth/pin';
        $password = ['current_password' => 'password'];

        $this->getJson($path)->assertUnauthorized();
        $this->actingAs($tester)->getJson($path)->assertOk()->assertJsonPath('data.has_pin', false);
        $this->putJson($path, ['current_password' => 'wrong', 'pin' => '0123'])
            ->assertUnprocessable()->assertJsonPath('errors.current_password.0', '当前密码错误。');
        $this->putJson($path, [...$password, 'pin' => '123'])->assertUnprocessable()->assertJsonValidationErrors('pin');
        $this->putJson($path, [...$password, 'pin' => '0123', 'user_id' => $admin->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->putJson($path, [...$password, 'pin_login_enabled' => true])->assertForbidden();
        $this->putJson($path, [...$password, 'pin' => '0123'])->assertOk()->assertJsonPath('data.has_pin', true)->assertDontSee('0123');
        $this->assertTrue(Hash::check('0123', $tester->fresh()->pin));

        $this->actingAs($admin)->putJson($path, [...$password, 'pin_login_enabled' => true])->assertOk()
            ->assertJsonPath('data.pin_login_enabled', true)->assertJsonPath('data.has_pin', false);
        $this->postJson(self::API.'/auth/logout')->assertOk();
        $this->postJson($login, ['username' => $tester->username, 'pin' => '0123'])->assertOk()->assertJsonPath('data.user.id', $tester->id);
        $this->putJson($path, [...$password, 'pin' => '98765432'])->assertOk()->assertJsonPath('data.has_pin', true);
        $this->assertTrue(Hash::check('98765432', $tester->fresh()->pin));
        $this->putJson($path, [...$password, 'pin' => null])->assertOk()->assertJsonPath('data.has_pin', false)->assertJsonPath('data.pin_login_enabled', true);
        $this->assertNull($tester->fresh()->pin);
        $this->postJson(self::API.'/auth/logout')->assertOk();
        $this->postJson($login, ['username' => $tester->username, 'pin' => '98765432'])->assertUnauthorized();
    }

    public function test_manual_staffing_is_scoped_versioned_and_replayable(): void
    {
        $actor = $this->actor('Supervisor');
        $actor->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        [$line, $shift] = $this->schedule($actor);
        $foreign = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $this->actingAs($actor);
        $path = self::API.'/wallboard/staffing';
        $record = [
            'business_date' => '2026-12-06', 'line_code' => $line->code, 'shift_code' => $shift->code,
            'headcount' => 5, 'crew_multiplier' => 1.25, 'target_output' => 50,
        ];
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $created = $this->putJson($path, ['entry' => $record], $key)
            ->assertCreated()->assertJsonPath('data.headcount', 5)->assertJsonPath('data.crew_multiplier', 1.25);
        $this->putJson($path, ['entry' => [...$record, 'crew_multiplier' => '1.250', 'headcount' => '5']], $key)
            ->assertCreated()->assertExactJson($created->json());
        $this->putJson($path, ['entry' => [...$record, 'headcount' => 6]], $key)->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $version = $created->json('data.version');
        $this->putJson($path, ['entry' => [...$record, 'crew_multiplier' => 100.001]], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('entry.crew_multiplier');
        $this->putJson($path, ['entry' => [...$record, 'line_code' => $foreign->code]], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertNotFound();
        $this->postJson($path, ['entry' => [...$record, 'headcount' => 7], 'version' => $version], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.headcount', 7);
        $this->putJson($path, ['entry' => $record, 'version' => $version], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertConflict();

        $this->get(self::API."/wallboard?date=2026-12-06&line_id={$line->id}&shift={$shift->code}")->assertOk()
            ->assertJsonPath('data.lines.0.line.id', $line->id)->assertJsonPath('data.lines.0.planned_qty', 50);
        $this->get(self::API."/reports/shift-time?business_date=2026-12-06&line_id={$line->id}")->assertOk()
            ->assertJsonPath('data.shifts.0.crew_multiplier', 1.25)->assertJsonPath('data.pending_corrections', []);
    }

    public function test_admin_and_supervisor_roles_alone_cannot_write_staffing(): void
    {
        $base = self::API.'/wallboard/staffing';
        foreach (['Admin', 'Supervisor'] as $role) {
            $actor = $this->actor($role);
            $this->assertFalse(Execution::can($actor, Execution::SUPERVISE));
            $this->actingAs($actor)->putJson($base)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            $this->postJson($base)->assertForbidden();
            $this->postJson($base.'/import-preview')->assertForbidden();
            $this->postJson($base.'/import')->assertForbidden();
        }
    }

    public function test_staffing_restore_uses_occurrence_history_and_invalidates_stale_edits(): void
    {
        $actor = $this->actor('Admin')->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        [$line, $shift] = $this->schedule($actor);
        $this->actingAs($actor);
        $path = self::API.'/wallboard/staffing';
        $input = ['entry' => [
            'business_date' => '2026-12-06', 'line_code' => $line->code, 'shift_code' => $shift->code,
            'headcount' => 5, 'crew_multiplier' => 1.25,
        ]];
        $save = fn (?int $version = null) => $this->putJson($path, $input + ($version === null ? [] : ['version' => $version]),
            ['Idempotency-Key' => (string) Str::uuid()]);
        $save()->assertCreated()->assertJsonPath('data.version', 1);
        $original = ExecutionShiftStaffing::sole();
        $original->delete();
        $save()->assertCreated()->assertJsonPath('data.version', 2);
        $replacement = ExecutionShiftStaffing::sole();
        $save(2)->assertOk()->assertJsonPath('data.version', 3);

        $restore = "/api/v1/trash/execution_shift_staffing/$original->id/restore";
        $this->postJson($restore)->assertConflict();
        $this->assertSoftDeleted($original);
        $replacement->fresh()->delete();
        $this->postJson($restore)->assertOk();
        $this->assertNotSoftDeleted($original);
        $this->assertSame(4, $original->fresh()->version);
        $save(3)->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
        $save(4)->assertOk()->assertJsonPath('data.version', 5);

        // Deployments can already have a restored active row whose version is
        // below the highest version in its history.
        DB::table('execution_shift_staffing')->where('id', $replacement->id)->update(['version' => 10]);
        $save(5)->assertOk()->assertJsonPath('data.version', 11);
    }

    public function test_flat_staffing_requires_a_key_and_the_current_version_under_lock(): void
    {
        $actor = $this->actor('Supervisor');
        $actor->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        [$line, $shift] = $this->schedule($actor);
        $this->actingAs($actor);
        $path = self::API.'/wallboard/staffing';
        $input = ['line_id' => $line->id, 'business_date' => '2026-12-06', 'shift_id' => $shift->id, 'crew_multiplier' => 1];
        $headers = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $this->putJson($path, $input)->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->postJson($path, $input, ['Idempotency-Key' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->postJson($path, [...$input, 'version' => 567], $headers())->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
        $createHeaders = $headers();
        $create = [...$input, 'version' => 0];
        $created = $this->putJson($path, $create, $createHeaders)->assertCreated();
        $this->putJson($path, $create, $createHeaders)->assertCreated()->assertExactJson($created->json());
        $this->postJson($path, [...$input, 'business_date' => '2026-12-07', 'version' => null], $headers())->assertCreated();

        $this->postJson($path, [...$input, 'crew_multiplier' => 3], $headers())->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
        $this->postJson($path, [...$input, 'crew_multiplier' => 3, 'version' => null], $headers())->assertConflict();
        $version = $created->json('data.version');
        $this->postJson($path, [...$input, 'crew_multiplier' => 2, 'version' => $version], $headers())
            ->assertOk()->assertJsonPath('data.crew_multiplier', 2);
        $this->postJson($path, [...$input, 'crew_multiplier' => 3, 'version' => $version], $headers())
            ->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
        $this->assertDatabaseHas('execution_shift_staffing', ['line_id' => $line->id, 'business_date' => '2026-12-06', 'crew_multiplier' => 2]);
    }

    public function test_staffing_upload_preview_and_import_are_atomic_on_a_stale_row(): void
    {
        $actor = $this->actor('Admin');
        $actor->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        [$first, $shift] = $this->schedule($actor);
        $second = Line::factory()->create(['tenant_id' => $actor->tenant_id]);
        $this->actingAs($actor);
        $base = self::API.'/wallboard/staffing';
        $template = $this->get($base.'/export-template?date=2026-12-06')->assertOk()->json();
        $this->assertCount(2, $template['rows']);
        $template['rows'][0]['crew_multiplier'] = 2.0;
        $preview = $this->post($base.'/import-preview', [
            'file' => UploadedFile::fake()->createWithContent('staffing.json', json_encode($template, JSON_THROW_ON_ERROR)),
        ])->assertOk()->assertJsonPath('data.can_import', true);
        $this->assertDatabaseCount('execution_shift_staffing', 0);
        $this->postJson($base, [
            'line_id' => $first->id, 'business_date' => '2026-12-06', 'shift_id' => $shift->id, 'crew_multiplier' => 3,
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $this->postJson($base.'/import', ['token' => $preview->json('data.token')], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertConflict()->assertJsonPath('code', 'STALE_PREVIEW');
        $this->assertDatabaseMissing('execution_shift_staffing', ['line_id' => $second->id]);
        $preview = $this->postJson($base.'/import-preview', $template)->assertOk()->assertJsonPath('data.can_import', true);
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $payload = ['token' => $preview->json('data.token')];
        $result = $this->postJson($base.'/import', $payload, $headers)->assertOk()
            ->assertJsonPath('data.inserted', 1)->assertJsonPath('data.updated', 1);
        $this->postJson($base.'/import', $payload, $headers)->assertOk()->assertExactJson($result->json());
    }

    public function test_staffing_replays_check_each_line_and_denied_preview_rows_hide_internal_ids(): void
    {
        $actor = $this->actor('Operator');
        $actor->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        [$first, $shift] = $this->schedule($actor);
        $second = Line::factory()->create(['tenant_id' => $actor->tenant_id]);
        $actor->lines()->attach([$first->id, $second->id]);
        $this->actingAs($actor);
        $base = self::API.'/wallboard/staffing';
        $manualHeaders = ['Idempotency-Key' => (string) Str::uuid()];
        $manual = ['line_id' => $second->id, 'business_date' => '2026-12-06', 'shift_id' => $shift->id, 'crew_multiplier' => 3];
        $manualResponse = $this->postJson($base, $manual, $manualHeaders)->assertCreated();

        $row = ['business_date' => '2026-12-06', 'shift_code' => $shift->code, 'crew_multiplier' => 4];
        $template = ['template' => 'execution_shift_staffing', 'version' => 1, 'rows' => [
            [...$row, 'line_code' => $first->code], [...$row, 'line_code' => $second->code],
        ]];
        $token = $this->postJson($base.'/import-preview', $template)->assertOk()->assertJsonPath('data.can_import', true)->json('data.token');
        $importHeaders = ['Idempotency-Key' => (string) Str::uuid()];
        $import = $this->postJson($base.'/import', ['token' => $token], $importHeaders)
            ->assertOk()->assertJsonPath('data.rows.1.line_id', $second->id);

        $actor->lines()->detach($second->id);
        $this->postJson($base, $manual, $manualHeaders)->assertForbidden()->assertJsonMissingPath('data');
        $this->postJson($base.'/import', ['token' => $token], $importHeaders)->assertForbidden()->assertJsonMissingPath('data');
        $this->postJson($base.'/import-preview', $template)->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonPath('data.rows.0.line_id', $first->id)->assertJsonPath('data.rows.0.shift_id', $shift->id)
            ->assertJsonPath('data.rows.1.action', 'error')->assertJsonPath('data.rows.1.entry', null)
            ->assertJsonPath('data.rows.1.line_id', null)->assertJsonPath('data.rows.1.shift_id', null);

        $actor->lines()->attach($second->id);
        $this->postJson($base, $manual, $manualHeaders)->assertCreated()->assertExactJson($manualResponse->json());
        $this->postJson($base.'/import', ['token' => $token], $importHeaders)->assertOk()->assertExactJson($import->json());
    }

    public function test_utc_shift_correction_preserves_plant_time_and_requires_a_distinct_reviewer(): void
    {
        config(['app.timezone' => 'Asia/Shanghai']);
        DB::table('system_settings')->updateOrInsert(['key' => 'app_timezone'], ['value' => json_encode('Asia/Shanghai')]);
        $this->travelTo(Carbon::parse('2026-12-06T19:00:00+08:00'));
        $actor = $this->actor('Supervisor');
        $reviewer = $this->actor('Supervisor', ['tenant_id' => $actor->tenant_id]);
        $unqualified = $this->actor('Admin', ['tenant_id' => $actor->tenant_id]);
        foreach ([$actor, $reviewer] as $supervisor) {
            $supervisor->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        }
        [$line, $shift] = $this->schedule($actor);
        $order = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $actor->tenant_id]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $revision = ProductRevision::factory()->create();
        $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $actor->tenant_id]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1,
            'plan' => Execution::json(['steps' => [['number' => 1, 'station' => $station->id]]]), 'created_at' => '2026-12-06 06:00:00',
        ]);
        DB::table('work_orders')->where('id', $order->id)->update(['execution_release_id' => $release]);
        $card = DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $unit->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id,
            'release_id' => $release, 'ordinal' => 1, 'created_at' => '2026-12-06 08:25:54',
        ]);
        $pass = DB::table('execution_passes')->insertGetId(['card_id' => $card, 'step_no' => 1, 'cycle' => 1]);
        $base = self::API.'/reports/shift-time';
        $this->actingAs($actor)->postJson(self::API.'/wallboard/staffing', [
            'line_id' => $line->id, 'business_date' => '2026-12-06', 'shift_id' => $shift->id, 'crew_multiplier' => 1.5,
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $correction = [
            'serial_unit_id' => $unit->id, 'pass_id' => $pass, 'kind' => 'person',
            'started_at' => '2026-12-06T00:26:00Z', 'ended_at' => '2026-12-06T02:26:00Z', 'reason' => 'Missed clock-in',
        ];
        $started = '2026-12-06T08:26:00+08:00';
        $ended = '2026-12-06T10:26:00+08:00';
        $id = $this->postJson($base.'/corrections', $correction)->assertCreated()->assertJsonPath('data.state', 'pending')
            ->assertJsonPath('data.started_at', $started)->assertJsonPath('data.ended_at', $ended)->json('data.id');
        $this->postJson($base.'/corrections', [
            ...$correction, 'started_at' => $started, 'ended_at' => $ended,
        ])->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseHas('execution_time_corrections', ['id' => $id, 'started_at' => '2026-12-06 08:26:00', 'ended_at' => '2026-12-06 10:26:00']);
        $report = $base."?line_id={$line->id}&business_date=2026-12-06";
        $this->get($report)->assertOk()->assertJsonPath('data.pending_corrections.0.id', $id)
            ->assertJsonPath('data.pending_corrections.0.started_at', $started)->assertJsonPath('data.pending_corrections.0.ended_at', $ended);
        $approve = $base."/corrections/{$id}/approve";
        $this->postJson($approve)->assertForbidden();
        $this->actingAs($unqualified)->postJson($approve)->assertForbidden();
        $this->actingAs($reviewer)->get($report)->assertOk()->assertJsonPath('data.pending_corrections.0.id', $id);
        $this->postJson($approve, ['note' => 'Verified the bench log'])
            ->assertOk()->assertJsonPath('data.state', 'approved')
            ->assertJsonPath('data.started_at', $started)->assertJsonPath('data.ended_at', $ended);
        $this->get($report)->assertOk()->assertJsonPath('data.pending_corrections', [])
            ->assertJsonPath('data.shifts.0.segments.0.started_at', $started)->assertJsonPath('data.shifts.0.segments.0.ended_at', $ended)
            ->assertJsonPath('data.shifts.0.labor_seconds', 7200)->assertJsonPath('data.shifts.0.crew_adjusted_labor_seconds', 10800);
    }

    public function test_settings_authorization_tenant_scoping_and_secret_redaction(): void
    {
        $admin = $this->actor('Admin');
        $operator = $this->actor('Operator', ['tenant_id' => $admin->tenant_id]);
        $foreign = $this->actor('Admin');
        $foreignLine = Line::factory()->create(['tenant_id' => $foreign->tenant_id]);
        $this->actingAs($operator)->get(self::API.'/settings/users')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->postJson(self::API.'/wallboard/staffing', ['crew_multiplier' => 1])->assertForbidden();
        $this->actingAs($admin)->get(self::API.'/settings/users')->assertJsonPath('meta.total', 2);
        $this->putJson(self::API."/settings/users/{$foreign->id}", ['name' => 'Other'])->assertNotFound();
        $this->putJson(self::API."/settings/users/{$operator->id}", ['line_ids' => [$foreignLine->id]])->assertNotFound();
        $this->putJson(self::API."/settings/users/{$operator->id}", ['tenant_id' => $foreign->tenant_id])
            ->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
        $this->putJson(self::API."/settings/users/{$operator->id}", ['execution_grants' => ['admin']])
            ->assertUnprocessable()->assertJsonValidationErrors('execution_grants.0');
        $this->putJson(self::API."/settings/users/{$operator->id}", ['execution_grants' => [Execution::OPERATE]])
            ->assertOk()->assertJsonPath('data.execution_grants.0', Execution::OPERATE);

        config(['execution.erp_snapshot_url' => 'https://private.example/secret', 'execution.erp_read_token' => 'erp-credential', 'execution.erp_read_tenant' => 'secret-tenant']);
        $this->get(self::API.'/settings/erp-sync')->assertOk()->assertJsonPath('data.configured', true)
            ->assertDontSee('private.example')->assertDontSee('erp-credential')->assertDontSee('secret-tenant');

        AuditLog::create([
            'user_id' => $admin->id, 'entity_type' => User::class, 'entity_id' => $operator->id, 'action' => 'updated',
            'before_state' => ['name' => 'Former', 'password' => 'old-secret'], 'after_state' => ['name' => 'Current', 'password' => 'new-secret'],
        ]);
        AuditLog::create([
            'user_id' => $foreign->id, 'entity_type' => User::class, 'entity_id' => $foreign->id, 'action' => 'updated',
            'after_state' => ['name' => 'Foreign visible marker'],
        ]);
        $this->get(self::API.'/settings/audit-logs?q=User&action=updated')->assertOk()
            ->assertJsonFragment(['field' => 'name', 'before' => 'Former', 'after' => 'Current'])
            ->assertDontSee('secret')->assertDontSee('Foreign visible marker');
    }

    public function test_terminal_binding_returns_a_cookie_and_logs_out_the_admin(): void
    {
        $admin = $this->actor('Admin');
        [$line] = $this->schedule($admin);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $this->actingAs($admin);
        $before = $this->getJson(self::API.'/csrf-token')->assertOk()->json('data.csrf_token');
        $this->get(self::API.'/settings/terminals')->assertOk()
            ->assertJsonPath('data.stations.0.station.id', $station->id)->assertJsonPath('data.stations.0.bound', false);
        $result = $this->post(self::API."/settings/terminals/{$station->id}/bind")
            ->assertOk()->assertJsonPath('data.redirect', '/mes/terminal')->assertHeaderMissing('Location')->assertCookie(StationBadgeAccess::COOKIE);
        $this->assertTrue($result->getCookie(StationBadgeAccess::COOKIE, false)->isHttpOnly());
        $this->assertSame('/', $result->getCookie(StationBadgeAccess::COOKIE, false)->getPath());
        $fresh = $this->getJson(self::API.'/csrf-token')->assertOk()->json('data.csrf_token');
        $this->assertNotSame($before, $fresh);
        $result->assertHeader('X-CSRF-TOKEN', $fresh);
        $this->assertGuest();
        $this->get(self::API.'/me')->assertUnauthorized();
        $this->actingAs($admin)->delete(self::API."/settings/terminals/{$station->id}/binding")->assertOk()->assertJsonPath('data.bound', false);
    }

    public function test_terminal_cookie_creation_and_revocation_are_confined_to_the_session_path(): void
    {
        $admin = $this->actor('Admin');
        [$line] = $this->schedule($admin);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $base = self::API.'/settings/terminals';
        foreach (['/app/mes' => true, '/app-test/mes' => false] as $mount => $byTerminal) {
            config(['session.path' => $mount]);
            $binding = $this->actingAs($admin)->withCredentials()->withCookie(StationBadgeAccess::COOKIE, '')
                ->postJson("$base/{$station->id}/bind")->assertOk();
            $cookie = $binding->getCookie(StationBadgeAccess::COOKIE);
            $this->assertSame($mount, $cookie->getPath());
            $this->assertTrue($cookie->isHttpOnly());
            $terminal = $binding->json('data.terminal.id');
            $path = $byTerminal ? "$base/bindings/$terminal" : "$base/{$station->id}/binding";
            $expired = $this->actingAs($admin)->withCookie(StationBadgeAccess::COOKIE, $cookie->getValue())
                ->deleteJson($path)->assertOk()->assertCookieExpired(StationBadgeAccess::COOKIE);
            $this->assertSame($mount, $expired->getCookie(StationBadgeAccess::COOKIE, false)->getPath());
        }
    }

    public function test_admin_station_screen_expires_only_the_matching_local_binding(): void
    {
        config(['session.path' => '/app-test/mes']);
        $admin = $this->actor('Admin');
        [$line] = $this->schedule($admin);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $url = "/admin/station-terminals/{$station->id}";
        $this->actingAs($admin)->post("$url/bind", ['label' => str_repeat('x', 81)])
            ->assertSessionHasErrors('label')->assertCookieMissing(StationBadgeAccess::COOKIE);
        $bound = $this->post("$url/bind")->assertRedirect('/app-test/mes/station-terminal');
        $cookie = $bound->getCookie(StationBadgeAccess::COOKIE);
        $this->assertSame('/app-test/mes', $cookie->getPath());
        $expired = $this->actingAs($admin)->withCookie(StationBadgeAccess::COOKIE, $cookie->getValue())
            ->delete("$url/binding")->assertCookieExpired(StationBadgeAccess::COOKIE);
        $this->assertSame('/app-test/mes', $expired->getCookie(StationBadgeAccess::COOKIE, false)->getPath());
    }

    public function test_two_browser_bindings_can_be_replaced_and_revoked_independently(): void
    {
        $admin = $this->actor('Admin');
        $foreignAdmin = $this->actor('Admin');
        [$line] = $this->schedule($admin);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $url = self::API.'/settings/terminals';
        $bind = "$url/{$station->id}/bind";
        $first = $this->actingAs($admin)->postJson($bind, ['label' => 'Left bench'])->assertOk()
            ->assertJsonPath('data.binding.bound_count', 1)->assertJsonPath('data.terminal.label', 'Left bench');
        $firstId = $first->json('data.terminal.id');
        $firstToken = $first->getCookie(StationBadgeAccess::COOKIE)->getValue();
        $second = $this->actingAs($admin)->postJson($bind, ['label' => 'Right bench'])->assertOk()
            ->assertJsonPath('data.binding.bound_count', 2)->assertJsonPath('data.terminal.label', 'Right bench');
        $secondId = $second->json('data.terminal.id');
        $secondToken = $second->getCookie(StationBadgeAccess::COOKIE)->getValue();
        $this->assertNotSame($firstId, $secondId);

        $this->actingAs($admin)->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $secondToken)
            ->getJson($url)->assertOk()->assertJsonPath('data.this_browser_terminal_id', $secondId)
            ->assertJsonPath('data.stations.0.bound_count', 2)
            ->assertJsonPath('data.stations.0.terminals.0.is_this_browser', false)
            ->assertJsonPath('data.stations.0.terminals.1.is_this_browser', true)
            ->assertJsonMissingPath('data.stations.0.terminals.0.token_hash');
        $this->postJson($bind, ['label' => 'Already paired'])->assertConflict();
        $this->postJson($bind, ['replace' => true, 'replace_terminal_id' => $firstId])
            ->assertConflict()->assertJsonPath('message', '当前浏览器已绑定本工位的另一终端，请先解绑或直接替换本机绑定。');
        $this->actingAs($foreignAdmin)->deleteJson("$url/bindings/$firstId")->assertNotFound();

        $this->actingAs($admin)->withCookie(StationBadgeAccess::COOKIE, '')->postJson($bind, [
            'replace_terminal_id' => $firstId, 'label' => 'Left replacement',
        ])->assertOk()->assertJsonPath('data.binding.bound_count', 2)->assertJsonPath('data.terminal.id', $firstId);
        $this->withCookie(StationBadgeAccess::COOKIE, $firstToken)->getJson('/station-terminal/session')
            ->assertOk()->assertJsonPath('station', null);
        $this->actingAs($admin)->postJson($bind, ['replace' => true])
            ->assertConflict()->assertJsonPath('message', '此浏览器的工位绑定已变化，请刷新后重试。');
        $this->assertDatabaseCount('station_terminals', 2);
        $this->withCookie(StationBadgeAccess::COOKIE, $secondToken)->getJson('/station-terminal/session')
            ->assertOk()->assertJsonPath('terminal.id', $secondId);

        $this->actingAs($admin)->deleteJson("$url/bindings/$firstId")->assertOk()->assertJsonPath('data.id', $firstId)
            ->assertCookieMissing(StationBadgeAccess::COOKIE);
        $this->getJson($url)->assertOk()->assertJsonPath('data.stations.0.bound_count', 1)
            ->assertJsonPath('data.stations.0.terminals.0.id', $secondId);

        $this->getJson(self::API.'/settings/station-terminals?bound=1')->assertOk()
            ->assertJsonPath('data.0.terminals.0.id', $secondId)->assertJsonPath('this_browser_terminal_id', $secondId);
        $this->deleteJson("$url/{$station->id}/binding", ['terminal_id' => $firstId + $secondId + 100])->assertNotFound();
        $this->deleteJson("$url/{$station->id}/binding", ['terminal_id' => $secondId])->assertOk()
            ->assertJsonPath('data.bound_count', 0)->assertCookieExpired(StationBadgeAccess::COOKIE);
    }

    public function test_precise_binding_and_personnel_settings_routes_validate_access_and_numeric_ids(): void
    {
        $settings = self::API.'/settings';
        $paths = [
            ['GET', "$settings/station-terminals"],
            ['DELETE', "$settings/terminals/bindings/1"],
            ['DELETE', "$settings/terminals/1/binding"],
            ['GET', "$settings/crafts"],
            ['POST', "$settings/crafts"],
            ['PATCH', "$settings/crafts/1"],
            ['DELETE', "$settings/crafts/1"],
            ['GET', "$settings/user-crafts"],
            ['PUT', "$settings/user-crafts/1"],
            ['POST', "$settings/user-crafts/batch"],
            ['GET', "$settings/capability-packs"],
            ['POST', "$settings/capability-packs"],
            ['PATCH', "$settings/capability-packs/1"],
            ['DELETE', "$settings/capability-packs/1"],
            ['POST', "$settings/users/batch"],
        ];
        foreach ($paths as [$method, $path]) {
            $this->json($method, $path)->assertUnauthorized();
        }
        $this->actingAs($this->actor('Operator'));
        foreach ($paths as [$method, $path]) {
            $this->json($method, $path)->assertForbidden();
        }
        $this->actingAs($this->actor('Admin'));
        foreach (['0', '99999999999999999999'] as $id) {
            $this->deleteJson("$settings/terminals/bindings/$id")->assertNotFound();
            $this->deleteJson("$settings/crafts/$id")->assertNotFound();
            $this->deleteJson("$settings/capability-packs/$id")->assertNotFound();
        }
        $this->postJson("$settings/capability-qualifications")->assertNotFound();
        $this->postJson("$settings/capability-qualifications/1/approve")->assertNotFound();
        $this->deleteJson("$settings/capability-qualifications/1")->assertNotFound();
        $this->getJson("$settings/station-terminals?line_id=not-a-line")->assertUnprocessable()->assertJsonValidationErrors('line_id');
        $this->deleteJson("$settings/terminals/1/binding", ['terminal_id' => 0])->assertUnprocessable()->assertJsonValidationErrors('terminal_id');
        $this->postJson("$settings/terminals/1/bind", ['label' => str_repeat('长', 81)])->assertUnprocessable()->assertJsonValidationErrors('label');
    }

    public function test_audit_logs_and_people_qualifications_four_dimensions_work_across_tenants_and_standalone(): void
    {
        $tenantAdmin = $this->actor('Admin');
        $tenantAdmin->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $reviewer = $this->actor('Engineer', ['tenant_id' => $tenantAdmin->tenant_id]);
        $reviewer->givePermissionTo(Permission::findOrCreate(Execution::ENGINEER, 'web'));
        $operator = $this->actor('Operator', ['tenant_id' => $tenantAdmin->tenant_id]);
        $operator->givePermissionTo(Permission::findOrCreate(Execution::OPERATE, 'web'));
        $workstationAccount = User::factory()->create(['tenant_id' => $tenantAdmin->tenant_id, 'account_type' => 'workstation']);
        $forcedPwd = User::factory()->create(['tenant_id' => $tenantAdmin->tenant_id, 'force_password_change' => true]);
        $forcedPwd->assignRole(Role::findOrCreate('Admin', 'web'));

        [$line] = $this->schedule($tenantAdmin);
        $operator->lines()->attach($line->id);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'is_active' => true]);

        $foreignAdmin = $this->actor('Admin');
        $foreignLine = Line::factory()->create(['tenant_id' => $foreignAdmin->tenant_id]);
        $foreignOperator = $this->actor('Operator', ['tenant_id' => $foreignAdmin->tenant_id]);
        $foreignStation = Workstation::factory()->create(['line_id' => $foreignLine->id, 'is_active' => true]);

        AuditLog::create([
            'user_id' => $tenantAdmin->id, 'entity_type' => User::class, 'entity_id' => $operator->id, 'action' => 'updated',
            'after_state' => ['name' => 'Tenant Audit'],
        ]);
        $standaloneAdmin = User::factory()->admin()->create(['tenant_id' => null]);
        AuditLog::create([
            'user_id' => $standaloneAdmin->id, 'entity_type' => User::class, 'entity_id' => $standaloneAdmin->id, 'action' => 'updated',
            'after_state' => ['name' => 'Standalone Audit'],
        ]);

        // Unauthenticated -> 401
        $this->getJson(self::API.'/settings/audit-logs?page=1&per_page=25')->assertUnauthorized();
        $this->getJson(self::API.'/settings/people')->assertUnauthorized();
        $this->getJson(self::API.'/settings/qualifications')->assertUnauthorized();
        $this->postJson(self::API.'/settings/qualifications', [])->assertUnauthorized();

        // Tenant Admin reads audit logs, users (with lines), certifications (with user_name)
        $this->actingAs($tenantAdmin)->getJson(self::API.'/settings/audit-logs?page=1&per_page=25')
            ->assertOk()->assertJsonFragment(['field' => 'name', 'after' => 'Tenant Audit'])->assertDontSee('Standalone Audit');
        $this->getJson(self::API.'/settings/users')
            ->assertOk()->assertJsonStructure(['data' => [['id', 'lines']]]);
        $this->postJson(self::API.'/settings/certifications', [
            'user_id' => $operator->id, 'cert_code' => 'ELEC-1', 'cert_name' => '高压电工证', 'valid_until' => now()->addYear()->toDateString(),
        ])->assertOk();
        $this->getJson(self::API.'/settings/certifications')
            ->assertOk()->assertJsonPath('data.0.user_name', $operator->name)->assertJsonPath('data.0.username', $operator->username);

        // Standalone Admin reads audit logs cleanly
        $this->actingAs($standaloneAdmin)->getJson(self::API.'/settings/audit-logs?page=1&per_page=25')
            ->assertOk()->assertJsonFragment(['field' => 'name', 'after' => 'Standalone Audit']);

        // 403 checks on qualifications & people
        foreach ([$operator, $workstationAccount, $forcedPwd] as $denied) {
            $this->actingAs($denied)->getJson(self::API.'/settings/people')->assertForbidden();
            $this->getJson(self::API.'/settings/qualifications')->assertForbidden();
            $this->postJson(self::API.'/settings/qualifications', [
                'user_id' => $operator->id, 'workstation_id' => $station->id, 'valid_until' => now()->addMonth()->toDateString(),
            ])->assertForbidden();
        }

        // Cross-tenant 404 checks
        $this->actingAs($tenantAdmin)->postJson(self::API.'/settings/qualifications', [
            'user_id' => $foreignOperator->id, 'workstation_id' => $station->id, 'valid_until' => now()->addMonth()->toDateString(),
        ])->assertNotFound();
        $this->postJson(self::API.'/settings/qualifications', [
            'user_id' => $operator->id, 'workstation_id' => $foreignStation->id, 'valid_until' => now()->addMonth()->toDateString(),
        ])->assertNotFound();

        // Happy path + approve + delete + foreign approve/delete 404
        $this->getJson(self::API.'/settings/people')->assertOk()->assertJsonFragment(['id' => $operator->id]);
        $qualId = $this->postJson(self::API.'/settings/qualifications', [
            'user_id' => $operator->id, 'workstation_id' => $station->id, 'valid_until' => now()->addMonth()->toDateString(),
        ])->assertOk()->json('data.id');
        $this->getJson(self::API.'/settings/qualifications')
            ->assertOk()->assertJsonPath('data.items.0.id', $qualId)->assertJsonPath('data.items.0.user_name', $operator->name);
        $this->actingAs($reviewer)->postJson(self::API."/settings/qualifications/{$qualId}/approve")
            ->assertOk()->assertJsonPath('data.approved_by', $reviewer->id);
        $this->actingAs($foreignAdmin)->postJson(self::API."/settings/qualifications/{$qualId}/approve")->assertNotFound();
        $this->actingAs($foreignAdmin)->deleteJson(self::API."/settings/qualifications/{$qualId}")->assertNotFound();
        $this->actingAs($tenantAdmin)->deleteJson(self::API."/settings/qualifications/{$qualId}")->assertOk();
        $this->assertDatabaseMissing('execution_qualifications', ['id' => $qualId]);
    }

    public function test_home_checks_role_or_permission_on_each_read_and_scopes_orders_to_tenant_and_line(): void
    {
        $path = self::API.'/home';
        $this->getJson($path)->assertUnauthorized()->assertJsonMissingPath('data');
        $admin = $this->actor('Admin');
        $tenant = $admin->tenant_id;
        $supervisor = $this->actor('Supervisor', ['tenant_id' => $tenant]);
        $staff = $this->actor('Operator', ['tenant_id' => $tenant]);
        $own = Line::factory()->create(['tenant_id' => $tenant]);
        $other = Line::factory()->create(['tenant_id' => $tenant]);
        $foreign = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $staff->lines()->attach($own);
        foreach ([$own, $other, $foreign] as $line) {
            WorkOrder::factory()->inProgress()->create(['tenant_id' => $line->tenant_id, 'line_id' => $line->id]);
        }

        // The overview has no input fields. Query parameters cannot select a tenant or line.
        $spoofed = $path."?tenant_id={$foreign->tenant_id}&line_id={$other->id}";
        foreach ([$admin, $supervisor] as $manager) {
            $this->actingAs($manager)->getJson($spoofed)->assertOk()
                ->assertJsonPath('data.active_work_orders_count', 2)->assertJsonCount(2, 'data.recent_active_work_orders')
                ->assertJsonMissing(['line_id' => $foreign->id]);
        }
        $this->actingAs($staff)->getJson($spoofed)->assertForbidden()->assertJsonMissingPath('data');
        foreach ([Execution::SUPERVISE, 'manage system settings'] as $permission) {
            $grant = Permission::findOrCreate($permission, 'web');
            $staff->givePermissionTo($grant);
            $snapshot = $this->getJson($spoofed)->assertOk()->assertJsonPath('data.active_work_orders_count', 1)
                ->assertJsonPath('data.recent_active_work_orders.0.line_id', $own->id)->json('data');
            $this->getJson($path)->assertOk()->assertJsonPath('data', $snapshot);
            $staff->revokePermissionTo($grant);
            $this->getJson($path)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN')->assertJsonMissingPath('data');
        }
    }

    public function test_route_approval_totals_follow_the_actors_pending_list_without_changing_publish_rights(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = $this->actor('Admin');
        $foreign = $this->actor('Admin');
        $fixture = app(TenantContext::class)->within($admin->tenant_id, fn () => SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD));
        $revision = $fixture['revisions']['A'];
        $engineer = $fixture['users']['engineer'];
        $this->actingAs($engineer);
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['finish', 'finish_step', []]]],
        ]);
        $design['fqc'] = ['外观检查'];
        [$token, $review] = ProcessInspectionFixture::save($fixture, $design);
        $this->assertFalse($review['requires_quality']);
        $this->assertTrue($review['may_publish']);
        // A second, incomplete draft must never inflate the queue.
        app(RouteDesignService::class)->start($fixture['revisions']['B'], $engineer, null);

        $pending = self::API.'/engineering/routes?quality_review_status=pending';
        $summary = self::API.'/quality/summary';
        $home = self::API.'/home';
        $this->getJson($pending)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($summary)->assertForbidden();
        $this->getJson($home)->assertForbidden();
        $this->flushSession()->actingAs($fixture['users']['quality'])->getJson($pending)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $revision->id);
        $this->getJson($summary)->assertOk()->assertJsonPath('data.route_approvals', 1);
        $this->getJson($home)->assertForbidden();
        $this->flushSession()->actingAs($fixture['users']['fqc'])->getJson($summary)->assertOk()->assertJsonPath('data.route_approvals', 0);
        $this->flushSession()->actingAs($fixture['users']['supervisor'])->getJson($home)->assertOk()->assertJsonPath('data.pending_route_approvals_count', 0);

        $assertTotals = function (User $actor, int $expected) use ($pending, $summary, $home) {
            $this->flushSession()->actingAs($actor)->getJson($pending)->assertOk()->assertJsonPath('meta.total', $expected);
            $this->getJson($summary)->assertOk()->assertJsonPath('data.route_approvals', $expected);
            $this->getJson($home)->assertOk()->assertJsonPath('data.pending_route_approvals_count', $expected);
        };
        $assertTotals($foreign, 0);
        $assertTotals($admin, 1);
        foreach ([$revision->productType, $revision->processTemplate] as $setup) {
            $setup->update(['is_active' => false]);
            $assertTotals($admin, 0);
            $setup->update(['is_active' => true]);
        }
        $revision->update(['lifecycle_status' => 'draft']);
        $assertTotals($admin, 0);
        $revision->update(['lifecycle_status' => 'released']);
        $assertTotals($admin, 1);
        $this->postJson(self::API."/engineering/routes/{$revision->id}/approve", [
            'token' => $token, 'fingerprint' => $review['fingerprint'],
        ])->assertOk()->assertJsonPath('data.inspection.reviewed', true);
        $assertTotals($admin, 0);
    }

    public function test_home_overview_counts_cross_midnight_night_shift_output_and_open_reworks(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 02:30:00'));
        $admin = $this->actor('Admin');
        $tenant = $admin->tenant_id;
        $line = Line::factory()->create(['tenant_id' => $tenant, 'is_active' => true]);
        Shift::create([
            'line_id' => $line->id, 'code' => 'NIGHT', 'name' => '夜班',
            'start_time' => '18:00:00', 'end_time' => '06:00:00', 'days_of_week' => range(1, 7), 'is_active' => true,
        ]);
        $revision = ProductRevision::factory()->create();
        $order = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $tenant, 'status' => WorkOrder::STATUS_IN_PROGRESS]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1,
            'plan' => Execution::json(['steps' => [['number' => 1, 'name' => 'Assembly']]]), 'created_at' => now(),
        ]);
        DB::table('work_orders')->where('id', $order->id)->update(['execution_release_id' => $release]);

        $completedUnit = SerialUnit::factory()->create([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $tenant, 'status' => SerialUnit::STATUS_COMPLETED,
        ]);
        $completedCard = DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $completedUnit->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id,
            'release_id' => $release, 'ordinal' => 1, 'completed_at' => '2026-12-11 01:45:00',
        ]);
        DB::table('execution_passes')->insert([
            'card_id' => $completedCard, 'step_no' => 1, 'cycle' => 1, 'finished_at' => '2026-12-11 01:45:00',
            'completion_shift' => Execution::json(['name' => '夜班', 'business_date' => '2026-12-10']),
        ]);

        $reworkUnit = SerialUnit::factory()->create([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $tenant, 'status' => SerialUnit::STATUS_BLOCKED,
        ]);
        $reworkCard = DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $reworkUnit->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id,
            'release_id' => $release, 'ordinal' => 2,
        ]);
        DB::table('execution_reworks')->insert([
            'card_id' => $reworkCard, 'target_step' => 1, 'test_step' => 1, 'status' => 'awaiting_retest',
            'reason' => 'Torque NG', 'opened_by' => $admin->id, 'created_at' => now(),
        ]);

        $defect = ExecutionDefectCode::create(['tenant_id' => $tenant, 'code' => 'ISOLATION', 'name' => '绝缘损伤',
            'category' => 'electrical', 'severity' => 'critical']);
        DB::table('execution_holds')->insert(['batch_id' => $batch->id, 'card_id' => $reworkCard,
            'kind' => 'ipqc', 'step_no' => 1, 'reason' => '绝缘损伤', 'defect_code_id' => $defect->id,
            'raised_by' => $admin->id, 'created_at' => now()]);
        ExecutionBadPartCase::create([
            'tenant_id' => $tenant, 'work_order_id' => $order->id, 'serial_unit_id' => $reworkUnit->id, 'case_no' => 'BP-ISOLATION',
            'defect_reason' => '绝缘损伤', 'reported_by' => $admin->id, 'reported_at' => now(), 'status' => ExecutionBadPartCase::REISSUE_REQUESTED,
        ]);
        ExecutionMaterialVoucher::create([
            'tenant_id' => $tenant, 'work_order_id' => $order->id, 'voucher_no' => 'MV-ISOLATION', 'requested_at' => now(),
            'voucher_type' => ExecutionMaterialVoucher::PRODUCTION_REQUEST, 'status' => ExecutionMaterialVoucher::REQUESTED,
        ]);
        $staff = $this->actor('Operator', ['tenant_id' => $tenant]);
        $staff->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $this->actingAs($staff)->getJson(self::API.'/home')->assertOk()->assertJsonPath('data.severe_quality_holds_count', 0)
            ->assertJsonPath('data.open_quality_holds_count', 0)->assertJsonPath('data.open_reworks_count', 0)
            ->assertJsonPath('data.urgent_bad_part_cases_count', 0)->assertJsonPath('data.pending_material_vouchers_count', 0)
            ->assertJsonCount(0, 'data.severe_quality_holds');
        $staff->lines()->attach($line);
        $this->getJson(self::API.'/home')->assertOk()->assertJsonPath('data.severe_quality_holds_count', 1)
            ->assertJsonPath('data.open_quality_holds_count', 1)->assertJsonPath('data.open_reworks_count', 1)
            ->assertJsonPath('data.urgent_bad_part_cases_count', 1)->assertJsonPath('data.pending_material_vouchers_count', 1)
            ->assertJsonPath('data.severe_quality_holds.0.defect_code', 'ISOLATION');
        $this->actingAs($admin)->getJson(self::API.'/home')
            ->assertOk()->assertJsonPath('data.critical_quality_holds_count', 1)->assertJsonPath('data.major_quality_holds_count', 0)
            ->assertJsonPath('data.severe_quality_holds.0.defect_code', 'ISOLATION')
            ->assertJsonPath('data.pending_shortage_requests_count', 0)->assertJsonCount(0, 'data.pending_shortage_requests')
            ->assertJsonPath('data.good_output_today', 1)
            ->assertJsonPath('data.open_reworks_count', 1);

        $material = Material::factory()->create(['tenant_id' => $tenant]);
        $pending = ExecutionUnitShortage::create(['tenant_id' => $tenant, 'card_id' => $reworkCard,
            'work_order_id' => $order->id, 'serial_unit_id' => $reworkUnit->id, 'step_no' => 1,
            'material_id' => $material->id, 'material_code' => $material->code, 'qty_short' => 1, 'kind' => 'missing_material',
            'requested_by' => $staff->id, 'requested_at' => now(), 'reason' => '等待补料', 'status' => 'pending']);
        $this->getJson(self::API.'/home')->assertOk()->assertJsonPath('data.pending_shortage_requests_count', 1)
            ->assertJsonPath('data.pending_shortage_requests.0.id', $pending->id);
        $staff->syncRoles([]);
        $staff->syncPermissions([Permission::findOrCreate('manage system settings', 'web')]);
        $this->actingAs($staff)->getJson(self::API.'/home')->assertOk()->assertJsonPath('data.severe_quality_holds_count', 1)
            ->assertJsonPath('data.severe_quality_holds', [])->assertJsonMissing(['defect_code' => 'ISOLATION'])
            ->assertJsonPath('data.pending_shortage_requests_count', 0)->assertJsonPath('data.pending_shortage_requests', []);
    }

    public function test_mes_json_error_responses_honor_zh_cn_locale(): void
    {
        $operator = $this->actor('Operator');

        $this->actingAs($operator)->withSession(['locale' => 'zh-CN'])->getJson(self::API.'/settings/users')
            ->assertForbidden()
            ->assertJsonPath('message', '您没有权限访问该资源。');
    }

    private function actor(string $role, array $attributes = []): User
    {
        $actor = User::factory()->create($attributes + ['account_type' => 'user', 'tenant_id' => Tenant::factory()->create()->id]);
        $actor->assignRole(Role::findOrCreate($role, 'web'));

        return $actor;
    }

    private function schedule(User $actor): array
    {
        $line = Line::factory()->create(['tenant_id' => $actor->tenant_id]);
        $shift = Shift::create([
            'code' => 'DAY', 'name' => 'Day', 'start_time' => '06:00:00', 'end_time' => '18:00:00', 'days_of_week' => range(1, 7), 'is_active' => true,
        ]);

        return [$line, $shift];
    }
}
