<?php

namespace Tests\Feature\Api;

use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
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

    private function insertRouteVersion(
        int $revisionId,
        int $version,
        string $source,
        array $definition,
        ?array $frozen = null,
    ): void {
        DB::table('execution_route_versions')->insert([
            'product_revision_id' => $revisionId,
            'version' => $version,
            'source' => $source,
            'definition' => json_encode($definition, JSON_UNESCAPED_UNICODE),
            'frozen' => $frozen !== null ? json_encode($frozen, JSON_UNESCAPED_UNICODE) : null,
            'edit_token' => (string) Str::ulid(),
            'edited_by' => $this->engineer->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertErpBom(int $revisionId, array $materials, string $sourceRef = 'ERP-BOM-001'): void
    {
        DB::table('execution_boms')->insert([
            'product_revision_id' => $revisionId,
            'source_ref' => $sourceRef,
            'snapshot_at' => now(),
            'materials' => json_encode($materials, JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function test_builds_multi_level_route_only_tree_and_symmetric_reverse_parents(): void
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
        $cduRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $cdu->id, 'process_template_id' => $cduTemplate->id, 'revision_code' => 'A2',
        ]);

        // Level-1 semi-finished: CTRL-BOX
        $box = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CTRL-BOX', 'name' => '电控箱总成',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '套',
        ]);
        $boxTemplate = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $box->id, 'name' => '电控箱装配', 'version' => 1, 'is_active' => true,
        ]);
        $boxRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $box->id, 'process_template_id' => $boxTemplate->id, 'revision_code' => 'B1',
        ]);
        $boxMaterial = Material::factory()->manufactured($boxTemplate->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CTRL-BOX', 'name' => '电控箱总成',
            'tracking_type' => 'serial', 'unit_of_measure' => '套',
        ]);

        // Level-2 semi-finished: PCB-MAIN (nested under CTRL-BOX)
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

        // Purchased raw material — MUST NOT appear in the semi-finished tree
        $bolt = Material::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'BOLT-M8', 'name' => 'M8 紧固螺栓',
            'is_manufactured' => false, 'tracking_type' => 'none',
        ]);

        // Wire published execution routes
        $cduFrozen = [
            'steps' => [
                ['number' => 20, 'name' => '主装集成'],
            ],
            'bom' => [
                ['id' => $boxMaterial->id, 'code' => 'CTRL-BOX', 'step' => 20, 'qty' => 2, 'supply_mode' => 'factory_bind'],
                ['id' => $bolt->id, 'code' => 'BOLT-M8', 'step' => 20, 'qty' => 10, 'supply_mode' => 'factory_consumable'],
            ],
        ];
        $this->insertRouteVersion($cduRev->id, 3, 'trial', $cduFrozen, $cduFrozen);

        $boxFrozen = [
            'steps' => [
                ['number' => 10, 'name' => '板卡安装'],
            ],
            'bom' => [
                ['id' => $pcbMaterial->id, 'code' => 'PCB-MAIN', 'step' => 10, 'qty' => 3, 'supply_mode' => 'factory_bind'],
            ],
        ];
        $this->insertRouteVersion($boxRev->id, 1, 'trial', $boxFrozen, $boxFrozen);

        $data = $this->getJson(self::API."/{$cdu->id}/subassembly-tree")->assertOk()->json('data');

        $this->assertSame('CDU-300', $data['root']['code']);
        $this->assertSame('published', $data['root']['route_status']);
        $this->assertSame(3, $data['root']['published_route_version']);
        $this->assertSame($cduRev->id, $data['root']['source_revision_id']);
        $this->assertSame('A2', $data['root']['source_revision_code']);
        $this->assertSame(3, $data['root']['source_route_version']);
        $this->assertFalse($data['root']['source_route_is_draft']);
        $this->assertArrayNotHasKey('template_name', $data['root']);

        $this->assertSame($cduRev->id, $data['selected_revision']['id']);
        $this->assertSame('A2', $data['selected_revision']['code']);
        $this->assertCount(1, $data['available_revisions']);

        $this->assertSame([
            'direct_count' => 1,
            'total_count' => 2,
            'unique_count' => 2,
            'max_depth' => 2,
            'has_cycle' => false,
        ], $data['summary']);

        $first = $data['children'][0];
        $this->assertSame($box->id, $first['product_id']);
        $this->assertSame('CTRL-BOX', $first['code']);
        $this->assertEquals(2.0, $first['quantity_per_unit']);
        $this->assertEquals(2.0, $first['cumulative_quantity']);
        $this->assertSame('套', $first['unit_of_measure']);
        $this->assertSame('serial', $first['tracking_type']);
        $this->assertSame('factory_bind', $first['supply_mode']);
        $this->assertSame('route_bom', $first['source_type']);
        $this->assertSame('工艺路线 · A2 V3', $first['source_label']);
        $this->assertSame(20, $first['step_number']);
        $this->assertSame('主装集成', $first['step_name']);
        $this->assertSame(['工序 20 · 主装集成'], $first['step_labels']);
        $this->assertSame('工序 20 · 主装集成', $first['step_summary']);
        $this->assertSame('published', $first['route_status']);
        $this->assertSame(1, $first['published_route_version']);
        $this->assertSame('B1', $first['latest_revision_code']);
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

        // Symmetric reverse parent lookup from CTRL-BOX
        $boxTree = $this->getJson(self::API."/{$box->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $boxTree['children']);
        $this->assertSame('PCB-MAIN', $boxTree['children'][0]['code']);
        $this->assertCount(1, $boxTree['used_in_parents']);
        $this->assertSame($cdu->id, $boxTree['used_in_parents'][0]['product_id']);
        $this->assertSame('CDU-300', $boxTree['used_in_parents'][0]['code']);
        $this->assertEquals(2.0, $boxTree['used_in_parents'][0]['quantity_per_unit']);
        $this->assertSame('工艺路线 · A2 V3', $boxTree['used_in_parents'][0]['source_label']);
        $this->assertFalse($boxTree['used_in_parents'][0]['source_route_is_draft']);
    }

    public function test_template_bom_and_standalone_erp_bom_never_affect_forward_tree_or_reverse_parents(): void
    {
        $this->actingAs($this->engineer);

        $parent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-ISOLATED', 'name' => '隔离测试成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $parentTemplate = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id, 'name' => '管理BOM模板', 'version' => 1, 'is_active' => true,
        ]);
        $parentRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $parentTemplate->id, 'revision_code' => 'A0',
        ]);

        $routeSub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-IN-ROUTE', 'name' => '路线内半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $routeSubTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $routeSub->id, 'is_active' => true,
        ]);
        $routeSubMat = Material::factory()->manufactured($routeSubTpl->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-IN-ROUTE', 'name' => '路线内半成品', 'tracking_type' => 'serial',
        ]);

        $bomOnlySub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-ONLY-TPL-BOM', 'name' => '仅模板BOM半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $bomOnlyTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $bomOnlySub->id, 'is_active' => true,
        ]);
        $bomOnlyMat = Material::factory()->manufactured($bomOnlyTpl->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-ONLY-TPL-BOM', 'name' => '仅模板BOM半成品', 'tracking_type' => 'serial',
        ]);

        $directProdSub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-DIRECT-PROD', 'name' => '模板直挂子产品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);

        // 1. No route yet, only template bom_items + standalone execution_boms -> tree MUST be empty!
        $tplItem1 = BomItem::create([
            'process_template_id' => $parentTemplate->id, 'material_id' => $bomOnlyMat->id, 'quantity_per_unit' => 5, 'sort_order' => 1,
        ]);
        BomItem::create([
            'process_template_id' => $parentTemplate->id, 'product_type_id' => $directProdSub->id, 'quantity_per_unit' => 2, 'sort_order' => 2,
        ]);
        $this->insertErpBom($parentRev->id, [
            ['id' => $bomOnlyMat->id, 'code' => 'SUB-ONLY-TPL-BOM', 'step' => 10, 'qty' => 4],
        ]);

        $emptyTree = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertSame([], $emptyTree['children']);
        $this->assertSame(0, $emptyTree['summary']['total_count']);
        $this->assertSame('none', $emptyTree['root']['route_status']);
        $this->assertNull($emptyTree['root']['source_route_version']);

        // Reverse check on bomOnlySub & directProdSub MUST also be empty!
        $this->assertSame([], $this->getJson(self::API."/{$bomOnlySub->id}/subassembly-tree")->assertOk()->json('data.used_in_parents'));
        $this->assertSame([], $this->getJson(self::API."/{$directProdSub->id}/subassembly-tree")->assertOk()->json('data.used_in_parents'));

        // 2. Now publish a route referencing SUB-IN-ROUTE (qty=2), while template bom_items overrides SUB-IN-ROUTE (qty=99) AND adds SUB-ONLY-TPL-BOM
        $frozen = [
            'steps' => [['number' => 10, 'name' => '装配']],
            'bom' => [
                ['id' => $routeSubMat->id, 'code' => 'SUB-IN-ROUTE', 'step' => 10, 'qty' => 2, 'supply_mode' => 'factory_bind'],
            ],
        ];
        $this->insertRouteVersion($parentRev->id, 1, 'trial', $frozen, $frozen);

        $tplOverride = BomItem::create([
            'process_template_id' => $parentTemplate->id, 'material_id' => $routeSubMat->id, 'quantity_per_unit' => 99, 'sort_order' => 3,
        ]);

        $treeWithRoute = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $treeWithRoute['children']);
        $this->assertSame('SUB-IN-ROUTE', $treeWithRoute['children'][0]['code']);
        $this->assertEquals(2.0, $treeWithRoute['children'][0]['quantity_per_unit']);

        // 3. Mutate and delete template BOM rows -> forward tree and reverse parents MUST remain completely unchanged!
        $tplOverride->update(['quantity_per_unit' => 77]);
        $tplItem1->delete();

        $treeAfterBomMutate = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $treeAfterBomMutate['children']);
        $this->assertEquals(2.0, $treeAfterBomMutate['children'][0]['quantity_per_unit']);

        $this->assertSame([], $this->getJson(self::API."/{$bomOnlySub->id}/subassembly-tree")->assertOk()->json('data.used_in_parents'));
        $routeSubParents = $this->getJson(self::API."/{$routeSub->id}/subassembly-tree")->assertOk()->json('data.used_in_parents');
        $this->assertCount(1, $routeSubParents);
        $this->assertSame('FG-ISOLATED', $routeSubParents[0]['code']);
        $this->assertEquals(2.0, $routeSubParents[0]['quantity_per_unit']);
    }

    public function test_published_route_takes_priority_over_draft_and_falls_back_to_draft_when_unpublished(): void
    {
        $this->actingAs($this->engineer);

        $parent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-PUB-DRAFT', 'name' => '发布草稿优先级测试成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $parentTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id, 'is_active' => true,
        ]);
        $rev = ProductRevision::factory()->released()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $parentTpl->id, 'revision_code' => 'A0',
        ]);

        $subDraft = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-DRAFT', 'name' => '草稿半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $subDraftMat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-DRAFT', 'name' => '草稿半成品', 'tracking_type' => 'serial',
        ]);

        $subPublished = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-PUB', 'name' => '已发布半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $subPubMat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-PUB', 'name' => '已发布半成品', 'tracking_type' => 'serial',
        ]);

        // Phase 1: Only draft (version = 0) exists -> falls back to draft with source_route_is_draft = true
        $draftDef = [
            'source' => 'trial',
            'steps' => [['id' => 'step_10', 'number' => 10, 'name' => '试制装配']],
            'bom' => [['id' => $subDraftMat->id, 'qty' => 1, 'step_id' => 'step_10', 'supply_mode' => 'factory_bind']],
        ];
        $this->insertRouteVersion($rev->id, 0, 'trial', $draftDef, null);

        $draftRes = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertTrue($draftRes['root']['source_route_is_draft']);
        $this->assertSame(0, $draftRes['root']['source_route_version']);
        $this->assertSame('draft', $draftRes['root']['route_status']);
        $this->assertNull($draftRes['root']['published_route_version']);
        $this->assertSame(['SUB-DRAFT'], array_column($draftRes['children'], 'code'));
        $this->assertSame('route_draft_bom', $draftRes['children'][0]['source_type']);
        $this->assertSame('工艺路线 · A0 草稿', $draftRes['children'][0]['source_label']);

        // Phase 2: Publish V1 referencing SUB-PUB while draft V0 still references SUB-DRAFT -> V1 MUST win!
        $v1Frozen = [
            'steps' => [['number' => 20, 'name' => '正式装配']],
            'bom' => [['id' => $subPubMat->id, 'code' => 'SUB-PUB', 'step' => 20, 'qty' => 2, 'supply_mode' => 'factory_bind']],
        ];
        $this->insertRouteVersion($rev->id, 1, 'trial', $v1Frozen, $v1Frozen);

        $pubRes = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertFalse($pubRes['root']['source_route_is_draft']);
        $this->assertSame(1, $pubRes['root']['source_route_version']);
        $this->assertSame('published', $pubRes['root']['route_status']);
        $this->assertSame(1, $pubRes['root']['published_route_version']);
        $this->assertTrue($pubRes['selected_revision']['has_draft_route']);
        $this->assertTrue($pubRes['selected_revision']['has_published_route']);
        $this->assertSame(['SUB-PUB'], array_column($pubRes['children'], 'code'));
        $this->assertEquals(2.0, $pubRes['children'][0]['quantity_per_unit']);

        // Reverse check agrees: SUB-DRAFT is NOT linked to parent anymore once V1 is published, SUB-PUB IS linked!
        $this->assertSame([], $this->getJson(self::API."/{$subDraft->id}/subassembly-tree")->assertOk()->json('data.used_in_parents'));
        $pubParents = $this->getJson(self::API."/{$subPublished->id}/subassembly-tree")->assertOk()->json('data.used_in_parents');
        $this->assertSame(['FG-PUB-DRAFT'], array_column($pubParents, 'code'));
    }

    public function test_hydrates_erp_draft_route_bom_by_key_with_draft_step_and_supply_mode(): void
    {
        $this->actingAs($this->engineer);

        $parent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-ERP', 'name' => 'ERP 正式成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $parentTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id, 'is_active' => true,
        ]);
        $rev = ProductRevision::factory()->released()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $parentTpl->id, 'revision_code' => 'E1',
        ]);

        $sub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-ERP', 'name' => 'ERP 半成品模组',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '套',
        ]);
        $subTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $sub->id, 'is_active' => true,
        ]);
        $subMat = Material::factory()->manufactured($subTpl->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-ERP', 'name' => 'ERP 半成品模组',
            'tracking_type' => 'serial', 'unit_of_measure' => '套',
        ]);

        // ERP BOM snapshot originally has step=10, qty=4
        $this->insertErpBom($rev->id, [
            ['id' => $subMat->id, 'code' => 'SUB-ERP', 'revision' => 'R1', 'step' => 10, 'qty' => 4],
        ], 'ERP-2026-01');

        // ERP draft definition ONLY stores key + reassigned step_id (step_30) + supply_mode (no id/code/qty!)
        $erpDraftDef = [
            'source' => 'erp',
            'steps' => [
                ['id' => 'step_10', 'number' => 10, 'name' => '原始工序'],
                ['id' => 'step_30', 'number' => 30, 'name' => '重分配总装'],
            ],
            'bom' => [
                ['key' => 'm'.$subMat->id.'_s10', 'step_id' => 'step_30', 'supply_mode' => 'factory_bind'],
            ],
        ];
        $this->insertRouteVersion($rev->id, 0, 'erp', $erpDraftDef, null);

        $data = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertTrue($data['root']['source_route_is_draft']);
        $this->assertCount(1, $data['children']);
        $node = $data['children'][0];
        $this->assertSame($sub->id, $node['product_id']);
        $this->assertSame('SUB-ERP', $node['code']);
        $this->assertEquals(4.0, $node['quantity_per_unit']);
        $this->assertSame('factory_bind', $node['supply_mode']);
        $this->assertSame(30, $node['step_number']);
        $this->assertSame('重分配总装', $node['step_name']);
        $this->assertSame(['工序 30 · 重分配总装'], $node['step_labels']);

        // Symmetric reverse lookup also hydrates ERP draft!
        $subTree = $this->getJson(self::API."/{$sub->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $subTree['used_in_parents']);
        $this->assertSame('FG-ERP', $subTree['used_in_parents'][0]['code']);
        $this->assertEquals(4.0, $subTree['used_in_parents'][0]['quantity_per_unit']);
        $this->assertSame(30, $subTree['used_in_parents'][0]['step_number']);
        $this->assertTrue($subTree['used_in_parents'][0]['source_route_is_draft']);
    }

    public function test_parses_draft_parallel_preassembly_and_frozen_stock_feeders_with_revision_pinning_and_bom_dedup(): void
    {
        $this->actingAs($this->engineer);

        // Child subassembly with two revisions: A0 (nested sub SUB-LEAF-A0) and A1 (nested sub SUB-LEAF-A1)
        $subFeeder = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-FEED', 'name' => '预装支线总成',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '套',
        ]);
        $subFeederTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $subFeeder->id, 'is_active' => true,
        ]);
        $subFeederRevA0 = ProductRevision::factory()->released()->create([
            'product_type_id' => $subFeeder->id, 'process_template_id' => $subFeederTpl->id,
            'revision_code' => 'A0', 'released_at' => now()->subDays(5),
        ]);
        $subFeederRevA1 = ProductRevision::factory()->released()->create([
            'product_type_id' => $subFeeder->id, 'process_template_id' => $subFeederTpl->id,
            'revision_code' => 'A1', 'released_at' => now()->subDay(),
        ]);

        $leafA0 = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'LEAF-A0', 'name' => 'A0专属子件',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $leafA0Mat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'LEAF-A0', 'name' => 'A0专属子件', 'tracking_type' => 'serial',
        ]);
        $leafA1 = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'LEAF-A1', 'name' => 'A1专属子件',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $leafA1Mat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'LEAF-A1', 'name' => 'A1专属子件', 'tracking_type' => 'serial',
        ]);

        $this->insertRouteVersion($subFeederRevA0->id, 1, 'trial', [], [
            'steps' => [['number' => 10, 'name' => 'A0预装']],
            'bom' => [['id' => $leafA0Mat->id, 'code' => 'LEAF-A0', 'step' => 10, 'qty' => 2]],
        ]);
        $this->insertRouteVersion($subFeederRevA1->id, 1, 'trial', [], [
            'steps' => [['number' => 10, 'name' => 'A1预装']],
            'bom' => [['id' => $leafA1Mat->id, 'code' => 'LEAF-A1', 'step' => 10, 'qty' => 1]],
        ]);

        // Another subassembly that appears in BOTH bom AND parallel_preassembly -> MUST dedup without double-counting!
        $subBoth = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-BOTH', 'name' => '双重引用半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $subBothMat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-BOTH', 'name' => '双重引用半成品', 'tracking_type' => 'serial',
        ]);

        // Parent 1: Draft route with parallel_preassembly
        $draftParent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-DRAFT-PRE', 'name' => '草稿预装成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $draftParentTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $draftParent->id, 'is_active' => true,
        ]);
        $draftParentRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $draftParent->id, 'process_template_id' => $draftParentTpl->id, 'revision_code' => 'D0',
        ]);
        $this->insertRouteVersion($draftParentRev->id, 0, 'trial', [
            'source' => 'trial',
            'steps' => [
                [
                    'id' => 'step_10', 'number' => 10, 'name' => '主装配',
                    'actions' => [
                        [
                            'id' => 'act_1',
                            'parallel_preassembly' => [
                                ['item_code' => 'SUB-FEED', 'revision' => 'A0', 'quantity' => 2, 'label' => '预装支线'],
                                ['item_code' => 'SUB-BOTH', 'revision' => null, 'quantity' => 3, 'label' => '重复覆盖'],
                                ['item_code' => '', 'quantity' => 1, 'label' => '普通预装非入库'],
                            ],
                        ],
                    ],
                ],
            ],
            'bom' => [
                ['id' => $subBothMat->id, 'qty' => 3, 'step_id' => 'step_10', 'supply_mode' => 'factory_bind'],
            ],
        ], null);

        $draftData = $this->getJson(self::API."/{$draftParent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(2, $draftData['children']);
        $byCode = collect($draftData['children'])->keyBy('code');

        // SUB-BOTH was in bom (qty=3) AND parallel_preassembly (qty=3) -> MUST stay 3, not 6!
        $this->assertEquals(3.0, $byCode->get('SUB-BOTH')['quantity_per_unit']);
        $this->assertSame('route_draft_bom', $byCode->get('SUB-BOTH')['source_type']);

        // SUB-FEED comes from draft parallel_preassembly and expands pinned revision A0 (LEAF-A0)!
        $feedNode = $byCode->get('SUB-FEED');
        $this->assertSame('preassembly_draft_feeder', $feedNode['source_type']);
        $this->assertEquals(2.0, $feedNode['quantity_per_unit']);
        $this->assertSame('A0', $feedNode['latest_revision_code']);
        $this->assertSame(['LEAF-A0'], array_column($feedNode['children'], 'code'));
        $this->assertEquals(4.0, $feedNode['children'][0]['cumulative_quantity']);

        // Parent 2: Published route with frozen stock_feeders pinning product_revision_id = $subFeederRevA0->id
        $pubParent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-PUB-PRE', 'name' => '发布预装成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $pubParentTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $pubParent->id, 'is_active' => true,
        ]);
        $pubParentRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $pubParent->id, 'process_template_id' => $pubParentTpl->id, 'revision_code' => 'P0',
        ]);
        $this->insertRouteVersion($pubParentRev->id, 1, 'erp', [], [
            'steps' => [
                [
                    'number' => 20, 'name' => '合装',
                    'traveler' => [
                        'stock_feeders' => [
                            [
                                'key' => 'f1', 'item_code' => 'SUB-FEED', 'revision' => 'A0',
                                'product_revision_id' => $subFeederRevA0->id, 'quantity' => 1,
                            ],
                        ],
                    ],
                ],
            ],
            'bom' => [],
        ]);

        $pubData = $this->getJson(self::API."/{$pubParent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $pubData['children']);
        $this->assertSame('preassembly_feeder', $pubData['children'][0]['source_type']);
        $this->assertSame($subFeederRevA0->id, $pubData['children'][0]['latest_revision_id']);
        $this->assertSame(['LEAF-A0'], array_column($pubData['children'][0]['children'], 'code'));

        // Reverse lookup from SUB-FEED finds BOTH draft and published preassembly parents!
        $feedParents = $this->getJson(self::API."/{$subFeeder->id}/subassembly-tree")->assertOk()->json('data.used_in_parents');
        $this->assertSame(['FG-DRAFT-PRE', 'FG-PUB-PRE'], array_column($feedParents, 'code'));
    }

    public function test_accumulates_quantity_and_merges_steps_when_same_subassembly_used_across_multiple_steps(): void
    {
        $this->actingAs($this->engineer);

        $parent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-MULTI-STEP', 'name' => '多工序成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $parentTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id, 'is_active' => true,
        ]);
        $parentRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $parentTpl->id, 'revision_code' => 'M1',
        ]);

        $sub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-MULTI', 'name' => '多工序半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '组',
        ]);
        $subTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $sub->id, 'is_active' => true,
        ]);
        $subRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $sub->id, 'process_template_id' => $subTpl->id, 'revision_code' => 'S1',
        ]);
        $subMat = Material::factory()->manufactured($subTpl->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-MULTI', 'name' => '多工序半成品',
            'tracking_type' => 'serial', 'unit_of_measure' => '组',
        ]);

        $leaf = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-LEAF', 'name' => '二级子件',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '件',
        ]);
        $leafMat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-LEAF', 'name' => '二级子件', 'tracking_type' => 'serial',
        ]);

        // Parent assigns SUB-MULTI in step 10 (qty=1) AND step 30 (qty=2.5) -> total 3.5!
        $this->insertRouteVersion($parentRev->id, 1, 'trial', [], [
            'steps' => [
                ['number' => 10, 'name' => '初装'],
                ['number' => 30, 'name' => '终装'],
            ],
            'bom' => [
                ['id' => $subMat->id, 'code' => 'SUB-MULTI', 'step' => 10, 'qty' => 1, 'supply_mode' => 'factory_bind'],
                ['id' => $subMat->id, 'code' => 'SUB-MULTI', 'step' => 30, 'qty' => 2.5, 'supply_mode' => 'factory_bind'],
            ],
        ]);
        $this->insertRouteVersion($subRev->id, 1, 'trial', [], [
            'steps' => [['number' => 10, 'name' => '子装']],
            'bom' => [['id' => $leafMat->id, 'code' => 'SUB-LEAF', 'step' => 10, 'qty' => 2]],
        ]);

        $data = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $data['children']);
        $node = $data['children'][0];
        $this->assertEquals(3.5, $node['quantity_per_unit']);
        $this->assertEquals(3.5, $node['cumulative_quantity']);
        $this->assertSame(['工序 10 · 初装', '工序 30 · 终装'], $node['step_labels']);
        $this->assertSame('工序 10 · 初装、工序 30 · 终装', $node['step_summary']);
        // Grandchild cumulative qty must multiply accumulated 3.5 * 2 = 7.0!
        $this->assertEquals(7.0, $node['children'][0]['cumulative_quantity']);

        // Reverse lookup accumulates qty=3.5 and merges both steps as well!
        $subTree = $this->getJson(self::API."/{$sub->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $subTree['used_in_parents']);
        $this->assertEquals(3.5, $subTree['used_in_parents'][0]['quantity_per_unit']);
        $this->assertSame(['工序 10 · 初装', '工序 30 · 终装'], $subTree['used_in_parents'][0]['step_labels']);
        $this->assertSame('工序 10 · 初装、工序 30 · 终装', $subTree['used_in_parents'][0]['step_summary']);
    }

    public function test_smart_default_avoids_empty_revision_shadowing_and_supports_explicit_revision_switch(): void
    {
        $this->actingAs($this->engineer);

        $parent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-REV', 'name' => '多版本成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $tpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id, 'is_active' => true,
        ]);

        // A0: Released earlier, has published route V2
        $revA0 = ProductRevision::factory()->released()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $tpl->id,
            'revision_code' => 'A0', 'released_at' => now()->subDays(5),
        ]);
        // A1: Released later, NO route yet (must NOT shadow A0!)
        $revA1 = ProductRevision::factory()->released()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $tpl->id,
            'revision_code' => 'A1', 'released_at' => now()->subDay(),
        ]);
        // A2: Draft revision with draft route V0
        $revA2 = ProductRevision::factory()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $tpl->id,
            'revision_code' => 'A2',
        ]);

        $subA0 = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-A0', 'name' => 'A0半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $subA0Mat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-A0', 'name' => 'A0半成品', 'tracking_type' => 'serial',
        ]);
        $subA2 = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-A2', 'name' => 'A2草稿半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $subA2Mat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-A2', 'name' => 'A2草稿半成品', 'tracking_type' => 'serial',
        ]);

        $this->insertRouteVersion($revA0->id, 2, 'trial', [], [
            'steps' => [['number' => 10, 'name' => 'A0装配']],
            'bom' => [['id' => $subA0Mat->id, 'code' => 'SUB-A0', 'step' => 10, 'qty' => 2]],
        ]);
        $this->insertRouteVersion($revA2->id, 0, 'trial', [
            'source' => 'trial',
            'steps' => [['id' => 'step_10', 'number' => 10, 'name' => 'A2草稿装配']],
            'bom' => [['id' => $subA2Mat->id, 'qty' => 1, 'step_id' => 'step_10']],
        ], null);

        // 1. Default request -> smartly selects A0 (Released + published V2), NOT empty A1!
        $defaultRes = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertSame($revA0->id, $defaultRes['selected_revision']['id']);
        $this->assertTrue($defaultRes['selected_revision']['is_default']);
        $this->assertSame('A0', $defaultRes['root']['source_revision_code']);
        $this->assertSame(2, $defaultRes['root']['source_route_version']);
        $this->assertFalse($defaultRes['root']['source_route_is_draft']);
        $this->assertSame(['SUB-A0'], array_column($defaultRes['children'], 'code'));
        $this->assertCount(3, $defaultRes['available_revisions']);

        // 2. Explicit switch to empty A1 -> route_status MUST be 'none' and published_route_version MUST be null (no cross-revision leak of A0's V2!)
        $a1Res = $this->getJson(self::API."/{$parent->id}/subassembly-tree?revision_id={$revA1->id}")->assertOk()->json('data');
        $this->assertSame($revA1->id, $a1Res['selected_revision']['id']);
        $this->assertSame('A1', $a1Res['root']['latest_revision_code']);
        $this->assertSame('none', $a1Res['root']['route_status']);
        $this->assertNull($a1Res['root']['published_route_version']);
        $this->assertNull($a1Res['root']['source_route_version']);
        $this->assertFalse($a1Res['root']['source_route_is_draft']);
        $this->assertSame([], $a1Res['children']);

        // 3. Explicit switch to draft A2 -> shows draft route with source_route_is_draft = true
        $a2Res = $this->getJson(self::API."/{$parent->id}/subassembly-tree?revision_id={$revA2->id}")->assertOk()->json('data');
        $this->assertSame($revA2->id, $a2Res['selected_revision']['id']);
        $this->assertSame('A2', $a2Res['root']['source_revision_code']);
        $this->assertSame(0, $a2Res['root']['source_route_version']);
        $this->assertTrue($a2Res['root']['source_route_is_draft']);
        $this->assertSame('draft', $a2Res['root']['route_status']);
        $this->assertSame(['SUB-A2'], array_column($a2Res['children'], 'code'));

        // 4. Invalid revision_id -> 422 (non-integer) or 404 (belongs to another product / nonexistent)
        $this->getJson(self::API."/{$parent->id}/subassembly-tree?revision_id=abc")->assertStatus(422);
        $this->getJson(self::API."/{$parent->id}/subassembly-tree?revision_id=999999")->assertNotFound();

        $otherProduct = ProductType::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'FG-OTHER', 'name' => '其他产品']);
        $otherRev = ProductRevision::factory()->create(['product_type_id' => $otherProduct->id, 'revision_code' => 'X0']);
        $this->getJson(self::API."/{$parent->id}/subassembly-tree?revision_id={$otherRev->id}")->assertNotFound();
    }

    public function test_cycle_guard_prevents_infinite_recursion_on_cyclic_routes(): void
    {
        $this->actingAs($this->engineer);

        $subA = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CYC-A', 'name' => '循环件 A',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $tplA = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $subA->id, 'is_active' => true,
        ]);
        $revA = ProductRevision::factory()->released()->create([
            'product_type_id' => $subA->id, 'process_template_id' => $tplA->id, 'revision_code' => 'A0',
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
        $revB = ProductRevision::factory()->released()->create([
            'product_type_id' => $subB->id, 'process_template_id' => $tplB->id, 'revision_code' => 'B0',
        ]);
        $matB = Material::factory()->manufactured($tplB->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'CYC-B', 'name' => '循环件 B', 'tracking_type' => 'serial',
        ]);

        // Cyclic routes: A -> B -> A
        $this->insertRouteVersion($revA->id, 1, 'trial', [], [
            'steps' => [['number' => 10, 'name' => '装B']],
            'bom' => [['id' => $matB->id, 'code' => 'CYC-B', 'step' => 10, 'qty' => 1]],
        ]);
        $this->insertRouteVersion($revB->id, 1, 'trial', [], [
            'steps' => [['number' => 10, 'name' => '装A']],
            'bom' => [['id' => $matA->id, 'code' => 'CYC-A', 'step' => 10, 'qty' => 1]],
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
        $rev = ProductRevision::factory()->released()->create([
            'product_type_id' => $product->id, 'process_template_id' => $template->id, 'revision_code' => 'A0',
        ]);

        $otherTenant = Tenant::create(['name' => '外部组织']);
        [$foreignProduct, $foreignRev, $foreignMaterial] = app(TenantContext::class)->within($otherTenant->id, function () use ($otherTenant) {
            $fp = ProductType::factory()->create([
                'tenant_id' => $otherTenant->id, 'code' => 'FOREIGN-SUB', 'name' => '外部半成品',
                'product_kind' => ProductType::KIND_SEMI_FINISHED,
            ]);
            $ft = ProcessTemplate::factory()->create([
                'tenant_id' => $otherTenant->id, 'product_type_id' => $fp->id, 'is_active' => true,
            ]);
            $fr = ProductRevision::factory()->released()->create([
                'product_type_id' => $fp->id, 'process_template_id' => $ft->id, 'revision_code' => 'F0',
            ]);
            $fm = Material::factory()->manufactured($ft->id)->create([
                'tenant_id' => $otherTenant->id, 'code' => 'FOREIGN-SUB', 'name' => '外部半成品',
            ]);

            return [$fp, $fr, $fm];
        });

        // Corrupted route referencing foreign material & foreign stock feeder revision -> MUST be hidden by tenant filter
        $this->insertRouteVersion($rev->id, 1, 'trial', [], [
            'steps' => [
                [
                    'number' => 10, 'name' => '装配',
                    'traveler' => [
                        'stock_feeders' => [
                            ['key' => 'f1', 'item_code' => 'FOREIGN-SUB', 'product_revision_id' => $foreignRev->id, 'quantity' => 1],
                        ],
                    ],
                ],
            ],
            'bom' => [
                ['id' => $foreignMaterial->id, 'code' => 'FOREIGN-SUB', 'step' => 10, 'qty' => 1],
            ],
        ]);

        // Unauthenticated -> 401
        $this->getJson(self::API."/{$product->id}/subassembly-tree")->assertUnauthorized();

        // Unauthorized role -> 403
        $unprivileged = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->actingAs($unprivileged)->getJson(self::API."/{$product->id}/subassembly-tree")->assertForbidden();

        // Cross-tenant product -> 404
        $this->actingAs($this->engineer)->getJson(self::API."/{$foreignProduct->id}/subassembly-tree")->assertNotFound();

        // Cross-tenant revision_id on own product -> 404
        $this->actingAs($this->engineer)->getJson(self::API."/{$product->id}/subassembly-tree?revision_id={$foreignRev->id}")->assertNotFound();

        // Own product must NOT leak foreign child material/product/feeder
        $data = $this->actingAs($this->engineer)->getJson(self::API."/{$product->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertSame(0, $data['summary']['total_count']);
        $this->assertSame([], $data['children']);
    }

    public function test_soft_deleted_material_and_non_manufactured_template_link_stay_strictly_symmetric(): void
    {
        $this->actingAs($this->engineer);

        $parent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-SYM', 'name' => '对称性测试成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $parentTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id, 'is_active' => true,
        ]);
        $parentRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $parentTpl->id, 'revision_code' => 'S0',
        ]);

        // 1. Semi-finished product whose material is soft-deleted
        $deletedSub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-SOFT-DEL', 'name' => '软删物料半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $deletedSubMat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-SOFT-DEL', 'name' => '软删物料半成品', 'tracking_type' => 'serial',
        ]);
        $deletedSubMat->delete();

        // 2. Finished product linked by a non-manufactured material via producing_process_template_id
        $nonMfgFinished = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-NON-MFG', 'name' => '非自制模板绑定成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $nonMfgTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $nonMfgFinished->id, 'is_active' => true,
        ]);
        $nonMfgMat = Material::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'MAT-NON-MFG', 'name' => '非自制绑定物料',
            'is_manufactured' => false, 'producing_process_template_id' => $nonMfgTpl->id, 'tracking_type' => 'none',
        ]);

        // 3. Finished product linked by a manufactured material via producing_process_template_id (valid subassembly)
        $mfgFinished = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-MFG-CHILD', 'name' => '自制模板绑定子成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $mfgTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $mfgFinished->id, 'is_active' => true,
        ]);
        $mfgMat = Material::factory()->manufactured($mfgTpl->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'MAT-MFG-CHILD', 'name' => '自制模板绑定子成品',
            'tracking_type' => 'serial',
        ]);

        $frozen = [
            'steps' => [['number' => 10, 'name' => '总装']],
            'bom' => [
                ['id' => $deletedSubMat->id, 'code' => 'SUB-SOFT-DEL', 'step' => 10, 'qty' => 2],
                ['id' => $nonMfgMat->id, 'code' => 'MAT-NON-MFG', 'step' => 10, 'qty' => 3],
                ['id' => $mfgMat->id, 'code' => 'MAT-MFG-CHILD', 'step' => 10, 'qty' => 1],
            ],
        ];
        $this->insertRouteVersion($parentRev->id, 1, 'erp', $frozen, $frozen);

        // Forward: only FG-MFG-CHILD is included; soft-deleted and non-manufactured template links are excluded
        $forward = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertSame(['FG-MFG-CHILD'], array_column($forward['children'], 'code'));

        // Reverse: strictly symmetric!
        $this->assertSame([], $this->getJson(self::API."/{$deletedSub->id}/subassembly-tree")->assertOk()->json('data.used_in_parents'));
        $this->assertSame([], $this->getJson(self::API."/{$nonMfgFinished->id}/subassembly-tree")->assertOk()->json('data.used_in_parents'));

        $mfgReverse = $this->getJson(self::API."/{$mfgFinished->id}/subassembly-tree")->assertOk()->json('data.used_in_parents');
        $this->assertCount(1, $mfgReverse);
        $this->assertSame('FG-SYM', $mfgReverse[0]['code']);
        $this->assertEquals(1.0, $mfgReverse[0]['quantity_per_unit']);
    }

    public function test_cross_step_bom_and_preassembly_accumulate_symmetrically_while_same_step_dedups(): void
    {
        $this->actingAs($this->engineer);

        $sub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-XSTEP', 'name' => '跨工序混合半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED, 'unit_of_measure' => '套',
        ]);
        $subTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $sub->id, 'is_active' => true,
        ]);
        $subRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $sub->id, 'process_template_id' => $subTpl->id, 'revision_code' => 'R1',
        ]);
        $subMat = Material::factory()->manufactured($subTpl->id)->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-XSTEP', 'name' => '跨工序混合半成品',
            'tracking_type' => 'serial', 'unit_of_measure' => '套',
        ]);

        // Parent 1 (Draft): step 10 has BOM(2) + parallel_preassembly(2) [same-step dedup => 2],
        // step 30 has parallel_preassembly(3) [cross-step => +3], total MUST be 5!
        $draftParent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-XSTEP-DRAFT', 'name' => '跨工序草稿成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $draftTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $draftParent->id, 'is_active' => true,
        ]);
        $draftRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $draftParent->id, 'process_template_id' => $draftTpl->id, 'revision_code' => 'D1',
        ]);
        $this->insertRouteVersion($draftRev->id, 0, 'trial', [
            'source' => 'trial',
            'steps' => [
                [
                    'id' => 'step_10', 'number' => 10, 'name' => '初装',
                    'actions' => [
                        [
                            'id' => 'act_10',
                            'parallel_preassembly' => [
                                ['item_code' => 'SUB-XSTEP', 'revision' => 'R1', 'quantity' => 2],
                            ],
                        ],
                    ],
                ],
                [
                    'id' => 'step_30', 'number' => 30, 'name' => '终装',
                    'actions' => [
                        [
                            'id' => 'act_30',
                            'parallel_preassembly' => [
                                ['item_code' => 'SUB-XSTEP', 'revision' => 'R1', 'quantity' => 3],
                            ],
                        ],
                    ],
                ],
            ],
            'bom' => [
                ['id' => $subMat->id, 'qty' => 2, 'step_id' => 'step_10', 'supply_mode' => 'factory_bind'],
            ],
        ], null);

        // Parent 2 (Published): step 20 has BOM(1.5), step 40 has stock_feeders(2.5), total MUST be 4.0!
        $pubParent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-XSTEP-PUB', 'name' => '跨工序发布成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $pubTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $pubParent->id, 'is_active' => true,
        ]);
        $pubRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $pubParent->id, 'process_template_id' => $pubTpl->id, 'revision_code' => 'P1',
        ]);
        $this->insertRouteVersion($pubRev->id, 1, 'erp', [], [
            'steps' => [
                ['number' => 20, 'name' => '主装'],
                [
                    'number' => 40, 'name' => '并装',
                    'traveler' => [
                        'stock_feeders' => [
                            ['key' => 'f40', 'item_code' => 'SUB-XSTEP', 'revision' => 'R1', 'product_revision_id' => $subRev->id, 'quantity' => 2.5],
                        ],
                    ],
                ],
            ],
            'bom' => [
                ['id' => $subMat->id, 'code' => 'SUB-XSTEP', 'step' => 20, 'qty' => 1.5, 'supply_mode' => 'factory_bind'],
            ],
        ]);

        // Forward assertions
        $draftForward = $this->getJson(self::API."/{$draftParent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $draftForward['children']);
        $this->assertEquals(5.0, $draftForward['children'][0]['quantity_per_unit']);
        $this->assertSame(['工序 10 · 初装', '工序 30 · 终装'], $draftForward['children'][0]['step_labels']);

        $pubForward = $this->getJson(self::API."/{$pubParent->id}/subassembly-tree")->assertOk()->json('data');
        $this->assertCount(1, $pubForward['children']);
        $this->assertEquals(4.0, $pubForward['children'][0]['quantity_per_unit']);
        $this->assertSame(['工序 20 · 主装', '工序 40 · 并装'], $pubForward['children'][0]['step_labels']);

        // Reverse assertions MUST match forward quantity and step_labels identically!
        $reverseParents = collect(
            $this->getJson(self::API."/{$sub->id}/subassembly-tree")->assertOk()->json('data.used_in_parents')
        )->keyBy('code');

        $this->assertEquals(5.0, $reverseParents->get('FG-XSTEP-DRAFT')['quantity_per_unit']);
        $this->assertSame(['工序 10 · 初装', '工序 30 · 终装'], $reverseParents->get('FG-XSTEP-DRAFT')['step_labels']);

        $this->assertEquals(4.0, $reverseParents->get('FG-XSTEP-PUB')['quantity_per_unit']);
        $this->assertSame(['工序 20 · 主装', '工序 40 · 并装'], $reverseParents->get('FG-XSTEP-PUB')['step_labels']);
    }

    public function test_handles_erp_draft_duplicate_keys_inherited_serial_qty_supplier_provided_and_sorted_draft_steps(): void
    {
        $this->actingAs($this->engineer);

        $parent = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'FG-EDGE', 'name' => '边界解析成品',
            'product_kind' => ProductType::KIND_FINISHED,
        ]);
        $parentTpl = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id, 'is_active' => true,
        ]);
        $parentRev = ProductRevision::factory()->released()->create([
            'product_type_id' => $parent->id, 'process_template_id' => $parentTpl->id, 'revision_code' => 'E9',
        ]);

        // 1. Serial material with inherited supply_mode=null (stray draft qty=99 must NOT override ERP qty=4) + duplicate draft key + unsorted multi-steps
        $serialSub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-SER', 'name' => '序列号继承半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $serialMat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-SER', 'name' => '序列号继承半成品',
            'tracking_type' => 'serial',
        ]);

        // 2. Supplier-provided semi-finished row with qty=0 and supplier_qty=2.5 (must NOT be dropped)
        $supplierSub = ProductType::factory()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-SUPP', 'name' => '供应商随件半成品',
            'product_kind' => ProductType::KIND_SEMI_FINISHED,
        ]);
        $supplierMat = Material::factory()->manufactured()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'SUB-SUPP', 'name' => '供应商随件半成品',
            'tracking_type' => 'batch',
        ]);

        $this->insertErpBom($parentRev->id, [
            ['id' => $serialMat->id, 'code' => 'SUB-SER', 'step' => 30, 'qty' => 4],
            ['id' => $serialMat->id, 'code' => 'SUB-SER', 'step' => 10, 'qty' => 1],
            ['id' => $supplierMat->id, 'code' => 'SUB-SUPP', 'step' => 20, 'qty' => 0, 'supplier_qty' => 2.5, 'supply_mode' => 'supplier_provided'],
        ], 'ERP-EDGE-01');

        $this->insertRouteVersion($parentRev->id, 0, 'erp', [
            'source' => 'erp',
            'steps' => [
                ['id' => 'step_30', 'number' => 30, 'name' => '后装'],
                ['id' => 'step_10', 'number' => 10, 'name' => '预装'],
                ['id' => 'step_20', 'number' => 20, 'name' => '中装'],
            ],
            'bom' => [
                // Listed out of step order (30 before 10), duplicate key for step 30, and stray qty=99 with supply_mode=null on serial material
                ['key' => 'm'.$serialMat->id.'_s30', 'step_id' => 'step_30', 'supply_mode' => null, 'qty' => 99],
                ['key' => 'm'.$serialMat->id.'_s30', 'step_id' => 'step_30', 'supply_mode' => null, 'qty' => 99],
                ['key' => 'm'.$serialMat->id.'_s10', 'step_id' => 'step_10', 'supply_mode' => null, 'qty' => 88],
                ['key' => 'm'.$supplierMat->id.'_s20', 'step_id' => 'step_20', 'supply_mode' => 'supplier_provided', 'qty' => 0, 'supplier_qty' => 2.5],
            ],
        ], null);

        $forward = $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->json('data');
        $byCode = collect($forward['children'])->keyBy('code');

        // Serial sub: ERP qty 4 (deduped) + 1 = 5.0 (NOT 99+99+88), steps sorted ascending [10, 30]
        $serNode = $byCode->get('SUB-SER');
        $this->assertNotNull($serNode);
        $this->assertEquals(5.0, $serNode['quantity_per_unit']);
        $this->assertSame(10, $serNode['step_number']);
        $this->assertSame('预装', $serNode['step_name']);
        $this->assertSame(['工序 10 · 预装', '工序 30 · 后装'], $serNode['step_labels']);

        // Supplier-provided sub: qty=0 + supplier_qty=2.5 => 2.5 (NOT dropped)
        $suppNode = $byCode->get('SUB-SUPP');
        $this->assertNotNull($suppNode);
        $this->assertEquals(2.5, $suppNode['quantity_per_unit']);
        $this->assertSame('supplier_provided', $suppNode['supply_mode']);
        $this->assertSame(['工序 20 · 中装'], $suppNode['step_labels']);

        // Reverse symmetry for both
        $serReverse = $this->getJson(self::API."/{$serialSub->id}/subassembly-tree")->assertOk()->json('data.used_in_parents');
        $this->assertCount(1, $serReverse);
        $this->assertEquals(5.0, $serReverse[0]['quantity_per_unit']);
        $this->assertSame(10, $serReverse[0]['step_number']);
        $this->assertSame(['工序 10 · 预装', '工序 30 · 后装'], $serReverse[0]['step_labels']);

        $suppReverse = $this->getJson(self::API."/{$supplierSub->id}/subassembly-tree")->assertOk()->json('data.used_in_parents');
        $this->assertCount(1, $suppReverse);
        $this->assertEquals(2.5, $suppReverse[0]['quantity_per_unit']);
        $this->assertSame(['工序 20 · 中装'], $suppReverse[0]['step_labels']);
    }

    public function test_inactive_option_removes_bom_and_feeders_in_both_directions_for_draft_and_publication(): void
    {
        $this->actingAs($this->engineer);
        $parent = ProductType::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'OPTION-PARENT']);
        $revision = ProductRevision::factory()->released()->create(['product_type_id' => $parent->id]);
        $child = ProductType::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'OPTION-PART',
            'product_kind' => ProductType::KIND_SEMI_FINISHED]);
        $material = Material::factory()->manufactured()->create(['tenant_id' => $this->tenant->id, 'code' => $child->code]);
        foreach ([0, 1, 2] as $version) {
            $entry = ['item_code' => $child->code, 'quantity' => 1];
            $design = [
                'graph' => ['options' => [['id' => 'size', 'selected' => $version === 2 ? 'large' : 'small']],
                    'conditions' => [['step_id' => 'fit', 'option' => 'size', 'equals' => 'large']]],
                'steps' => [['number' => 10, 'id' => 'fit', 'name' => '装配',
                    'actions' => [['parallel_preassembly' => [$entry]]], 'traveler' => ['stock_feeders' => [$entry]]]],
                'bom' => [['id' => $material->id, 'qty' => 1, 'step' => 10, 'step_id' => 'fit', 'supply_mode' => 'factory_bind']],
            ];
            $this->insertRouteVersion($revision->id, $version, 'trial', $design, $version ? $design : null);
            $count = $version === 2 ? 1 : 0;
            $this->getJson(self::API."/{$parent->id}/subassembly-tree")->assertOk()->assertJsonCount($count, 'data.children');
            $this->getJson(self::API."/{$child->id}/subassembly-tree")->assertOk()->assertJsonCount($count, 'data.used_in_parents');
        }
    }
}
