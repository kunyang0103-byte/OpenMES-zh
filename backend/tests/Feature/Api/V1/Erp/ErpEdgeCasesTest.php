<?php

namespace Tests\Feature\Api\V1\Erp;

use App\Enums\ApiScope;
use App\Enums\ChangeRequestStatus;
use App\Models\ApiKey;
use App\Models\BomItem;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Services\CsvImport\WorkOrderImportService;
use App\Services\Erp\BomImportService;
use App\Services\Erp\MaterialImportService;
use App\Services\Erp\StockImportService;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ErpEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private int $tenantId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->tenantId = Tenant::create(['name' => 'ERP Edge Tenant'])->id;
        app(TenantContext::class)->set($this->tenantId);
    }

    /** @return array{0: ApiKey, 1: string} */
    private function issueKey(array $scopes, string $name = 'ERP Edge Key'): array
    {
        return ApiKey::issue([
            'name' => $name,
            'scopes' => array_map(fn (ApiScope $s) => $s->value, $scopes),
            'tenant_id' => $this->tenantId,
        ]);
    }

    public function test_negative_stock_snapshot_rows_are_rejected_at_http_and_per_row_in_service(): void
    {
        $warehouse = Warehouse::factory()->rawMaterial()->create(['code' => 'RAW-EDGE']);
        $matBad = Material::factory()->create(['code' => 'MAT-NEG', 'unit_of_measure' => 'kg', 'stock_quantity' => 25]);
        $matGood = Material::factory()->create(['code' => 'MAT-POS', 'unit_of_measure' => 'kg', 'stock_quantity' => 10]);

        WarehouseStock::factory()->create([
            'warehouse_id' => $warehouse->id,
            'material_id' => $matBad->id,
            'material_lot_id' => null,
            'quantity' => 25,
            'unit_of_measure' => 'kg',
        ]);

        [, $secret] = $this->issueKey([ApiScope::StockWrite]);

        // 1. HTTP FormRequest rejects negative snapshot balance with 422 before hitting the service
        $this->withHeader('X-Api-Key', $secret)
            ->postJson('/api/v1/erp/stock/import', [
                'warehouse_code' => 'RAW-EDGE',
                'balances' => [
                    ['material_code' => 'MAT-NEG', 'quantity' => -5, 'unit_of_measure' => 'kg'],
                    ['material_code' => 'MAT-POS', 'quantity' => 30, 'unit_of_measure' => 'kg'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('balances.0.quantity');

        $this->assertEquals(25.0, (float) WarehouseStock::where('warehouse_id', $warehouse->id)
            ->where('material_id', $matBad->id)
            ->value('quantity'));
        $this->assertSame(0, WarehouseStock::where('material_id', $matGood->id)->count());

        // 2. Direct service invocation isolates negative row error while importing valid sibling rows
        $report = app(StockImportService::class)->import([
            ['warehouse_code' => 'RAW-EDGE', 'material_code' => 'MAT-NEG', 'quantity' => -0.01, 'unit_of_measure' => 'kg'],
            ['warehouse_code' => 'RAW-EDGE', 'material_code' => 'MAT-POS', 'quantity' => 42.5, 'unit_of_measure' => 'kg'],
        ]);

        $this->assertSame(1, $report['imported']);
        $this->assertCount(1, $report['errors']);
        $this->assertSame(1, $report['errors'][0]['row']);
        $this->assertSame('quantity', $report['errors'][0]['field']);
        $this->assertStringContainsString('negative', strtolower($report['errors'][0]['message']));

        $this->assertEquals(25.0, (float) WarehouseStock::where('warehouse_id', $warehouse->id)
            ->where('material_id', $matBad->id)
            ->value('quantity'));
        $this->assertEquals(42.5, (float) WarehouseStock::where('warehouse_id', $warehouse->id)
            ->where('material_id', $matGood->id)
            ->value('quantity'));
    }

    public static function nonPositiveBomQuantityProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-2.5],
        ];
    }

    #[DataProvider('nonPositiveBomQuantityProvider')]
    public function test_bom_import_rejects_non_positive_quantity_per_unit(int|float $qty): void
    {
        $product = ProductType::factory()->create(['code' => 'PROD-QTY']);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true]);
        $material = Material::factory()->create(['code' => 'COMP-1', 'unit_of_measure' => 'pcs']);

        [, $secret] = $this->issueKey([ApiScope::MasterDataWrite]);

        // HTTP layer enforces gt:0 -> 422
        $this->withHeader('X-Api-Key', $secret)
            ->postJson('/api/v1/erp/boms/import', [
                'recipes' => [[
                    'product_type_code' => 'PROD-QTY',
                    'components' => [['material_code' => 'COMP-1', 'quantity_per_unit' => $qty]],
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recipes.0.components.0.quantity_per_unit');

        // Direct service invocation reports per-row components error without writing BOM items
        $report = app(BomImportService::class)->import([[
            'product_type_code' => 'PROD-QTY',
            'components' => [['material_code' => 'COMP-1', 'quantity_per_unit' => $qty]],
        ]]);

        $this->assertSame(0, $report['imported']);
        $this->assertCount(1, $report['errors']);
        $this->assertSame('components', $report['errors'][0]['field']);
        $this->assertStringContainsString('单台用量保留四位小数后必须大于 0', $report['errors'][0]['message']);
        $this->assertSame(0, BomItem::where('process_template_id', $template->id)
            ->where('material_id', $material->id)
            ->count());
    }

    public function test_bom_import_rejects_duplicate_material_rows_atomically_per_recipe(): void
    {
        $prodBad = ProductType::factory()->create(['code' => 'PROD-DUP']);
        $tplBad = ProcessTemplate::factory()->create(['product_type_id' => $prodBad->id, 'is_active' => true]);
        $prodGood = ProductType::factory()->create(['code' => 'PROD-GOOD']);
        $tplGood = ProcessTemplate::factory()->create(['product_type_id' => $prodGood->id, 'is_active' => true]);

        $flour = Material::factory()->create(['code' => 'FLOUR-01', 'unit_of_measure' => 'kg']);
        $salt = Material::factory()->create(['code' => 'SALT-01', 'unit_of_measure' => 'kg']);

        // Existing component on PROD-DUP must survive a failed replace import
        BomItem::create([
            'process_template_id' => $tplBad->id,
            'material_id' => $salt->id,
            'quantity_per_unit' => 0.1,
        ]);

        [, $secret] = $this->issueKey([ApiScope::MasterDataWrite]);

        $response = $this->withHeader('X-Api-Key', $secret)
            ->postJson('/api/v1/erp/boms/import', [
                'mode' => 'replace',
                'recipes' => [
                    [
                        'product_type_code' => 'PROD-DUP',
                        'components' => [
                            ['material_code' => 'FLOUR-01', 'quantity_per_unit' => 1.5],
                            ['material_code' => 'FLOUR-01', 'quantity_per_unit' => 0.5],
                        ],
                    ],
                    [
                        'product_type_code' => 'PROD-GOOD',
                        'components' => [
                            ['material_code' => 'FLOUR-01', 'quantity_per_unit' => 2.0],
                        ],
                    ],
                ],
            ]);

        $response->assertStatus(207)
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.updated', 0)
            ->assertJsonCount(1, 'data.errors')
            ->assertJsonPath('data.errors.0.row', 1)
            ->assertJsonPath('data.errors.0.field', 'components');

        $this->assertStringContainsString('FLOUR-01', $response->json('data.errors.0.message'));
        $this->assertStringContainsString('twice', $response->json('data.errors.0.message'));

        // PROD-DUP retains its prior SALT-01 BOM untouched, PROD-GOOD received FLOUR-01
        $this->assertSame([$salt->id], BomItem::where('process_template_id', $tplBad->id)->pluck('material_id')->all());
        $this->assertSame([$flour->id], BomItem::where('process_template_id', $tplGood->id)->pluck('material_id')->all());
    }

    public function test_clearing_in_progress_work_order_due_date_and_description_with_empty_or_null(): void
    {
        Line::factory()->create(['code' => 'L-EDGE']);
        $product = ProductType::factory()->create(['code' => 'P-EDGE']);
        ProcessTemplate::factory()->withSteps(2)->create([
            'product_type_id' => $product->id,
            'is_active' => true,
        ]);

        $order = WorkOrder::factory()->create([
            'tenant_id' => $this->tenantId,
            'order_no' => 'WO-CLEAR-01',
            'line_id' => Line::where('code', 'L-EDGE')->value('id'),
            'product_type_id' => $product->id,
            'planned_qty' => 50,
            'due_date' => '2026-12-30',
            'description' => 'Original assembly notes',
            'status' => WorkOrder::STATUS_IN_PROGRESS,
        ]);

        [$apiKey, $secret] = $this->issueKey([ApiScope::OrdersImport]);

        $baseRow = [
            'order_no' => 'WO-CLEAR-01',
            'line_code' => 'L-EDGE',
            'product_type_code' => 'P-EDGE',
            'planned_qty' => 50,
        ];

        // 1. Omitting optional keys leaves existing due_date & description untouched (no CR)
        $this->withHeader('X-Api-Key', $secret)
            ->postJson('/api/v1/erp/work-orders/import', ['orders' => [$baseRow]])
            ->assertOk()
            ->assertJsonPath('data.skipped', 1)
            ->assertJsonPath('data.change_requested', 0);

        $this->assertSame(0, WorkOrderChangeRequest::count());
        $this->assertSame('2026-12-30', $order->fresh()->due_date?->toDateString());
        $this->assertSame('Original assembly notes', $order->fresh()->description);

        // 2. Sending explicit null / empty string via HTTP creates a change request to clear both
        $response = $this->withHeader('X-Api-Key', $secret)
            ->postJson('/api/v1/erp/work-orders/import', [
                'orders' => [[
                    ...$baseRow,
                    'due_date' => null,
                    'description' => '',
                    'change_reason' => 'Schedule & notes reset by ERP',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.change_requested', 1)
            ->assertJsonPath('data.results.0.action', 'change_requested');

        $crId = $response->json('data.results.0.change_request_id');
        $cr = WorkOrderChangeRequest::findOrFail($crId);
        $this->assertSame(ChangeRequestStatus::Submitted, $cr->status);
        $this->assertSame(['due_date' => null, 'description' => null], $cr->proposed);
        $this->assertSame('2026-12-30', $order->fresh()->due_date?->toDateString());
        $this->assertSame('Original assembly notes', $order->fresh()->description);

        // 3. Direct WorkOrderImportService call with reversed empty/null keeps single open CR aligned
        $serviceReport = app(WorkOrderImportService::class)->importErp([[
            ...$baseRow,
            'due_date' => '',
            'description' => null,
        ]], 'update_or_create', $apiKey);

        $this->assertSame(1, $serviceReport['change_requested']);
        $this->assertSame(1, WorkOrderChangeRequest::count());
        $this->assertSame(['due_date' => null, 'description' => null], $cr->fresh()->proposed);

        // 4. Supervisor approves & applies -> both due_date and description are cleared to null
        $supervisor = User::factory()->create(['tenant_id' => $this->tenantId, 'account_type' => 'user']);
        $supervisor->assignRole('Supervisor');

        $this->actingAs($supervisor, 'web')
            ->post("/admin/work-order-change-requests/{$crId}/approve")
            ->assertSessionHas('success');

        // Cannot apply configuration changes while work order is actively IN_PROGRESS
        $this->actingAs($supervisor, 'web')
            ->post("/admin/work-order-change-requests/{$crId}/apply")
            ->assertSessionHas('error');

        $order->update(['status' => WorkOrder::STATUS_CHANGE_HOLD]);

        $this->actingAs($supervisor, 'web')
            ->post("/admin/work-order-change-requests/{$crId}/apply")
            ->assertSessionHas('success');

        $applied = $order->fresh();
        $this->assertNull($applied->due_date);
        $this->assertNull($applied->description);
        $this->assertSame(ChangeRequestStatus::Applied, $cr->fresh()->status);
    }

    public function test_material_import_generates_unique_suffixed_codes_on_collision_and_truncation(): void
    {
        $service = app(MaterialImportService::class);
        $options = ['match' => 'cascade', 'generate_code' => true];

        Material::factory()->create(['code' => 'PUMP-01', 'external_code' => 'EXT-EXISTING', 'external_system' => 'legacy']);

        $longExternal = str_repeat('LONGPART', 8); // 64 chars -> truncated to 47 before suffixing
        $expectedTruncatedBase = strtoupper(substr($longExternal, 0, 47));

        $report = $service->import([
            // Collides with existing 'PUMP-01' -> gets '-1'
            ['code' => '', 'external_code' => 'pump 01', 'external_system' => 'erp-a', 'name' => 'Collision 1'],
            // Second collision on same base -> gets '-2'
            ['code' => '', 'external_code' => 'PUMP_01', 'external_system' => 'erp-b', 'name' => 'Collision 2'],
            // Pure non-ASCII name falls back to 'MAT', then 'MAT-1'
            ['code' => '', 'ean' => '6900000000001', 'name' => '精密冷却水泵'],
            ['code' => '', 'ean' => '6900000000002', 'name' => '精密冷却传感器'],
            // >47-char external_code truncates base, second collides with '-1'
            ['code' => '', 'external_code' => $longExternal, 'external_system' => 'erp-c', 'name' => 'Long 1'],
            ['code' => '', 'external_code' => $longExternal.'-EXTRA', 'external_system' => 'erp-d', 'name' => 'Long 2'],
        ], 'update_or_create', [], null, $options);

        $this->assertSame(6, $report['imported']);
        $this->assertSame([], $report['errors']);

        $this->assertSame('PUMP-01-1', Material::where('name', 'Collision 1')->value('code'));
        $this->assertSame('PUMP-01-2', Material::where('name', 'Collision 2')->value('code'));
        $this->assertSame('MAT', Material::where('name', '精密冷却水泵')->value('code'));
        $this->assertSame('MAT-1', Material::where('name', '精密冷却传感器')->value('code'));
        $this->assertSame($expectedTruncatedBase, Material::where('name', 'Long 1')->value('code'));
        $this->assertSame($expectedTruncatedBase.'-1', Material::where('name', 'Long 2')->value('code'));
    }
}
