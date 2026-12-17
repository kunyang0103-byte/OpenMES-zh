<?php

namespace Tests\Feature\Api;

use App\Enums\ApiScope;
use App\Jobs\DeliverWebhookJob;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\IntegrationConfig;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\WebhookEventRegistry;
use App\Support\WebhookNetworkAllowlist;
use App\Support\WebhookUrlGuard;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesIntegrationsBffTest extends TestCase
{
    use RefreshDatabase;

    private const HOOKS = '/api/mes/v1/settings/webhooks';

    private const KEYS = '/api/mes/v1/settings/api-keys';

    private const HOOK = [
        'name' => '工单通知',
        'url' => 'https://receiver.example.com/events',
        'events' => [WebhookEventRegistry::WORK_ORDER_CREATED],
    ];

    private const KEY = ['name' => '生产查询', 'scopes' => ['erp:production:read']];

    protected function setUp(): void
    {
        parent::setUp();
        WebhookUrlGuard::resolveUsing(fn () => ['93.184.216.34']);
        Http::preventStrayRequests();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        WebhookUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    public function test_synchronous_test_delivery_reports_target_errors_and_preserves_each_attempt(): void
    {
        config(['queue.default' => 'sync']);
        Http::fakeSequence()->push('不支持此方法', 405)->pushFailedConnection()->push('', 204);
        $this->actingAs(User::factory()->admin()->create());
        $id = $this->postJson(self::HOOKS, self::HOOK)->assertCreated()->json('data.webhook.id');
        $url = self::HOOKS."/$id/test";

        $failed = $this->postJson($url)->assertCreated()->assertJsonPath('data.delivery.status', 'failed')
            ->assertJsonPath('data.delivery.attempts', 1)->assertJsonPath('data.delivery.response_code', 405)
            ->assertJsonPath('data.delivery.last_error', 'HTTP 405')
            ->assertJsonPath('message', '测试推送已发送，目标返回错误：HTTP 405')->json('data.delivery.id');
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $failed, 'status' => 'failed', 'response_code' => 405]);
        $this->postJson($url)->assertCreated()->assertJsonPath('data.delivery.status', 'failed')
            ->assertJsonPath('data.delivery.last_error', '推送失败，请检查目标地址、网络连接和队列。')
            ->assertDontSee('receiver.example.com');
        $this->postJson($url)->assertCreated()->assertJsonPath('data.delivery.status', 'success')
            ->assertJsonPath('data.delivery.last_error', null);
        $this->assertDatabaseCount('webhook_deliveries', 3);
    }

    public function test_webhook_lifecycle_queues_test_and_only_discloses_generated_secret_on_creation(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->admin()->create());
        $created = $this->postJson(self::HOOKS, [
            ...self::HOOK, 'headers' => ['X-Site' => 'east'], 'legacy_signature' => true,
        ])->assertCreated()->assertJsonPath('data.webhook.has_secret', true)
            ->assertJsonPath('data.webhook.is_active', true)->assertJsonMissingPath('data.webhook.secret');
        $hook = Webhook::findOrFail($created->json('data.webhook.id'));
        $secret = $created->json('data.signing_secret_once');
        $this->assertSame(40, strlen($secret));
        $this->assertSame($secret, $hook->secret);
        $this->assertNull($hook->tenant_id);
        $path = self::HOOKS.'/'.$hook->id;

        $this->postJson($path.'/toggle')->assertOk()->assertJsonPath('data.webhook.is_active', false)
            ->assertJsonMissingPath('data.webhook.secret');
        $this->postJson($path.'/test')->assertUnprocessable()->assertJsonPath('message', '请先启用该 Webhook 后再发送测试推送。');
        Queue::assertNotPushed(DeliverWebhookJob::class);
        $this->assertDatabaseCount('webhook_deliveries', 0);
        $this->patchJson($path, [...self::HOOK, 'name' => '  工单变更  ', 'secret' => null])
            ->assertOk()->assertJsonPath('data.webhook.name', '工单变更')->assertJsonPath('data.webhook.is_active', false)
            ->assertJsonPath('data.webhook.legacy_signature', true)->assertJsonMissingPath('data.signing_secret_once')
            ->assertJsonMissingPath('data.webhook.secret')->assertDontSee($secret);
        $this->assertSame($secret, $hook->refresh()->secret);
        $this->postJson($path.'/toggle')->assertOk()->assertJsonPath('data.webhook.is_active', true);

        $queued = $this->postJson($path.'/test')->assertCreated()->assertJsonPath('data.delivery.status', 'pending')
            ->assertJsonPath('data.delivery.attempts', 0)->assertJsonMissingPath('data.delivery.payload')->assertDontSee($secret);
        $delivery = WebhookDelivery::findOrFail($queued->json('data.delivery.id'));
        $this->assertSame($hook->id, $delivery->webhook_id);
        $this->assertSame('webhook.test', $delivery->payload['event']);
        $this->assertSame('这是一条来自 OpenMES 的测试推送。', $delivery->payload['data']['message']);
        Queue::assertPushed(DeliverWebhookJob::class, fn ($job) => $job->deliveryId === $delivery->id);
        WebhookDelivery::factory()->create(['webhook_id' => $hook->id, 'status' => 'failed', 'attempts' => 3]);
        WebhookDelivery::factory()->create(['webhook_id' => Webhook::factory()->create()->id, 'status' => 'pending']);
        $this->getJson($path.'/deliveries?status=pending')->assertOk()->assertJsonPath('meta.per_page', 20)
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $delivery->id)
            ->assertJsonMissingPath('data.items.0.payload')->assertJsonMissingPath('data.items.0.secret')->assertDontSee($secret);
        $this->getJson($path.'/deliveries?per_page=1&page=2')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.items.0.id', $delivery->id);
        $this->getJson($path.'/deliveries?status=invalid')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson(self::HOOKS.'?q=receiver')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.deliveries_count', 2)->assertJsonPath('data.items.0.headers.X-Site', 'east')
            ->assertJsonPath('data.events.0.key', WebhookEventRegistry::WORK_ORDER_CREATED)
            ->assertJsonMissingPath('data.items.0.secret')->assertJsonMissingPath('data.signing_secret_once')->assertDontSee($secret);

        $replacement = Str::random(32);
        $this->putJson($path, [...self::HOOK, 'secret' => $replacement, 'headers' => []])->assertOk()
            ->assertJsonPath('data.webhook.headers', null)->assertJsonMissingPath('data.webhook.secret')
            ->assertDontSee($secret)->assertDontSee($replacement);
        $this->assertSame($replacement, $hook->refresh()->secret);
        $this->assertStringNotContainsString($secret, $hook->auditLogs()->toJson());
        $this->deleteJson($path)->assertOk();
        $this->assertSoftDeleted($hook);
        $this->deleteJson($path)->assertNotFound();
        $this->getJson($path.'/deliveries')->assertNotFound();
        $this->postJson(self::HOOKS, [...self::HOOK, 'secret' => $replacement])->assertCreated()
            ->assertJsonPath('data.signing_secret_once', null)->assertDontSee($replacement);
    }

    public function test_webhook_validation_rejects_invalid_fields_and_duplicate_live_names(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (['127.0.0.1', '169.254.169.254', '10.0.0.5'] as $address) {
            $this->postJson(self::HOOKS, [...self::HOOK, 'url' => "http://$address/events"])
                ->assertUnprocessable()->assertJsonValidationErrors('url');
        }
        $this->postJson(self::HOOKS, [
            ...self::HOOK, 'events' => ['invalid'], 'headers' => ['Bad Name' => 'value'],
            'secret' => 'short', 'tenant_id' => 1, 'api_key_id' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors(['events.0', 'headers', 'secret', 'tenant_id', 'api_key_id']);
        $this->getJson(self::HOOKS.'?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->postJson(self::HOOKS, self::HOOK)->assertCreated();
        $this->postJson(self::HOOKS, self::HOOK)->assertUnprocessable()->assertJsonValidationErrors('name');
        $other = Webhook::factory()->create();
        $this->patchJson(self::HOOKS.'/'.$other->id, self::HOOK)->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame($other->name, $other->fresh()->name);
    }

    public function test_single_plant_allowlist_is_audited_and_rechecked_before_queueing(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson(self::HOOKS)->assertOk()->assertJsonPath('data.can_edit_allowlist', true);
        $path = self::HOOKS.'/allowlist';
        $this->putJson($path, ['entries' => ['127.0.0.1']])->assertUnprocessable()->assertJsonValidationErrors('entries.0');
        $this->putJson($path, ['entries' => ['ERP.EXAMPLE', ' erp.example ']])->assertUnprocessable();
        $this->putJson($path, ['entries' => [' 10.0.0.5 ', ' ', ' ERP.EXAMPLE ']])->assertOk()
            ->assertJsonPath('data.allowlist', ['10.0.0.5/32', 'erp.example']);
        $log = AuditLog::where('action', 'webhook_network_allowlist_updated')->sole();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame([], $log->before_state['entries']);
        $this->assertSame(['10.0.0.5/32', 'erp.example'], $log->after_state['entries']);
        $id = $this->postJson(self::HOOKS, [...self::HOOK, 'url' => 'http://10.0.0.5/events'])
            ->assertCreated()->json('data.webhook.id');
        $this->putJson($path, ['entries' => []])->assertOk()->assertJsonPath('data.allowlist', []);
        $this->postJson(self::HOOKS."/$id/test")->assertUnprocessable();
        Queue::assertNotPushed(DeliverWebhookJob::class);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public function test_key_lifecycle_hides_hash_and_disables_owned_hooks_without_reactivating_them(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $config = IntegrationConfig::factory()->create();
        IntegrationConfig::factory()->create(['is_active' => false]);
        $created = $this->postJson(self::KEYS, [
            ...self::KEY, 'integration_config_id' => $config->id, 'ip_allowlist' => ['192.0.2.10'],
            'expires_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->assertJsonMissingPath('data.api_key.key_hash')
            ->assertJsonPath('data.api_key.is_active', true)->assertJsonPath('data.api_key.is_expired', false)
            ->assertJsonPath('data.api_key.integration_config_name', $config->system_name);
        $plaintext = $created->json('data.plaintext_key');
        $key = ApiKey::findOrFail($created->json('data.api_key.id'));
        $path = self::KEYS.'/'.$key->id;
        $this->assertStringStartsWith(ApiKey::PREFIX, $plaintext);
        $this->assertSame(ApiKey::hashSecret($plaintext), $key->key_hash);
        $this->assertNull($key->tenant_id);
        $this->getJson(self::KEYS.'?q='.$key->key_prefix)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.ip_allowlist', ['192.0.2.10'])->assertJsonCount(1, 'data.integration_configs')
            ->assertJsonMissingPath('data.integration_configs.0.api_config')->assertJsonMissingPath('data.items.0.key_hash')
            ->assertJsonMissingPath('data.plaintext_key')->assertDontSee($plaintext)->assertDontSee($key->key_hash);
        $this->patchJson($path, [...self::KEY, 'name' => '更新后的查询', 'scopes' => [ApiScope::QualityRead->value]])
            ->assertOk()->assertJsonPath('data.api_key.name', '更新后的查询')->assertJsonMissingPath('data.plaintext_key')
            ->assertJsonMissingPath('data.api_key.key_hash')->assertDontSee($plaintext)->assertDontSee($key->key_hash);
        $this->assertTrue($key->refresh()->hasScope(ApiScope::QualityRead));
        $owned = Webhook::factory()->create(['api_key_id' => $key->id]);
        $other = Webhook::factory()->create();
        $this->postJson($path.'/toggle')->assertOk()->assertJsonPath('data.api_key.is_active', false)
            ->assertJsonMissingPath('data.plaintext_key')->assertJsonMissingPath('data.api_key.key_hash');
        $this->assertFalse($owned->refresh()->is_active);
        $this->postJson($path.'/toggle')->assertOk()->assertJsonPath('data.api_key.is_active', true);
        $this->assertFalse($owned->refresh()->is_active);
        $owned->update(['is_active' => true]);
        $this->deleteJson($path)->assertOk()->assertJsonMissingPath('data.plaintext_key');
        $this->assertSoftDeleted($key);
        $this->assertFalse($owned->refresh()->is_active);
        $this->assertTrue($other->refresh()->is_active);
        $this->postJson($path.'/toggle')->assertNotFound();
        $this->deleteJson($path)->assertNotFound();
        $this->getJson(self::KEYS)->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_expiry_can_be_retained_but_never_set_to_a_different_past_instant(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $key = ApiKey::factory()->expired()->create();
        $path = self::KEYS.'/'.$key->id;
        $expired = $key->expires_at->toISOString();
        $this->postJson(self::KEYS, [
            ...self::KEY, 'expires_at' => $expired, 'scopes' => ['unknown'], 'ip_allowlist' => ['invalid'],
            'key_hash' => 'ignored', 'tenant_id' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors(['expires_at', 'scopes.0', 'ip_allowlist.0', 'key_hash', 'tenant_id']);
        $this->putJson($path, [...self::KEY, 'expires_at' => $expired])->assertOk()->assertJsonPath('data.api_key.is_expired', true);
        $this->patchJson($path, [...self::KEY, 'expires_at' => now()->subDays(2)->toISOString()])
            ->assertUnprocessable()->assertJsonValidationErrors('expires_at');
        $this->patchJson($path, [...self::KEY, 'expires_at' => null])->assertOk()->assertJsonPath('data.api_key.is_expired', false);
        $this->assertNull($key->refresh()->expires_at);
        $this->getJson(self::KEYS.'?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
        $config = IntegrationConfig::factory()->create();
        $config->delete();
        $this->postJson(self::KEYS, [...self::KEY, 'integration_config_id' => $config->id])
            ->assertUnprocessable()->assertJsonValidationErrors('integration_config_id');
    }

    public function test_tenants_and_standalone_admin_are_isolated_even_for_matching_names_and_config_ids(): void
    {
        Queue::fake();
        [$first, $second] = Tenant::factory()->count(2)->create();
        $tenantAdmin = User::factory()->admin()->create(['tenant_id' => $first->id]);
        $standalone = User::factory()->admin()->create();
        $foreignHook = Webhook::factory()->create([...self::HOOK, 'tenant_id' => $second->id]);
        $foreignKey = ApiKey::factory()->create(['tenant_id' => $second->id]);
        $foreignConfig = IntegrationConfig::factory()->create(['tenant_id' => $second->id]);
        $ownedConfig = IntegrationConfig::factory()->create(['tenant_id' => $first->id]);
        WebhookNetworkAllowlist::save(['10.0.0.5']);
        $hookPath = self::HOOKS.'/'.$foreignHook->id;
        $keyPath = self::KEYS.'/'.$foreignKey->id;
        foreach ([$tenantAdmin, $standalone] as $user) {
            $this->actingAs($user)->getJson(self::HOOKS)->assertOk()->assertJsonCount(0, 'data.items');
            $this->getJson(self::KEYS)->assertOk()->assertJsonCount(0, 'data.items')
                ->assertJsonCount($user->tenant_id === null ? 0 : 1, 'data.integration_configs');
            $this->patchJson($hookPath, self::HOOK)->assertNotFound();
            $this->postJson($hookPath.'/toggle')->assertNotFound();
            $this->postJson($hookPath.'/test')->assertNotFound();
            $this->getJson($hookPath.'/deliveries')->assertNotFound();
            $this->deleteJson($hookPath)->assertNotFound();
            $this->patchJson($keyPath, self::KEY)->assertNotFound();
            $this->postJson($keyPath.'/toggle')->assertNotFound();
            $this->deleteJson($keyPath)->assertNotFound();
            $this->postJson(self::KEYS, [...self::KEY, 'integration_config_id' => $foreignConfig->id])
                ->assertUnprocessable()->assertJsonValidationErrors('integration_config_id');

            $id = $this->postJson(self::HOOKS, self::HOOK)->assertCreated()->json('data.webhook.id');
            $this->assertDatabaseHas('webhooks', ['id' => $id, 'tenant_id' => $user->tenant_id]);
            $config = $user->tenant_id === null ? null : $ownedConfig->id;
            $id = $this->postJson(self::KEYS, [...self::KEY, 'integration_config_id' => $config])
                ->assertCreated()->json('data.api_key.id');
            $this->assertDatabaseHas('api_keys', ['id' => $id, 'tenant_id' => $user->tenant_id]);
            $this->patchJson(self::KEYS.'/'.$id, [...self::KEY, 'integration_config_id' => $foreignConfig->id])
                ->assertUnprocessable()->assertJsonValidationErrors('integration_config_id');
        }
        $this->actingAs($tenantAdmin)->getJson(self::HOOKS)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.can_edit_allowlist', false)->assertJsonPath('data.allowlist', []);
        $this->putJson(self::HOOKS.'/allowlist', ['entries' => []])->assertForbidden();
        $this->assertSame(['10.0.0.5/32'], WebhookNetworkAllowlist::entries());
        Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_login_permissions_and_restricted_roles_apply_to_both_resources(): void
    {
        $this->getJson(self::HOOKS)->assertUnauthorized();
        $this->getJson(self::KEYS)->assertUnauthorized();
        $editor = User::factory()->create();
        $this->actingAs($editor)->getJson(self::HOOKS)->assertForbidden();
        $this->getJson(self::KEYS)->assertForbidden();
        $editor->givePermissionTo('manage system settings');
        $this->getJson(self::HOOKS)->assertOk()->assertJsonPath('data.can_edit_allowlist', false);
        $this->putJson(self::HOOKS.'/allowlist', ['entries' => []])->assertForbidden();
        $this->getJson(self::KEYS)->assertOk();
        $users = [
            User::factory()->admin()->forcePasswordChange()->create(),
            User::factory()->admin()->create(['account_type' => 'workstation']),
        ];
        foreach (['Supervisor', 'Operator', 'Workstation', ShippedUnitTrace::ROLE] as $role) {
            $users[] = User::factory()->create()->assignRole(Role::findOrCreate($role, 'web'));
        }
        foreach ($users as $user) {
            $user->givePermissionTo('manage system settings');
            $this->actingAs($user)->getJson(self::HOOKS)->assertForbidden();
            $this->postJson(self::HOOKS, self::HOOK)->assertForbidden();
            $this->putJson(self::HOOKS.'/allowlist', ['entries' => []])->assertForbidden();
            $this->getJson(self::KEYS)->assertForbidden();
            $this->postJson(self::KEYS, self::KEY)->assertForbidden();
        }
    }
}
