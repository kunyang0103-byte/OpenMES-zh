<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialType;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\StandardActions;
use Database\Seeders\MaterialTypesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RouteAuxiliaryConsumableReferenceTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering';

    public function test_builtin_material_type_defaults_are_localized_once_without_touching_custom_names(): void
    {
        $types = [
            'raw_material' => ['原材料', 'Raw Material', ' RAW_MATERIAL ', ''],
            'semi_finished' => ['半成品', 'Semi-Finished Product', 'semi_finished', 'Semi-Finished'],
            'packaging' => ['包装材料', 'Packaging Material', 'packaging', '  '],
            'auxiliary' => ['辅料', 'Auxiliary Material', 'auxiliary', ''],
        ];
        $tenants = Tenant::factory()->count(3)->create();
        $table = DB::table('material_types');
        $expected = [];
        foreach ($types as $code => [$name, $default, $alias, $variant]) {
            foreach ([null, ...$tenants->modelKeys()] as $index => $tenant) {
                $old = [$default, $alias, $variant, '车间专用材料'][$index];
                $id = (clone $table)->insertGetId(['code' => $code, 'tenant_id' => $tenant, 'name' => $old]);
                $expected[$id] = $index === 3 ? $old : $name;
            }
        }
        $custom = (clone $table)->insertGetId(['code' => 'custom', 'name' => 'Raw Material']);
        $expected[$custom] = 'Raw Material';

        $migration = require database_path('migrations/2026_12_24_100000_localize_builtin_material_type_names.php');
        $migration->up();
        $this->assertSame($expected, (clone $table)->orderBy('id')->pluck('name', 'id')->all());
        $snapshot = (clone $table)->orderBy('id')->get();
        $this->travel(1)->minute();
        $migration->up();
        $migration->down();
        $this->assertEquals($snapshot, (clone $table)->orderBy('id')->get());

        (clone $table)->whereNull('tenant_id')->delete();
        $this->seed(MaterialTypesSeeder::class);
        foreach ($types as $code => [$name, $default]) {
            $standalone = (clone $table)->whereNull('tenant_id')->where('code', $code);
            $this->assertSame($name, $standalone->sole()->name);
            $standalone->update(['name' => $default]);
        }
        $this->seed(MaterialTypesSeeder::class);
        foreach ($types as $code => [$name]) {
            $this->assertSame($name, (clone $table)->whereNull('tenant_id')->where('code', $code)->sole()->name);
        }
        (clone $table)->whereNull('tenant_id')->where('code', 'packaging')->update(['name' => 'Custom Packaging']);
        $this->seed(MaterialTypesSeeder::class);
        $this->assertSame('Custom Packaging', (clone $table)->whereNull('tenant_id')->where('code', 'packaging')->sole()->name);
    }

    public function test_migration_and_seeder_idempotently_localize_auxiliary_without_overwriting_custom_names(): void
    {
        $tenantDefault = Tenant::factory()->create();
        $tenantLower = Tenant::factory()->create();
        $tenantCustom = Tenant::factory()->create();

        $standaloneId = DB::table('material_types')->insertGetId([
            'code' => 'auxiliary',
            'name' => 'Auxiliary Material',
            'tenant_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tenantDefaultId = DB::table('material_types')->insertGetId([
            'code' => 'auxiliary',
            'name' => 'Auxiliary Material',
            'tenant_id' => $tenantDefault->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tenantLowerId = DB::table('material_types')->insertGetId([
            'code' => 'auxiliary',
            'name' => 'auxiliary',
            'tenant_id' => $tenantLower->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tenantCustomId = DB::table('material_types')->insertGetId([
            'code' => 'auxiliary',
            'name' => '车间专用耗材',
            'tenant_id' => $tenantCustom->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_21_110000_localize_auxiliary_material_type_name.php');
        $migration->up();
        // Second invocation must be strictly idempotent.
        $migration->up();

        $this->assertSame('辅料', DB::table('material_types')->where('id', $standaloneId)->value('name'));
        $this->assertSame('辅料', DB::table('material_types')->where('id', $tenantDefaultId)->value('name'));
        $this->assertSame('辅料', DB::table('material_types')->where('id', $tenantLowerId)->value('name'));
        $this->assertSame('车间专用耗材', DB::table('material_types')->where('id', $tenantCustomId)->value('name'));

        // down() must be non-destructive and keep localized/custom names intact.
        $migration->down();
        $this->assertSame('辅料', DB::table('material_types')->where('id', $standaloneId)->value('name'));
        $this->assertSame('车间专用耗材', DB::table('material_types')->where('id', $tenantCustomId)->value('name'));

        // Seeder must not overwrite a standalone customized name on repeated boots.
        DB::table('material_types')->where('id', $standaloneId)->update(['name' => '定制辅料分类']);
        $this->seed(MaterialTypesSeeder::class);
        $this->assertSame('定制辅料分类', DB::table('material_types')->where('id', $standaloneId)->value('name'));

        // Fresh seed on empty table creates auxiliary directly as '辅料'.
        DB::table('material_types')->whereNull('tenant_id')->delete();
        $this->seed(MaterialTypesSeeder::class);
        $this->assertSame(
            '辅料',
            DB::table('material_types')->where('code', 'auxiliary')->whereNull('tenant_id')->value('name'),
        );
    }

    public function test_route_reference_data_exposes_material_type_code_with_tenant_isolation_and_preserves_sop_consumables(): void
    {
        $this->seed([RolesAndPermissionsSeeder::class, MaterialTypesSeeder::class]);

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $engineerA = User::factory()->create(['tenant_id' => $tenantA->id]);
        $engineerA->givePermissionTo([Execution::ENGINEER, 'tab:product_engineering', 'tab:production']);

        $engineerB = User::factory()->create(['tenant_id' => $tenantB->id]);
        $engineerB->givePermissionTo([Execution::ENGINEER, 'tab:product_engineering']);

        $auxType = MaterialType::whereNull('tenant_id')->where('code', 'auxiliary')->firstOrFail();
        $rawType = MaterialType::whereNull('tenant_id')->where('code', 'raw_material')->firstOrFail();
        $tenantBType = MaterialType::create(['code' => 'auxiliary', 'name' => '租户B辅料', 'tenant_id' => $tenantB->id]);

        $auxMaterial = Material::factory()->create([
            'tenant_id' => $tenantA->id,
            'code' => 'AUX-GLUE-01',
            'name' => '导热硅脂 704',
            'material_type_id' => $auxType->id,
            'tracking_type' => 'none',
            'is_active' => true,
        ]);
        $rawMaterial = Material::factory()->create([
            'tenant_id' => $tenantA->id,
            'code' => 'RAW-PUMP-01',
            'name' => '循环水泵',
            'material_type_id' => $rawType->id,
            'tracking_type' => 'serial',
            'is_active' => true,
        ]);
        $untypedMaterial = Material::factory()->create([
            'tenant_id' => $tenantA->id,
            'code' => 'MAT-UNTYPED',
            'name' => '未分类紧固件',
            'material_type_id' => null,
            'tracking_type' => 'none',
            'is_active' => true,
        ]);
        $otherTenantMaterial = Material::factory()->create([
            'tenant_id' => $tenantB->id,
            'code' => 'AUX-FOREIGN',
            'name' => '外租户辅料',
            'material_type_id' => $tenantBType->id,
            'is_active' => true,
        ]);

        $line = Line::factory()->create(['tenant_id' => $tenantA->id, 'is_active' => true]);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'is_active' => true]);
        $product = ProductType::factory()->create(['tenant_id' => $tenantA->id, 'is_active' => true]);
        $template = ProcessTemplate::factory()->create([
            'tenant_id' => $tenantA->id,
            'product_type_id' => $product->id,
            'is_active' => true,
        ]);
        $revision = ProductRevision::factory()->create([
            'product_type_id' => $product->id,
            'process_template_id' => $template->id,
            'lifecycle_status' => 'released',
        ]);

        $actions = app(StandardActions::class);
        $labelActionId = $actions->add($engineerA, ['code' => 'STD-LABEL', 'name' => '首次贴码并回扫', 'kind' => 'unit_label_confirm']);
        $bindActionId = $actions->add($engineerA, ['code' => 'STD-BIND', 'name' => '物料扫码安装', 'kind' => 'material_bind']);
        $finishActionId = $actions->add($engineerA, ['code' => 'STD-FIN', 'name' => '扫码完工', 'kind' => 'finish_step']);

        // 1. Unauthenticated request rejected with 401.
        $this->getJson(self::API."/routes/{$revision->id}")->assertUnauthorized();

        // 2. Happy path: show() and options() expose material_type_id / material_type_code / material_type_name.
        $this->actingAs($engineerA, 'web');
        $workspace = $this->getJson(self::API."/routes/{$revision->id}")->assertOk()->json('data');
        $options = $this->getJson(self::API."/revisions/{$revision->id}/route/options")->assertOk()->json('data');

        foreach ([$workspace['materials'], $options['materials']] as $materialList) {
            $byCode = collect($materialList)->keyBy('code');

            $this->assertTrue($byCode->has($auxMaterial->code));
            $this->assertSame($auxType->id, $byCode[$auxMaterial->code]['material_type_id']);
            $this->assertSame('auxiliary', $byCode[$auxMaterial->code]['material_type_code']);
            $this->assertSame('辅料', $byCode[$auxMaterial->code]['material_type_name']);

            $this->assertSame($rawType->id, $byCode[$rawMaterial->code]['material_type_id']);
            $this->assertSame('raw_material', $byCode[$rawMaterial->code]['material_type_code']);
            $this->assertSame($rawType->name, $byCode[$rawMaterial->code]['material_type_name']);

            $this->assertNull($byCode[$untypedMaterial->code]['material_type_id']);
            $this->assertNull($byCode[$untypedMaterial->code]['material_type_code']);
            $this->assertNull($byCode[$untypedMaterial->code]['material_type_name']);

            $this->assertFalse($byCode->has($otherTenantMaterial->code));
        }

        // 3. SOP consumables keep {name, code?, qty_note?} contract for both catalog-picked and free-text entries
        //    and do NOT leak into frozen BOM / warehouse issue rows.
        $draft = $this->postJson(self::API."/routes/{$revision->id}/draft")->assertCreated()->json('data');
        $saved = $this->putJson(self::API."/routes/{$revision->id}/draft", [
            'token' => $draft['token'],
            'design' => [
                'title' => '辅料 SOP 兼容验证路线',
                'line_id' => $line->id,
                'source' => 'trial',
                'bom' => [[
                    'id' => $rawMaterial->id,
                    'qty' => '1',
                    'supply_mode' => 'factory_bind',
                    'step_id' => 'step_10',
                ]],
                'steps' => [[
                    'id' => 'step_10',
                    'number' => 10,
                    'name' => '涂胶装配',
                    'responsible' => '装配员',
                    'station_id' => $station->id,
                    'consumables' => [
                        ['name' => '导热硅脂 704', 'code' => 'AUX-GLUE-01', 'qty_note' => '5g/台'],
                        ['name' => '防松标记笔', 'qty_note' => '按需'],
                    ],
                    'actions' => [
                        ['id' => 'act_label', 'action_version_id' => $labelActionId],
                        ['id' => 'act_bind', 'action_version_id' => $bindActionId],
                        ['id' => 'act_finish', 'action_version_id' => $finishActionId],
                    ],
                ]],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.inspection.valid', true)
            ->assertJsonPath('data.draft.design.steps.0.consumables.0.name', '导热硅脂 704')
            ->assertJsonPath('data.draft.design.steps.0.consumables.0.code', 'AUX-GLUE-01')
            ->assertJsonPath('data.draft.design.steps.0.consumables.1.name', '防松标记笔')
            ->json('data');

        $this->assertCount(1, $saved['inspection']['frozen']['bom']);
        $this->assertSame($rawMaterial->code, $saved['inspection']['frozen']['bom'][0]['code']);

        // 4. Tenant isolation: foreign tenant receives 404.
        $this->actingAs($engineerB, 'web')
            ->getJson(self::API."/routes/{$revision->id}")
            ->assertNotFound();
    }
}
