<?php

namespace Tests\Feature\Api;

use App\Import\Importers\MaterialImporter;
use App\Models\InspectionPlan;
use App\Models\Material;
use App\Models\MaterialType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Erp\MaterialImportService;
use App\Services\Material\MaterialSyncService;
use App\Services\Settings\ConfigurationImporter;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MaterialTypeTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_categories_are_isolated_in_lists_route_bindings_and_writes(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        [$first, $second] = Tenant::factory()->count(2)->create();
        $tenantAdmin = User::factory()->admin()->create(['tenant_id' => $first->id]);
        $standaloneAdmin = User::factory()->admin()->create();
        $own = MaterialType::create(['code' => 'OWN', 'name' => 'Own', 'tenant_id' => $first->id]);
        $foreign = MaterialType::create(['code' => 'RAW', 'name' => 'Foreign raw', 'tenant_id' => $second->id]);
        $standalone = MaterialType::create(['code' => 'RAW', 'name' => 'Standalone raw']);

        $api = '/api/v1/material-types';
        $web = '/admin/material-types';
        $this->actingAs($tenantAdmin, 'web')->getJson('/api/collections/material_types')
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $own->id);
        $this->getJson($api)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $own->id])->assertJsonFragment(['id' => $standalone->id])
            ->assertJsonMissing(['id' => $foreign->id]);
        $this->getJson("$api/$own->id")->assertOk();
        $this->getJson("$api/$foreign->id")->assertNotFound();
        $this->getJson("$api/$standalone->id")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($tenantAdmin, 'web');
        $this->getJson("$web/$foreign->id/edit")->assertNotFound();
        $this->putJson("$web/$foreign->id", ['code' => 'EDIT', 'name' => 'Edit'])->assertNotFound();
        $this->deleteJson("$web/$foreign->id")->assertRedirect()->assertSessionHas('info');
        $this->getJson("$web/$standalone->id/edit")->assertForbidden();
        $this->putJson("$web/$standalone->id", ['code' => 'EDIT', 'name' => 'Edit'])->assertForbidden();
        $this->deleteJson("$web/$standalone->id")->assertForbidden();
        $this->assertDatabaseHas('material_types', ['id' => $foreign->id, 'name' => $foreign->name]);
        $this->assertDatabaseHas('material_types', ['id' => $standalone->id, 'name' => $standalone->name]);
        $this->post($web, ['code' => 'RAW', 'name' => 'Tenant raw'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('material_types', ['code' => 'RAW', 'tenant_id' => $first->id]);

        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($standaloneAdmin, 'web')->getJson($api)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $standalone->id);
        $this->getJson("$api/$own->id")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->actingAs($standaloneAdmin, 'web')->deleteJson("$web/$own->id")->assertRedirect()->assertSessionHas('info');
        $this->assertDatabaseHas('material_types', ['id' => $own->id]);
        $this->post($web, ['code' => 'NEW', 'name' => 'Standalone new'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('material_types', ['code' => 'NEW', 'tenant_id' => null]);
        $this->put("$web/$standalone->id", ['code' => 'RAW', 'name' => 'Edited standalone'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('material_types', ['id' => $standalone->id, 'name' => 'Edited standalone']);
        $this->delete("$web/$standalone->id")->assertRedirect()->assertSessionHas('success');
        $this->assertModelMissing($standalone);
    }

    public function test_v1_material_assignments_are_scoped_and_legacy_references_resolve(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        [$first, $second] = Tenant::factory()->count(2)->create();
        $admin = User::factory()->admin()->create(['tenant_id' => $first->id]);
        $shared = MaterialType::factory()->create();
        $own = MaterialType::factory()->create(['tenant_id' => $first->id]);
        $foreign = MaterialType::factory()->create(['tenant_id' => $second->id]);
        $legacy = Material::factory()->create(['tenant_id' => $first->id, 'material_type_id' => $shared->id]);
        $this->actingAs($admin)->getJson("/api/v1/materials/$legacy->id")
            ->assertOk()->assertJsonPath('data.material_type.id', $shared->id);
        $this->assertTrue($legacy->fresh()->materialType->is($shared));

        $url = '/api/v1/materials';
        $input = ['code' => 'SCOPE-MATERIAL', 'name' => 'Scoped material'];
        $this->postJson($url, $input + ['material_type_id' => $foreign->id])->assertUnprocessable()
            ->assertJsonValidationErrors('material_type_id');
        $this->patchJson("$url/$legacy->id", ['material_type_id' => $foreign->id])->assertUnprocessable()
            ->assertJsonValidationErrors('material_type_id');
        $this->assertDatabaseHas('materials', ['id' => $legacy->id, 'material_type_id' => $shared->id]);
        $this->postJson($url, $input + ['material_type_id' => $own->id])->assertCreated()
            ->assertJsonPath('data.material_type_id', $own->id);
        $this->patchJson("$url/$legacy->id", ['material_type_id' => $own->id])->assertOk()
            ->assertJsonPath('data.material_type_id', $own->id);
        $this->patchJson("$url/$legacy->id", ['material_type_id' => $shared->id])->assertOk()
            ->assertJsonPath('data.material_type_id', $shared->id);

        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->admin()->create(), 'web')
            ->delete("/admin/material-types/$shared->id")->assertRedirect()->assertSessionHas('error');
        $this->assertModelExists($shared);
    }

    public function test_invalid_foreign_material_references_do_not_block_owner_deletion(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        [$first, $second] = Tenant::factory()->count(2)->create();
        $admin = User::factory()->admin()->create(['tenant_id' => $first->id]);
        $type = MaterialType::factory()->create(['tenant_id' => $first->id]);
        $own = Material::factory()->create(['tenant_id' => $first->id, 'material_type_id' => $type->id]);
        $foreign = Material::factory()->create(['tenant_id' => $second->id, 'material_type_id' => $type->id]);
        $standalone = Material::factory()->create(['material_type_id' => $type->id]);
        $foreignPlan = InspectionPlan::factory()->create(['tenant_id' => $second->id, 'material_type_id' => $type->id, 'is_active' => true]);
        $foreign->delete();
        $url = "/admin/material-types/$type->id";

        $this->actingAs($admin)->delete($url)->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseHas('materials', ['id' => $foreign->id, 'material_type_id' => $type->id]);
        $own->update(['material_type_id' => null]);
        $this->delete($url)->assertRedirect()->assertSessionHas('success');
        $this->assertModelMissing($type);
        foreach ([$standalone, $foreign] as $material) {
            $this->assertDatabaseHas('materials', ['id' => $material->id, 'material_type_id' => null]);
        }
        $this->assertDatabaseHas('inspection_plans', ['id' => $foreignPlan->id, 'material_type_id' => null, 'is_active' => false]);
    }

    public static function materialUpdates(): array
    {
        return [
            'V1' => ['v1'],
            'web' => ['web'],
            'CSV backed by ERP import' => ['csv'],
            'settings import' => ['config'],
        ];
    }

    #[DataProvider('materialUpdates')]
    public function test_omitting_the_category_clears_legacy_foreign_references(string $surface): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        [$owner, $other] = Tenant::factory()->count(2)->create();
        $admin = User::factory()->admin()->create(['tenant_id' => $owner->id]);
        $foreign = MaterialType::factory()->create(['tenant_id' => $other->id]);
        $shared = MaterialType::factory()->create();
        $this->actingAs($admin);

        foreach ([$foreign, $shared] as $type) {
            $material = Material::factory()->create(['tenant_id' => $owner->id, 'material_type_id' => $type->id]);
            $values = ['code' => $material->code, 'name' => 'Updated material'];
            match ($surface) {
                'v1' => $this->patchJson("/api/v1/materials/$material->id", ['name' => $values['name']])->assertOk(),
                'web' => $this->put("/admin/materials/$material->id", $values)->assertRedirect()->assertSessionHasNoErrors(),
                'csv' => app(MaterialImporter::class)->import([$values], []),
                'config' => app(ConfigurationImporter::class)->import(['materials' => [$values]]),
            };
            $this->assertDatabaseHas('materials', ['id' => $material->id, 'name' => $values['name'],
                'material_type_id' => $type->is($shared) ? $shared->id : null]);
        }
    }

    public function test_config_import_clears_an_existing_category_when_the_new_reference_is_rejected(): void
    {
        [$owner, $other] = Tenant::factory()->count(2)->create();
        $admin = User::factory()->create(['tenant_id' => $owner->id]);
        $own = MaterialType::factory()->create(['tenant_id' => $owner->id]);
        $foreign = MaterialType::factory()->create(['tenant_id' => $other->id]);
        $material = Material::factory()->create(['tenant_id' => $owner->id, 'material_type_id' => $own->id]);

        $this->actingAs($admin);
        app(ConfigurationImporter::class)->import(['materials' => [
            ['code' => $material->code, 'name' => 'Updated configuration', 'material_type_id' => $foreign->id],
        ]]);
        $this->assertDatabaseHas('materials', ['id' => $material->id, 'name' => 'Updated configuration', 'material_type_id' => null]);
    }

    public function test_material_sync_uses_shared_categories_headlessly_and_prefers_the_callers_own_type(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        [$owner, $other] = Tenant::factory()->count(2)->create();
        $own = MaterialType::factory()->create(['tenant_id' => $owner->id, 'code' => 'raw_material']);
        MaterialType::factory()->create(['tenant_id' => $other->id, 'code' => 'raw_material']);
        $sync = app(MaterialSyncService::class);
        $row = ['external_code' => 'HEADLESS', 'name' => 'Imported material'];
        $this->assertFalse(app(TenantContext::class)->isEstablished());
        $this->assertSame(1, $sync->importFromExternalSystem('test-erp', [$row])['created']);
        $this->assertDatabaseHas('materials', ['external_code' => 'HEADLESS', 'tenant_id' => null, 'material_type_id' => null]);

        $shared = MaterialType::factory()->create(['code' => 'raw_material']);
        $this->assertSame(1, $sync->importFromExternalSystem('test-erp', [$row])['updated']);
        $this->assertDatabaseHas('materials', ['external_code' => 'HEADLESS', 'tenant_id' => null, 'material_type_id' => $shared->id]);

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $owner->id]))
            ->postJson('/api/v1/materials/import', [
                'source_system' => 'test-erp', 'materials' => [['external_code' => 'TENANT-IMPORT', 'name' => 'Tenant material']],
            ])->assertOk()->assertJsonPath('data.created', 1);
        $this->assertDatabaseHas('materials', ['external_code' => 'TENANT-IMPORT', 'tenant_id' => $owner->id, 'material_type_id' => $own->id]);
    }

    public function test_material_sync_only_updates_external_matches_in_the_current_scope(): void
    {
        $tenant = Tenant::factory()->create();
        $own = MaterialType::factory()->create(['tenant_id' => $tenant->id, 'code' => 'raw_material']);
        $shared = MaterialType::factory()->create(['code' => 'raw_material']);
        $external = ['external_code' => 'ERP-PART', 'external_system' => 'test-erp'];
        $owned = Material::factory()->create($external + ['tenant_id' => $tenant->id, 'material_type_id' => $own->id, 'name' => 'Tenant part']);
        $sync = app(MaterialSyncService::class);
        $row = ['external_code' => 'ERP-PART', 'name' => 'Standalone import'];
        $this->assertFalse(app(TenantContext::class)->isEstablished());

        $this->assertSame(['created' => 1, 'updated' => 0, 'errors' => []], $sync->importFromExternalSystem('test-erp', [$row]));
        $row['name'] = 'Standalone update';
        $this->assertSame(['created' => 0, 'updated' => 1, 'errors' => []], $sync->importFromExternalSystem('test-erp', [$row]));
        $this->assertDatabaseHas('materials', ['id' => $owned->id, 'name' => 'Tenant part', 'material_type_id' => $own->id]);

        $row['name'] = 'Tenant update';
        $result = app(TenantContext::class)->within($tenant->id, fn () => $sync->importFromExternalSystem('test-erp', [$row]));
        $this->assertSame(['created' => 0, 'updated' => 1, 'errors' => []], $result);
        $this->assertDatabaseHas('materials', ['id' => $owned->id, 'name' => 'Tenant update', 'material_type_id' => $own->id]);
        $this->assertDatabaseHas('materials', $external + ['tenant_id' => null, 'name' => 'Standalone update', 'material_type_id' => $shared->id]);
    }

    public function test_material_sync_generates_codes_within_the_current_tenant(): void
    {
        $tenant = Tenant::findOrFail(1);
        foreach (['ERP-PART', 'ERP-PART-1'] as $code) {
            Material::factory()->create(['tenant_id' => $tenant->id, 'code' => $code]);
        }

        $result = app(MaterialSyncService::class)->importFromExternalSystem('test-erp', [
            ['external_code' => 'ERP-PART', 'name' => 'Standalone base code'],
            ['external_code' => 'ERP PART', 'name' => 'Standalone suffixed code'],
        ]);

        $this->assertSame(['created' => 2, 'updated' => 0, 'errors' => []], $result);
        foreach (['ERP-PART' => 'ERP-PART', 'ERP PART' => 'ERP-PART-1'] as $externalCode => $code) {
            $this->assertDatabaseHas('materials', ['tenant_id' => $tenant->id, 'code' => $code]);
            $this->assertDatabaseHas('materials', ['tenant_id' => null, 'code' => $code, 'external_code' => $externalCode]);
        }
    }

    public function test_saving_a_projected_material_validates_its_category_against_the_stored_tenant(): void
    {
        [$tenant, $other] = Tenant::factory()->count(2)->create();
        $own = MaterialType::factory()->create(['tenant_id' => $tenant->id]);
        $foreign = MaterialType::factory()->create(['tenant_id' => $other->id]);
        $shared = MaterialType::factory()->create();

        foreach ([$own, $foreign, $shared] as $type) {
            $material = Material::factory()->manufactured()->create(['tenant_id' => $tenant->id, 'material_type_id' => $type->id]);
            $projected = Material::withoutGlobalScopes()->select('id', 'material_type_id')->findOrFail($material->id);
            $this->assertArrayNotHasKey('tenant_id', $projected->getAttributes());
            $this->assertArrayNotHasKey('is_manufactured', $projected->getAttributes());
            $projected->update(['name' => 'Projected update']);

            $this->assertDatabaseHas('materials', [
                'id' => $material->id, 'name' => 'Projected update', 'material_type_id' => $type->is($foreign) ? null : $type->id,
                'is_manufactured' => true,
            ]);
        }
    }

    public function test_headless_erp_creates_a_category_in_its_own_scope(): void
    {
        $first = Tenant::factory()->create();
        $foreign = MaterialType::create(['code' => 'RAW', 'name' => 'Raw material', 'tenant_id' => $first->id]);
        $tenant = Tenant::factory()->create();
        $import = app(MaterialImportService::class);
        $context = app(TenantContext::class);

        foreach ([$tenant->id, null] as $tenantId) {
            $context->within($tenantId, function () use ($import, $foreign, $tenantId) {
                $this->assertSame(1, $import->import([['code' => 'M-1', 'name' => 'Imported', 'category' => 'RAW']])['imported']);
                $type = MaterialType::findOrFail(Material::where('code', 'M-1')->sole()->material_type_id);
                $this->assertNotSame($foreign->id, $type->id);
                $this->assertSame($tenantId, $type->tenant_id);
            });
        }
    }
}
