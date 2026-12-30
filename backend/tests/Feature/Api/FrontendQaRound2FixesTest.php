<?php

namespace Tests\Feature\Api;

use App\Models\AdDirectoryConfig;
use App\Models\AuditLog;
use App\Models\LabelTemplate;
use App\Models\Material;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ad\LdapTransportInterface;
use App\Support\SoftDeleteRegistry;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FrontendQaRound2FixesTest extends TestCase
{
    use RefreshDatabase;

    private const AD = '/api/mes/v1/settings/ad-directory';

    private const LABELS = '/api/collections/label_templates';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Role::findOrCreate('Admin', 'web');
        Role::findOrCreate('Operator', 'web');
        $this->admin = User::factory()->admin()->create();
    }

    private function certificate(): string
    {
        static $pem = null;
        if ($pem === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            $csr = openssl_csr_new(['commonName' => 'directory.example.invalid'], $key);
            openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $pem);
        }

        return trim($pem);
    }

    private function restoredDirectory(string ...$unreadable): AdDirectoryConfig
    {
        $record = AdDirectoryConfig::create([
            'tenant_key' => 0, 'is_enabled' => true, 'server' => 'ldaps://directory.example.invalid',
            'base_dn' => 'DC=example,DC=invalid', 'bind_dn' => 'CN=Reader,DC=example,DC=invalid',
            'bind_password' => Str::random(32), 'ca_cert_pem' => $this->certificate(),
            'last_test_ok' => true, 'last_tested_at' => now(), 'last_test_summary' => ['ok' => true],
        ]);
        // Reproduce a restore from a different installation without changing the running app's key.
        $cipher = config('app.cipher');
        $previous = new Encrypter(Encrypter::generateKey($cipher), $cipher);
        $raw = [];
        foreach ($unreadable as $field) {
            $raw[$field] = $previous->encryptString($record->getAttribute($field));
        }
        DB::table('ad_directory_configs')->where('id', $record->id)->update($raw);

        return $record->refresh();
    }

    public function test_restored_password_never_uses_platform_defaults_and_unsafe_targets_fail_first(): void
    {
        $record = $this->restoredDirectory('bind_password');
        config([
            'ad.server' => $record->server, 'ad.bind_dn' => $record->bind_dn,
            'ad.ca_cert_pem' => $this->certificate(), 'ad.bind_password' => Str::random(32),
        ]);
        $this->mock(LdapTransportInterface::class)->shouldNotReceive('snapshot');
        $this->actingAs($this->admin)->getJson(self::AD)->assertOk()
            ->assertJsonPath('data.config.credentials_unreadable', true)
            ->assertJsonPath('data.config.has_bind_password', false)
            ->assertJsonPath('data.config.has_ca_cert_pem', true)
            ->assertJsonMissingPath('data.config.bind_password')->assertJsonMissingPath('data.config.ca_cert_pem')
            ->assertDontSee($record->getRawOriginal('bind_password'), false)->assertDontSee('BEGIN CERTIFICATE');

        foreach (['ldap://127.0.0.1', 'ldaps://[::1]', "ldaps://directory\0.example.invalid"] as $server) {
            $draft = ['server' => $server, 'use_starttls' => str_starts_with($server, 'ldap://')];
            foreach ([true, false] as $enabled) {
                $this->putJson(self::AD.'/config', $draft + ['is_enabled' => $enabled])
                    ->assertUnprocessable()->assertJsonValidationErrors('server')->assertJsonMissingPath('errors.bind_password');
            }
            foreach (['test-connection', 'ous'] as $action) {
                $this->postJson(self::AD.'/'.$action, $draft)->assertUnprocessable()
                    ->assertJsonValidationErrors('server')->assertJsonMissingPath('errors.bind_password');
            }
        }
        $this->postJson(self::AD.'/test-connection', ['server' => $record->server.':636', 'port' => 1636])
            ->assertUnprocessable()->assertJsonValidationErrors('server')->assertJsonMissingPath('errors.bind_password');
        $this->putJson(self::AD.'/config', ['bind_password' => '  '])->assertUnprocessable()
            ->assertJsonValidationErrors(['bind_password' => '已保存的只读服务账号密码无法解密，请重新填写后再保存。']);
        $this->postJson(self::AD.'/test-connection')->assertUnprocessable()
            ->assertJsonValidationErrors(['bind_password' => '已保存的只读服务账号密码无法解密，请重新填写后再测试连接。']);
        $this->assertSame($record->getRawOriginal(), $record->fresh()->getRawOriginal());

        $this->putJson(self::AD.'/config', ['is_enabled' => false, 'server' => ''])->assertOk()
            ->assertJsonPath('data.config.credentials_unreadable', false)->assertJsonPath('data.config.has_bind_password', false);
        $this->assertNull($record->fresh()->getRawOriginal('bind_password'));
        $this->assertSame($record->getRawOriginal('ca_cert_pem'), $record->fresh()->getRawOriginal('ca_cert_pem'));
    }

    public function test_replacement_credentials_can_be_tested_then_saved_and_reused_without_disclosure(): void
    {
        $record = $this->restoredDirectory('bind_password', 'ca_cert_pem');
        $replacement = ['bind_password' => Str::random(32), 'ca_cert_pem' => $this->certificate()];
        $this->mock(LdapTransportInterface::class)->shouldReceive('snapshot')->twice()
            ->withArgs(fn ($config, $countsOnly) => $countsOnly && $config->bindPassword === $replacement['bind_password']
                && $config->caCertPem === $replacement['ca_cert_pem'])
            ->andReturn(['ous' => [], 'users' => []]);
        $this->actingAs($this->admin)->getJson(self::AD)->assertOk()
            ->assertJsonPath('data.config.credentials_unreadable', true)
            ->assertJsonPath('data.config.has_bind_password', false)->assertJsonPath('data.config.has_ca_cert_pem', false);
        $this->postJson(self::AD.'/test-connection', $replacement)->assertOk()->assertJsonPath('data.ok', true);
        $this->assertSame($record->getRawOriginal(), $record->fresh()->getRawOriginal());

        $this->putJson(self::AD.'/config', $replacement)->assertOk()
            ->assertJsonPath('data.config.credentials_unreadable', false)
            ->assertJsonPath('data.config.has_bind_password', true)->assertJsonPath('data.config.has_ca_cert_pem', true)
            ->assertJsonPath('data.config.last_test_summary', null)
            ->assertDontSee($replacement['bind_password'])->assertDontSee('BEGIN CERTIFICATE');
        $saved = $record->fresh();
        $this->putJson(self::AD.'/config', ['bind_password' => '', 'ca_cert_pem' => ''])->assertOk();
        foreach ($replacement as $field => $value) {
            $this->assertSame($value, $saved->getAttribute($field));
            $this->assertNotSame($value, $saved->getRawOriginal($field));
            $this->assertSame($saved->getRawOriginal($field), $record->fresh()->getRawOriginal($field));
        }
        $this->postJson(self::AD.'/test-connection')->assertOk();
        $this->assertTrue($record->fresh()->last_test_ok);
        $audit = AuditLog::where('action', 'ad_config_updated')->get()->toJson();
        $this->assertStringNotContainsString($replacement['bind_password'], $audit);
        $this->assertStringNotContainsString('BEGIN CERTIFICATE', $audit);
    }

    public function test_damaged_ca_is_independent_and_cannot_silently_change_the_trust_boundary(): void
    {
        $record = $this->restoredDirectory('ca_cert_pem');
        $this->mock(LdapTransportInterface::class)->shouldNotReceive('snapshot');
        $this->actingAs($this->admin)->getJson(self::AD)->assertOk()
            ->assertJsonPath('data.config.credentials_unreadable', true)
            ->assertJsonPath('data.config.has_bind_password', true)->assertJsonPath('data.config.has_ca_cert_pem', false);
        $this->postJson(self::AD.'/test-connection')->assertUnprocessable()->assertJsonValidationErrors('ca_cert_pem');
        $this->putJson(self::AD.'/config', ['clear_ca_cert_pem' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('bind_password');
        $this->putJson(self::AD.'/config', ['is_enabled' => false, 'clear_ca_cert_pem' => true])->assertOk()
            ->assertJsonPath('data.config.credentials_unreadable', false);
        $this->assertNull($record->fresh()->getRawOriginal('ca_cert_pem'));
        $this->assertNull($record->fresh()->getRawOriginal('bind_password'));
    }

    public function test_invalid_saved_policy_still_returns_safe_directory_display_fields(): void
    {
        $record = $this->restoredDirectory('bind_password');
        DB::table('ad_directory_configs')->where('id', $record->id)
            ->update(['allowed_dept_prefixes' => json_encode(['invalid' => '测试'])]);
        $this->actingAs($this->admin)->getJson(self::AD)->assertOk()
            ->assertJsonPath('data.config.config_source', 'database')
            ->assertJsonPath('data.config.credentials_unreadable', true)
            ->assertJsonPath('data.config.has_bind_password', false)->assertJsonPath('data.config.has_ca_cert_pem', true)
            ->assertJsonMissingPath('data.config.bind_password')->assertJsonMissingPath('data.config.ca_cert_pem');
    }

    public function test_admin_shipments_accept_chinese_plates_and_reject_invalid_or_oversize_edits(): void
    {
        $this->actingAs($this->admin)->withSession(['locale' => 'zh-CN']);
        $header = ['shipment_no' => 'QA-PLATE'];
        $this->postJson('/admin/shipments', $header + ['vehicle_no' => '粤B 12345', 'items_text' => 'PAL-1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $shipment = Shipment::where('shipment_no', $header['shipment_no'])->sole();
        $this->assertSame('粤B 12345', $shipment->vehicle_no);
        $url = '/admin/shipments/'.$shipment->id;
        $limit = '粤'.str_repeat('B', 63);
        foreach (['鲁Y-12345', '粤B·12345', $limit] as $plate) {
            $this->putJson($url, $header + ['vehicle_no' => $plate])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($plate, $shipment->fresh()->vehicle_no);
        }
        foreach (['粤B@123', '-鲁Y', '<script>'] as $invalid) {
            $this->putJson($url, $header + ['vehicle_no' => $invalid])->assertUnprocessable()
                ->assertJsonValidationErrors(['vehicle_no' => '请填写有效的车牌号，最多 64 个字符。']);
        }
        $this->putJson($url, $header + ['vehicle_no' => $limit.'1'])->assertUnprocessable()
            ->assertJsonValidationErrors(['vehicle_no' => '车牌号 最多可输入 64 个字符。']);
        $this->assertSame($limit, $shipment->fresh()->vehicle_no);
    }

    public function test_audit_page_and_export_redact_nested_values_and_list_only_own_distinct_actions(): void
    {
        $secret = Str::random(32);
        $entry = AuditLog::create([
            'user_id' => $this->admin->id, 'action' => 'updated',
            'before_state' => ['password' => $secret, 'fields' => [['pin' => $secret, 'title' => '原名称']]],
            'after_state' => ['secret' => $secret, 'fields' => [['api_key' => $secret, 'token' => $secret, 'title' => '新名称']]],
        ]);
        foreach (['login', 'login', 'ad_config_updated'] as $action) {
            AuditLog::create(['action' => $action, 'after_state' => ['bind_password' => $secret]]);
        }
        AuditLog::create(['tenant_id' => Tenant::factory()->create()->id, 'action' => 'foreign_action']);
        $this->actingAs($this->admin)->get('/admin/audit-logs?action=updated')->assertOk()->assertDontSee($secret)
            ->assertInertia(fn (Assert $page) => $page->component('admin/AuditLogs')
                ->where('actions', ['ad_config_updated', 'login', 'updated'])->has('auditLogs.data', 1)
                ->where('auditLogs.data.0.before_state.password', '[REDACTED]')
                ->where('auditLogs.data.0.before_state.fields.0.pin', '[REDACTED]')
                ->where('auditLogs.data.0.before_state.fields.0.title', '原名称')
                ->where('auditLogs.data.0.after_state.secret', '[REDACTED]')
                ->where('auditLogs.data.0.after_state.fields.0.api_key', '[REDACTED]')
                ->where('auditLogs.data.0.after_state.fields.0.token', '[REDACTED]')
                ->where('auditLogs.data.0.after_state.fields.0.title', '新名称'));
        $this->get('/admin/audit-logs?action=login')->assertOk()->assertDontSee($secret)
            ->assertInertia(fn (Assert $page) => $page->has('auditLogs.data', 2)
                ->where('auditLogs.data.0.before_state', null)
                ->where('auditLogs.data.0.after_state.bind_password', '[REDACTED]'));
        $csv = $this->get('/admin/audit-logs/export')->assertOk()->streamedContent();
        $this->assertStringNotContainsString($secret, $csv);
        $this->assertStringNotContainsString('foreign_action', $csv);
        $this->assertStringContainsString('[REDACTED]', $csv);
        $this->assertStringContainsString('新名称', $csv);
        $this->assertSame($secret, $entry->fresh()->before_state['password']);
    }

    public function test_audit_date_bounds_include_the_entire_day_in_both_page_and_csv(): void
    {
        foreach (['2026-01-13 23:59:59', '2026-01-14 00:00:00', '2026-01-14 23:59:59', '2026-01-15 00:00:00'] as $i => $time) {
            AuditLog::forceCreate([
                'user_id' => $this->admin->id, 'action' => 'updated', 'entity_type' => User::class,
                'entity_id' => $i + 1, 'created_at' => $time,
            ]);
        }
        $this->actingAs($this->admin);
        foreach ([
            'start_date=2026-01-14' => [4, 3, 2],
            'end_date=2026-01-14' => [3, 2, 1],
            'start_date=2026-01-14&end_date=2026-01-14' => [3, 2],
        ] as $query => $ids) {
            $rows = $this->get('/admin/audit-logs?'.$query)->assertOk()->inertiaProps('auditLogs.data');
            $this->assertSame($ids, array_column($rows, 'entity_id'));
            $csv = $this->get('/admin/audit-logs/export?'.$query)->assertOk()->streamedContent();
            $lines = array_slice(explode("\r\n", trim($csv)), 1);
            $this->assertSame(array_map(fn ($id) => 'User #'.$id, $ids),
                array_map(fn ($line) => str_getcsv($line, escape: '')[2], $lines));
        }
        foreach (['/admin/audit-logs', '/admin/audit-logs/export'] as $url) {
            $this->getJson($url.'?end_date=2026-02-30')->assertUnprocessable()->assertJsonValidationErrors('end_date');
        }
    }

    public function test_label_snapshot_localizes_exact_defaults_without_changing_stored_or_custom_names(): void
    {
        $template = ['fields_config' => [], 'type' => 'carton', 'name' => 'Standard Carton', 'is_default' => true];
        $carton = LabelTemplate::create($template);
        $custom = LabelTemplate::create(['name' => 'Standard Pallet XL', 'type' => 'pallet'] + $template);
        $copy = LabelTemplate::create(['is_default' => false] + $template);
        $foreign = LabelTemplate::create(['tenant_id' => Tenant::factory()->create()->id] + $template);
        $deleted = LabelTemplate::create(['name' => '已删除', 'is_default' => false] + $template);
        $deleted->delete();

        $response = $this->actingAs($this->admin)->withSession(['locale' => 'zh-CN'])->getJson(self::LABELS)->assertOk();
        $names = array_column($response->json('rows'), 'name', 'id');
        $this->assertSame('标准箱标签', $names[$carton->id]);
        $this->assertSame($carton->fresh()->name, $names[$carton->id]);
        $this->assertSame('Standard Pallet XL', $names[$custom->id]);
        $this->assertSame('Standard Carton', $names[$copy->id]);
        $this->assertArrayNotHasKey($foreign->id, $names);
        $this->assertArrayNotHasKey($deleted->id, $names);
        $english = $this->withSession(['locale' => 'en'])->getJson(self::LABELS)->assertOk()->json('rows');
        $this->assertSame('Standard Carton', array_column($english, 'name', 'id')[$carton->id]);
        $this->assertDatabaseHas('label_templates', ['id' => $carton->id, 'name' => 'Standard Carton']);
    }

    public function test_filtered_trash_retains_all_type_labels_and_only_own_rows(): void
    {
        $own = Material::factory()->create();
        $own->delete();
        Material::factory()->create(['tenant_id' => Tenant::factory()->create()->id])->delete();
        $this->actingAs($this->admin)->get('/admin/trash?type=materials')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/trash/Index')
                ->where('selectedType', 'materials')->has('items', 1)->where('items.0.id', $own->id)
                ->where('counts.materials', 1)->has('typeLabels', count(SoftDeleteRegistry::all()))
                ->where('typeLabels.materials', '物料')->where('typeLabels.label_templates', '标签模板')
                ->where('typeLabels.users', '用户账号'));
        $this->get('/admin/trash?type=unknown')->assertNotFound();
    }

    public function test_sessionless_error_uses_system_language_and_offline_html_while_api_errors_stay_json(): void
    {
        $this->app['env'] = 'production';
        config(['app.locale' => 'en', 'app.debug' => false]);
        DB::table('system_settings')->updateOrInsert(['key' => 'language'], ['value' => json_encode('zh_cn')]);
        $this->get('/admin/qa-missing-page')->assertNotFound()
            ->assertDontSee('fonts.googleapis.com', false)->assertDontSee('fonts.gstatic.com', false)
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 404)->missing('auth')
                ->where('locale', 'zh-CN')->where('translations.Page not found', '页面不存在'));
        $this->getJson('/api/v1/qa-missing-page')->assertNotFound()->assertHeaderMissing('X-Inertia')
            ->assertJsonMissingPath('props.translations');
    }

    public function test_sessionless_error_falls_back_to_config_when_system_language_is_unknown(): void
    {
        $this->app['env'] = 'production';
        config(['app.locale' => 'zh-CN']);
        DB::table('system_settings')->updateOrInsert(['key' => 'language'], ['value' => json_encode('unknown')]);
        $response = $this->get('/qa-missing-page')->assertNotFound();
        $this->assertSame('zh-CN', $response->inertiaProps('locale'));
        $this->assertSame('异常类型与报废原因代码。', $response->inertiaProps('translations')['Issues and scrap reason codes.']);
        $this->assertSame('编码', __('validation.attributes.code'));
    }

    public function test_guests_and_operators_cannot_access_protected_administration_data(): void
    {
        $urls = [self::AD, self::LABELS, '/admin/audit-logs', '/admin/audit-logs/export', '/admin/trash'];
        foreach ($urls as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        $this->actingAs(User::factory()->operator()->create());
        foreach ($urls as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->putJson(self::AD.'/config', ['is_enabled' => false])->assertForbidden();
        $this->postJson('/admin/shipments', ['vehicle_no' => '粤B 12345'])->assertForbidden();
        $this->assertDatabaseCount('ad_directory_configs', 0);
        $this->assertDatabaseCount('shipments', 0);
    }
}
