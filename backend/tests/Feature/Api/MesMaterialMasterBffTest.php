<?php

namespace Tests\Feature\Api;

use App\Models\BomItem;
use App\Models\InspectionPlan;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\UnitAlias;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesMaterialMasterBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public static function scopes(): array
    {
        return ['single factory' => [false], 'tenant' => [true]];
    }

    #[DataProvider('scopes')]
    public function test_material_and_type_lifecycle(bool $tenant): void
    {
        $tenantId = $tenant ? Tenant::factory()->create()->id : null;
        $this->actingAs($this->editor($tenantId));
        $types = self::API.'/material-types';
        $type = ['code' => 'RAW', 'name' => '原料'];
        $id = $this->postJson($types, $type)->assertCreated()->assertJsonPath('data.read_only', false)->json('data.id');
        $this->assertDatabaseHas('material_types', ['id' => $id, 'tenant_id' => $tenantId]);
        $this->postJson($types, $type)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->putJson("$types/$id", ['code' => 'RAW', 'name' => '原材料'])->assertOk();
        $this->getJson($types.'?q=raw&per_page=1')->assertOk()->assertJsonPath('data.0.name', '原材料')
            ->assertJsonPath('meta.total', 1)->assertJsonMissingPath('data.0.is_active');

        $materials = self::API.'/materials';
        $material = $this->postJson($materials, ['code' => 'M-01', 'name' => '钢板'])->assertCreated()->json('data.id');
        $url = "$materials/$material";
        $data = [
            'code' => 'M-02', 'name' => '薄钢板', 'description' => '厚度 2 毫米',
            'material_type_id' => $id, 'unit_of_measure' => 'kg', 'tracking_type' => 'batch',
            'default_scrap_percentage' => '2.50', 'is_active' => false,
        ];
        $this->putJson($url, [...$data, 'tracking_reason' => '按炉批管理'])->assertOk()->assertJson(['data' => $data])
            ->assertJsonMissingPath('data.tracking_reason');
        $this->patchJson($url, ['code' => 'M-02'])->assertOk()->assertJsonPath('data.name', '薄钢板');
        $this->postJson($url.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', true);
        $this->postJson($url.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', false);
        $this->deleteJson("$types/$id")->assertUnprocessable()->assertJsonValidationErrors('material_type_id');
        $this->patchJson($url, ['material_type_id' => null])->assertOk()->assertJsonPath('data.material_type_id', null);
        $this->deleteJson("$types/$id")->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertDatabaseMissing('material_types', ['id' => $id]);
        $this->deleteJson($url)->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSoftDeleted('materials', ['id' => $material]);
        $this->deleteJson($url)->assertNotFound();
        $this->postJson($materials, ['code' => 'M-02', 'name' => '新钢板'])->assertCreated();
    }

    #[DataProvider('scopes')]
    public function test_alias_normalization_pagination_and_reuse(bool $tenant): void
    {
        $tenantId = $tenant ? Tenant::factory()->create()->id : null;
        $this->actingAs($this->editor($tenantId, 'tab:materials'));
        Material::factory()->create(['unit_of_measure' => '卷']);
        ProductType::factory()->create(['unit_of_measure' => '箱']);
        $url = self::API.'/unit-aliases';
        $id = $this->postJson($url, ['alias' => '  Reel    Pack. ', 'unit' => '盘'])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('unit_aliases', ['id' => $id, 'tenant_id' => $tenantId, 'alias_normalized' => 'reel pack']);
        $this->postJson($url, ['alias' => 'REEL pack', 'unit' => '卷'])
            ->assertUnprocessable()->assertJsonPath('errors.alias.0', '该单位别名已存在。');
        $this->putJson("$url/$id", ['alias' => 'REEL Pack', 'unit' => '盘'])->assertOk()->assertJsonPath('data.alias', 'REEL Pack');
        $this->postJson($url, ['alias' => 'Reel box', 'unit' => '箱'])->assertCreated();
        $this->patchJson("$url/$id", ['alias' => 'reel  box.'])->assertUnprocessable()->assertJsonValidationErrors('alias');
        $this->getJson($url.'?q=reel&per_page=1&page=2')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.page', 2);
        $result = $this->getJson($url.'?q='.urlencode('盘'))->assertOk()->assertJsonPath('data.0.id', $id);
        $units = $result->json('meta.known_units');
        $this->assertSame([], array_diff(['卷', '箱', '盘'], $units));
        $this->assertSame($units, array_unique($units));
        $this->deleteJson("$url/$id")->assertOk();
        $this->assertSoftDeleted('unit_aliases', ['id' => $id]);
        $this->patchJson("$url/$id", ['unit' => '箱'])->assertNotFound();
        $this->postJson($url, ['alias' => 'reel pack.', 'unit' => '箱'])->assertCreated();
    }

    #[DataProvider('scopes')]
    public function test_default_intake_mode_is_nullable_filterable_and_tenant_scoped(bool $tenant): void
    {
        $tenantId = $tenant ? Tenant::factory()->create()->id : null;
        $foreign = Material::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'default_intake_mode' => 'quality']);
        $this->actingAs($this->editor($tenantId));
        $path = self::API.'/materials';
        $row = ['code' => 'IQC-01', 'name' => '接线端子', 'default_intake_mode' => 'quality'];
        $id = $this->postJson($path, $row)->assertCreated()->assertJsonPath('data.default_intake_mode', 'quality')->json('data.id');
        $this->patchJson("$path/$foreign->id", ['default_intake_mode' => 'ordinary'])->assertNotFound();
        $this->getJson("$path?default_intake_mode=quality")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.default_intake_mode', 'quality');
        $this->patchJson("$path/$id", ['name' => '铜端子'])->assertOk()->assertJsonPath('data.default_intake_mode', 'quality');
        $this->patchJson("$path/$id", ['default_intake_mode' => 'ordinary'])->assertOk()->assertJsonPath('data.default_intake_mode', 'ordinary');
        $this->getJson("$path?default_intake_mode=ordinary")->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson("$path?default_intake_mode=default")->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("$path/$id", ['default_intake_mode' => null])->assertOk()->assertJsonPath('data.default_intake_mode', null);
        $this->getJson("$path?default_intake_mode=default")->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson("$path?default_intake_mode=ordinary")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$path?default_intake_mode=unknown")->assertUnprocessable()->assertJsonValidationErrors('default_intake_mode');
        foreach (['default', 'iqc', ['quality']] as $invalid) {
            $this->postJson($path, [...$row, 'code' => 'IQC-BAD', 'default_intake_mode' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('default_intake_mode');
            $this->patchJson("$path/$id", ['default_intake_mode' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('default_intake_mode');
        }
        $this->assertDatabaseHas('materials', ['id' => $id, 'default_intake_mode' => null]);
        $this->assertDatabaseHas('materials', ['id' => $foreign->id, 'default_intake_mode' => 'quality']);
    }

    public function test_partial_material_updates_preserve_units_and_repair_blank_legacy_units(): void
    {
        $this->actingAs($this->editor(null));
        $row = Material::factory()->create(['unit_of_measure' => '卷', 'default_scrap_percentage' => '2.50']);
        $url = self::API.'/materials/'.$row->id;

        $this->putJson($url, ['tracking_type' => 'serial', 'tracking_reason' => '逐件追溯'])->assertOk()->assertJsonPath('data.unit_of_measure', '卷');
        foreach ([null, '', '  '] as $unit) {
            $this->patchJson($url, ['unit_of_measure' => $unit])->assertOk()
                ->assertJsonPath('data.unit_of_measure', '卷')->assertJsonPath('data.tracking_type', 'serial')
                ->assertJsonPath('data.default_scrap_percentage', '2.50');
        }
        $this->assertSame('卷', $row->refresh()->unit_of_measure);
        $row->update(['unit_of_measure' => '']);
        $this->putJson($url, ['unit_of_measure' => null])->assertOk()->assertJsonPath('data.unit_of_measure', 'pcs');
        $this->assertSame('pcs', $row->refresh()->unit_of_measure);
    }

    public function test_invalid_writes_and_filters_are_rejected(): void
    {
        $this->actingAs($this->editor(null));
        $row = Material::factory()->create();
        $url = self::API.'/materials/'.$row->id;
        $other = Material::factory()->create();
        $this->patchJson($url, ['code' => $other->code])->assertUnprocessable()->assertJsonValidationErrors('code');
        foreach ([-1, 101, '1.234'] as $value) {
            $this->patchJson($url, ['default_scrap_percentage' => $value])->assertUnprocessable()
                ->assertJsonValidationErrors('default_scrap_percentage');
        }
        $this->putJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('_');
        $this->patchJson($url, ['tracking_type' => 'unknown', 'tenant_id' => 8, 'stock_quantity' => 42])
            ->assertUnprocessable()->assertJsonValidationErrors(['tracking_type', 'tenant_id', 'stock_quantity']);
        $this->postJson($url.'/toggle-active', ['is_active' => false])->assertUnprocessable();
        $this->assertTrue($row->refresh()->is_active);
        $this->postJson(self::API.'/material-types', ['code' => str_repeat('A', 31), 'is_active' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['code', 'name', 'is_active']);
        $this->postJson(self::API.'/unit-aliases', ['alias' => '...', 'unit' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['alias', 'unit']);
        $this->getJson(self::API.'/unit-aliases?per_page=101')->assertUnprocessable();
        $this->getJson(self::API.'/material-types?page=0')->assertUnprocessable();
        $this->getJson(self::API.'/material-types?q[]=1')->assertUnprocessable();
    }

    public function test_bom_and_lot_references_prevent_deletion_until_removed_or_exhausted(): void
    {
        $this->actingAs($this->editor(Tenant::factory()->create()->id));
        $material = Material::factory()->create();
        $url = self::API.'/materials/'.$material->id;
        $item = BomItem::factory()->create(['material_id' => $material->id]);
        $this->deleteJson($url)->assertUnprocessable()->assertJsonPath('errors.material.0', '该物料仍被 BOM 明细引用，无法删除，请改为停用。');
        $item->delete();
        $lot = MaterialLot::factory()->create(['material_id' => $material->id, 'quantity_available' => 0.01]);
        $this->deleteJson($url)->assertUnprocessable()->assertJsonPath('errors.material.0', '该物料仍有可用库存批次，无法删除。');
        $this->assertNotSoftDeleted($material);
        $lot->update(['quantity_available' => 0]);
        $this->deleteJson($url)->assertOk();
        $this->assertSoftDeleted($material);
    }

    public function test_shared_type_is_readable_but_writable_only_in_single_factory_scope(): void
    {
        $shared = MaterialType::factory()->create(['tenant_id' => null]);
        $tenantId = Tenant::factory()->create()->id;
        $foreign = Tenant::factory()->create()->id;
        $type = MaterialType::factory()->create(['tenant_id' => $foreign]);
        $material = Material::factory()->create(['tenant_id' => $foreign, 'material_type_id' => $type->id, 'unit_of_measure' => '外部物料']);
        $alias = UnitAlias::factory()->create(['tenant_id' => $foreign, 'unit' => '外部单位']);
        ProductType::factory()->create(['tenant_id' => $foreign, 'unit_of_measure' => '外部产品']);
        $global = UnitAlias::factory()->create(['tenant_id' => null, 'unit' => '外部全局']);
        $this->actingAs($this->editor($tenantId));
        $this->getJson(self::API.'/material-types')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $shared->id)->assertJsonPath('data.0.read_only', true);
        $aliases = $this->getJson(self::API.'/unit-aliases?q='.urlencode('外部'))->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame([], array_intersect(['外部物料', '外部单位', '外部产品', '外部全局'], $aliases->json('meta.known_units')));
        $url = self::API.'/materials/'.$material->id;
        $this->patchJson($url, ['name' => '改名'])->assertNotFound();
        $this->postJson($url.'/toggle-active')->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        foreach ([$type, $shared] as $denied) {
            $this->patchJson(self::API.'/material-types/'.$denied->id, ['name' => '改名'])->assertNotFound();
            $this->deleteJson(self::API.'/material-types/'.$denied->id)->assertNotFound();
        }
        foreach ([$alias, $global] as $denied) {
            $this->patchJson(self::API.'/unit-aliases/'.$denied->id, ['unit' => '卷'])->assertNotFound();
            $this->patchJson(self::API.'/unit-aliases/'.$denied->id, ['alias' => 'pcs'])->assertNotFound();
            $this->deleteJson(self::API.'/unit-aliases/'.$denied->id)->assertNotFound();
        }
        $own = Material::factory()->create(['tenant_id' => $tenantId, 'material_type_id' => null]);
        $this->patchJson(self::API.'/materials/'.$own->id, ['material_type_id' => $type->id])
            ->assertUnprocessable()->assertJsonValidationErrors('material_type_id');
        $this->patchJson(self::API.'/materials/'.$own->id, ['material_type_id' => $shared->id, 'code' => $material->code])->assertOk();
        $this->postJson(self::API.'/unit-aliases', ['alias' => $alias->alias, 'unit' => '箱'])->assertCreated();
    }

    public function test_shared_type_deletion_checks_references_in_other_tenants_including_trashed_records(): void
    {
        $type = MaterialType::factory()->create();
        $tenant = Tenant::factory()->create();
        $plan = InspectionPlan::factory()->create(['tenant_id' => $tenant->id, 'material_id' => null, 'material_type_id' => $type->id]);
        $this->actingAs($this->editor(null));
        $url = self::API.'/material-types/'.$type->id;
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('material_type_id');
        $plan->delete();
        $this->deleteJson($url)->assertUnprocessable();
        $this->assertSoftDeleted($plan);
        $this->assertDatabaseHas('material_types', ['id' => $type->id]);
    }

    public function test_authentication_roles_and_read_only_permissions_cover_all_endpoints(): void
    {
        $reads = [['GET', '/material-types'], ['GET', '/unit-aliases']];
        $writes = [
            ['PUT', '/materials/1'], ['POST', '/materials/1/toggle-active'], ['DELETE', '/materials/1'],
            ['POST', '/material-types'], ['PATCH', '/material-types/1'], ['DELETE', '/material-types/1'],
            ['POST', '/unit-aliases'], ['PUT', '/unit-aliases/1'], ['DELETE', '/unit-aliases/1'],
        ];
        foreach ([...$reads, ...$writes] as [$method, $path]) {
            $this->json($method, self::API.$path)->assertUnauthorized();
        }
        $actors = [
            User::factory()->operator()->create(),
            User::factory()->create(['account_type' => 'workstation'])->givePermissionTo(Execution::ENGINEER),
            $this->editor(null)->assignRole(Role::findOrCreate(ShippedUnitTrace::ROLE, 'web')),
        ];
        foreach ($actors as $actor) {
            $this->actingAs($actor);
            foreach ([...$reads, ...$writes] as [$method, $path]) {
                $this->json($method, self::API.$path)->assertForbidden();
            }
        }
        $this->actingAs($this->editor(null, Execution::QUALITY));
        foreach ($reads as [$method, $path]) {
            $this->json($method, self::API.$path)->assertOk();
        }
        foreach ($writes as [$method, $path]) {
            $this->json($method, self::API.$path)->assertForbidden();
        }
    }

    private function editor(?int $tenantId, string $permission = Execution::ENGINEER): User
    {
        return User::factory()->create(['tenant_id' => $tenantId])->givePermissionTo($permission);
    }
}
