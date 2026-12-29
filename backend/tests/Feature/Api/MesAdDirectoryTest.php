<?php

namespace Tests\Feature\Api;

use App\Models\AdDirectoryConfig;
use App\Models\AdSyncRun;
use App\Models\AuditLog;
use App\Models\Line;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Ad\AdDirectoryException;
use App\Services\Ad\AdDirectoryService;
use App\Services\Ad\LdapTransportInterface;
use App\Services\Auth\AuthService;
use App\Services\Auth\CredentialAuthenticator;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StepCrew;
use App\Services\Execution\UnitQualitySignature;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesAdDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/settings/ad-directory';

    private const DN = 'OU=制造,OU=集团,DC=example,DC=invalid';

    private static ?string $pem = null;

    private MockInterface $ldap;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Operator', 'Admin', 'After Sales', 'Supervisor'] as $name) {
            Role::findOrCreate($name, 'web');
        }
        $this->admin = User::factory()->admin()->create(['username' => 'factory-admin']);
        $this->ldap = $this->mock(LdapTransportInterface::class);
        if (! self::$pem) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            $csr = openssl_csr_new(['commonName' => 'ad.example.invalid'], $key);
            openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $pem);
            self::$pem = $pem;
        }
    }

    private function settings(): array
    {
        return ['is_enabled' => true, 'server' => 'ldaps://ad.example.invalid', 'bind_dn' => 'CN=Reader,DC=example,DC=invalid',
            'base_dn' => 'DC=example,DC=invalid', 'ca_cert_pem' => self::$pem, 'bind_password' => ' '.Str::random(24).' ',
            'default_role_name' => 'Operator', 'strip_ou_prefix' => '集团'];
    }

    private function enable(array $values = []): AdDirectoryConfig
    {
        return AdDirectoryConfig::create($values + $this->settings() + ['tenant_key' => 0])->refresh();
    }

    private function employee(string $no = 'E1001', string $account = 'entry-a', int $uac = 512): array
    {
        return ['employeeID' => $no, 'sAMAccountName' => $account, 'displayName' => '测试员工',
            'userAccountControl' => (string) $uac, 'distinguishedName' => 'CN='.$account.','.self::DN,
            'manager' => 'CN=测试主管,'.self::DN, 'title' => '装配', 'mail' => $account.'@example.invalid'];
    }

    private function snapshot(array $users): array
    {
        return ['ous' => [['distinguishedName' => self::DN, 'objectGUID' => hex2bin('33221100554477668899aabbccddeeff')]],
            'users' => $users];
    }

    private function adUser(array $values = []): User
    {
        return User::factory()->create($values + ['auth_source' => 'ad', 'employee_no' => 'E1001', 'ad_account' => 'entry-a'])->refresh();
    }

    public function test_every_route_requires_a_web_admin_and_rejects_undeclared_fields(): void
    {
        $routes = [['GET', ''], ['PUT', '/config'], ['POST', '/test-connection'], ['POST', '/ous'], ['POST', '/sync'],
            ['POST', '/apply-role-rules'],
            ['GET', '/users'], ['PATCH', '/users/1'], ['GET', '/runs']];
        foreach ($routes as [$method, $path]) {
            $this->json($method, self::API.$path)->assertUnauthorized();
        }
        $this->actingAs(User::factory()->operator()->create());
        foreach ($routes as [$method, $path]) {
            $this->json($method, self::API.$path)->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create(['account_type' => 'workstation']));
        foreach ($routes as [$method, $path]) {
            $this->json($method, self::API.$path)->assertForbidden();
        }
        $this->actingAs($this->admin);
        foreach ($routes as [$method, $path]) {
            $this->json($method, self::API.$path, ['tenant_id' => 1])->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
        }
    }

    #[TestWith(['env'])]
    #[TestWith(['file'])]
    public function test_tenant_never_inherits_platform_directory_policy_or_bind_secret(string $source): void
    {
        $platform = $this->settings() + ['login_access_policy' => 'dept_whitelist',
            'allowed_dept_prefixes' => ['示例制造部'], 'default_line_assignment' => 'all_lines'];
        $file = null;
        try {
            if ($source === 'file') {
                $file = tempnam(sys_get_temp_dir(), 'ad-platform-');
                chmod($file, 0600);
                file_put_contents($file, json_encode($platform, JSON_THROW_ON_ERROR));
                config(['ad.config_path' => $file]);
            } else {
                config(['ad' => array_replace(config('ad'), $platform)]);
            }
            $directory = app(AdDirectoryService::class);
            $this->assertSame($source, $directory->publicConfig(null)['config_source']);
            $this->assertTrue($directory->enabled(null));
            $tenant = Tenant::factory()->create();
            $admin = User::factory()->admin()->create(['tenant_id' => $tenant->id]);
            $this->ldap->shouldNotReceive('snapshot');
            $this->ldap->shouldNotReceive('findEmployee');
            $this->actingAs($admin)->getJson(self::API)->assertOk()
                ->assertJsonPath('data.config.config_source', 'unconfigured')->assertJsonPath('data.config.is_enabled', false)
                ->assertJsonPath('data.config.server', '')->assertJsonPath('data.config.base_dn', '')
                ->assertJsonPath('data.config.bind_dn', '')->assertJsonPath('data.config.ca_file', '')
                ->assertJsonPath('data.config.has_bind_password', false)->assertJsonPath('data.config.has_ca_cert_pem', false);
            $this->assertFalse($directory->enabled($tenant->id));
            $this->getJson('/api/mes/v1/csrf-token')->assertOk()->assertJsonPath('data.ad_enabled', false);
            $policy = $directory->loginPolicy($tenant->id, withMappings: true);
            $this->assertSame([], $policy['allowed_dept_prefixes']);
            $this->assertSame('none', $policy['default_line_assignment']);
            foreach (['ous', 'test-connection', 'sync'] as $operation) {
                $this->postJson(self::API.'/'.$operation)->assertStatus(503)->assertJsonPath('code', 'AD_UNCONFIGURED');
            }
            $this->putJson(self::API.'/config', ['is_enabled' => true])->assertUnprocessable();
            $this->putJson(self::API.'/config', ['sync_cron' => '0 4 * * *'])->assertOk()
                ->assertJsonPath('data.config.server', '')->assertJsonPath('data.config.has_bind_password', false);

            // A tenant row with exactly the same trust boundary still needs its own password.
            unset($platform['bind_password']);
            AdDirectoryConfig::where('tenant_id', $tenant->id)->sole()->update($platform);
            $this->getJson(self::API)->assertOk()->assertJsonPath('data.config.config_source', 'database')
                ->assertJsonPath('data.config.has_bind_password', false);
            foreach (['ous', 'test-connection', 'sync'] as $operation) {
                $this->postJson(self::API.'/'.$operation)->assertStatus(503)->assertJsonPath('code', 'AD_UNCONFIGURED');
            }
            config(['ad.config_path' => 'invalid.json']);
            $this->postJson(self::API.'/ous')->assertStatus(503)->assertJsonPath('code', 'AD_UNCONFIGURED');
            $this->expectException(AdDirectoryException::class);
            $directory->authenticateByEmployeeNo($this->adUser(['tenant_id' => $tenant->id]), Str::random(24));
        } finally {
            if ($file) {
                unlink($file);
            }
        }
    }

    public function test_only_platform_admins_can_submit_a_ca_file_and_tenant_pem_still_works(): void
    {
        $settings = $this->settings();
        $path = tempnam(sys_get_temp_dir(), 'ad-ca-');
        try {
            file_put_contents($path, self::$pem);
            $this->actingAs($this->admin)->putJson(self::API.'/config', ['ca_file' => $path, 'ca_cert_pem' => null] + $settings)
                ->assertOk()->assertJsonPath('data.config.ca_file', $path);
            $tenant = Tenant::factory()->create();
            $this->actingAs(User::factory()->admin()->create(['tenant_id' => $tenant->id]));
            foreach ([['PUT', 'config'], ['POST', 'test-connection'], ['POST', 'ous']] as [$method, $operation]) {
                $this->json($method, self::API.'/'.$operation, ['ca_file' => $path] + $settings)
                    ->assertUnprocessable()->assertJsonValidationErrors(['ca_file' => '仅单机平台管理员可配置服务器证书文件路径，请改用 PEM 证书内容。']);
            }
            $this->putJson(self::API.'/config', ['ca_file' => ''] + $settings)->assertOk()
                ->assertJsonPath('data.config.ca_file', '')->assertJsonPath('data.config.has_ca_cert_pem', true);
            $this->ldap->shouldReceive('snapshot')->once()->withArgs(fn ($config, $only) => $only && $config->bindPassword === $settings['bind_password'])
                ->andReturn($this->snapshot([]));
            $this->postJson(self::API.'/ous')->assertOk()->assertJsonCount(1, 'data.items');
        } finally {
            unlink($path);
        }
    }

    public function test_role_mapping_rejects_privileged_roles_invalid_conditions_and_cross_tenant_or_inactive_lines(): void
    {
        $foreign = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $inactive = Line::factory()->create(['is_active' => false]);
        $deleted = Line::factory()->create();
        $deleted->delete();
        $rule = ['name' => '生产主管', 'dept_prefix' => '制造部', 'role_name' => 'Supervisor'];
        $this->actingAs($this->admin);
        $url = self::API.'/config';
        foreach ([['name' => ' '], ['name' => str_repeat('a', 101)], ['name' => "a\0b"], ['dept_prefix' => ' / ', 'title_keywords' => [' ']],
            ['title_keywords' => array_fill(0, 31, '工艺')], ['title_keywords' => [str_repeat('a', 101)]], ['dept_prefix' => str_repeat('a', 513)],
            ['role_name' => 'Admin'], ['role_name' => 'After Sales'], ['role_name' => 'Missing'], ['workbench_permissions' => ['forbidden']],
            ['unexpected' => []], ['line_ids' => [true]], ['line_ids' => [$foreign->id]], ['line_ids' => [$deleted->id]], ['line_ids' => [$inactive->id]]] as $change) {
            $this->putJson($url, ['role_mapping_rules' => [$change + $rule]])->assertUnprocessable();
        }
        $this->putJson($url, ['role_mapping_rules' => array_fill(0, 101, $rule)])->assertUnprocessable()->assertJsonValidationErrors('role_mapping_rules');
        $this->putJson($url, ['default_workbench_permissions' => ['forbidden'], 'default_line_assignment' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors(['default_workbench_permissions.0', 'default_line_assignment']);
        $this->putJson($url, ['default_line_assignment' => 'selected_lines', 'default_line_ids' => [$foreign->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('default_line_ids');
        $this->postJson(self::API.'/apply-role-rules', ['include_customized' => 'yes'])->assertUnprocessable();
        $this->assertDatabaseCount('ad_directory_configs', 0);
    }

    public function test_saving_mappings_replaces_only_managed_grants_and_active_tenant_lines_without_touching_admin_or_manual_accounts(): void
    {
        $record = $this->enable();
        $target = $this->adUser(['ad_dept_path' => '制造部/示例一厂', 'ad_title' => '工艺工程师']);
        $target->assignRole('Supervisor');
        $target->givePermissionTo(Permission::findOrCreate('execution.supervise', 'web'), Permission::findOrCreate('unrelated grant', 'web'));
        $other = $this->adUser(['employee_no' => 'E1002', 'ad_account' => 'entry-b', 'ad_dept_path' => '制造部门', 'ad_title' => '工艺工程师']);
        $custom = $this->adUser(['employee_no' => 'E1003', 'ad_account' => 'entry-c', 'ad_rights_customized' => true]);
        $admin = $this->adUser(['employee_no' => 'E1004', 'ad_account' => 'entry-d']);
        $admin->assignRole('Admin');
        $disabled = $this->adUser(['employee_no' => 'E1005', 'ad_account' => 'entry-e', 'ad_disabled' => true]);
        $tenant = Tenant::factory()->create();
        $outside = $this->adUser(['employee_no' => 'E1006', 'ad_account' => 'entry-f', 'tenant_id' => $tenant->id]);
        $first = Line::factory()->create();
        $second = Line::factory()->create();
        Line::factory()->create(['is_active' => false]);
        Line::factory()->create(['tenant_id' => $tenant->id]);
        $target->lines()->attach($second);
        $rule = ['name' => '工艺工程师', 'dept_prefix' => ' /制造部/ ', 'title_keywords' => ['工艺工程师', '工艺工程师'],
            'role_name' => 'Operator', 'workbench_permissions' => ['view work orders', 'execution.engineer', 'view work orders'],
            'line_ids' => [$first->id, $first->id]];
        $this->actingAs($this->admin)->putJson(self::API.'/config', ['default_role_name' => 'Supervisor',
            'default_workbench_permissions' => ['execution.supervise'], 'default_line_assignment' => 'all_lines', 'role_mapping_rules' => [$rule]])
            ->assertOk()->assertJsonPath('data.config.has_bind_password', true)
            ->assertJsonPath('data.config.role_mapping_rules.0.title_keywords', ['工艺工程师'])
            ->assertJsonPath('data.config.role_mapping_rules.0.dept_prefix', '制造部')
            ->assertJsonPath('data.config.role_mapping_rules.0.line_ids', [$first->id]);
        $this->assertSame($record->getRawOriginal('bind_password'), $record->fresh()->getRawOriginal('bind_password'));
        $this->assertTrue($target->refresh()->hasExactRoles(['Operator']));
        $this->assertTrue($target->hasDirectPermission('unrelated grant'));
        $this->assertFalse($target->hasDirectPermission('execution.supervise'));
        $this->getJson(self::API.'/users')->assertOk()->assertJsonPath('data.items.0.ad_rights_customized', false)
            ->assertJsonPath('data.items.0.ad_matched_rule', '工艺工程师')->assertJsonPath('data.items.0.line_ids', [$first->id])
            ->assertJsonPath('data.items.0.workbench_permissions', ['execution.engineer', 'view work orders'])
            ->assertJsonPath('data.items.1.ad_matched_rule', null)->assertJsonPath('data.items.1.roles', ['Supervisor'])
            ->assertJsonPath('data.items.1.workbench_permissions', ['execution.supervise'])
            ->assertJsonPath('data.items.1.line_ids', [$first->id, $second->id]);
        $this->assertTrue($admin->refresh()->hasExactRoles(['Admin']));
        foreach ([$custom, $disabled, $outside] as $skipped) {
            $this->assertCount(0, $skipped->roles);
        }
        $audit = AuditLog::where('action', 'ad_config_updated')->latest('id')->firstOrFail()->after_state;
        $this->assertSame(2, $audit['applied_count']);
        $this->assertSame('工艺工程师', $audit['role_mapping_rules'][0]['name']);
        $this->assertArrayNotHasKey('bind_password', $audit);
        $this->assertArrayNotHasKey('ca_cert_pem', $audit);
        $this->putJson(self::API.'/config', ['default_line_assignment' => 'selected_lines', 'default_line_ids' => [$second->id],
            'role_mapping_rules' => []])->assertOk();
        $this->assertSame([$second->id], $target->refresh()->lines->modelKeys());
        $this->assertSame([$second->id], $other->refresh()->lines->modelKeys());
        $this->assertNull($target->ad_matched_rule);
        $this->assertTrue($target->hasDirectPermission('unrelated grant'));
        $this->assertFalse($target->hasDirectPermission('execution.engineer'));
    }

    public function test_batch_recalculation_requires_explicit_opt_in_to_replace_customizations_and_always_protects_administrators(): void
    {
        $this->enable(['default_role_name' => 'Supervisor', 'default_workbench_permissions' => ['execution.supervise']]);
        $regular = $this->adUser();
        $custom = $this->adUser(['employee_no' => 'E1002', 'ad_account' => 'entry-b', 'ad_rights_customized' => true]);
        $admin = $this->adUser(['employee_no' => 'E1003', 'ad_account' => 'entry-c', 'ad_rights_customized' => true]);
        $admin->assignRole('Admin');
        $admin->givePermissionTo(Permission::findOrCreate('execution.engineer', 'web'));
        $admin->lines()->attach($line = Line::factory()->create());
        $disabled = $this->adUser(['employee_no' => 'E1004', 'ad_account' => 'entry-d', 'ad_disabled' => true, 'ad_rights_customized' => true]);
        $this->adUser(['employee_no' => 'E1005', 'ad_account' => 'entry-e', 'tenant_id' => Tenant::factory()->create()->id]);
        $url = self::API.'/apply-role-rules';
        $this->actingAs($this->admin)->postJson($url)->assertOk()->assertJsonPath('data.applied_count', 1)
            ->assertJsonPath('data.skipped_customized_count', 1)->assertJsonPath('data.skipped_admin_count', 1);
        $this->assertTrue($regular->refresh()->hasRole('Supervisor'));
        $this->assertTrue($custom->refresh()->ad_rights_customized);
        $this->postJson($url, ['include_customized' => true])->assertOk()->assertJsonPath('data.applied_count', 2)
            ->assertJsonPath('data.skipped_customized_count', 0)->assertJsonPath('data.skipped_admin_count', 1);
        $this->assertFalse($custom->refresh()->ad_rights_customized);
        $this->assertTrue($custom->hasDirectPermission('execution.supervise'));
        $this->assertTrue($disabled->refresh()->ad_rights_customized);
        $this->patchJson(self::API.'/users/'.$admin->id, ['reset_rights_to_rules' => true])->assertUnprocessable();
        $this->assertTrue($admin->refresh()->hasExactRoles(['Admin']));
        $this->assertTrue($admin->ad_rights_customized);
        $this->assertTrue($admin->hasDirectPermission('execution.engineer'));
        $this->assertSame([$line->id], $admin->lines->modelKeys());
        $this->assertSame(2, AuditLog::where('action', 'ad_role_rules_applied')->count());
    }

    public function test_ad_and_general_account_editors_preserve_login_only_changes_and_reset_only_requested_rights(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $line = Line::factory()->create();
        $this->enable(['role_mapping_rules' => [['name' => '工艺工程师', 'title_keywords' => ['工艺'], 'role_name' => 'Operator',
            'workbench_permissions' => ['execution.engineer'], 'line_ids' => [$line->id]]]]);
        $target = $this->adUser(['ad_title' => '工艺工程师']);
        $url = self::API.'/users/'.$target->id;
        $general = '/api/mes/v1/settings/users/'.$target->id;
        $reset = ['reset_rights_to_rules' => true];
        $this->actingAs($this->admin);
        foreach (['roles', 'role_ids', 'workbench_permissions', 'line_ids'] as $field) {
            $this->patchJson($url, $reset + [$field => []])->assertUnprocessable()->assertJsonValidationErrors('reset_rights_to_rules');
        }
        $this->patchJson($url, ['workbench_permissions' => ['forbidden']])->assertUnprocessable();
        $this->patchJson($url, ['workbench_permissions' => ['execution.engineer', 'execution.engineer']])->assertUnprocessable();
        $this->patchJson($url, ['roles' => ['After Sales'], 'workbench_permissions' => ['execution.engineer']])->assertUnprocessable();
        $this->patchJson($url, $reset)->assertOk()->assertJsonPath('data.user.ad_matched_rule', '工艺工程师');
        $this->patchJson($url, ['ad_login_override' => 'deny'])->assertOk()->assertJsonPath('data.user.ad_rights_customized', false);
        $this->patchJson($general, ['roles' => ['Operator'], 'workbench_permissions' => ['execution.engineer'], 'line_ids' => [$line->id]])
            ->assertOk()->assertJsonPath('data.ad_rights_customized', false);
        $this->patchJson($url, ['workbench_permissions' => ['view work orders', 'execution.supervise']])->assertOk()
            ->assertJsonPath('data.user.ad_rights_customized', true)->assertJsonPath('data.user.ad_matched_rule', null)
            ->assertJsonPath('data.user.workbench_permissions', ['execution.supervise', 'view work orders']);
        foreach ([['roles' => ['Supervisor']], ['workbench_permissions' => []], ['line_ids' => []]] as $change) {
            $this->patchJson($url, $reset)->assertOk()->assertJsonPath('data.user.ad_rights_customized', false)
                ->assertJsonPath('data.user.ad_matched_rule', '工艺工程师')->assertJsonPath('data.user.roles', ['Operator'])
                ->assertJsonPath('data.user.workbench_permissions', ['execution.engineer'])->assertJsonPath('data.user.line_ids', [$line->id])
                ->assertJsonPath('data.user.ad_login_override', 'deny')->assertJsonPath('data.user.workbench_login_enabled', false);
            $this->patchJson($general, $change)->assertOk()->assertJsonPath('data.ad_rights_customized', true)
                ->assertJsonPath('data.ad_matched_rule', null);
        }
    }

    public function test_sync_maps_new_and_linked_accounts_then_tracks_transfers_except_for_admins_and_manual_adjustments(): void
    {
        $line = Line::factory()->create();
        $this->enable(['role_mapping_rules' => [
            ['name' => '工艺工程师', 'dept_prefix' => '制造', 'title_keywords' => ['工艺'], 'role_name' => 'Operator',
                'workbench_permissions' => ['execution.engineer'], 'line_ids' => [$line->id]],
            ['name' => '生产主管', 'title_keywords' => ['主管'], 'role_name' => 'Supervisor', 'workbench_permissions' => ['execution.supervise']],
        ]]);
        $linked = User::factory()->create(['username' => 'E1002']);
        $admin = $this->adUser(['employee_no' => 'E1003', 'ad_account' => 'entry-c']);
        $admin->assignRole('Admin');
        $engineer = ['title' => '工艺工程师'] + $this->employee();
        $supervisor = ['title' => '生产主管'] + $this->employee();
        $second = ['title' => '工艺工程师'] + $this->employee('E1002', 'entry-b');
        $third = ['title' => '生产主管'] + $this->employee('E1003', 'entry-c');
        $this->ldap->shouldReceive('snapshot')->times(3)->andReturn(
            $this->snapshot([$engineer, $second, $third]), $this->snapshot([$supervisor, $second, $third]), $this->snapshot([$engineer]));
        $this->actingAs($this->admin)->postJson(self::API.'/sync')->assertOk()->assertJsonPath('data.run.created_count', 1)
            ->assertJsonPath('data.run.linked_count', 1);
        $person = User::where('employee_no', 'E1001')->firstOrFail();
        foreach ([$person, $linked->refresh()] as $user) {
            $this->assertSame('工艺工程师', $user->ad_matched_rule);
            $this->assertSame([$line->id], $user->lines->modelKeys());
            $this->assertTrue($user->hasDirectPermission('execution.engineer'));
        }
        $this->patchJson(self::API.'/users/'.$linked->id, ['roles' => ['Supervisor'], 'workbench_permissions' => [], 'line_ids' => []])->assertOk();
        app(AdDirectoryService::class)->syncDirectory(null, null, 'schedule');
        $this->assertTrue($admin->refresh()->hasExactRoles(['Admin']));
        $this->assertNull($admin->ad_matched_rule);
        $this->assertTrue($linked->refresh()->ad_rights_customized);
        $this->assertNull($linked->ad_matched_rule);
        $this->assertTrue($linked->hasRole('Supervisor'));
        $this->assertEmpty($linked->lines);
        $this->assertFalse($linked->hasDirectPermission('execution.engineer'));
        $this->assertTrue($person->refresh()->hasExactRoles(['Supervisor']));
        $this->assertSame('生产主管', $person->ad_matched_rule);
        $this->assertTrue($person->hasDirectPermission('execution.supervise'));
        $this->assertFalse($person->hasDirectPermission('execution.engineer'));
        $this->assertEmpty($person->lines);
        $line->update(['is_active' => false]);
        $this->postJson(self::API.'/sync')->assertOk();
        $this->assertSame('工艺工程师', $person->refresh()->ad_matched_rule);
        $this->assertEmpty($person->lines);
    }

    public function test_config_encryption_write_only_fields_strict_validation_and_draft_test(): void
    {
        $this->actingAs($this->admin)->getJson(self::API)->assertOk()->assertJsonPath('data.config.config_source', 'unconfigured');
        $values = $this->settings();
        foreach ([
            ['server' => 'ldap://ad.example.invalid'], ['ca_cert_pem' => null], ['port' => 65536], ['bind_password' => '  '],
            ['sync_cron' => '* * * * * *'], ['sync_cron' => '60 * * * *'], ['default_role_name' => 'Admin'],
            ['default_role_name' => 'After Sales'], ['default_role_name' => 'Missing'],
        ] as $invalid) {
            $this->putJson(self::API.'/config', $invalid + $values)->assertUnprocessable();
        }
        $this->putJson(self::API.'/config', ['port' => 65535] + $values)->assertOk()
            ->assertJsonPath('data.config.has_bind_password', true)->assertJsonPath('data.config.has_ca_cert_pem', true)
            ->assertJsonMissingPath('data.config.bind_password')->assertJsonMissingPath('data.config.ca_cert_pem');
        $record = AdDirectoryConfig::firstOrFail();
        $this->assertSame($values['bind_password'], $record->bind_password);
        $this->assertNotSame($values['bind_password'], $record->getRawOriginal('bind_password'));
        $this->assertNotSame(self::$pem, $record->getRawOriginal('ca_cert_pem'));
        $this->assertArrayNotHasKey('ca_cert_pem', $record->toArray());
        $this->putJson(self::API.'/config', ['bind_password' => '', 'ca_cert_pem' => '', 'port' => 65535])->assertOk();
        $this->assertSame($record->getRawOriginal('bind_password'), $record->fresh()->getRawOriginal('bind_password'));
        $this->ldap->shouldReceive('snapshot')->twice()->withArgs(fn ($config, $only) => $only && $config->bindPassword === $values['bind_password'])
            ->andReturn($this->snapshot([$this->employee(), $this->employee('', 'service'), $this->employee('E1002', 'entry-b', 514)]));
        $this->postJson(self::API.'/test-connection', ['bind_password' => '', 'ca_cert_pem' => ''])->assertOk()
            ->assertJsonPath('data.ou_count', 1)->assertJsonPath('data.sample_active_employees', 1);
        $this->assertNull($record->fresh()->last_tested_at);
        $this->postJson(self::API.'/test-connection')->assertOk()->assertJsonPath('data.protocol', 'ldaps');
        $this->assertTrue($record->fresh()->last_test_ok);
        $this->getJson(self::API)->assertOk()->assertJsonMissingPath('data.config.bind_password')
            ->assertJsonMissingPath('data.config.ca_cert_pem')->assertJsonPath('data.config.last_test_summary.ok', true);
        $this->putJson(self::API.'/config', ['is_enabled' => false, 'clear_ca_cert_pem' => true])->assertOk()
            ->assertJsonPath('data.config.has_ca_cert_pem', false);
        $audit = AuditLog::where('action', 'ad_config_updated')->get()->toJson();
        foreach (['bind_password', 'ca_cert_pem', 'BEGIN CERTIFICATE', trim($values['bind_password'])] as $secret) {
            $this->assertStringNotContainsString($secret, $audit);
        }
    }

    public function test_read_only_password_never_crosses_a_changed_trust_boundary_in_tests_or_saves(): void
    {
        $record = $this->enable();
        $this->actingAs($this->admin);
        $this->ldap->shouldNotReceive('snapshot');
        $message = '修改服务器、端口、加密方式、证书或只读账号时，必须重新填写只读账号密码。';
        foreach ([
            ['server' => 'ldaps://other.example.invalid'], ['port' => 1636], ['use_starttls' => true],
            ['tls_server_name' => 'other.example.invalid'], ['ca_file' => 'different.pem'],
            ['ca_cert_pem' => 'different'], ['clear_ca_cert_pem' => true], ['bind_dn' => 'CN=Other,DC=example,DC=invalid'],
        ] as $change) {
            $this->postJson(self::API.'/test-connection', $change + ['bind_password' => '  '])
                ->assertUnprocessable()->assertJsonValidationErrors(['bind_password' => $message]);
            $this->putJson(self::API.'/config', $change)->assertUnprocessable()->assertJsonValidationErrors(['bind_password' => $message]);
        }
        $this->assertSame($record->getRawOriginal('bind_password'), $record->fresh()->getRawOriginal('bind_password'));
        $this->putJson(self::API.'/config', ['is_enabled' => false, 'port' => 1636])->assertOk()
            ->assertJsonPath('data.config.has_bind_password', false);
        $this->assertNull($record->fresh()->getRawOriginal('bind_password'));
        $this->postJson(self::API.'/test-connection')->assertStatus(503)->assertJsonPath('code', 'AD_UNCONFIGURED');
        $this->putJson(self::API.'/config', ['is_enabled' => true])->assertUnprocessable();
    }

    public function test_equivalent_endpoints_and_query_changes_reuse_password_but_new_targets_need_new_credentials(): void
    {
        $record = $this->enable();
        $same = ['server' => 'LDAPS://AD.example.invalid:636', 'tls_server_name' => 'AD.example.invalid',
            'port' => '636', 'sync_base_dn' => self::DN, 'bind_password' => ''];
        $this->ldap->shouldReceive('snapshot')->once()->withArgs(fn ($config) => $config->bindPassword === $record->bind_password)
            ->andReturn($this->snapshot([]));
        $this->actingAs($this->admin)->postJson(self::API.'/test-connection', $same)->assertOk();
        $this->putJson(self::API.'/config', $same)->assertOk();
        $this->assertSame($record->getRawOriginal('bind_password'), $record->fresh()->getRawOriginal('bind_password'));
        $password = Str::random(32);
        $this->putJson(self::API.'/config', ['server' => 'ldaps://other.example.invalid', 'bind_password' => $password])->assertOk();
        $this->assertSame($password, $record->fresh()->bind_password);
    }

    public function test_external_secrets_require_an_identical_saved_boundary_and_cleared_ca_is_not_restored(): void
    {
        $values = $this->settings();
        config(['ad' => array_replace(config('ad'), $values)]);
        $this->ldap->shouldNotReceive('snapshot');
        $this->actingAs($this->admin)->postJson(self::API.'/test-connection', ['port' => 1636])
            ->assertUnprocessable()->assertJsonValidationErrors('bind_password');
        $record = $this->enable(['bind_password' => null, 'port' => 1636]);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.config.has_bind_password', false);
        $this->postJson(self::API.'/test-connection')->assertStatus(503);
        $record->update(['port' => 636]);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.config.has_bind_password', true);
        config(['ad.ca_file' => 'fallback.pem']);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.config.ca_file', '')
            ->assertJsonPath('data.config.has_ca_cert_pem', true)->assertJsonPath('data.config.has_bind_password', false);
        config(['ad.ca_file' => '']);
        $this->putJson(self::API.'/config', ['is_enabled' => false, 'clear_ca_cert_pem' => true])
            ->assertOk()->assertJsonPath('data.config.has_ca_cert_pem', false)->assertJsonPath('data.config.has_bind_password', false);
        $this->assertNull($record->fresh()->ca_cert_pem);
        $this->postJson(self::API.'/test-connection')->assertStatus(503);
    }

    public function test_missing_private_file_allows_diagnosis_but_no_connection_sync_or_login(): void
    {
        config(['ad.config_path' => 'relative.json']);
        $this->ldap->shouldNotReceive('snapshot');
        $this->ldap->shouldNotReceive('findEmployee');
        $this->actingAs($this->admin)->getJson(self::API)->assertOk()
            ->assertJsonPath('data.config.config_source', 'unconfigured')->assertJsonPath('data.config.has_bind_password', false);
        $this->enable(['bind_password' => null]);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.config.config_source', 'database');
        foreach (['test-connection', 'sync'] as $operation) {
            $this->postJson(self::API.'/'.$operation)->assertStatus(503)->assertJsonPath('code', 'AD_FILE_PERMISSIONS');
        }
        $this->expectException(AdDirectoryException::class);
        app(CredentialAuthenticator::class)->verifyPassword($this->adUser(), Str::random(25));
    }

    public function test_browse_ous_uses_trusted_drafts_counts_only_active_employees_and_never_exposes_user_data(): void
    {
        $record = $this->enable();
        $parent = 'OU=示例制造部,OU=集团,DC=example,DC=invalid';
        $plant = 'OU=示例一厂,'.$parent;
        $child = 'OU=装配,'.$plant;
        $empty = 'OU=示例研发部,OU=集团,DC=example,DC=invalid';
        $row = fn ($dn, $id = 'E1001', $status = '512') => [
            'distinguishedName' => 'CN=Sample,'.$dn, 'employeeID' => $id, 'userAccountControl' => $status,
        ];
        $snapshot = [
            'ous' => array_map(fn ($dn) => ['distinguishedName' => $dn], [$child, $empty, $plant, $parent]),
            'users' => [$row($parent), $row($plant, 'E1002'), $row($child, 'E1003'), $row($empty, '', '512'),
                $row($plant, 'E1004', '514'), $row($child, 'E1005', 'invalid')],
        ];
        $this->actingAs($this->admin);
        $this->postJson(self::API.'/ous', ['server' => 'ldaps://other.example.invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('bind_password');
        $this->postJson(self::API.'/ous', ['clear_ca_cert_pem' => true])->assertUnprocessable()->assertJsonValidationErrors('bind_password');
        $this->ldap->shouldReceive('snapshot')->once()->withArgs(fn ($config, $countsOnly) => $countsOnly
            && $config->syncBaseDn === $parent && $config->bindPassword === $record->bind_password)->andReturn($snapshot);
        $response = $this->postJson(self::API.'/ous', ['sync_base_dn' => $parent, 'login_access_policy' => 'dept_whitelist',
            'allowed_dept_prefixes' => ['示例制造部']])->assertOk()->assertJsonPath('data.protocol', 'ldaps')
            ->assertJsonPath('data.sync_base_dn', $parent)->assertJsonPath('data.total_active_employees', 3)
            ->assertJsonPath('data.items', [
                ['path' => '示例制造部', 'dn' => $parent, 'direct_active_count' => 1, 'subtree_active_count' => 3],
                ['path' => '示例制造部/示例一厂', 'dn' => $plant, 'direct_active_count' => 1, 'subtree_active_count' => 2],
                ['path' => '示例制造部/示例一厂/装配', 'dn' => $child, 'direct_active_count' => 1, 'subtree_active_count' => 1],
                ['path' => '示例研发部', 'dn' => $empty, 'direct_active_count' => 0, 'subtree_active_count' => 0],
            ]);
        foreach (['E1001', 'CN=Sample', 'bind_password', 'ca_cert_pem', trim($record->bind_password)] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        $this->ldap->shouldReceive('snapshot')->once()->withArgs(fn ($config, $only) => $only && $config->useStarttls)
            ->andReturn($snapshot);
        $this->postJson(self::API.'/ous', ['server' => 'ldap://ad.example.invalid', 'use_starttls' => true,
            'bind_password' => Str::random(24), 'require_employee_id' => false, 'strip_ou_prefix' => 'true'])
            ->assertOk()->assertJsonPath('data.protocol', 'starttls')->assertJsonPath('data.total_active_employees', 4)
            ->assertJsonPath('data.items.3.subtree_active_count', 1);
        $this->ldap->shouldReceive('snapshot')->once()->andThrow(new RuntimeException($record->bind_dn.$record->bind_password));
        $error = $this->postJson(self::API.'/ous')->assertStatus(503)->assertJsonPath('code', 'AD_UNAVAILABLE');
        $this->assertStringNotContainsString($record->bind_dn, $error->getContent());
        $this->assertStringNotContainsString(trim($record->bind_password), $error->getContent());
        $this->assertNull($record->refresh()->last_tested_at);
        $this->assertSame('', $record->sync_base_dn);
        $this->assertSame('all', $record->login_access_policy);
        $this->assertSame(0, AdSyncRun::count());
    }

    public function test_policy_save_is_immediate_tenant_scoped_fail_closed_and_preserves_admin_and_exceptions(): void
    {
        $config = $this->enable();
        $prefix = '示例制造部/示例一厂';
        $allowed = $this->adUser(['ad_dept_path' => $prefix.'/装配', 'workbench_login_enabled' => false]);
        $outside = $this->adUser(['employee_no' => 'E1002', 'ad_account' => 'entry-b', 'ad_dept_path' => $prefix.'二车间',
            'pin' => Hash::make(Str::random(8))]);
        $outside->createToken('test');
        $oldPassword = $outside->password;
        $oldPin = $outside->pin;
        $exception = $this->adUser(['employee_no' => 'E1003', 'ad_account' => 'entry-c', 'ad_dept_path' => '示例研发部',
            'ad_login_override' => 'allow', 'ad_login_override_reason' => '跨部门协作']);
        $denied = $this->adUser(['employee_no' => 'E1004', 'ad_account' => 'entry-d', 'ad_dept_path' => $prefix,
            'ad_login_override' => 'deny', 'workbench_login_enabled' => false]);
        $foreign = $this->adUser(['employee_no' => 'E1005', 'ad_account' => 'entry-e', 'tenant_id' => Tenant::factory()->create()->id]);
        $local = User::factory()->admin()->create();
        $this->admin->update(['auth_source' => 'ad', 'employee_no' => 'E9999', 'ad_account' => 'admin-entry']);
        $this->actingAs($this->admin);
        foreach ([['login_access_policy' => 'invalid'], ['allowed_dept_prefixes' => array_fill(0, 201, '示例研发部')],
            ['allowed_dept_prefixes' => [str_repeat('x', 513)]], ['allowed_dept_prefixes' => [['示例研发部']]],
            ['allowed_dept_prefixes' => '示例研发部']] as $invalid) {
            $this->putJson(self::API.'/config', $invalid)->assertUnprocessable();
        }
        $this->putJson(self::API.'/config', ['login_access_policy' => 'dept_whitelist',
            'allowed_dept_prefixes' => [' /'.$prefix.'/', '', $prefix, '/']])->assertOk()
            ->assertJsonPath('data.config.allowed_dept_prefixes', [$prefix])->assertJsonPath('data.config.has_bind_password', true);
        $this->assertSame($config->getRawOriginal('bind_password'), $config->fresh()->getRawOriginal('bind_password'));
        $this->assertTrue($allowed->fresh()->canLoginWorkbench());
        $this->assertFalse($outside->refresh()->canLoginWorkbench());
        $this->assertSame(0, $outside->tokens()->count());
        $this->assertNotSame($oldPassword, $outside->password);
        $this->assertSame($oldPin, $outside->pin);
        $this->assertSame(4, password_get_info($outside->password)['options']['cost']);
        $audit = AuditLog::where('action', 'ad_config_updated')->sole()->after_state;
        $this->assertSame('dept_whitelist', $audit['login_access_policy']);
        $this->assertSame([$prefix], $audit['allowed_dept_prefixes']);
        $this->assertArrayNotHasKey('bind_password', $audit);
        $this->putJson(self::API.'/config', ['allowed_dept_prefixes' => []])->assertOk();
        $this->assertFalse($allowed->fresh()->canLoginWorkbench());
        $this->assertSame($outside->password, $outside->fresh()->password);
        foreach ([$foreign, $this->admin, $exception, $local] as $protected) {
            $this->assertTrue($protected->fresh()->canLoginWorkbench());
        }
        $this->putJson(self::API.'/config', ['login_access_policy' => 'all', 'default_workbench_login_enabled' => false])->assertOk();
        $this->assertFalse($allowed->fresh()->canLoginWorkbench());
        $this->putJson(self::API.'/config', ['default_workbench_login_enabled' => true])->assertOk();
        $this->assertTrue($allowed->fresh()->canLoginWorkbench());
        $this->assertTrue($outside->fresh()->canLoginWorkbench());
        $this->assertFalse($denied->fresh()->canLoginWorkbench());
    }

    public function test_policy_status_filters_preserve_membership_independently_of_exceptions_and_disabled_state(): void
    {
        $this->enable(['login_access_policy' => 'dept_whitelist', 'allowed_dept_prefixes' => ['示例研发部', 'A%_/示例一厂']]);
        $this->adUser(['ad_dept_path' => '示例研发部/示例一厂', 'ad_login_override' => 'deny', 'workbench_login_enabled' => false]);
        $this->adUser(['employee_no' => 'E1002', 'ad_account' => 'entry-b', 'ad_dept_path' => '示例研发部二组',
            'ad_login_override' => 'allow', 'ad_login_override_reason' => '跨部门协作']);
        $this->adUser(['employee_no' => 'E1003', 'ad_account' => 'entry-c', 'ad_dept_path' => 'A%_/示例一厂', 'ad_disabled' => true]);
        $this->adUser(['employee_no' => 'E1004', 'ad_account' => 'entry-d', 'ad_dept_path' => 'AbC/示例一厂']);
        $this->adUser(['employee_no' => 'E1005', 'ad_account' => 'entry-e', 'ad_dept_path' => null]);
        $this->actingAs($this->admin);
        $this->getJson(self::API.'/users?status=whitelisted')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.items.0.dept_whitelisted', true)->assertJsonPath('data.items.0.login_policy_source', 'override_deny')
            ->assertJsonPath('data.items.1.login_policy_source', 'ad_disabled');
        $this->getJson(self::API.'/users?status=outside_whitelist')->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.items.0.dept_whitelisted', false)->assertJsonPath('data.items.0.login_policy_source', 'override_allow')
            ->assertJsonPath('data.items.0.ad_login_override_reason', '跨部门协作')->assertJsonPath('data.items.1.login_policy_source', 'outside_whitelist');
        $this->getJson(self::API.'/users?status=override&per_page=1&page=2')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.items.0.employee_no', 'E1002');
    }

    public function test_toggles_and_explicit_exceptions_share_the_same_rules_in_both_management_screens(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->enable(['login_access_policy' => 'dept_whitelist', 'allowed_dept_prefixes' => ['示例研发部']]);
        $target = $this->adUser(['ad_dept_path' => '示例制造部', 'workbench_login_enabled' => false]);
        $url = self::API.'/users/'.$target->id;
        $general = '/api/mes/v1/settings/users/'.$target->id;
        $this->actingAs($this->admin);
        $this->patchJson($url, ['ad_login_override' => 'invalid'])->assertUnprocessable();
        $this->patchJson($url, ['ad_login_override' => 'allow', 'ad_login_override_reason' => str_repeat('x', 256)])
            ->assertUnprocessable()->assertJsonValidationErrors('ad_login_override_reason');
        $this->patchJson($url, ['ad_login_override' => 'allow', 'ad_login_override_reason' => '临时协作'])->assertOk()
            ->assertJsonPath('data.user.workbench_login_enabled', true)->assertJsonPath('data.user.login_policy_source', 'override_allow')
            ->assertJsonPath('data.user.ad_login_override_reason', '临时协作');
        $target->createToken('test');
        $this->patchJson($url, ['ad_login_override' => null])->assertOk()->assertJsonPath('data.user.ad_login_override_reason', null)
            ->assertJsonPath('data.user.workbench_login_enabled', false)->assertJsonPath('data.user.login_policy_source', 'outside_whitelist');
        $this->assertSame(0, $target->tokens()->count());
        $this->patchJson($general, ['workbench_login_enabled' => true])->assertOk()->assertJsonPath('data.ad_login_override', 'allow');
        $this->patchJson($url, ['workbench_login_enabled' => false])->assertOk()->assertJsonPath('data.user.ad_login_override', null);
        $target->update(['ad_dept_path' => '示例研发部']);
        $this->patchJson($url, ['workbench_login_enabled' => true])->assertOk()->assertJsonPath('data.user.login_policy_source', 'whitelist');
        $this->patchJson($url, ['workbench_login_enabled' => false])->assertOk()->assertJsonPath('data.user.ad_login_override', 'deny');
        $this->patchJson($general, ['workbench_login_enabled' => true])->assertOk()->assertJsonPath('data.ad_login_override', null);
        $this->patchJson($general, ['workbench_login_enabled' => false])->assertOk()->assertJsonPath('data.ad_login_override', 'deny');
        $this->assertSame('deny', $target->refresh()->ad_login_override);
        $this->assertFalse($target->canLoginWorkbench());
        $target->update(['ad_disabled' => true]);
        $this->patchJson($url, ['ad_login_override' => 'allow'])->assertUnprocessable()->assertJsonValidationErrors('ad_login_override');
        $this->patchJson($url, ['workbench_login_enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('workbench_login_enabled');
        $this->admin->update(['auth_source' => 'ad', 'ad_dept_path' => '示例制造部', 'ad_login_override' => 'allow']);
        foreach (['deny', null] as $override) {
            $this->patchJson(self::API.'/users/'.$this->admin->id, ['ad_login_override' => $override])->assertUnprocessable()
                ->assertJsonValidationErrors('ad_login_override');
        }
        $this->assertTrue($this->admin->fresh()->canLoginWorkbench());
    }

    public function test_scheduled_transfers_revoke_sessions_preserve_override_and_pin_and_offboarding_always_wins(): void
    {
        config(['hashing.bcrypt.rounds' => 6]);
        Hash::forgetDrivers();
        $this->assertSame(6, password_get_info(Hash::make(Str::random(32)))['options']['cost']);
        $this->enable(['login_access_policy' => 'dept_whitelist', 'allowed_dept_prefixes' => ['示例制造部/示例一厂']]);
        $admin = $this->admin;
        $admin->update(['auth_source' => 'ad', 'employee_no' => 'E9999', 'ad_account' => 'admin-entry']);
        $linked = User::factory()->create(['username' => 'E1003']);
        $inside = 'CN=Sample,OU=装配,OU=示例一厂,OU=示例制造部,OU=集团,DC=example,DC=invalid';
        $outside = 'CN=Sample,OU=示例研发部,OU=集团,DC=example,DC=invalid';
        $a = $this->employee();
        $b = $this->employee('E1002', 'entry-b');
        $c = $this->employee('E1003', 'entry-c');
        $this->ldap->shouldReceive('snapshot')->times(4)->andReturn(
            $this->snapshot([['distinguishedName' => $inside] + $a, ['distinguishedName' => $outside] + $b, $c, $this->employee('E9999', 'admin-entry')]),
            $this->snapshot([['distinguishedName' => $outside] + $a, $b, ['distinguishedName' => $inside] + $c]),
            $this->snapshot([['distinguishedName' => $inside] + $a, $this->employee('', 'entry-b', 514), ['distinguishedName' => $inside] + $c]),
            $this->snapshot([$b])
        );
        $this->actingAs($admin)->postJson(self::API.'/sync')->assertOk()->assertJsonPath('data.run.created_count', 2)
            ->assertJsonPath('data.run.linked_count', 1);
        $this->assertTrue($admin->fresh()->canLoginWorkbench());
        $employee = User::whereUsername('E1001')->sole();
        $exception = User::whereUsername('E1002')->sole();
        $this->assertTrue($employee->canLoginWorkbench());
        $this->assertFalse($exception->canLoginWorkbench());
        $this->assertFalse($linked->fresh()->canLoginWorkbench());
        foreach ([$employee, $exception, $linked->fresh()] as $adUser) {
            $this->assertTrue(Hash::isHashed($adUser->password));
            $this->assertSame(4, password_get_info($adUser->password)['options']['cost']);
        }
        $this->assertNotSame($employee->password, $exception->password);
        $pin = Hash::make(Str::random(8));
        $employee->update(['pin' => $pin]);
        $employee->createToken('test');
        $this->patchJson(self::API.'/users/'.$exception->id, ['ad_login_override' => 'allow', 'ad_login_override_reason' => '跨部门协作'])->assertOk();
        $this->artisan('mes:sync-ad --trigger=schedule')->assertSuccessful();
        $this->assertFalse($employee->fresh()->canLoginWorkbench());
        $this->assertSame($pin, $employee->fresh()->pin);
        $this->assertNotSame($employee->password, $employee->fresh()->password);
        $this->assertSame(0, $employee->tokens()->count());
        $this->assertTrue($linked->fresh()->canLoginWorkbench());
        $this->assertTrue($exception->fresh()->canLoginWorkbench());
        $this->patchJson(self::API.'/users/'.$linked->id, ['ad_login_override' => 'deny'])->assertOk();
        $this->artisan('mes:sync-ad --trigger=schedule')->assertSuccessful();
        $this->assertTrue($employee->fresh()->canLoginWorkbench());
        $this->assertFalse($linked->fresh()->canLoginWorkbench());
        $this->assertFalse($exception->fresh()->canLoginWorkbench());
        $this->assertTrue($exception->fresh()->ad_disabled);
        $this->assertSame('allow', $exception->fresh()->ad_login_override);
        $this->artisan('mes:sync-ad --trigger=schedule')->assertSuccessful();
        $this->assertTrue($exception->fresh()->canLoginWorkbench());
        $this->assertSame('跨部门协作', $exception->fresh()->ad_login_override_reason);
    }

    public function test_snapshot_linking_offboarding_without_number_resume_and_replay(): void
    {
        $this->enable();
        $worker = Worker::factory()->create(['code' => 'E1001']);
        $linked = User::factory()->create(['username' => 'e1002']);
        $worker2 = Worker::factory()->create(['code' => 'E1003']);
        $other = User::factory()->create(['worker_id' => $worker2->id]);
        $entries = [$this->employee(), $this->employee('E1002', 'entry-b'), $this->employee('E1003', 'entry-c'),
            $this->employee('', 'service'), $this->employee('E1004', 'left', 514)];
        $level = DB::transactionLevel();
        $this->ldap->shouldReceive('snapshot')->times(3)->andReturnUsing(function () use ($level, $entries) {
            static $call = 0;
            $this->assertSame($level, DB::transactionLevel());

            return $this->snapshot(++$call === 2 ? [$this->employee('', 'entry-a', 514)] : $entries);
        });
        $this->actingAs($this->admin)->postJson(self::API.'/sync')->assertOk()->assertJsonPath('data.run.status', 'succeeded')
            ->assertJsonPath('data.run.created_count', 1)->assertJsonPath('data.run.linked_count', 2)
            ->assertJsonPath('data.run.skipped_non_employee_count', 1)->assertJsonPath('data.stats.department_count', 1);
        $user = User::whereUsername('E1001')->firstOrFail();
        $this->assertSame($worker->id, $user->worker_id);
        $this->assertSame('制造', $user->ad_dept_path);
        $this->assertSame('测试主管', $user->ad_manager_name);
        $this->assertSame('00112233-4455-6677-8899-aabbccddeeff', $user->ad_ou_guid);
        $this->assertTrue($user->hasRole('Operator'));
        $this->assertTrue($linked->fresh()->isAdUser());
        $this->assertTrue($other->fresh()->isAdUser());
        $this->assertSame(2, Worker::count());
        $user->createToken('test');
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert(['id' => Str::random(30), 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $this->postJson(self::API.'/sync')->assertOk()->assertJsonPath('data.run.disabled_count', 1)
            ->assertJsonPath('data.run.skipped_non_employee_count', 0)->assertJsonPath('data.stats.disabled_ad_users', 1);
        $this->assertFalse($user->fresh()->canLoginWorkbench());
        $this->assertSame('E1001', $user->fresh()->employee_no);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertSame(0, $user->tokens()->count());
        $this->postJson(self::API.'/sync')->assertOk()->assertJsonPath('data.run.reenabled_count', 1)
            ->assertJsonPath('data.run.updated_count', 3)->assertJsonPath('data.run.created_count', 0);
        $this->assertTrue($user->fresh()->canLoginWorkbench());
        $this->assertSame(3, AuditLog::where('action', 'ad_directory_synced')->count());
        $this->getJson(self::API.'/runs?per_page=1&page=2')->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.disabled_count', 1);
    }

    public function test_another_domain_account_cannot_take_over_existing_users_or_administrators_by_number(): void
    {
        $this->enable();
        $ordinary = $this->adUser();
        $admin = $this->adUser(['employee_no' => 'E1002', 'ad_account' => 'entry-b'])->assignRole('Admin');
        $worker = Worker::factory()->create(['code' => 'E1003']);
        $linked = $this->adUser(['employee_no' => 'E1004', 'ad_account' => 'entry-c', 'worker_id' => $worker->id]);
        $local = User::factory()->create(['username' => 'E1005', 'ad_account' => 'reserved']);
        $this->ldap->shouldReceive('snapshot')->once()->andReturn($this->snapshot([
            $this->employee('e1001', 'other-a'), $this->employee('E1002', 'other-b', 514),
            $this->employee('E1003', 'other-c'), $this->employee('E1005', 'other-d'), $this->employee('E1006', 'new-user'),
        ]));
        $this->actingAs($this->admin)->postJson(self::API.'/sync')->assertOk()
            ->assertJsonPath('data.run.conflict_count', 4)->assertJsonCount(4, 'data.run.error_samples')
            ->assertJsonPath('data.run.created_count', 1)->assertJsonPath('data.run.linked_count', 0);
        foreach ([$ordinary, $admin, $linked, $local] as $user) {
            $this->assertSame($user->ad_account, $user->fresh()->ad_account);
            $this->assertSame($user->password, $user->fresh()->password);
            $this->assertTrue($user->fresh()->canLoginWorkbench());
        }
    }

    public function test_case_folded_global_and_snapshot_conflicts_are_isolated_in_either_order(): void
    {
        $this->enable();
        $tenant = Tenant::factory()->create();
        User::factory()->create(['tenant_id' => $tenant->id, 'username' => 'e2001', 'ad_account' => 'reserved']);
        $entries = [$this->employee('E2001', 'other-tenant'), $this->employee('E2002', 'RESERVED'),
            $this->employee('E2003', 'dup'), $this->employee('E2004', 'DUP'),
            $this->employee('E2005', 'a'), $this->employee('e2005', 'b'), $this->employee('factory-admin', 'override'),
            $this->employee(str_repeat('E', 51), 'overflow'),
            ['mail' => $this->admin->email] + $this->employee(),
            ['mail' => 'same@example.invalid'] + $this->employee('E1002', 'valid-b'),
            ['mail' => 'SAME@example.invalid'] + $this->employee('E1003', 'valid-c')];
        $this->ldap->shouldReceive('snapshot')->twice()->andReturn($this->snapshot($entries), $this->snapshot(array_reverse($entries)));
        $this->actingAs($this->admin);
        foreach ([3, 0] as $created) {
            $result = $this->postJson(self::API.'/sync')->assertOk()->assertJsonPath('data.run.status', 'partial')
                ->assertJsonPath('data.run.conflict_count', 8)->assertJsonPath('data.run.created_count', $created)
                ->assertJsonPath('data.stats.total_ad_users', 3);
            $this->assertStringNotContainsString('E2001', $result->getContent());
            $this->assertStringNotContainsString('DC=example', $result->getContent());
        }
        $this->assertFalse($this->admin->fresh()->isAdUser());
        $this->assertSame(3, User::where('auth_source', 'ad')->whereNull('email')->count());
    }

    public function test_lock_failure_directory_errors_and_history_do_not_leak_or_mutate_users(): void
    {
        $config = $this->enable();
        $user = $this->adUser();
        $this->actingAs($this->admin);
        $lock = Cache::lock('mes-ad-sync:0', 180);
        $this->assertTrue($lock->get());
        try {
            $this->postJson(self::API.'/sync')->assertConflict()->assertJsonPath('code', 'AD_SYNC_IN_PROGRESS');
        } finally {
            $lock->release();
        }
        $this->assertSame(0, AdSyncRun::count());
        $this->ldap->shouldReceive('snapshot')->twice()->andThrow(new RuntimeException($config->bind_dn.$config->bind_password));
        foreach (['test-connection', 'sync'] as $path) {
            $response = $this->postJson(self::API.'/'.$path)->assertStatus(503)->assertJsonPath('code', 'AD_UNAVAILABLE');
            $this->assertStringNotContainsString($config->bind_dn, $response->getContent());
        }
        $this->assertFalse($config->fresh()->last_test_ok);
        $run = AdSyncRun::firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertNotNull($run->duration_ms);
        $this->assertStringNotContainsString($config->bind_password, $run->toJson());
        $this->assertTrue($user->fresh()->canLoginWorkbench());
        $this->assertTrue(Cache::lock('mes-ad-sync:0')->get(fn () => true));
    }

    public function test_queries_and_account_changes_are_tenant_scoped_and_revoke_access(): void
    {
        $this->enable();
        $tenant = Tenant::factory()->create();
        $outside = $this->adUser(['tenant_id' => $tenant->id, 'employee_no' => 'E2002', 'ad_account' => 'other']);
        $line = Line::factory()->create();
        $foreign = Line::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->adUser(['ad_dept_path' => '制造', 'ad_title' => '测试%岗位']);
        $user->createToken('test');
        $this->actingAs($this->admin);
        $this->getJson(self::API.'/users?q=%25&status=active&per_page=1&dept='.urlencode('制造'))->assertOk()
            ->assertJsonPath('data.items.0.id', $user->id)->assertJsonPath('meta.total', 1)
            ->assertJsonMissingPath('data.items.0.ad_dn')->assertJsonPath('data.departments', ['制造']);
        $this->getJson(self::API.'/users?status=no&per_page=101')->assertUnprocessable()->assertJsonValidationErrors(['status', 'per_page']);
        $this->getJson(self::API.'/runs?page=0')->assertUnprocessable();
        $url = self::API.'/users/';
        $this->patchJson($url.$outside->id, ['roles' => []])->assertNotFound();
        $this->patchJson($url.$this->admin->id, ['roles' => []])->assertNotFound();
        $this->patchJson($url.$user->id, ['line_ids' => [$foreign->id]])->assertNotFound();
        $this->patchJson($url.$user->id, ['roles' => ['After Sales', 'Operator']])->assertUnprocessable();
        $this->patchJson($url.$user->id, ['role_ids' => [], 'roles' => []])->assertUnprocessable();
        $this->patchJson($url.$user->id, ['workbench_login_enabled' => false, 'roles' => ['Supervisor'], 'line_ids' => [$line->id]])
            ->assertOk()->assertJsonPath('data.user.roles', ['Supervisor'])->assertJsonPath('data.user.line_ids', [$line->id]);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertFalse($user->fresh()->canLoginWorkbench());
        $this->getJson(self::API.'/users?status=login_disabled')->assertOk()->assertJsonPath('meta.total', 1);
        $this->patchJson($url.$user->id, ['role_ids' => [Role::findByName('Operator')->id], 'line_ids' => []])
            ->assertOk()->assertJsonPath('data.user.roles', ['Operator'])->assertJsonPath('data.user.line_ids', []);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ad_user_updated', 'entity_id' => $user->id]);
        $user->update(['ad_disabled' => true]);
        $this->patchJson($url.$user->id, ['workbench_login_enabled' => true])->assertUnprocessable();
        $this->admin->update(['auth_source' => 'ad']);
        $this->patchJson($url.$this->admin->id, ['workbench_login_enabled' => false])->assertUnprocessable();
    }

    public function test_login_requires_unique_active_employee_and_never_falls_back_to_the_local_hash(): void
    {
        $config = $this->enable();
        $user = $this->adUser();
        $this->getJson('/api/mes/v1/csrf-token')->assertOk()->assertJsonPath('data.ad_enabled', true);
        $entry = $this->employee('e1001', 'ENTRY-A');
        $this->ldap->shouldReceive('findEmployee')->times(6)->andReturn([], [$entry, $entry],
            [$this->employee('E1001', 'entry-b')], [$this->employee('E1001', 'entry-a', 514)], [$this->employee('E1002')], [$entry]);
        $this->ldap->shouldReceive('bindUser')->once()->andReturnFalse();
        $data = ['username' => 'e1001', 'password' => 'password'];
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/mes/v1/auth/login', $data)->assertUnauthorized();
        }
        $config->update(['is_enabled' => false]);
        $this->postJson('/api/mes/v1/auth/login', $data)->assertStatus(503)->assertJsonPath('code', 'AD_UNCONFIGURED');
        $config->update(['is_enabled' => true]);
        $this->ldap->shouldReceive('findEmployee')->once()->andThrow(new AdDirectoryException);
        $this->postJson('/api/mes/v1/auth/login', $data)->assertStatus(503)->assertJsonPath('code', 'AD_UNAVAILABLE');
        $user->update(['ad_disabled' => true]);
        $this->postJson('/api/mes/v1/auth/login', $data)->assertUnauthorized();
        $this->postJson('/api/mes/v1/auth/login', ['username' => $this->admin->username] + $data)
            ->assertOk()->assertJsonPath('data.user.auth_source', 'local');
    }

    public function test_domain_sign_in_session_pin_and_two_factor_verify_outside_transactions_and_signature_uses_pin(): void
    {
        $this->enable();
        $user = $this->adUser();
        $password = Str::random(28);
        $level = DB::transactionLevel();
        $this->ldap->shouldReceive('findEmployee')->times(4)->andReturn([$this->employee()]);
        $this->ldap->shouldReceive('bindUser')->times(4)->andReturnUsing(function ($config, $dn, $input) use ($level, $password) {
            $this->assertSame($level, DB::transactionLevel());
            $this->assertSame('CN=entry-a,'.self::DN, $dn);

            return $password === $input;
        });
        $token = app(AuthService::class)->login('E1001', $password);
        $this->assertNotEmpty($token['token']);
        $this->postJson('/api/mes/v1/auth/login', ['username' => 'e1001', 'password' => $password])
            ->assertOk()->assertJsonPath('data.user.employee_no', 'E1001')->assertJsonPath('data.session.auth_source', 'ad');
        $this->getJson('/api/mes/v1/me')->assertOk()->assertJsonPath('data.user.auth_source', 'ad');
        $this->putJson('/api/mes/v1/settings/account-pin', ['current_password' => $password, 'pin' => '0135'])->assertOk();
        $this->assertTrue(Hash::check('0135', $user->fresh()->pin));
        $user->update(['two_factor_enabled' => true]);
        $this->deleteJson('/api/mes/v1/settings/two-factor', ['current_password' => $password])->assertOk();
        $this->assertFalse($user->fresh()->two_factor_enabled);
        $this->assertTrue(app(UnitQualitySignature::class)->verifyInspectionCredential($user, $user->id, 'pin', '0135')->is($user));
        $this->postJson('/api/mes/v1/auth/change-password', ['current_password' => $password, 'new_password' => $password,
            'new_password_confirmation' => $password])->assertUnprocessable()->assertJsonPath('message', AuthService::AD_PASSWORD_MESSAGE);
        $this->expectException(ValidationException::class);
        app(AuthService::class)->changePassword($user, $password, Str::random(30));
    }

    public function test_ad_inspection_accepts_only_pin_without_any_directory_call_and_rejects_disabled_users(): void
    {
        $this->ldap->shouldNotReceive('findEmployee');
        $this->ldap->shouldNotReceive('bindUser');
        $signature = app(UnitQualitySignature::class);
        $pin = (string) random_int(100000, 999999);
        $user = $this->adUser(['pin' => Hash::make($pin)]);
        $this->assertTrue(DB::transaction(fn () => $signature->verifyInspectionCredential($user, $user->id, 'pin', $pin))->is($user));
        foreach ([['password', false, '请使用个人 PIN 码'], ['pin', true, '该集团 AD 账号已停用'], ['password', true, '该集团 AD 账号已停用']] as [$method, $disabled, $reason]) {
            $user->update(['ad_disabled' => $disabled]);
            try {
                DB::transaction(fn () => $signature->verifyInspectionCredential($user, $user->id, $method, $pin));
                $this->fail('不应允许签核。');
            } catch (ValidationException $error) {
                $this->assertSame(422, $error->status);
                $this->assertStringContainsString($reason, $error->errors()['quality_credential'][0]);
            }
        }
        $user->update(['ad_disabled' => false, 'pin' => null]);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('系统设置 → 账号安全');
        $signature->prepareSecondary(new StationTerminal, $user, []);
    }

    public function test_offboarding_clears_pin_terminates_station_access_and_denies_all_badge_paths(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->enable();
        $worker = Worker::factory()->create(['code' => 'E1001', 'is_active' => true]);
        $user = $this->adUser(['worker_id' => $worker->id, 'pin' => Hash::make(Str::random(6))]);
        $user->assignRole('Operator')->givePermissionTo([Execution::OPERATE, Execution::MATERIAL_SIGN]);
        $line = Line::factory()->create(['is_active' => true]);
        $user->lines()->attach($line);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'is_active' => true]);
        $raw = bin2hex(random_bytes(32));
        $terminal = StationTerminal::create(['workstation_id' => $station->id, 'token_hash' => hash('sha256', $raw), 'bound_at' => now()]);
        $order = new WorkOrder(['line_id' => $line->id]);
        $crew = app(StepCrew::class);
        $step = ['station' => $station->id];
        $this->assertSame([$user->id], array_column($crew->candidates($order, $step, $station), 'id'));
        $access = app(StationBadgeAccess::class);
        $code = (string) random_int(10000000, 99999999);
        $access->assign($this->admin, $user->id, $code);
        $this->assertSame(200, $access->scan($raw, $code, 'enter', 0)[0]);
        $this->assertTrue($access->currentUser($terminal->refresh())->is($user));
        $this->assertNotNull($access->verifyMaterialSignerBadge($terminal, $code));
        $active = clone $terminal;
        $this->ldap->shouldReceive('snapshot')->once()->andReturn($this->snapshot([$this->employee('', 'entry-a', 514)]));
        $run = app(AdDirectoryService::class)->syncDirectory(null, $this->admin, 'manual');
        $this->assertSame(1, $run->disabled_count);
        $this->assertNull($user->refresh()->pin);
        $this->assertTrue($user->ad_disabled);
        $terminal->refresh();
        foreach (['active_user_id', 'session_id', 'opened_at', 'expires_at', 'last_activity_at', 'last_badge_id', 'last_badge_at'] as $field) {
            $this->assertNull($terminal->{$field});
        }
        $this->assertSame($active->revision + 1, $terminal->revision);
        $this->assertNull($access->currentUser($active, false));
        $this->assertSame([], $crew->candidates($order, $step, $station));
        $this->assertFalse($access->canIssue($user));
        $this->assertFalse($access->canCountersign($user));
        $this->assertNull($access->signingUser(null, $code, secondary: true));
        $this->assertNull($access->signingUser(null, $code));
        $this->assertNull($access->verifyMaterialSignerBadge($terminal, $code));
        $this->assertSame(403, $access->scan($raw, $code, 'enter', $terminal->revision)[0]);
    }

    public function test_non_database_session_and_pending_second_factor_are_invalidated_by_revocation_only(): void
    {
        config(['session.driver' => 'array']);
        $this->enable();
        $user = $this->adUser(['two_factor_enabled' => true, 'two_factor_secret' => Str::random(30)]);
        $oldHash = $user->password;
        $this->ldap->shouldReceive('snapshot')->once()->andReturn($this->snapshot([$this->employee()]));
        $directory = app(AdDirectoryService::class);
        $directory->syncDirectory(null, $this->admin, 'manual');
        $this->assertSame($oldHash, $user->refresh()->password);
        $this->ldap->shouldReceive('findEmployee')->once()->andReturn([$this->employee()]);
        $this->ldap->shouldReceive('bindUser')->once()->andReturnTrue();
        $this->postJson('/api/mes/v1/auth/login', ['username' => 'E1001', 'password' => Str::random(24)])
            ->assertOk()->assertJsonPath('data.state', 'two_factor_required')->assertSessionHas('mes_auth_challenge');
        $directory->revoke($user);
        $this->assertNotSame($oldHash, $user->refresh()->password);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'remember_token' => null]);
        $this->postJson('/api/mes/v1/auth/2fa', ['code' => '123456'])->assertUnauthorized();
        $this->actingAs($user)->withSession(['password_hash_web' => $oldHash])->getJson('/api/mes/v1/me')->assertUnauthorized();
    }

    public function test_local_password_verification_only_rehashes_at_login(): void
    {
        $credentials = app(CredentialAuthenticator::class);
        $password = Str::random(25);
        $old = Hash::make($password, ['rounds' => (int) config('hashing.bcrypt.rounds') === 4 ? 5 : 4]);
        $this->assertTrue(Hash::needsRehash($old));
        $user = User::factory()->create();
        // Simulate a hash predating the current cost policy, bypassing the write-time hashed cast.
        DB::table('users')->where('id', $user->id)->update(['password' => $old]);
        $user->refresh();
        $this->assertTrue($credentials->verifyPassword($user, $password));
        $this->assertSame($old, $user->fresh()->password);
        $this->assertTrue($credentials->authenticate($user->username, $password)->is($user));
        $this->assertFalse(Hash::needsRehash($user->fresh()->password));
    }

    public function test_account_administration_cannot_reset_domain_credentials_convert_or_reactivate_a_disabled_user(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $target = $this->adUser(['username' => 'E1001']);
        $password = Str::password(28);
        $path = '/api/mes/v1/settings/users/'.$target->id;
        $this->actingAs($this->admin)->getJson($path)->assertOk()
            ->assertJsonPath('data.auth_source', 'ad')->assertJsonPath('data.ad_disabled', false);
        foreach (['password' => $password, 'force_password_change' => true, 'account_type' => 'workstation'] as $field => $value) {
            $this->patchJson($path, [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $target->update(['ad_disabled' => true, 'workbench_login_enabled' => false]);
        $this->patchJson($path, ['workbench_login_enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('workbench_login_enabled');
        $legacy = ['name' => $target->name, 'username' => $target->username, 'role' => 'Operator', 'account_type' => 'user'];
        foreach (['force_password_change', 'workbench_login_enabled'] as $field) {
            $this->putJson(route('admin.users.update', $target), [$field => true] + $legacy)
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $change = ['password' => $password, 'password_confirmation' => $password];
        $this->putJson(route('admin.users.update', $target), $change + $legacy)->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->withToken($this->admin->createToken('test')->plainTextToken)
            ->postJson("/api/v1/users/{$target->id}/reset-password", $change)->assertUnprocessable()
            ->assertJsonValidationErrors(['password' => '集团 AD 账号密码由集团域控管理，无法在 MES 内重置。']);
        $this->assertSame($target->password, $target->fresh()->password);
        $this->assertFalse($target->fresh()->force_password_change);
        $this->assertTrue($target->fresh()->isUserAccount());
        $this->assertFalse($target->fresh()->workbench_login_enabled);
    }

    public function test_legacy_pin_and_two_factor_settings_verify_the_directory_password_outside_transactions(): void
    {
        $this->enable();
        $user = $this->adUser(['two_factor_enabled' => true]);
        $this->actingAs($user);
        $this->postJson(route('settings.update-password'))->assertUnprocessable()->assertJsonValidationErrors('current_password');
        DB::table('system_settings')->updateOrInsert(['key' => 'pin_login_enabled'], ['value' => 'true']);
        $password = Str::random(24);
        $pin = (string) random_int(100000, 999999);
        $level = DB::transactionLevel();
        $this->ldap->shouldReceive('findEmployee')->times(4)->andReturnUsing(function () use ($level) {
            $this->assertSame($level, DB::transactionLevel());

            return [$this->employee()];
        });
        $this->ldap->shouldReceive('bindUser')->times(4)->andReturnUsing(function ($config, $dn, $input) use ($level, $password) {
            $this->assertSame($level, DB::transactionLevel());

            return $input === $password;
        });
        $this->post(route('settings.update-pin'), ['current_password' => $password, 'pin' => $pin, 'pin_confirmation' => $pin])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check($pin, $user->fresh()->pin));
        $this->delete(route('settings.remove-pin'), ['current_password' => $password])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->pin);
        $this->post(route('settings.two-factor.recovery-codes'), compact('password'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($user->fresh()->two_factor_recovery_codes);
        $this->post(route('settings.two-factor.disable'), compact('password'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->two_factor_enabled);
    }

    #[TestWith(['disable'])]
    #[TestWith(['recovery-codes'])]
    public function test_web_two_factor_settings_recheck_the_locked_ad_identity_after_bind(string $action): void
    {
        $this->enable();
        $user = $this->adUser(['two_factor_enabled' => true, 'two_factor_confirmed_at' => now()]);
        $this->ldap->shouldReceive('findEmployee')->once()->andReturn([$this->employee()]);
        $level = DB::transactionLevel();
        $this->ldap->shouldReceive('bindUser')->once()->andReturnUsing(function () use ($user, $level) {
            $this->assertSame($level, DB::transactionLevel());
            User::whereKey($user->id)->update(['ad_account' => 'entry-replaced']);

            return true;
        });
        $this->actingAs($user)->post(route('settings.two-factor.'.$action), ['password' => Str::random(24)])
            ->assertSessionHasErrors('password')->assertSessionMissing('recoveryCodes');
        $this->assertTrue($user->fresh()->two_factor_enabled);
        $this->assertNull($user->fresh()->two_factor_recovery_codes);
    }

    public function test_disable_during_bind_prevents_token_issuance_and_local_username_wins(): void
    {
        $this->enable();
        $user = $this->adUser();
        $local = User::factory()->create(['username' => 'E1001']);
        $this->assertTrue(app(CredentialAuthenticator::class)->findLoginUser('E1001')->is($local));
        $this->ldap->shouldReceive('findEmployee')->once()->andReturn([$this->employee()]);
        $this->ldap->shouldReceive('bindUser')->once()->andReturnUsing(function () use ($user) {
            $user->update(['workbench_login_enabled' => false]);

            return true;
        });
        try {
            app(AuthService::class)->login('e1001', Str::random(36));
            $this->fail('已停用账号不应签发令牌。');
        } catch (ValidationException) {
            $this->assertSame(0, $user->tokens()->count());
        }
    }

    public function test_due_sync_uses_one_minute_for_all_tenants_and_includes_external_defaults_only_without_a_database_override(): void
    {
        $this->travelTo(now()->setTime(3, 5, 59));
        config(['ad' => array_replace(config('ad'), $this->settings(), ['sync_cron' => '5 3 * * *'])]);
        $keys = [0];
        foreach (Tenant::factory()->count(2)->create() as $tenant) {
            $keys[] = $tenant->id;
            $this->enable(['tenant_id' => $tenant->id, 'tenant_key' => $tenant->id, 'sync_cron' => '5 3 * * *']);
        }
        $this->ldap->shouldReceive('snapshot')->times(3)->andReturnUsing(function () {
            $this->travel(1)->minutes();

            return $this->snapshot([]);
        });
        $this->artisan('mes:sync-ad --due-only --trigger=schedule')->assertSuccessful();
        $this->assertSame($keys, AdSyncRun::orderBy('tenant_key')->pluck('tenant_key')->all());
        $this->travelTo(now()->setTime(3, 5));
        $this->enable(['is_enabled' => false]);
        $this->artisan('mes:sync-ad --due-only --tenant=0')->assertSuccessful();
        $this->assertSame(3, AdSyncRun::count());
        foreach (['-1', 'wrong', '9223372036854775808', '999999999999999999999999999999'] as $tenant) {
            $this->artisan('mes:sync-ad', ['--tenant' => $tenant])->assertExitCode(2);
        }
    }

    public function test_schedule_filters_tenants_and_uses_due_time_and_default_role_fallback(): void
    {
        $this->travelTo(now()->setTime(3, 5));
        $this->enable(['sync_cron' => '0 2 * * *']);
        $tenant = Tenant::factory()->create();
        $record = $this->enable(['tenant_key' => $tenant->id, 'tenant_id' => $tenant->id, 'sync_cron' => '5 3 * * *',
            'default_role_name' => 'Admin', 'default_workbench_login_enabled' => false]);
        $this->ldap->shouldReceive('snapshot')->once()->andReturn($this->snapshot([$this->employee()]));
        $this->artisan('mes:sync-ad --trigger=schedule --due-only')->assertSuccessful();
        $this->assertDatabaseHas('ad_sync_runs', ['tenant_key' => $tenant->id, 'trigger' => 'schedule', 'status' => 'succeeded']);
        $person = User::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertTrue($person->hasRole('Operator'));
        $this->assertFalse($person->canLoginWorkbench());
        $this->assertNotNull($record->fresh()->last_synced_at);
        $record->update(['auto_sync_enabled' => false]);
        $this->artisan('mes:sync-ad --trigger=schedule --due-only')->assertSuccessful();
        $this->assertSame(1, AdSyncRun::count());
    }

    public function test_self_protection_duplicate_sample_limit_and_disabled_link_policy(): void
    {
        $this->enable(['link_existing_by_employee_no' => false]);
        $this->admin->update(['auth_source' => 'ad', 'ad_account' => 'admin-entry', 'employee_no' => 'E9999']);
        $local = User::factory()->create(['username' => 'E1001']);
        $employees = [$this->employee(), $this->employee('E9999', 'admin-entry', 514), $this->employee('E1002', 'valid')];
        for ($i = 1; $i <= 52; $i++) {
            $employees[] = $this->employee('E2001', 'dup-'.$i);
        }
        $this->ldap->shouldReceive('snapshot')->once()->andReturn($this->snapshot($employees));
        $this->actingAs($this->admin)->postJson(self::API.'/sync')->assertOk()
            ->assertJsonPath('data.run.conflict_count', 54)->assertJsonPath('data.run.created_count', 1)
            ->assertJsonCount(50, 'data.run.error_samples');
        $this->assertTrue($this->admin->fresh()->canLoginWorkbench());
        $this->assertFalse($local->fresh()->isAdUser());
    }

    public function test_changed_settings_invalidate_pending_snapshot_and_connection_test(): void
    {
        $record = $this->enable();
        $this->ldap->shouldReceive('snapshot')->twice()->andReturnUsing(function () use ($record) {
            $record->update(['sync_base_dn' => 'OU='.Str::random(8).','.self::DN]);

            return $this->snapshot([$this->employee()]);
        });
        $this->actingAs($this->admin)->postJson(self::API.'/test-connection')->assertOk();
        $this->assertNull($record->fresh()->last_test_ok);
        $this->postJson(self::API.'/sync')->assertStatus(503)->assertJsonPath('code', 'AD_UNAVAILABLE');
        $this->assertSame(0, User::where('auth_source', 'ad')->count());
        $this->assertSame('failed', AdSyncRun::firstOrFail()->status);
    }

    public function test_web_failed_login_audits_only_the_identifier(): void
    {
        $password = Str::random(32);
        $this->postJson('/login', ['username' => 'E1001', 'password' => $password])->assertUnprocessable();
        $audit = AuditLog::where('action', 'login_failed')->sole();
        $this->assertSame(['username' => 'E1001'], $audit->before_state);
        $this->assertStringNotContainsString($password, $audit->toJson());
        $this->assertFalse(AuditLog::whereIn('action', ['login', 'logout'])->exists());
    }

    public function test_web_and_mes_login_preserve_pending_second_factor_and_ambiguous_ids_are_rejected(): void
    {
        $this->enable();
        $user = $this->adUser(['employee_no' => 'E1001', 'two_factor_enabled' => true]);
        $this->adUser(['employee_no' => 'e1001', 'ad_account' => 'entry-b']);
        $this->assertTrue(app(CredentialAuthenticator::class)->findLoginUser('E1001')->is($user));
        $this->adUser(['employee_no' => 'ABC', 'ad_account' => 'entry-c']);
        $this->adUser(['employee_no' => 'abc', 'ad_account' => 'entry-d']);
        $this->assertNull(app(CredentialAuthenticator::class)->findLoginUser('AbC'));
        $data = ['username' => 'E1001', 'password' => Str::random(24)];
        $this->ldap->shouldReceive('findEmployee')->twice()->andReturn([$this->employee()]);
        $this->ldap->shouldReceive('bindUser')->twice()->andReturnTrue();
        $this->post('/login', $data + ['remember' => true])->assertRedirect(route('two-factor.challenge'))
            ->assertSessionHas('2fa_user_id', $user->id)->assertSessionHas('2fa_remember', true);
        $this->assertSame($user->getRememberToken(), $user->fresh()->getRememberToken());
        $this->assertFalse(AuditLog::whereIn('action', ['login', 'logout'])->exists());
        $this->assertGuest();
        $this->postJson('/api/mes/v1/auth/login', $data)->assertOk()->assertJsonPath('data.state', 'two_factor_required')
            ->assertJsonPath('data.session', null);
        $this->assertGuest();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_ad_two_factor_blocks_tokens_and_completing_mes_challenge_clears_web_keys(bool $enabled): void
    {
        $this->freezeTime();
        $this->enable();
        $code = Str::random(10);
        $user = $this->adUser(['two_factor_enabled' => $enabled, 'two_factor_confirmed_at' => now(),
            'two_factor_secret' => Crypt::encryptString((new Google2FA)->generateSecretKey()),
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode([Hash::make($code)]))]);
        $data = ['username' => $user->employee_no, 'password' => Str::random(24)];
        $this->ldap->shouldReceive('findEmployee')->times(3)->andReturn([$this->employee()]);
        $this->ldap->shouldReceive('bindUser')->times(3)->andReturnTrue();
        $this->postJson('/api/auth/login', $data)->assertUnprocessable()
            ->assertJsonValidationErrors(['username' => '此账号已启用双重验证，请在网页登录并完成验证。'])
            ->assertJsonMissingPath('data.token');
        $this->assertSame(0, $user->tokens()->count());
        $this->post('/login', $data + ['remember' => true])->assertRedirect(route('two-factor.challenge'))
            ->assertSessionHas('2fa_user_id', $user->id)->assertSessionHas('2fa_remember', true)
            ->assertSessionHas('2fa_password_hash', hash('sha256', $user->password))
            ->assertSessionHas('2fa_expires_at', now()->addMinutes(10)->timestamp);
        $this->assertGuest();
        $this->postJson('/api/mes/v1/auth/login', $data)->assertOk()->assertJsonPath('data.state', 'two_factor_required');
        $this->assertGuest();
        $this->assertNull($user->fresh()->last_login_at);
        $this->postJson('/api/mes/v1/auth/2fa', ['recovery_code' => $code])->assertOk()
            ->assertJsonPath('data.state', 'authenticated')->assertJsonPath('data.user.two_factor_enabled', true)
            ->assertSessionMissing('mes_auth_challenge')->assertSessionMissing('2fa_user_id')->assertSessionMissing('2fa_remember')
            ->assertSessionMissing('2fa_password_hash')->assertSessionMissing('2fa_expires_at');
        $this->assertAuthenticatedAs($user);
    }

    public function test_admin_login_can_resume_the_directory_and_ou_reads_have_a_separate_limit(): void
    {
        config(['execution.default_ui' => 'mes']);
        $password = Str::random(24);
        $this->admin->update(['password' => $password]);
        $this->postJson('/api/mes/v1/auth/login', ['username' => $this->admin->username, 'password' => $password,
            'intended' => '/mes/ad-directory'])->assertOk()->assertJsonPath('data.session.resume_path', '/mes/ad-directory');
        $this->enable();
        $this->ldap->shouldReceive('snapshot')->times(11)->andReturn($this->snapshot([]));
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson(self::API.'/ous')->assertOk();
        }
        $this->postJson(self::API.'/ous')->assertTooManyRequests();
        $this->postJson(self::API.'/test-connection')->assertOk();
    }

    public function test_environment_fallback_and_configured_database_disable_take_precedence(): void
    {
        foreach ($this->settings() as $key => $value) {
            config(['ad.'.$key => $value]);
        }
        $directory = app(AdDirectoryService::class);
        $this->assertSame('env', $directory->publicConfig(null)['config_source']);
        $this->assertTrue($directory->enabled());
        $this->enable(['is_enabled' => false]);
        $this->assertSame('database', $directory->publicConfig(null)['config_source']);
        $this->assertFalse($directory->enabled(null));
        $this->expectException(AdDirectoryException::class);
        $directory->authenticateByEmployeeNo($this->adUser(), Str::random(24));
    }
}
