<?php

namespace Tests\Feature\Api;

use App\Models\Material;
use App\Models\MaterialType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MesMaterialMasterBatchTest extends TestCase
{
    use RefreshDatabase;

    private const MATERIALS = '/api/mes/v1/engineering/materials';

    private const BATCH = self::MATERIALS.'/batch-tracking';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_batch_updates_only_selected_materials_and_replays_without_changing_the_result(): void
    {
        $tenantId = Tenant::factory()->create()->id;
        $this->actingAs($this->actor($tenantId, Execution::ENGINEER));
        $first = Material::factory()->create(['tracking_type' => 'serial', 'unit_of_measure' => '卷']);
        $second = Material::factory()->inactive()->create(['tracking_type' => 'batch', 'material_type_id' => null]);
        $other = Material::factory()->create(['tracking_type' => 'batch']);

        foreach (['none' => [], 'batch' => ['reason' => '   '], 'serial' => ['reason' => '调整来料管理']] as $tracking => $reason) {
            $payload = ['material_ids' => [$second->id, $first->id], 'tracking_type' => $tracking, ...$reason];
            $response = $this->postJson(self::BATCH, $payload)->assertOk()->assertJsonPath('ok', true)
                ->assertJsonPath('data.updated_count', 2)->assertJsonPath('data.tracking_type', $tracking)
                ->assertJsonCount(2, 'data.items')->assertJsonMissingPath('data.items.0.tenant_id')
                ->assertJsonPath('data.items.0.id', $first->id)->assertJsonPath('data.items.0.tracking_type', $tracking)
                ->assertJsonPath('data.items.1.id', $second->id)->assertJsonPath('data.items.1.tracking_type', $tracking);
            $this->postJson(self::BATCH, $payload)->assertOk()->assertExactJson($response->json());
            $this->assertSame($tracking, $first->refresh()->tracking_type);
            $this->assertSame($tracking, $second->refresh()->tracking_type);
            $this->assertDatabaseHas('material_tracking_changes', [
                'material_id' => $first->id, 'to_type' => $tracking, 'source' => 'batch', 'reason' => trim($reason['reason'] ?? ''),
            ]);
            $this->assertSame('卷', $first->unit_of_measure);
            $this->assertFalse($second->is_active);
            $this->assertSame('batch', $other->refresh()->tracking_type);
        }
    }

    public function test_invalid_batches_are_rejected_before_writing(): void
    {
        $this->actingAs($this->actor(null, 'tab:materials'));
        $row = Material::factory()->create();
        $valid = ['material_ids' => [$row->id], 'tracking_type' => 'serial', 'reason' => '关键件追溯'];

        foreach ([
            [['reason' => ['invalid']], 'reason'],
            [['reason' => str_repeat('件', 501)], 'reason'],
            [['confirm_impact' => 'yes'], 'confirm_impact'],
            [['material_ids' => []], 'material_ids'],
            [['material_ids' => range(1, 201)], 'material_ids'],
            [['material_ids' => [$row->id, (string) $row->id]], 'material_ids.1'],
            [['material_ids' => [0]], 'material_ids.0'],
            [['material_ids' => ['abc']], 'material_ids.0'],
            [['tracking_type' => 'lot'], 'tracking_type'],
            [['tracking_type' => null], 'tracking_type'],
            [['tenant_id' => 1], 'tenant_id'],
        ] as [$changes, $field]) {
            $this->postJson(self::BATCH, [...$valid, ...$changes])->assertUnprocessable()
                ->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrors($field);
        }
        $this->assertSame('none', $row->refresh()->tracking_type);
    }

    public function test_batch_requires_a_material_write_grant_and_supports_single_factory_accounts(): void
    {
        $material = Material::factory()->create(['tenant_id' => null]);
        $payload = ['material_ids' => [$material->id], 'tracking_type' => 'serial', 'reason' => '客户要求'];
        $this->postJson(self::BATCH, $payload)->assertUnauthorized();
        $this->actingAs($this->actor(null, Execution::QUALITY))->postJson(self::BATCH, $payload)
            ->assertForbidden()->assertJsonPath('required_permissions', [Execution::ENGINEER, 'tab:materials']);
        $this->assertSame('none', $material->refresh()->tracking_type);
        $this->actingAs($this->actor(null, 'tab:materials'))->postJson(self::BATCH, $payload)
            ->assertOk()->assertJsonPath('data.updated_count', 1);
        $this->assertSame('serial', $material->refresh()->tracking_type);
    }

    public function test_foreign_missing_and_deleted_ids_reject_the_whole_batch_without_disclosing_ownership(): void
    {
        $tenantId = Tenant::factory()->create()->id;
        $foreign = Material::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $global = Material::factory()->create(['tenant_id' => null]);
        $this->actingAs($this->actor($tenantId, 'tab:materials'));
        $own = Material::factory()->create();
        $deleted = Material::factory()->create();
        $deleted->delete();

        foreach ([$foreign->id, $global->id, $deleted->id, $deleted->id + 1] as $id) {
            $payload = ['material_ids' => [$own->id, $id], 'tracking_type' => 'batch'];
            $this->postJson(self::BATCH.'-impact', $payload)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
            $this->postJson(self::BATCH, [...$payload, 'reason' => '按批次管理'])->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
            $this->assertSame('none', $own->refresh()->tracking_type);
        }
        foreach ([$foreign, $global, $deleted] as $row) {
            $this->assertDatabaseHas('materials', ['id' => $row->id, 'tracking_type' => 'none']);
        }
        $this->assertSoftDeleted($deleted);
    }

    public function test_material_catalog_filters_are_tenant_scoped_and_composable(): void
    {
        $tenantId = Tenant::factory()->create()->id;
        Material::factory()->create([
            'tenant_id' => Tenant::factory()->create()->id, 'code' => 'PUMP-OTHER',
            'name' => '循环泵', 'material_type_id' => null, 'tracking_type' => 'serial',
        ]);
        $this->actingAs($this->actor($tenantId, Execution::QUALITY));
        $type = MaterialType::factory()->create();
        $pump = Material::factory()->create([
            'code' => 'PUMP-01', 'name' => '循环泵', 'material_type_id' => $type->id, 'tracking_type' => 'serial',
        ]);
        $pipe = Material::factory()->inactive()->create([
            'code' => 'PIPE-02', 'name' => '水管', 'material_type_id' => null, 'tracking_type' => 'batch',
        ]);

        $this->getJson(self::MATERIALS)->assertOk()->assertJsonPath('meta.total', 2);
        foreach ([
            'q=pump' => $pump,
            'q='.urlencode('水管') => $pipe,
            'tracking_type=serial' => $pump,
            'material_type_id=0' => $pipe,
            'material_type_id='.$type->id => $pump,
            'is_active=true' => $pump,
            'is_active=false' => $pipe,
            'q=pipe&tracking_type=batch&material_type_id=0&is_active=0' => $pipe,
        ] as $query => $row) {
            $this->getJson(self::MATERIALS.'?'.$query)->assertOk()
                ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $row->id);
        }
        $this->getJson(self::MATERIALS.'?q=pump&tracking_type=batch')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::MATERIALS.'?tracking_type=invalid&material_type_id=-1')
            ->assertUnprocessable()->assertJsonValidationErrors(['tracking_type', 'material_type_id']);
    }

    private function actor(?int $tenantId, string $permission): User
    {
        return User::factory()->create(['tenant_id' => $tenantId])->givePermissionTo($permission);
    }
}
