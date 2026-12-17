<?php

namespace Tests\Feature\Api;

use App\Enums\ApiTokenScope;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\LineStatus;
use App\Models\MachineConnection;
use App\Models\MachineCounter;
use App\Models\MachineMessage;
use App\Models\Tenant;
use App\Models\TopicMapping;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesConnectivityBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/connectivity';

    private const DEVICES = self::API.'/connections';

    private const COUNTERS = self::API.'/counters';

    private const TOKENS = self::API.'/gateway-tokens';

    private function actor(?int $tenant = null, string $role = 'Admin', array $attributes = []): User
    {
        return User::factory()->create($attributes + ['tenant_id' => $tenant])->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function createDevice(string $protocol, array $attributes = []): int
    {
        $config = match ($protocol) {
            'mqtt' => ['broker_host' => '192.168.0.10'],
            'modbus' => ['host' => '10.0.0.8'],
            'opcua' => ['endpoint_url' => 'opc.tcp://172.16.0.1:4840'],
        };

        return $this->postJson(self::DEVICES, $attributes + ['name' => '测试台', 'protocol' => $protocol,
            'is_active' => true, $protocol => $config])->assertCreated()->json('data.id');
    }

    public function test_protocol_updates_preserve_secrets_and_never_serialize_them(): void
    {
        $this->actingAs($this->actor());
        foreach (['mqtt', 'modbus', 'opcua'] as $protocol) {
            $secret = Str::random(32);
            $key = Str::random(48);
            $config = match ($protocol) {
                'mqtt' => ['broker_host' => 'broker.factory.test', 'password' => $secret],
                'modbus' => ['host' => '10.0.1.10', 'unit_id' => 2],
                'opcua' => ['endpoint_url' => 'opc.tcp://192.168.1.9:4840', 'password' => $secret, 'client_key' => $key],
            };
            $create = $this->postJson(self::DEVICES, ['name' => '设备', 'protocol' => $protocol, $protocol => $config])->assertCreated()
                ->assertJsonPath('data.has_password', $protocol !== 'modbus')->assertJsonPath('data.has_client_key', $protocol === 'opcua');
            $id = $create->json('data.id');
            $url = self::DEVICES.'/'.$id;
            $device = MachineConnection::findOrFail($id);
            $relation = $protocol.'Connection';
            $stored = $device->{$relation};
            $blank = $clear = [];
            $forbidden = [$secret, $key, '"password"', '"client_key"', 'password_encrypted', 'client_key_encrypted'];
            foreach (['password' => $secret, 'client_key' => $key] as $field => $value) {
                if (isset($config[$field])) {
                    $cipher = $stored->{$field.'_encrypted'};
                    $this->assertSame($value, Crypt::decryptString($cipher));
                    $forbidden[] = $cipher;
                    $blank[$field] = '';
                    $clear['clear_'.$field] = true;
                }
            }
            $patch = $this->patchJson($url, ['name' => '新名称', $protocol => $blank ?: ['port' => 503]])->assertOk()->assertJsonPath('data.name', '新名称');
            $this->assertSame(1, $device->{$relation}()->count());
            foreach ($blank as $field => $value) {
                $this->assertSame($stored->{$field.'_encrypted'}, $stored->fresh()->{$field.'_encrypted'});
            }
            $this->patchJson($url, ['name' => '再次编辑'])->assertOk();
            $this->patchJson($url, ['protocol' => $protocol === 'mqtt' ? 'modbus' : 'mqtt'])->assertUnprocessable();
            $toggle = $this->postJson($url.'/toggle')->assertOk()->assertJsonPath('data.is_active', true);
            foreach ([$create, $patch, $toggle, $this->getJson($url)->assertOk(), $this->getJson(self::DEVICES)->assertOk()] as $response) {
                foreach ($forbidden as $text) {
                    $this->assertStringNotContainsString($text, json_encode($response->json(), JSON_UNESCAPED_SLASHES));
                }
            }
            if ($clear) {
                $this->putJson($url, [$protocol => $clear])->assertOk()->assertJsonPath('data.has_password', false)->assertJsonPath('data.has_client_key', false);
            }
            $this->deleteJson($url)->assertOk();
            $this->assertSoftDeleted($device);
            $this->assertSoftDeleted($stored);
            $this->getJson($url)->assertNotFound();
        }
    }

    public function test_invalid_hosts_and_protocols_are_refused_and_private_factory_networks_are_allowed(): void
    {
        $this->actingAs($this->actor());
        foreach (['device.Localhost.', 'localhost.localdomain', 'metadata.goog', 'instance-data',
            '169.254.169.254', '169.254.170.2', '100.100.100.200', 'fd00:ec2::254', '169.254.1.2',
            'fe80::1', '0.1.2.3', '::', '224.1.2.3', 'ff02::1', '::ffff:169.254.169.254', 'host name', ' host', "ab\ncd"] as $host) {
            $this->postJson(self::DEVICES, ['name' => '设备', 'protocol' => 'mqtt', 'mqtt' => ['broker_host' => $host]])->assertUnprocessable();
        }
        foreach (['https://10.0.0.1', 'opc.tcp://[fd00:ec2::254]:4840', 'opc.tcp://user@192.168.1.1', 'opc.tcp://169.254.4.2'] as $url) {
            $this->postJson(self::DEVICES, ['name' => '设备', 'protocol' => 'opcua', 'opcua' => ['endpoint_url' => $url]])->assertUnprocessable();
        }
        $this->postJson(self::DEVICES, ['name' => '设备', 'protocol' => 'rest'])->assertUnprocessable();
        $this->assertDatabaseCount('machine_connections', 0);
        $id = $this->createDevice('modbus');
        $this->patchJson(self::DEVICES.'/'.$id, ['modbus' => ['host' => '169.254.169.254']])->assertUnprocessable();
        $this->assertSame('10.0.0.8', MachineConnection::findOrFail($id)->modbusConnection->host);
    }

    public function test_certificate_flags_preserve_blanks_and_require_explicit_clear(): void
    {
        $this->actingAs($this->actor());
        foreach (['mqtt' => 'ca_cert', 'opcua' => 'client_cert'] as $protocol => $field) {
            $url = self::DEVICES.'/'.$this->createDevice($protocol);
            $value = Str::random(64);
            $this->patchJson($url, [$protocol => [$field => $value]])->assertOk()->assertJsonPath("data.has_$field", true)
                ->assertJsonMissingPath("data.$protocol.$field")->assertDontSee($value);
            $this->patchJson($url, [$protocol => [$field => '']])->assertOk()->assertJsonPath("data.has_$field", true);
            $this->patchJson($url, [$protocol => [$field => $value, "clear_$field" => true]])->assertUnprocessable()
                ->assertJsonValidationErrors("$protocol.$field");
            $this->getJson(self::DEVICES)->assertOk()->assertDontSee($value);
            $this->patchJson($url, [$protocol => ["clear_$field" => true]])->assertOk()->assertJsonPath("data.has_$field", false);
        }
    }

    public function test_port_limits_match_storage_for_each_protocol(): void
    {
        $this->actingAs($this->actor());
        foreach (['mqtt' => 'broker_port', 'modbus' => 'port'] as $protocol => $field) {
            $url = self::DEVICES.'/'.$this->createDevice($protocol);
            $this->patchJson($url, [$protocol => [$field => 32767]])->assertOk();
            $this->patchJson($url, [$protocol => [$field => 32768]])->assertUnprocessable()->assertJsonValidationErrors("$protocol.$field");
        }
        $url = self::DEVICES.'/'.$this->createDevice('opcua');
        $this->patchJson($url, ['opcua' => ['endpoint_url' => 'opc.tcp://device.test:65535']])->assertOk();
        $this->patchJson($url, ['opcua' => ['endpoint_url' => 'opc.tcp://device.test:65536']])->assertUnprocessable();
    }

    public function test_mqtt_topics_mappings_messages_and_parent_and_protocol_boundaries(): void
    {
        $this->actingAs($this->actor());
        $id = $this->createDevice('mqtt');
        $base = self::DEVICES.'/'.$id;
        $other = self::DEVICES.'/'.$this->createDevice('mqtt');
        $this->getJson($base.'/tags')->assertNotFound();
        $this->getJson(self::DEVICES.'/'.$this->createDevice('modbus').'/topics')->assertNotFound();
        $topic = $this->postJson($base.'/topics', ['topic_pattern' => 'line/one'])->assertCreated()->json('data.id');
        $url = $base.'/topics/'.$topic;
        $this->patchJson($url, ['payload_format' => 'plain'])->assertOk()->assertJsonPath('data.payload_format', 'plain');
        $this->deleteJson($other.'/topics/'.$topic)->assertNotFound();
        $mappings = $url.'/mappings';
        $this->postJson($mappings, ['action_type' => 'log_event', 'condition_expr' => 'invalid'])->assertUnprocessable();
        $this->postJson($mappings, ['action_type' => 'webhook_forward', 'action_params' => ['url' => 'http://169.254.169.254']])->assertUnprocessable();
        foreach (array_keys(TopicMapping::ACTION_LABELS) as $type) {
            $params = $type === 'webhook_forward' ? ['url' => 'https://8.8.8.8/receive'] : [];
            $mapping = $this->postJson($mappings, ['action_type' => $type, 'action_params' => $params, 'condition_expr' => 'value > 0'])
                ->assertCreated()->assertJsonPath('data.action_type', $type)->json('data.id');
            $this->patchJson($mappings.'/'.$mapping, ['priority' => 11])->assertOk();
            if ($type === 'webhook_forward') {
                $this->patchJson($mappings.'/'.$mapping, ['action_params' => ['url' => 'http://127.0.0.1']])->assertUnprocessable();
            }
            if ($type === 'count_step') {
                $this->postJson(self::COUNTERS.'/register', ['source_type' => 'mapping', 'source_id' => $mapping])->assertCreated();
            }
        }
        $this->getJson($base.'/topics')->assertOk()->assertJsonCount(8, 'data.0.mappings');
        $second = $this->postJson($base.'/topics', ['topic_pattern' => 'line/two'])->assertCreated()->json('data.id');
        $this->deleteJson($base."/topics/$second/mappings/$mapping")->assertNotFound();
        $this->deleteJson($mappings.'/'.$mapping)->assertOk();
        MachineMessage::create(['machine_connection_id' => $id, 'topic' => 'line/one', 'raw_payload' => '敏感载荷',
            'processing_status' => 'ok', 'received_at' => now()]);
        $this->getJson($base.'/messages')->assertOk()->assertJsonPath('data.0.topic', 'line/one')->assertJsonMissingPath('data.0.raw_payload');
        $this->deleteJson($url)->assertOk();
        $this->getJson(self::COUNTERS)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_mapping_references_require_tenant_ownership_and_a_matching_line(): void
    {
        $tenant = Tenant::factory()->create()->id;
        $other = Tenant::factory()->create()->id;
        $line = Line::factory()->create(['tenant_id' => $tenant]);
        $second = Line::factory()->create(['tenant_id' => $tenant]);
        $foreign = Line::factory()->create(['tenant_id' => $other]);
        $issue = IssueType::factory()->create(['tenant_id' => $other]);
        $foreignStatus = LineStatus::create(['name' => '外部状态', 'line_id' => $foreign->id]);
        $localStatus = LineStatus::create(['name' => '本线状态', 'line_id' => $line->id]);
        $global = LineStatus::create(['name' => '通用状态']);

        $this->actingAs($this->actor($tenant));
        $topics = self::DEVICES.'/'.$this->createDevice('mqtt').'/topics';
        $topic = $this->postJson($topics, ['topic_pattern' => 'line/status'])->assertCreated()->json('data.id');
        $url = $topics.'/'.$topic.'/mappings';
        $this->postJson($url, ['action_type' => TopicMapping::ACTION_CREATE_ISSUE, 'action_params' => ['issue_type_id' => $issue->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('action_params.issue_type_id');
        $action = ['action_type' => TopicMapping::ACTION_UPDATE_LINE_STATUS];
        $this->postJson($url, $action + ['action_params' => ['status_id' => $foreignStatus->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('action_params.status_id');
        $mapping = $this->postJson($url, $action + ['action_params' => ['line_id' => $line->id, 'status_id' => $localStatus->id]])
            ->assertCreated()->json('data.id');
        $this->patchJson($url.'/'.$mapping, ['action_params' => ['line_id' => $second->id, 'status_id' => $localStatus->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('action_params.status_id');
        $this->patchJson($url.'/'.$mapping, ['action_params' => ['line_id' => $second->id, 'status_id' => $global->id]])->assertOk();
        $localStatus->delete();
        $this->patchJson($url.'/'.$mapping, ['action_params' => ['status_id' => $localStatus->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('action_params.status_id');
    }

    public function test_tag_counter_configuration_reset_simulation_and_single_review(): void
    {
        $station = Workstation::factory()->create(['line_id' => Line::factory()->create()->id]);
        $this->actingAs($this->actor());
        $tags = self::DEVICES.'/'.$this->createDevice('modbus', ['line_id' => $station->line_id]).'/tags';
        $body = ['name' => '良品数', 'address' => '40001', 'signal_type' => 'good_count', 'workstation_id' => $station->id];
        $tag = $this->postJson($tags, $body)->assertCreated()->json('data.id');
        $otherLine = Line::factory()->create();
        $otherStation = Workstation::factory()->for($otherLine)->create();
        $this->patchJson(dirname($tags), ['line_id' => $otherLine->id])->assertUnprocessable()->assertJsonValidationErrors('line_id');
        $this->patchJson($tags.'/'.$tag, ['workstation_id' => $otherStation->id])->assertUnprocessable()->assertJsonValidationErrors('workstation_id');
        $this->patchJson($tags.'/'.$tag, ['name' => '更新点位'])->assertOk();
        $this->getJson($tags)->assertOk()->assertJsonPath('data.0.name', '更新点位');
        $other = self::DEVICES.'/'.$this->createDevice('opcua').'/tags';
        $this->deleteJson($other.'/'.$tag)->assertNotFound();
        $this->postJson($other, ['address' => 'ns=1;s=Count'] + $body)->assertCreated();
        $source = ['source_type' => 'tag', 'source_id' => $tag];
        $counter = $this->postJson(self::COUNTERS.'/register', $source)->assertCreated()->json('data.id');
        $this->postJson(self::COUNTERS.'/register', $source)->assertOk()->assertJsonPath('data.id', $counter);
        $url = self::COUNTERS.'/'.$counter;
        $this->getJson(self::COUNTERS)->assertOk()->assertJsonPath('data.0.line_id', $station->line_id)
            ->assertJsonPath('data.0.tag_workstation_id', $station->id);
        $this->patchJson($url, ['mode' => 'cumulative', 'kind' => 'good', 'workstation_id' => $otherStation->id, 'note' => '越线'])
            ->assertUnprocessable()->assertJsonValidationErrors('workstation_id');
        $this->postJson($url.'/simulate', ['value' => 1])->assertNotFound();
        $this->patchJson($url, ['mode' => 'cumulative', 'kind' => 'good', 'workstation_id' => $station->id, 'note' => '关联工位'])->assertOk();
        $this->postJson($url.'/reset', ['note' => '校准'])->assertOk();
        MachineCounter::findOrFail($counter)->update(['is_simulated' => true]);
        $this->travel(1)->seconds();
        $this->postJson($url.'/simulate', ['value' => 5])->assertOk()->assertJsonPath('data.status', 'baseline');
        $this->travel(1)->seconds();
        $payload = ['value' => 7, 'event_id' => 'sample-7'];
        $reading = $this->postJson($url.'/simulate', $payload)->assertOk()->assertJsonPath('data.status', 'unassigned')->json('data.id');
        $this->postJson($url.'/simulate', $payload)->assertOk()->assertJsonPath('data.id', $reading);
        $this->getJson($url.'/readings')->assertOk()->assertJsonPath('data.0.id', $reading)
            ->assertJsonPath('data.0.kind', 'good')->assertJsonMissingPath('data.0.payload');
        $review = $url."/readings/$reading/review";
        $decision = ['decision' => 'dismiss', 'note' => '排除校准数据'];
        $this->postJson($review, $decision)->assertOk();
        $this->postJson($review, $decision)->assertUnprocessable();
        $this->deleteJson($tags.'/'.$tag)->assertOk();
        $this->getJson(self::COUNTERS)->assertOk()->assertJsonPath('data.0.label', '已移除的点位');
    }

    public function test_tenant_active_line_and_station_scope_for_devices_and_monitor(): void
    {
        foreach ([null, Tenant::factory()->create()->id, Tenant::factory()->create()->id] as $i => $tenant) {
            $actors[$i] = $this->actor($tenant);
            $lines[$i] = Line::factory()->create(['tenant_id' => $tenant]);
            $stations[$i] = Workstation::factory()->create(['line_id' => $lines[$i]->id]);
        }
        $this->actingAs($actors[1]);
        $id = $this->createDevice('modbus', ['line_id' => $lines[1]->id]);
        $url = self::DEVICES.'/'.$id;
        $this->patchJson($url, ['line_id' => $lines[2]->id])->assertNotFound();
        $this->postJson($url.'/tags', ['workstation_id' => $stations[2]->id, 'name' => '无效', 'address' => '1', 'signal_type' => 'state'])->assertNotFound();
        $this->postJson(self::API.'/monitor/workstations/'.$stations[1]->id.'/state', ['state' => 'RUNNING'])->assertOk();
        $this->getJson(self::API.'/monitor')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.state', 'RUNNING');
        foreach ([0, 2] as $i) {
            $this->actingAs($actors[$i])->getJson(self::DEVICES)->assertOk()->assertJsonCount(0, 'data');
            $this->deleteJson($url)->assertNotFound();
            $this->getJson($url.'/messages')->assertNotFound();
            $this->postJson(self::API.'/monitor/workstations/'.$stations[1]->id.'/state', ['state' => 'STOPPED'])->assertNotFound();
            $this->getJson(self::API.'/options')->assertOk()->assertJsonCount(1, 'data.workstations')
                ->assertJsonPath('data.workstations.0.id', $stations[$i]->id);
        }
        $lines[2]->update(['is_active' => false]);
        $this->getJson(self::API.'/monitor')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_gateway_token_is_shown_once_and_only_owned_gateway_credentials_can_be_revoked(): void
    {
        $actor = $this->actor();
        $other = $this->actor()->createToken('其他用户', ApiTokenScope::MachineGateway->abilities());
        $full = $actor->createToken('全能令牌');
        $read = $actor->createToken('只读令牌', ApiTokenScope::ReadOnly->abilities());
        $this->actingAs($actor)->postJson(self::TOKENS, ['name' => '越权', 'abilities' => ['*']])->assertUnprocessable();
        $response = $this->postJson(self::TOKENS, ['name' => '网关'])->assertCreated()->assertJsonMissingPath('data.token');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertNotEmpty($response->json('data.plain_text_token'));
        $id = $response->json('data.id');
        $this->assertSame(['machine-gateway'], $actor->tokens()->findOrFail($id)->abilities);
        $this->getJson(self::TOKENS)->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.token')->assertJsonMissingPath('data.0.plain_text_token');
        foreach ([$full, $read, $other] as $denied) {
            $this->deleteJson(self::TOKENS.'/'.$denied->accessToken->id)->assertNotFound();
        }
        $this->deleteJson(self::TOKENS.'/'.$id)->assertOk();
        $this->deleteJson(self::TOKENS.'/'.$id)->assertNotFound();
    }

    public function test_connectivity_managers_without_admin_role_cannot_manage_gateway_tokens(): void
    {
        foreach (['tab:connectivity', 'manage system settings'] as $permission) {
            $actor = $this->actor(role: '配置员')->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            $token = $actor->createToken('已有网关', ApiTokenScope::MachineGateway->abilities())->accessToken;
            $this->actingAs($actor)->getJson(self::DEVICES)->assertOk();
            $this->getJson(self::TOKENS)->assertForbidden();
            $this->postJson(self::TOKENS, ['name' => '新网关'])->assertForbidden();
            $this->deleteJson(self::TOKENS.'/'.$token->id)->assertForbidden();
            $this->assertSame($token->id, $actor->tokens()->sole()->id);
        }
    }

    public function test_supervisor_permissions_and_dedicated_accounts(): void
    {
        $this->getJson(self::API.'/options')->assertUnauthorized();
        $manage = Permission::findOrCreate('tab:connectivity', 'web');
        $this->actingAs($this->actor(role: '配置员')->givePermissionTo($manage))->getJson(self::DEVICES)->assertOk();
        foreach ([Execution::SUPERVISE, 'tab:machine_counters', null] as $permission) {
            $actor = $this->actor(role: $permission ? '操作员' : 'Supervisor');
            if ($permission) {
                $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            }
            $this->actingAs($actor)->getJson(self::API.'/options')->assertOk()->assertJsonPath('data.can_manage', false);
            $this->getJson(self::COUNTERS)->assertOk();
            $this->getJson(self::API.'/monitor')->assertOk();
            $this->getJson(self::DEVICES)->assertForbidden();
            $this->postJson(self::TOKENS, ['name' => '网关'])->assertForbidden();
        }
        foreach ([$this->actor(role: '访客'), $this->actor(attributes: ['account_type' => 'workstation']),
            $this->actor(attributes: ['force_password_change' => true]), $this->actor(role: ShippedUnitTrace::ROLE)->givePermissionTo($manage)] as $denied) {
            $this->actingAs($denied)->getJson(self::API.'/options')->assertForbidden();
            $this->getJson(self::DEVICES)->assertForbidden();
        }
    }
}
