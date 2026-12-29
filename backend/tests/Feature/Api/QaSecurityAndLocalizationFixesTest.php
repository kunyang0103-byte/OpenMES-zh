<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\AddSecurityHeaders;
use App\Models\AdDirectoryConfig;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ad\AdConfigData;
use App\Services\Ad\AdDirectoryException;
use App\Services\Ad\NativeLdapTransport;
use App\Services\Execution\Execution;
use App\Services\ModuleManager;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class QaSecurityAndLocalizationFixesTest extends TestCase
{
    use RefreshDatabase;

    private function actor(?string $role = null, ?string $permission = null): User
    {
        $user = User::factory()->create();
        if ($role) {
            $user->assignRole(Role::findOrCreate($role, 'web'));
        }
        if ($permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_scramble_serves_the_v1_contract_without_workbench_routes(): void
    {
        ini_set('memory_limit', '256M');
        $this->assertSame('256M', ini_get('memory_limit'));
        $this->get('/docs/api.json')->assertForbidden();
        $this->actingAs(User::factory()->create());
        $document = $this->get('/docs/api.json')->assertOk()->assertJsonStructure(['openapi', 'paths'])->json();
        $this->assertStringStartsWith('3.', $document['openapi']);
        $this->assertArrayHasKey('/lines', $document['paths']);
        $this->assertStringNotContainsString('/mes/v1/', implode(',', array_keys($document['paths'])));
        unset($document);
        $this->get('/docs/api')->assertOk();
    }

    public function test_modules_stay_a_list_and_system_configuration_requires_admin(): void
    {
        $this->actingAs($this->actor('Operator'), 'sanctum');
        foreach (['modules', 'dashboard-widgets', 'update-check'] as $path) {
            $this->getJson('/api/v1/system/'.$path)->assertForbidden();
        }

        $this->actingAs($this->actor('Admin'), 'sanctum');
        $this->getJson('/api/v1/system/dashboard-widgets')->assertOk()->assertJsonStructure(['data']);
        $this->getJson('/api/v1/system/update-check')->assertOk()->assertJsonPath('data.current_version', config('version.current'));
        $modules = app(ModuleManager::class)->discover();
        $this->assertTrue(array_is_list($modules->all()));
        $this->assertSame($modules->sortBy('display_name')->values()->all(), $modules->all());
        $this->mock(ModuleManager::class)->shouldReceive('discover')->once()->andReturn(collect([8 => ['name' => 'B'], 2 => ['name' => 'C']]));
        $this->getJson('/api/v1/system/modules')->assertOk()->assertExactJson(['data' => [['name' => 'B'], ['name' => 'C']]]);
    }

    public function test_api_guests_get_json_without_accept_and_binding_errors_do_not_expose_models(): void
    {
        config(['app.debug' => false]);
        foreach (['/api/v1/lines', '/api/auth/me'] as $path) {
            $this->get($path)->assertUnauthorized()->assertHeader('Content-Type', 'application/json')
                ->assertHeaderMissing('Location')->assertJsonStructure(['message']);
        }
        $this->get('/api/mes/v1/me')->assertUnauthorized()->assertJsonPath('ok', false)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->actingAs($this->actor('Admin'), 'sanctum')->get('/api/v1/lines/999999')
            ->assertNotFound()->assertExactJson(['message' => '请求的资源不存在。']);
    }

    public function test_unused_admin_show_actions_are_absent_but_edit_and_update_remain(): void
    {
        foreach (['issue-types', 'maintenance-events'] as $resource) {
            $this->assertFalse(Route::has('admin.'.$resource.'.show'));
            $this->assertTrue(Route::has('admin.'.$resource.'.edit'));
            $this->assertTrue(Route::has('admin.'.$resource.'.update'));
            $this->getJson('/admin/'.$resource.'/1')->assertStatus(405);
        }
    }

    public function test_browser_headers_preserve_explicit_policies_and_realtime_is_opt_in(): void
    {
        $this->withoutVite();
        config(['broadcasting.default' => 'null', 'execution.default_ui' => 'legacy']);
        $this->get('/mes')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get('/login')->assertOk()->assertSee('<meta name="mes-realtime" content="off">', false);
        config(['broadcasting.default' => 'reverb']);
        $this->get('/login')->assertOk()->assertSee('<meta name="mes-realtime" content="on">', false);
        $response = (new AddSecurityHeaders)->handle(Request::create('/'), fn () => response('', 200, [
            'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'same-origin',
        ]));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'));
    }

    public function test_expired_station_csrf_returns_chinese_json_with_or_without_accept(): void
    {
        $this->withMiddleware(ValidateCsrfToken::class);
        $this->app->instance(ValidateCsrfToken::class, new class($this->app, $this->app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $message = '工位页面会话已过期，请刷新页面后重新扫描。';
        $this->post('/station-terminal/badge')->assertStatus(419)->assertHeaderMissing('Location')->assertExactJson(['message' => $message]);
        $this->postJson('/station-terminal/scan')->assertStatus(419)->assertJsonPath('message', $message);
        $this->postJson('/station-terminal/inline/test/upload')->assertStatus(419)
            ->assertJsonPath('code', 'CSRF_MISMATCH')->assertJsonPath('message', $message);
    }

    public function test_after_sales_login_never_issues_a_personal_token_or_records_a_success(): void
    {
        $user = $this->actor(ShippedUnitTrace::ROLE);
        $password = Str::random(32);
        $user->update(['password' => Hash::make($password)]);
        $this->postJson('/api/auth/login', ['username' => $user->username, 'password' => $password])
            ->assertUnprocessable()->assertJsonValidationErrors('username')->assertJsonMissingPath('data.token')
            ->assertJsonPath('errors.username.0', '售后账号仅支持网页登录，请通过售后追溯页面登录。');
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNull($user->refresh()->last_login_at);
    }

    public function test_empty_analytics_have_zero_averages(): void
    {
        $this->actingAs($this->actor('Admin'), 'sanctum');
        $this->getJson('/api/v1/analytics/cycle-time')->assertOk()
            ->assertJsonPath('data.average_cycle_time_minutes', 0)->assertJsonPath('data.average_cycle_time_hours', 0);
        $this->getJson('/api/v1/analytics/throughput')->assertOk()->assertJsonPath('data.average_daily_throughput', 0);
    }

    public function test_disabled_or_offline_update_checks_only_report_the_local_version(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $this->actingAs($this->actor('Admin'));
        $fallback = ['available' => false, 'current' => config('version.current')];
        config(['app.update_check_enabled' => false]);
        $this->getJson('/admin/update/check')->assertOk()->assertExactJson($fallback);
        Http::assertNothingSent();

        config(['app.update_check_enabled' => true]);
        $this->getJson('/admin/update/check')->assertOk()->assertExactJson($fallback);
        Http::assertSentCount(1);
    }

    public function test_disabled_directory_drafts_allow_clearing_but_reject_unsafe_servers_before_persistence(): void
    {
        $url = '/api/mes/v1/settings/ad-directory/config';
        $this->actingAs($this->actor('Admin'));
        $this->putJson($url, ['is_enabled' => false])->assertOk();
        $valid = 'ldaps://directory.example.invalid';
        $this->putJson($url, ['server' => $valid])->assertOk();
        foreach (['ip6-localhost', 'IP6-Loopback', 'dc.localdomain', 'localhost', '127.0.0.1', '169.254.169.254',
            '[::1]', '[::]', '[fe80::1]', '[febf::1]', '[::ffff:127.0.0.1]', '0177.0.0.1'] as $host) {
            $this->putJson($url, ['is_enabled' => false, 'server' => 'ldaps://'.$host])
                ->assertUnprocessable()->assertJsonValidationErrors('server');
        }
        foreach (['https://directory.example.invalid', 'ldap://directory.example.invalid', $valid.':65536'] as $server) {
            $this->putJson($url, ['server' => $server])->assertUnprocessable()->assertJsonValidationErrors('server');
        }
        $this->assertSame($valid, AdDirectoryConfig::sole()->server);
        $this->putJson($url, ['server' => ''])->assertOk()->assertJsonPath('data.config.server', '');
        $this->putJson($url, [])->assertOk()->assertJsonPath('data.config.is_enabled', false);
    }

    public function test_directory_dials_only_vetted_addresses_and_preserves_tls_identity(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'certificate.example.invalid'], $key);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $pem);
        $settings = [
            'server' => 'ldaps://directory.example.invalid', 'tls_server_name' => 'certificate.example.invalid',
            'base_dn' => 'DC=example,DC=invalid', 'bind_dn' => 'CN=Reader,DC=example,DC=invalid',
            'bind_password' => Str::random(24), 'ca_cert_pem' => $pem,
        ];
        $config = new AdConfigData($settings);
        $dials = [];
        $answers = [];
        $lookups = [];
        $transport = new NativeLdapTransport(
            streamFactory: function ($address, $context) use (&$dials) {
                $dials[] = [$address, stream_context_get_options($context)['ssl']];

                return false; // Stop before any network I/O.
            },
            resolver: function ($host) use (&$answers, &$lookups) {
                $lookups[] = $host;

                return $answers;
            },
        );
        $attempt = function (AdConfigData $target) use ($transport) {
            try {
                $transport->bindUser($target, $target->bindDn, $target->bindPassword);
                $this->fail('未建立受信连接时不应完成身份验证。');
            } catch (AdDirectoryException $error) {
                $this->assertSame('AD_UNAVAILABLE', $error->errorCode);
            }
        };
        $attempt($config);
        foreach (['127.0.1.1', '0.0.0.1', '169.254.169.254', '::1', '::', 'fe80::1', 'febf::1', '::ffff:7f00:1', 'invalid'] as $blocked) {
            $answers = ['192.0.2.1', $blocked];
            $attempt($config);
        }
        $this->assertSame([], $dials);
        foreach (['10.0', '172.16', '192.168'] as $network) {
            $answers = [$network.'.0.1'];
            $attempt($config);
            [$address, $tls] = array_pop($dials);
            $this->assertSame('tcp://'.$answers[0].':636', $address);
            $this->assertTrue($tls['verify_peer'] && $tls['verify_peer_name']);
            $this->assertSame($config->tlsServerName, $tls['peer_name']);
        }
        $answers = ['2001:db8::1'];
        $attempt($config);
        $this->assertSame('tcp://[2001:db8::1]:636', array_pop($dials)[0]);
        $this->assertSame([$config->host], array_unique($lookups));
        $lookups = [];
        $attempt(new AdConfigData(['server' => 'ldaps://[2001:db8::2]:1636'] + $settings));
        $this->assertSame('tcp://[2001:db8::2]:1636', array_pop($dials)[0]);
        $this->assertSame([], $lookups);
    }

    public function test_quality_authorization_precedes_command_and_idempotency_validation(): void
    {
        $root = '/api/mes/v1/quality/';
        $this->actingAs($this->actor('Operator'))->withSession(['locale' => 'zh-CN']);
        foreach (['holds/clear', 'holds/clear/signature', 'fqc', 'fqc/signature', 'fqc/reject'] as $command) {
            $this->postJson($root.$command)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN')->assertJsonMissingPath('errors');
            $this->postJson($root.$command, ['operation' => 'invalid'])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            $this->postJson($root.$command, [], ['Idempotency-Key' => 'invalid'])->assertForbidden();
        }

        $this->actingAs($this->actor(permission: Execution::QUALITY));
        $this->postJson($root.'fqc')->assertForbidden();
        $this->postJson($root.'fqc/reject')->assertUnprocessable()->assertJsonValidationErrors('target_step');
        $hold = $this->postJson($root.'holds/clear')->assertUnprocessable()->assertJsonValidationErrors(['hold_id', 'reason', 'quality_method']);
        $this->assertStringContainsString('冻结记录', $hold->json('errors.hold_id.0'));
        $this->assertStringContainsString('另有', $hold->json('message'));
        $this->assertStringNotContainsString('more errors', $hold->json('message'));

        $this->actingAs($this->actor(permission: Execution::FINAL));
        $this->postJson($root.'holds/clear')->assertForbidden();
        $this->postJson($root.'fqc/reject')->assertUnprocessable()->assertJsonValidationErrors('target_step');
        $this->postJson($root.'fqc', ['operation' => 'invalid'])->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('errors.operation.0', '请填写有效的操作标识（UUID）。');
        $fqc = $this->postJson($root.'fqc/signature')->assertUnprocessable()->assertJsonValidationErrors(['serial', 'checks']);
        $this->assertStringContainsString('终检项目', $fqc->json('errors.checks.0'));
        $this->assertStringContainsString('另有 1 项校验错误', $fqc->json('message'));
    }

    public function test_warehouse_preserves_the_first_validation_error_and_engineering_localizes_failures(): void
    {
        $planning = '/api/mes/v1/planning/orders';
        $engineering = '/api/mes/v1/engineering/products';
        foreach ([$planning, $engineering] as $path) {
            $this->get($path)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED')->assertJsonPath('message', '请先登录后再操作。');
        }
        $this->actingAs($this->actor(permission: 'create work orders'))->withSession(['locale' => 'zh-CN']);
        $invalid = $this->postJson($planning)->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['revision_id', 'line_id']);
        $this->assertStringStartsWith($invalid->json('errors.revision_id.0'), $invalid->json('message'));
        $this->assertStringContainsString('另有', $invalid->json('message'));
        $this->getJson($engineering)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('message', '您没有执行此操作的权限。')->assertJsonStructure(['required_permissions']);
        $this->actingAs($this->actor(permission: Execution::ENGINEER))->getJson($engineering.'/999999')
            ->assertNotFound()->assertJsonPath('code', 'NOT_FOUND')->assertJsonPath('message', '未找到请求的记录或资源。');
    }

    public function test_route_conflicts_and_bom_snapshots_retain_codes_and_localized_labels(): void
    {
        $root = '/api/mes/v1/engineering';
        $this->actingAs($this->actor(permission: Execution::ENGINEER));
        $data = $this->postJson($root.'/products/quick-start', ['code' => 'QA-PART', 'name' => '测试部件', 'revision_code' => 'A'])
            ->assertCreated()->json('data');
        $revision = $data['route_revision_id'];
        $template = $data['template']['id'];
        $this->postJson($root."/routes/{$revision}/draft")->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT')
            ->assertJsonPath('message', '该产品版本已存在工艺路线草稿。')->assertJsonStructure(['details' => ['current_token']]);
        DB::table('execution_boms')->insert([
            'product_revision_id' => $revision, 'source_ref' => 'QA-ERP', 'snapshot_at' => now(), 'materials' => '[]',
        ]);
        $this->getJson($root."/templates/{$template}/bom/snapshots")->assertOk()
            ->assertJsonPath('data.trial_route_boms.0.label', '试制工艺路线 BOM')->assertJsonPath('data.trial_route_boms.0.source', 'trial')
            ->assertJsonPath('data.execution_boms.0.label', '正式 ERP BOM 快照')->assertJsonPath('data.execution_boms.0.read_only', true);
    }

    public function test_audit_actions_filter_exactly_and_nested_route_changes_are_visible_only_in_tenant(): void
    {
        $path = '/api/mes/v1/settings/audit-logs';
        $admin = $this->actor('Admin');
        $foreign = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $this->actingAs($admin);
        foreach (['ad_config_updated', 'login', 'terminal_bound', 'badge_assigned', 'work_order.erp_binding_updated'] as $action) {
            AuditLog::create(['user_id' => $admin->id, 'entity_type' => User::class, 'action' => $action]);
            $this->getJson($path.'?action='.$action)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.action', $action);
        }
        $this->getJson($path.'?action=bad%20action')->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->getJson($path.'?action[]=login')->assertUnprocessable()->assertJsonValidationErrors('action');
        $secret = Str::random(28);
        $route = ['entity_type' => 'execution_route_version', 'entity_id' => 42, 'action' => 'updated'];
        AuditLog::create($route + ['user_id' => $foreign->id, 'tenant_id' => $foreign->tenant_id, 'after_state' => ['fields' => ['title' => '其他租户']]]);
        AuditLog::create($route + [
            'user_id' => $admin->id,
            'before_state' => ['scopes' => ['quality'], 'fields' => ['title' => '原路线'], 'steps' => [['fields' => ['tools' => ['扳手']]]]],
            'after_state' => ['scopes' => ['tools'], 'fields' => ['title' => '新路线', 'token' => $secret],
                'steps' => [['fields' => ['tools' => ['量具'], 'password' => $secret]]], 'bind_password' => $secret],
        ]);
        $result = $this->getJson($path.'?action=updated&entity_type=execution_route_version')
            ->assertOk()->assertJsonCount(1, 'data')->assertDontSee($secret);
        $changes = collect($result->json('data.0.changes'))->keyBy('field');
        $this->assertSame('["tools"]', $changes['scopes']['after']);
        $this->assertSame('{"title":"新路线"}', $changes['fields']['after']);
        $this->assertStringContainsString('扳手', $changes['steps']['before']);
        $this->assertStringContainsString('量具', $changes['steps']['after']);
        $this->actingAs($this->actor('Operator'))->getJson($path)->assertForbidden();
    }

    public function test_malformed_and_overflowing_scalar_int_route_params_return_404_instead_of_500(): void
    {
        $admin = $this->actor('Admin');
        $overflow = '999999999999999999999';

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/trash/materials/abc/restore')->assertNotFound();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/trash/materials/{$overflow}/restore")->assertNotFound();
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/lot/preview/abc')->assertNotFound();
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/lot/preview/{$overflow}")->assertNotFound();
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/process-templates/abc/qc-templates')->assertNotFound();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/process-templates/{$overflow}/qc-templates", [])->assertNotFound();

        $this->actingAs($admin, 'web')
            ->post("/admin/trash/materials/{$overflow}/restore")->assertNotFound();
    }

    public function test_web_login_csrf_419_and_roleless_login_fallback_return_chinese_and_avoid_403(): void
    {
        $this->withMiddleware(ValidateCsrfToken::class);
        $this->app->instance(ValidateCsrfToken::class, new class($this->app, $this->app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $this->postJson('/login', ['username' => 'x', 'password' => 'y'])
            ->assertStatus(419)
            ->assertExactJson(['message' => '会话已过期，请刷新页面后重试。']);
        $this->post('/login', ['username' => 'x', 'password' => 'y'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('session');

        $roleless = User::factory()->create(['username' => 'qa-roleless', 'password' => Hash::make('Secret!2026')]);
        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/login', ['username' => $roleless->username, 'password' => 'Secret!2026'])
            ->assertRedirect('/mes/settings');
        $this->actingAs($roleless, 'web')
            ->getJson(route('operator.select-line'))
            ->assertForbidden()
            ->assertExactJson(['message' => '您没有执行此操作的权限。']);
    }
}
