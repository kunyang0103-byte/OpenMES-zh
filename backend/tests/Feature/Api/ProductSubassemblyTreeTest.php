<?php

namespace Tests\Feature\Api;

use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductSubassemblyTreeTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering/products';

    private Tenant $tenant;

    private User $engineer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->tenant = Tenant::create(['name' => '液冷总成工厂']);
        $this->engineer = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->engineer->givePermissionTo(Execution::ENGINEER);
    }

    public function test_builds_multi_level_subassembly_tree_and_reverse_parent_links(): void
    {
        $this->actingAs($this->engineer);

        // Finished product: CDU-300
        $cdu = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CDU-300', 'name' => '3.0MW 液冷 CDU',
            'product_kind' => ProductType::KIND_FINISHED, 'unit_of_measure' => '台',
        ]);
        $cduTemplate = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $cdu->id, 'name' => 'CDU 总装模板', 'version' => 2, 'is_active' => true,
        ]);
        $cduStep = TemplateStep::factory()->create([
            'process_template_id' => $cduTemplate->id, 'step_number' => 20, 'name' => '主装集成',
        ]);
        $cduRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $cdu->id, 'process_template_id' => $cduTemplate->id, 'revision_code' => 'A2',
        ]);
        DB::table('execution_route_versions')->insert([
            'product_revision_id' => $cduRev->id, 'version' => 3, 'source' => 'trial',
            'definition' => json_encode(['steps' => [], 'bom' => []]), 'frozen' => json_encode(['steps' => [], 'bom' => []]),
            'edit_token' => (string) Str::ulid(), 'edited_by' => $this->engineer->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Level-1 semi-finished product: CTRL-BOX (linked via manufactured material)
        $box = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CTRL-BOX', 'name' => '电控箱总成',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '套',
        ]);
        $boxTemplate = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $box->id, 'name' => '电控箱装配', 'version' => 1, 'is_active' => true,
        ]);
        $boxStep = TemplateStep::factory()->create([
            'process_template_id' => $boxTemplate->id, 'step_number' => 10, 'name' => '板卡安装',
        ]);
        $boxRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $box->id, 'process_template_id' => $boxTemplate->id, 'revision_code' => 'B1',
        ]);
        DB::table('execution_route_versions')->insert([
            'product_revision_id' => $boxRev->id, 'version' => 1, 'source' => 'trial',
            'definition' => json_encode(['steps' => [], 'bom' => []]), 'frozen' => json_encode(['steps' => [], 'bom' => []]),
            'edit_token' => (string) Str::ulid(), 'edited_by' => $this->engineer->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $boxMaterial = Material::factory()->manufactured($boxTemplate->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CTRL-BOX', 'name' => '电控箱总成',
            'tracking_type' => 'serial', 'unit_of_measure' => '套',
        ]);

        // Level-2 semi-finished product: PCB-MAIN (nested under CTRL-BOX)
        $pcb = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'PCB-MAIN', 'name' => '主控板组件',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '块',
        ]);
        $pcbTemplate = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $pcb->id, 'name' => '主控板测试', 'version' => 1, 'is_active' => true,
        ]);
        $pcbMaterial = Material::factory()->manufactured($pcbTemplate->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'PCB-MAIN', 'name' => '主控板组件',
            'tracking_type' => 'serial', 'unit_of_measure' => '块',
        ]);

        // Level-1 direct product_type BOM reference: PUMP-MOD
        $pumpMod = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'PUMP-MOD', 'name' => '循环泵模组',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '组',
        ]);

        // Purchased raw material — MUST NOT appear in the semi-finished tree
        $bolt = Material::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'BOLT-M8', 'name' => 'M8 紧固螺栓',
            'is_manufactured' => false, 'tracking_type' => 'none',
        ]);

        // Wire BOMs: CDU -> 2 x CTRL-BOX, 1 x PUMP-MOD, 10 x BOLT-M8; CTRL-BOX -> 3 x PCB-MAIN
        BomItem::create([
            'process_template_id' => $cduTemplate->id, 'template_step_id' => $cduStep->id,
            'material_id' => $boxMaterial->id, 'quantity_per_unit' => 2, 'scrap_percentage' => 1.5,
            'supply_mode' => BomItem::SUPPLY_FACTORY_BIND, 'sort_order' => 1,
        ]);
        BomItem::create([
            'process_template_id' => $cduTemplate->id, 'template_step_id' => $cduStep->id,
            'product_type_id' => $pumpMod->id, 'quantity_per_unit' => 1, 'scrap_percentage' => 0,
            'sort_order' => 2,
        ]);
        BomItem::create([
            'process_template_id' => $cduTemplate->id, 'material_id' => $bolt->id,
            'quantity_per_unit' => 10, 'sort_order' => 3,
        ]);
        BomItem::create([
            'process_template_id' => $boxTemplate->id, 'template_step_id' => $boxStep->id,
            'material_id' => $pcbMaterial->id, 'quantity_per_unit' => 3, 'scrap_percentage' => 0,
            'sort_order' => 1,
        ]);

        $response = $this->getJson(self::API."/{$cdu->id}/subassembly-tree")->assertOk();
        $data = $response->json('data');

        $this->assertSame('CDU-300', $data['root']['code']);
        $this->assertSame('published', $data['root']['route_status']);
        $this->assertSame(3, $data['root']['published_route_version']);
        $this->assertSame([
            'direct_count' => 2,
            'total_count' => 3,
            'unique_count' => 3,
            'max_depth' => 2,
            'has_cycle' => false,
        ], $data['summary']);

        $this->assertCount(2, $data['children']);

        $first = $data['children'][0];
        $this->assertSame($box->id, $first['product_id']);
        $this->assertSame('CTRL-BOX', $first['code']);
        $this->assertEquals(2.0, $first['quantity_per_unit']);
        $this->assertEquals(2.0, $first['cumulative_quantity']);
        $this->assertEquals(1.5, $first['scrap_percentage']);
        $this->assertSame('套', $first['unit_of_measure']);
        $this->assertSame('serial', $first['tracking_type']);
        $this->assertSame('factory_bind', $first['supply_mode']);
        $this->assertSame(20, $first['step_number']);
        $this->assertSame('主装集成', $first['step_name']);
        $this->assertSame('published', $first['route_status']);
        $this->assertSame(1, $first['published_route_version']);
        $this->assertSame('B1', $first['latest_revision_code']);
        $this->assertStringContainsString('CDU 总装模板 V2', $first['source_label']);
        $this->assertFalse($first['cycle_detected']);

        $this->assertCount(1, $first['children']);
        $nested = $first['children'][0];
        $this->assertSame($pcb->id, $nested['product_id']);
        $this->assertSame('PCB-MAIN', $nested['code']);
        $this->assertEquals(3.0, $nested['quantity_per_unit']);
        $this->assertEquals(6.0, $nested['cumulative_quantity']);
        $this->assertSame(2, $nested['depth']);
        $this->assertSame(10, $nested['step_number']);
        $this->assertSame('板卡安装', $nested['step_name']);

        $second = $data['children'][1];
        $this->assertSame($pumpMod->id, $second['product_id']);
        $this->assertSame('PUMP-MOD', $second['code']);
        $this->assertSame('template_bom_product', $second['source_type']);

        // Reverse parent lookup from the semi-finished product
        $boxTree = $this->getJson(self::API."/{$box->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $boxTree['children']);
        $this->assertSame('PCB-MAIN', $boxTree['children'][0]['code']);
        $this->assertCount(1, $boxTree['used_in_parents']);
        $this->assertSame($cdu->id, $boxTree['used_in_parents'][0]['product_id']);
        $this->assertSame('CDU-300', $boxTree['used_in_parents'][0]['code']);
        $this->assertEquals(2.0, $boxTree['used_in_parents'][0]['quantity_per_unit']);
    }

    public function test_includes_route_bom_and_preassembly_feeders_when_template_bom_is_empty(): void
    {
        $this->actingAs($this->engineer);

        $parent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SYS-01', 'name' => '整机系统',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $parentTemplate = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id, 'is_active' => true,
        ]);
        $parentRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $parentTemplate->id, 'revision_code' => 'R1',
        ]);

        $subRoute = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-ROUTE', 'name' => '路线关联半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '件',
        ]);
        $subRouteTemplate = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $subRoute->id, 'is_active' => true,
        ]);
        $subRouteMat = Material::factory()->manufactured($subRouteTemplate->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-ROUTE', 'name' => '路线关联半成品',
            'tracking_type' => 'serial', 'unit_of_measure' => '件',
        ]);

        $subFeeder = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-FEED', 'name' => '预装支线半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '套',
        ]);

        $frozen = [
            'steps' => [
                [
                    'number' => 10, 'name' => '主装配',
                    'traveler' => [
                        'stock_feeders' => [
                            ['key' => 'f1', 'item_code' => 'SUB-FEED', 'revision' => 'A0', 'quantity' => 2],
                        ],
                    ],
                ],
            ],
            'bom' => [
                ['id' => $subRouteMat->id, 'code' => $subRouteMat->code, 'step' => 10, 'qty' => 1, 'supply_mode' => 'factory_bind'],
            ],
        ];
        DB::table('execution_route_versions')->insert([
            'product_revision_id' => $parentRev->id, 'version' => 1, 'source' => 'trial',
            'definition' => json_encode($frozen), 'frozen' => json_encode($frozen),
            'edit_token' => (string) Str::ulid(), 'edited_by' => $this->engineer->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $data = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertSame(2, $data['summary']['direct_count']);
        $codes = array_column($data['children'], 'code');
        $this->assertSame(['SUB-ROUTE', 'SUB-FEED'], $codes);
        $this->assertSame('route_bom', $data['children'][0]['source_type']);
        $this->assertSame('preassembly_feeder', $data['children'][1]['source_type']);
        $this->assertEquals(2.0, $data['children'][1]['quantity_per_unit']);
    }

    public function test_cycle_guard_prevents_infinite_recursion_on_corrupted_cyclic_bom(): void
    {
        $this->actingAs($this->engineer);

        $subA = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CYC-A', 'name' => '循环件 A',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $tplA = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $subA->id, 'is_active' => true,
        ]);
        $matA = Material::factory()->manufactured($tplA->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CYC-A', 'name' => '循环件 A', 'tracking_type' => 'serial',
        ]);

        $subB = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CYC-B', 'name' => '循环件 B',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $tplB = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $subB->id, 'is_active' => true,
        ]);
        $matB = Material::factory()->manufactured($tplB->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CYC-B', 'name' => '循环件 B', 'tracking_type' => 'serial',
        ]);

        // Direct DB inserts bypass write-time cycle guards to simulate legacy/corrupted cycle A -> B -> A.
        DB::table('bom_items')->insert([
            [
                'process_template_id' => $tplA->id, 'material_id' => $matB->id,
                'quantity_per_unit' => 1, 'scrap_percentage' => 0, 'sort_order' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'process_template_id' => $tplB->id, 'material_id' => $matA->id,
                'quantity_per_unit' => 1, 'scrap_percentage' => 0, 'sort_order' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        $data = $this->getJson(self::API."/{$subA->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertTrue($data['summary']['has_cycle']);
        $this->assertCount(1, $data['children']);
        $this->assertSame('CYC-B', $data['children'][0]['code']);
        $this->assertFalse($data['children'][0]['cycle_detected']);
        $this->assertCount(1, $data['children'][0]['children']);
        $this->assertSame('CYC-A', $data['children'][0]['children'][0]['code']);
        $this->assertTrue($data['children'][0]['children'][0]['cycle_detected']);
        $this->assertSame([], $data['children'][0]['children'][0]['children']);
    }

    public function test_enforces_auth_permissions_and_strict_tenant_isolation(): void
    {
        $product = ProductType::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'FG-1', 'name' => '成品 1']);
        $template = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $product->id, 'is_active' => true,
        ]);

        $otherTenant = Tenant::create(['name' => '外部组织']);
        [$foreignProduct, $foreignMaterial] = app(TenantContext::class)->within($otherTenant->id, function () use ($otherTenant) {
            $fp = ProductType::factory()->create([
                'tenant_id' => $otherTenant->id, 'code' => 'FOREIGN-SUB', 'name' => '外部半成品',
                'product_kind' => ProductType::KIND_SEMI_FINISHED,
            ]);
            $ft = ProcessTemplate::factory()->create([
                'tenant_id' => $otherTenant->id, 'product_type_id' => $fp->id, 'is_active' => true,
            ]);
            $fm = Material::factory()->manufactured($ft->id)->create([
                'tenant_id' => $otherTenant->id, 'code' => 'FOREIGN-SUB', 'name' => '外部半成品',
            ]);

            return [$fp, $fm];
        });

        // Even if a corrupted BOM item pointed at a foreign material, tenant filter must hide it.
        DB::table('bom_items')->insert([
            'process_template_id' => $template->id, 'material_id' => $foreignMaterial->id,
            'quantity_per_unit' => 1, 'scrap_percentage' => 0, 'sort_order' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Unauthenticated -> 401
        $this->getJson(self::API."/{$product->id}/subassembly-tree")->assertUnauthorized();

        // Unauthorized role -> 403
        $unprivileged = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->actingAs($unprivileged)->getJson(self::API."/{$product->id}/subassembly-tree")->assertForbidden();

        // Cross-tenant product -> 404
        $this->actingAs($this->engineer)->getJson(self::API."/{$foreignProduct->id}/subassembly-tree")->assertNotFound();

        // Own product must NOT leak foreign child material/product
        $data = $this->actingAs($this->engineer)->getJson(self::API."/{$product->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertSame(0, $data['summary']['total_count']);
        $this->assertSame([], $data['children']);
    }

    public function test_excludes_soft_deleted_bom_items(): void
    {
        $this->actingAs($this->engineer);

        $parent = ProductType::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'FG-DEL', 'name' => '成品']);
        $parentTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id, 'is_active' => true,
        ]);
        $sub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-DEL', 'name' => '已删半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $item = BomItem::create([
            'process_template_id' => $parentTpl->id, 'product_type_id' => $sub->id, 'quantity_per_unit' => 1,
        ]);
        $item->delete();

        $data = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertSame(0, $data['summary']['total_count']);
        $this->assertSame([], $data['children']);
    }
}
