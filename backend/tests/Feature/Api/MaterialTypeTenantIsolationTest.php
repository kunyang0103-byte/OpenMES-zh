<?php

namespace Tests\Feature\Api;

use App\Models\Material;
use App\Models\MaterialType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Erp\MaterialImportService;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->getJson($api)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
        $this->getJson("$api/$own->id")->assertOk();
        foreach ([$foreign, $standalone] as $hidden) {
            $this->getJson("$api/$hidden->id")->assertNotFound();
        }
        $this->actingAs($tenantAdmin, 'web');
        foreach ([$foreign, $standalone] as $hidden) {
            $this->getJson("$web/$hidden->id/edit")->assertNotFound();
            $this->putJson("$web/$hidden->id", ['code' => 'EDIT', 'name' => 'Edit'])->assertNotFound();
            $this->deleteJson("$web/$hidden->id")->assertRedirect()->assertSessionHas('info');
            $this->assertDatabaseHas('material_types', ['id' => $hidden->id, 'name' => $hidden->name]);
        }
        $this->post($web, ['code' => 'RAW', 'name' => 'Tenant raw'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('material_types', ['code' => 'RAW', 'tenant_id' => $first->id]);

        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($standaloneAdmin, 'web')->getJson($api)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $standalone->id);
        $this->getJson("$api/$own->id")->assertNotFound();
        $this->actingAs($standaloneAdmin, 'web')->deleteJson("$web/$own->id")->assertRedirect()->assertSessionHas('info');
        $this->assertDatabaseHas('material_types', ['id' => $own->id]);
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
