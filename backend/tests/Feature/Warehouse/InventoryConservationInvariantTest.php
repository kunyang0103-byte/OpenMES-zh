<?php

namespace Tests\Feature\Warehouse;

use App\Enums\PalletStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Erp\BomImportService;
use App\Services\Erp\MaterialImportService;
use App\Services\Erp\MaterialLotImportService;
use App\Services\Erp\StockImportService;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Material\BomService;
use App\Services\Material\ManualMaterialReceiptService;
use App\Services\Material\MaterialAllocationService;
use App\Services\Material\MaterialReclassificationService;
use App\Services\Material\MaterialSyncService;
use App\Services\Material\StockMovementService;
use App\Services\Production\PalletBackflushService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\PalletStockDocumentService;
use App\Services\Warehouse\StockDocumentService;
use App\Services\Warehouse\WorkOrderStockDocumentService;
use App\Support\InspectionPermissions;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryConservationInvariantTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_movements_track_affects_global_flag_and_preserve_4_decimal_ledger_sum(): void
    {
        $material = Material::factory()->create(['stock_quantity' => 0, 'unit_of_measure' => 'kg']);
        $warehouse = Warehouse::factory()->rawMaterial()->isDefault()->create();
        $user = User::factory()->create();

        $movements = app(StockMovementService::class);
        $receipt = $movements->record($material, StockMovement::TYPE_RECEIPT, 10.1234, $user, 'test', 1, 'r1', $warehouse->id, true);
        $locationOnly = $movements->record($material, StockMovement::TYPE_CONSUME, -2.5000, $user, 'test', 2, 'l1', $warehouse->id, false);
        $issue = $movements->record($material, StockMovement::TYPE_CONSUME, -0.1234, $user, 'test', 3, 'i1', $warehouse->id, true);

        $this->assertTrue((bool) $receipt->affects_global);
        $this->assertFalse((bool) $locationOnly->affects_global);
        $this->assertTrue((bool) $issue->affects_global);

        $rawStock = (float) DB::table('materials')->where('id', $material->id)->value('stock_quantity');
        $effectiveSum = round((float) StockMovement::where('material_id', $material->id)->where('affects_global', true)->sum('quantity'), 4);

        $this->assertEqualsWithDelta(10.0000, $rawStock, 0.00001);
        $this->assertEqualsWithDelta($rawStock, $effectiveSum, 0.00001);
    }

    public function test_manual_receipt_and_imports_sync_all_layers_and_ledger(): void
    {
        $user = User::factory()->create();
        $warehouse = Warehouse::factory()->rawMaterial()->isDefault()->create(['code' => 'RAW-SYNC']);
        $material = Material::factory()->create(['stock_quantity' => 0, 'unit_of_measure' => 'kg']);

        app(ManualMaterialReceiptService::class)->receive($material, 12.3456, 'MAN-0001', $user);

        $this->assertEqualsWithDelta(12.3456, (float) DB::table('materials')->where('id', $material->id)->value('stock_quantity'), 0.00001);
        $this->assertEqualsWithDelta(12.3456, (float) DB::table('warehouse_stocks')->where('warehouse_id', $warehouse->id)->where('material_id', $material->id)->whereNull('material_lot_id')->value('quantity'), 0.00001);
        $this->assertEqualsWithDelta(12.3456, (float) StockMovement::where('material_id', $material->id)->where('affects_global', true)->sum('quantity'), 0.00001);

        // MaterialImportService create + update both go through StockMovementService
        $importReport = app(MaterialImportService::class)->import([
            ['code' => 'ERP-MAT-1', 'name' => 'ERP Part', 'unit' => 'kg', 'stock_quantity' => 25.4321],
        ]);
        $this->assertSame(1, $importReport['imported']);
        $erpMat = Material::where('code', 'ERP-MAT-1')->firstOrFail();
        $this->assertEqualsWithDelta(25.4321, (float) StockMovement::where('material_id', $erpMat->id)->where('affects_global', true)->sum('quantity'), 0.00001);

        app(MaterialImportService::class)->import([
            ['code' => 'ERP-MAT-1', 'name' => 'ERP Part', 'stock_quantity' => 20.1111],
        ]);
        $this->assertEqualsWithDelta(20.1111, (float) DB::table('materials')->where('id', $erpMat->id)->value('stock_quantity'), 0.00001);
        $this->assertEqualsWithDelta(20.1111, (float) StockMovement::where('material_id', $erpMat->id)->where('affects_global', true)->sum('quantity'), 0.00001);

        // MaterialSyncService create + update both go through StockMovementService
        $syncReport = app(MaterialSyncService::class)->importFromExternalSystem('sap', [
            ['external_code' => 'SAP-1', 'name' => 'SAP Part', 'unit' => 'kg', 'stock_quantity' => 5.5555],
        ]);
        $this->assertSame(1, $syncReport['created']);
        $sapMat = Material::where('external_code', 'SAP-1')->firstOrFail();
        $this->assertEqualsWithDelta(5.5555, (float) StockMovement::where('material_id', $sapMat->id)->where('affects_global', true)->sum('quantity'), 0.00001);

        app(MaterialSyncService::class)->importFromExternalSystem('sap', [
            ['external_code' => 'SAP-1', 'name' => 'SAP Part', 'unit' => 'kg', 'stock_quantity' => 8.8888],
        ]);
        $this->assertEqualsWithDelta(8.8888, (float) DB::table('materials')->where('id', $sapMat->id)->value('stock_quantity'), 0.00001);
        $this->assertEqualsWithDelta(8.8888, (float) StockMovement::where('material_id', $sapMat->id)->where('affects_global', true)->sum('quantity'), 0.00001);
    }

    public function test_lot_consume_endpoint_rejects_expired_lot_and_synchronizes_3_layers(): void
    {
        $tenant = Tenant::factory()->create();
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->admin()->create(['tenant_id' => $tenant->id]);
        $warehouse = Warehouse::factory()->rawMaterial()->isDefault()->create(['tenant_id' => $tenant->id]);
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_quantity' => 50, 'unit_of_measure' => 'kg']);
        $woForStep = WorkOrder::factory()->create(['tenant_id' => $tenant->id]);
        $batch = Batch::factory()->create(['work_order_id' => $woForStep->id]);
        $step = BatchStep::factory()->create(['batch_id' => $batch->id]);

        $expiredLot = MaterialLot::factory()->create([
            'tenant_id' => $tenant->id,
            'material_id' => $material->id,
            'warehouse_id' => $warehouse->id,
            'quantity_received' => 10,
            'quantity_available' => 10,
            'expiry_date' => now()->subDay()->toDateString(),
            'status' => MaterialLot::STATUS_RELEASED,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/material-lots/{$expiredLot->id}/consume", [
                'batch_step_id' => $step->id,
                'quantity' => 2,
            ])
            ->assertStatus(422);

        $goodLot = MaterialLot::factory()->create([
            'tenant_id' => $tenant->id,
            'material_id' => $material->id,
            'warehouse_id' => $warehouse->id,
            'quantity_received' => 20,
            'quantity_available' => 20,
            'expiry_date' => now()->addMonth()->toDateString(),
            'status' => MaterialLot::STATUS_RELEASED,
        ]);
        WarehouseStock::factory()->create(['tenant_id' => $tenant->id, 'warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => null, 'quantity' => 50]);
        WarehouseStock::factory()->create(['tenant_id' => $tenant->id, 'warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => $goodLot->id, 'quantity' => 20]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/material-lots/{$goodLot->id}/consume", [
                'batch_step_id' => $step->id,
                'quantity' => 4.25,
            ])
            ->assertCreated();

        $this->assertEqualsWithDelta(15.75, (float) $goodLot->fresh()->quantity_available, 0.0001);
        $this->assertEqualsWithDelta(45.75, (float) $material->fresh()->stock_quantity, 0.0001);
        $this->assertEqualsWithDelta(15.75, (float) WarehouseStock::where('material_lot_id', $goodLot->id)->value('quantity'), 0.0001);
        $this->assertEqualsWithDelta(45.75, (float) WarehouseStock::where('warehouse_id', $warehouse->id)->where('material_id', $material->id)->whereNull('material_lot_id')->value('quantity'), 0.0001);
        $this->assertEqualsWithDelta(-4.25, (float) StockMovement::where('material_id', $material->id)->where('affects_global', true)->sum('quantity'), 0.0001);
    }

    public function test_stock_document_lot_issue_does_not_clamp_and_reversal_is_exact_inverse(): void
    {
        $warehouse = Warehouse::factory()->rawMaterial()->isDefault()->create(['code' => 'RAW-REV']);
        $material = Material::factory()->create(['stock_quantity' => 0, 'unit_of_measure' => 'kg']);
        $docs = app(StockDocumentService::class);

        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id,
            'warehouse_id' => $warehouse->id,
            'quantity_received' => 10,
            'quantity_available' => 10,
            'unit_of_measure' => 'kg',
            'status' => MaterialLot::STATUS_RELEASED,
        ]);

        // Receipt first so stock_movements ledger matches initial balances
        $receipt = $docs->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'material_lot_id' => $lot->id, 'quantity' => 10, 'unit_of_measure' => 'kg']],
        ]);
        $lot->update(['quantity_available' => 0, 'status' => MaterialLot::STATUS_CONSUMED]);
        $docs->post($receipt);
        $this->assertEqualsWithDelta(10.0, (float) $lot->fresh()->quantity_available, 0.0001);

        // Over-issue when block_negative_stock=false must go negative (-5.1234), NOT clamp to 0!
        $issue = $docs->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['material_id' => $material->id, 'material_lot_id' => $lot->id, 'quantity' => 10.0000, 'unit_of_measure' => 'kg'],
                // Multi-line doc with 4-decimal qty: split into receipt & check exact reversal across all layers
            ],
        ]);
        $docs->cancel($issue); // Cancelling draft touches nothing

        $overIssue = $docs->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'material_lot_id' => $lot->id, 'quantity' => 15.1234, 'unit_of_measure' => 'kg']],
        ]);
        $docs->post($overIssue);

        $this->assertEqualsWithDelta(-5.1234, (float) DB::table('material_lots')->where('id', $lot->id)->value('quantity_available'), 0.00001);
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->fresh()->status);

        // Reversal must restore exact 10.0000 and RELEASED status across all 3 layers
        $docs->cancel($overIssue->fresh());

        $this->assertEqualsWithDelta(10.0000, (float) DB::table('material_lots')->where('id', $lot->id)->value('quantity_available'), 0.00001);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lot->fresh()->status);
        $this->assertEqualsWithDelta(10.0000, (float) DB::table('materials')->where('id', $material->id)->value('stock_quantity'), 0.00001);
        $this->assertEqualsWithDelta(10.0000, (float) DB::table('warehouse_stocks')->where('warehouse_id', $warehouse->id)->where('material_id', $material->id)->whereNull('material_lot_id')->value('quantity'), 0.00001);
        $this->assertEqualsWithDelta(10.0000, (float) DB::table('warehouse_stocks')->where('warehouse_id', $warehouse->id)->where('material_id', $material->id)->where('material_lot_id', $lot->id)->value('quantity'), 0.00001);
    }

    public function test_stock_document_lot_issue_enforces_status_expiry_stop_and_negative_blocks(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'block_negative_stock'], ['value' => json_encode(true)]);
        $warehouse = Warehouse::factory()->rawMaterial()->isDefault()->create();
        $material = Material::factory()->create(['stock_quantity' => 100, 'unit_of_measure' => 'kg']);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'quantity' => 100]);
        $docs = app(StockDocumentService::class);

        $quarantined = MaterialLot::factory()->quarantine()->create(['material_id' => $material->id, 'quantity_available' => 20]);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => $quarantined->id, 'quantity' => 20]);
        $qDoc = $docs->createDraft(['type' => StockDocument::TYPE_MATERIAL_ISSUE, 'warehouse_id' => $warehouse->id, 'lines' => [['material_id' => $material->id, 'material_lot_id' => $quarantined->id, 'quantity' => 5]]]);
        try {
            $docs->post($qDoc);
            $this->fail('Expected non-released lot issue to fail.');
        } catch (ValidationException) {
            $this->assertTrue($qDoc->fresh()->isDraft());
        }

        $expired = MaterialLot::factory()->create(['material_id' => $material->id, 'quantity_available' => 20, 'status' => MaterialLot::STATUS_RELEASED, 'expiry_date' => now()->subDay()->toDateString()]);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => $expired->id, 'quantity' => 20]);
        $eDoc = $docs->createDraft(['type' => StockDocument::TYPE_MATERIAL_ISSUE, 'warehouse_id' => $warehouse->id, 'lines' => [['material_id' => $material->id, 'material_lot_id' => $expired->id, 'quantity' => 5]]]);
        try {
            $docs->post($eDoc);
            $this->fail('Expected expired lot issue to fail.');
        } catch (ValidationException) {
            $this->assertTrue($eDoc->fresh()->isDraft());
        }

        $shortLot = MaterialLot::factory()->create(['material_id' => $material->id, 'quantity_available' => 3, 'status' => MaterialLot::STATUS_RELEASED]);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => $shortLot->id, 'quantity' => 10]);
        $sDoc = $docs->createDraft(['type' => StockDocument::TYPE_MATERIAL_ISSUE, 'warehouse_id' => $warehouse->id, 'lines' => [['material_id' => $material->id, 'material_lot_id' => $shortLot->id, 'quantity' => 5]]]);
        try {
            $docs->post($sDoc);
            $this->fail('Expected lot availability shortage to block issue.');
        } catch (ValidationException) {
            $this->assertEquals(3.0, (float) $shortLot->fresh()->quantity_available);
        }

        $whShortLot = MaterialLot::factory()->create(['material_id' => $material->id, 'quantity_available' => 20, 'status' => MaterialLot::STATUS_RELEASED]);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => $whShortLot->id, 'quantity' => 2]);
        $wDoc = $docs->createDraft(['type' => StockDocument::TYPE_MATERIAL_ISSUE, 'warehouse_id' => $warehouse->id, 'lines' => [['material_id' => $material->id, 'material_lot_id' => $whShortLot->id, 'quantity' => 5]]]);
        try {
            $docs->post($wDoc);
            $this->fail('Expected lot warehouse stock shortage to block issue.');
        } catch (ValidationException) {
            $this->assertEquals(20.0, (float) $whShortLot->fresh()->quantity_available);
        }

        $this->seed(RolesAndPermissionsSeeder::class);
        $qualityUser = User::factory()->create(['tenant_id' => $material->tenant_id]);
        $qualityUser->givePermissionTo([Execution::QUALITY]);
        $stoppedLot = MaterialLot::factory()->create(['tenant_id' => $material->tenant_id, 'material_id' => $material->id, 'quantity_available' => 20, 'status' => MaterialLot::STATUS_RELEASED]);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => $stoppedLot->id, 'quantity' => 20]);
        app(MaterialLotStopService::class)->stop($stoppedLot, 'Quality hold', $qualityUser);
        $stDoc = $docs->createDraft(['type' => StockDocument::TYPE_MATERIAL_ISSUE, 'warehouse_id' => $warehouse->id, 'lines' => [['material_id' => $material->id, 'material_lot_id' => $stoppedLot->id, 'quantity' => 5]]]);
        $this->expectException(ValidationException::class);
        $docs->post($stDoc);
    }

    public function test_idempotent_auto_documents_and_partial_unique_indexes(): void
    {
        $raw = Warehouse::factory()->rawMaterial()->isDefault()->create();
        $fg = Warehouse::factory()->finishedGoods()->isDefault()->create();
        $product = ProductType::factory()->create(['unit_of_measure' => 'pcs']);
        $material = Material::factory()->create(['unit_of_measure' => 'kg']);

        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true]);
        $template->bomItems()->create(['material_id' => $material->id, 'quantity_per_unit' => 2, 'scrap_percentage' => 0]);

        $wo = WorkOrder::factory()->create([
            'line_id' => Line::factory(),
            'product_type_id' => $product->id,
            'planned_qty' => 10,
            'produced_qty' => 10,
            'process_snapshot' => ['bom' => [['material_id' => $material->id, 'quantity_per_unit' => 2, 'scrap_percentage' => 0]]],
        ]);

        $woDocs = app(WorkOrderStockDocumentService::class);
        $firstIssue = $woDocs->generateMaterialIssue($wo);
        $secondIssue = $woDocs->generateMaterialIssue($wo);
        $this->assertNotNull($firstIssue);
        $this->assertSame($firstIssue->id, $secondIssue->id);
        $this->assertSame("wo:{$wo->id}:material_issue", $firstIssue->source_key);

        // Partial unique index on source_key allows cancelling the draft and regenerating cleanly
        app(StockDocumentService::class)->cancel($firstIssue);
        $regen = $woDocs->generateMaterialIssue($wo);
        $this->assertNotSame($firstIssue->id, $regen->id);

        // Duplicate source_key on an active doc violates DB unique index
        try {
            app(StockDocumentService::class)->createDraft([
                'type' => StockDocument::TYPE_MATERIAL_ISSUE,
                'warehouse_id' => $raw->id,
                'work_order_id' => $wo->id,
                'source_key' => $regen->source_key,
                'lines' => [['material_id' => $material->id, 'quantity' => 1]],
            ]);
            $this->fail('Expected unique index violation on duplicate source_key.');
        } catch (UniqueConstraintViolationException) {
            // expected
        }

        // Pallet partial unique index on (pallet_id, type) when active
        DB::table('system_settings')->updateOrInsert(['key' => PalletStockDocumentService::SETTING_KEY], ['value' => json_encode(PalletStockDocumentService::DRAFT)]);
        $pallet = Pallet::create(['work_order_id' => $wo->id, 'status' => PalletStatus::Closed->value, 'qty' => 5]);
        app(PalletStockDocumentService::class)->statusChanged($pallet);
        app(PalletStockDocumentService::class)->statusChanged($pallet);

        $this->assertSame(1, StockDocument::where('pallet_id', $pallet->id)->where('type', StockDocument::TYPE_PRODUCT_RECEIPT)->count());

        $this->expectException(UniqueConstraintViolationException::class);
        app(StockDocumentService::class)->createDraft([
            'type' => StockDocument::TYPE_PRODUCT_RECEIPT,
            'warehouse_id' => $fg->id,
            'work_order_id' => $wo->id,
            'pallet_id' => $pallet->id,
            'lines' => [['product_type_id' => $product->id, 'quantity' => 5]],
        ]);
    }

    public function test_4_decimal_execution_vouchers_and_handoff_precision(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($tenant->id);
        $this->actingAs($admin = User::factory()->create(['tenant_id' => $tenant->id]));
        $warehouse = Warehouse::factory()->rawMaterial()->isDefault()->create(['tenant_id' => $tenant->id, 'code' => 'EXE-WH']);
        $receiver = User::factory()->create(['tenant_id' => $tenant->id]);
        $receiver->assignRole('Admin');
        $receiver->givePermissionTo([InspectionPermissions::RECEIVE, Execution::OPERATE, Execution::ENGINEER, Execution::QUALITY]);
        $operator = User::factory()->create(['tenant_id' => $tenant->id]);
        $operator->assignRole('Admin');
        $operator->givePermissionTo([Execution::OPERATE]);

        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'code' => 'CHEM-4DP', 'unit_of_measure' => 'kg', 'stock_quantity' => 10]);
        $product = ProductType::factory()->create(['tenant_id' => $tenant->id, 'unit_of_measure' => 'pcs']);
        $lot = MaterialLot::factory()->create([
            'tenant_id' => $tenant->id,
            'material_id' => $material->id,
            'warehouse_id' => $warehouse->id,
            'quantity_received' => 10,
            'quantity_available' => 10,
            'unit_of_measure' => 'kg',
            'status' => MaterialLot::STATUS_RELEASED,
            'extra_data' => ['revision' => 'R1'],
        ]);
        WarehouseStock::factory()->create(['tenant_id' => $tenant->id, 'warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => null, 'quantity' => 10]);
        WarehouseStock::factory()->create(['tenant_id' => $tenant->id, 'warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => $lot->id, 'quantity' => 10]);

        $plan = [
            'steps' => [['number' => 10, 'name' => 'Mix', 'kind' => 'normal', 'bind_material' => true]],
            'bom' => [['id' => $material->id, 'code' => $material->code, 'name' => $material->name, 'step' => 10, 'qty' => 1.2345, 'revision' => 'R1', 'bind_material' => true]],
        ];

        $revision = ProductRevision::factory()->create(['product_type_id' => $product->id]);
        $wo = WorkOrder::factory()->create(['tenant_id' => $tenant->id, 'product_type_id' => $product->id, 'planned_qty' => 2, 'status' => WorkOrder::STATUS_IN_PROGRESS]);
        $releaseId = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $wo->id,
            'product_revision_id' => $revision->id,
            'version' => 1,
            'plan' => Execution::json($plan),
            'created_at' => now(),
        ]);
        $wo->forceFill(['execution_release_id' => $releaseId])->saveQuietly();

        $vouchers = app(MaterialVoucherService::class);
        $voucher = $vouchers->ensureReleaseVoucher($wo, $operator);
        $line = $voucher->lines->sole();
        $this->assertEqualsWithDelta(2.4690, (float) $line->qty_requested, 0.00001);

        // 4 decimals (0.1234) accepted
        $updated = $vouchers->issueLine($voucher, $line, ['lot' => $lot->lot_number, 'quantity' => 0.1234, 'reference' => 'ISS-4DP'], $receiver);
        $this->assertSame('0.1234', (string) $updated->qty_issued);

        // 5 decimals rejected
        try {
            $vouchers->issueLine($voucher->fresh(), $line->fresh(), ['lot' => $lot->lot_number, 'quantity' => 0.12345, 'reference' => 'ISS-5DP'], $receiver);
            $this->fail('Expected 5-decimal quantity to be rejected.');
        } catch (ValidationException) {
            // expected
        }

        // Equivalent check with SubstituteApprovals supports 4 decimals
        $approval = (object) ['primary_quantity' => 1, 'actual_quantity' => 2];
        $this->assertEqualsWithDelta(0.1234, app(SubstituteApprovals::class)->equivalent($approval, 0.2468), 0.00001);
        $this->expectException(ValidationException::class);
        app(SubstituteApprovals::class)->equivalent($approval, 0.0001); // 0.00005 -> 5 decimals rejected
    }

    public function test_unit_enforcement_across_documents_bom_reclassification_and_imports(): void
    {
        $warehouse = Warehouse::factory()->rawMaterial()->isDefault()->create();
        $kgMaterial = Material::factory()->create(['code' => 'MAT-KG', 'unit_of_measure' => 'kg', 'stock_quantity' => 100]);
        $pcsMaterial = Material::factory()->create(['code' => 'MAT-PCS', 'unit_of_measure' => 'pcs', 'stock_quantity' => 100]);
        $otherKg = Material::factory()->create(['code' => 'MAT-KG-2', 'unit_of_measure' => 'kg', 'stock_quantity' => 0]);
        $product = ProductType::factory()->create(['code' => 'PROD-UNIT']);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true]);
        $user = User::factory()->create();

        // StockDocumentService accepts valid alias ('个' for 'pcs') and rejects mismatched ('m' for 'kg')
        $docs = app(StockDocumentService::class);
        $aliasDoc = $docs->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $pcsMaterial->id, 'quantity' => 2, 'unit_of_measure' => 'ea']],
        ]);
        $this->assertTrue($aliasDoc->isDraft());

        try {
            $docs->createDraft([
                'type' => StockDocument::TYPE_MATERIAL_ISSUE,
                'warehouse_id' => $warehouse->id,
                'lines' => [['material_id' => $kgMaterial->id, 'quantity' => 2, 'unit_of_measure' => 'm']],
            ]);
            $this->fail('Expected mismatched UoM in stock document line to fail.');
        } catch (ValidationException) {
            // expected
        }

        // BomService rejects mismatched unit when supplied
        try {
            app(BomService::class)->addItem($template, ['material_id' => $kgMaterial->id, 'quantity_per_unit' => 1, 'unit_of_measure' => 'm']);
            $this->fail('Expected mismatched UoM in BomService to fail.');
        } catch (ValidationException) {
            // expected
        }

        // BomImportService rejects mismatched UoM, <=0 qty, and duplicates
        $bomReport = app(BomImportService::class)->import([
            ['product_type_code' => 'PROD-UNIT', 'components' => [['material_code' => 'MAT-KG', 'quantity_per_unit' => 1, 'unit_of_measure' => 'm']]],
            ['product_type_code' => 'PROD-UNIT', 'components' => [['material_code' => 'MAT-KG', 'quantity_per_unit' => 0]]],
            ['product_type_code' => 'PROD-UNIT', 'components' => [['material_code' => 'MAT-KG', 'quantity_per_unit' => 1], ['material_code' => 'MAT-KG', 'quantity_per_unit' => 2]]],
        ]);
        $this->assertCount(3, $bomReport['errors']);

        // MaterialReclassificationService rejects cross-UoM class reclassification and succeeds on matching UoM
        $reclass = app(MaterialReclassificationService::class);
        $reclass->reclassifyClass($kgMaterial, $otherKg, 5, $user);
        $this->assertEqualsWithDelta(5.0, (float) $otherKg->fresh()->stock_quantity, 0.0001);

        try {
            $reclass->reclassifyClass($kgMaterial, $pcsMaterial, 5, $user);
            $this->fail('Expected cross-UoM reclassification to fail.');
        } catch (\DomainException) {
            // expected
        }

        // StockImportService rejects negative quantities including 4th decimal
        $stockImport = app(StockImportService::class)->import([
            ['warehouse_code' => $warehouse->code, 'material_code' => 'MAT-KG', 'quantity' => -0.0001, 'unit_of_measure' => 'kg'],
        ]);
        $this->assertCount(1, $stockImport['errors']);
    }

    public function test_consumption_mode_mutual_exclusion_and_backflush_booked_at_source(): void
    {
        $warehouse = Warehouse::factory()->rawMaterial()->isDefault()->create();
        $user = User::factory()->create();
        $material = Material::factory()->create(['stock_quantity' => 50, 'unit_of_measure' => 'kg']);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'quantity' => 50]);
        $product = ProductType::factory()->create();
        $snapshot = ['bom' => [['material_id' => $material->id, 'quantity_per_unit' => 2, 'scrap_percentage' => 0, 'consumed_at' => 'start']]];

        // Order A enters backflush mode -> allocation rejected, completion issue marks SOURCE_PALLET booked_at_source
        $woBackflush = WorkOrder::factory()->create([
            'line_id' => Line::factory(),
            'product_type_id' => $product->id,
            'planned_qty' => 10,
            'produced_qty' => 5,
            'process_snapshot' => $snapshot,
        ]);
        $batchBackflush = Batch::factory()->create(['work_order_id' => $woBackflush->id, 'target_qty' => 10]);
        $pallet = Pallet::create(['work_order_id' => $woBackflush->id, 'batch_id' => $batchBackflush->id, 'status' => PalletStatus::Open->value, 'qty' => 5]);

        $movements = app(PalletBackflushService::class)->backflush($pallet, 5, $user);
        $this->assertCount(1, $movements);
        $this->assertSame('backflush', $woBackflush->fresh()->consumption_mode);
        $this->assertEqualsWithDelta(40.0, (float) $material->fresh()->stock_quantity, 0.0001);
        $this->assertEqualsWithDelta(40.0, (float) WarehouseStock::where('warehouse_id', $warehouse->id)->where('material_id', $material->id)->value('quantity'), 0.0001);

        try {
            app(MaterialAllocationService::class)->allocateForBatch($batchBackflush, $user);
            $this->fail('Expected allocation after backflush to fail.');
        } catch (ValidationException) {
            // expected
        }

        // WorkOrderStockDocumentService completion release marks SOURCE_PALLET lines booked_at_source = true
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true]);
        $template->bomItems()->create(['material_id' => $material->id, 'quantity_per_unit' => 2, 'scrap_percentage' => 0]);
        $woBackflush->bomTemplates()->attach($template->id);
        $issueDoc = app(WorkOrderStockDocumentService::class)->generateMaterialIssue($woBackflush->fresh());
        $this->assertTrue((bool) $issueDoc->lines->sole()->booked_at_source);
        app(StockDocumentService::class)->post($issueDoc);
        $this->assertEqualsWithDelta(40.0, (float) $material->fresh()->stock_quantity, 0.0001);

        // Backflush respects blocksNegativeStock()
        DB::table('system_settings')->updateOrInsert(['key' => 'block_negative_stock'], ['value' => json_encode(true)]);
        $palletOver = Pallet::create(['work_order_id' => $woBackflush->id, 'batch_id' => $batchBackflush->id, 'status' => PalletStatus::Open->value, 'qty' => 100]);
        try {
            app(PalletBackflushService::class)->backflush($palletOver, 100, $user);
            $this->fail('Expected backflush over stock to fail when block_negative_stock=true.');
        } catch (InsufficientStockException) {
            // expected
        }

        // Order B enters allocation mode -> backflush rejected
        $woAlloc = WorkOrder::factory()->create([
            'line_id' => Line::factory(),
            'product_type_id' => $product->id,
            'planned_qty' => 2,
            'process_snapshot' => $snapshot,
        ]);
        $batchAlloc = Batch::factory()->create(['work_order_id' => $woAlloc->id, 'target_qty' => 2]);
        app(MaterialAllocationService::class)->allocateForBatch($batchAlloc, $user);
        $this->assertSame('allocation', $woAlloc->fresh()->consumption_mode);
        $palletConflict = Pallet::create(['work_order_id' => $woAlloc->id, 'batch_id' => $batchAlloc->id, 'status' => PalletStatus::Open->value, 'qty' => 1]);
        $this->expectException(ValidationException::class);
        app(PalletBackflushService::class)->backflush($palletConflict, 1, $user);
    }

    public function test_reconcile_inventory_command_detects_and_fixes_drift_with_tenant_filter(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $whA = Warehouse::factory()->rawMaterial()->isDefault()->create(['tenant_id' => $tenantA->id]);

        $matA = Material::factory()->create([
            'tenant_id' => $tenantA->id,
            'code' => 'REC-A',
            'stock_quantity' => 50,
            'reserved_quantity' => 12,
        ]);
        WarehouseStock::factory()->create([
            'tenant_id' => $tenantA->id,
            'warehouse_id' => $whA->id,
            'material_id' => $matA->id,
            'quantity' => 30,
        ]);
        // Corrupt global vs warehouse + ledger + reserved on tenant A
        $matCleanB = Material::factory()->create([
            'tenant_id' => $tenantB->id,
            'code' => 'REC-B',
            'stock_quantity' => 0,
            'reserved_quantity' => 0,
        ]);

        // Tenant B is clean -> exit 0
        $this->artisan('mes:reconcile-inventory', ['--tenant' => $tenantB->id])->assertExitCode(0);

        // Tenant A has drift -> exit 1 without --fix
        $this->artisan('mes:reconcile-inventory', ['--tenant' => $tenantA->id])->assertExitCode(1);

        // Tenant A with --fix repairs warehouse->global, ledger balancing row, and reserved_quantity
        $this->artisan('mes:reconcile-inventory', ['--tenant' => $tenantA->id, '--fix' => true])->assertExitCode(0);

        $this->assertEqualsWithDelta(30.0, (float) DB::table('materials')->where('id', $matA->id)->value('stock_quantity'), 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) DB::table('materials')->where('id', $matA->id)->value('reserved_quantity'), 0.0001);
        $this->assertEqualsWithDelta(30.0, (float) StockMovement::where('material_id', $matA->id)->where('affects_global', true)->sum('quantity'), 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) DB::table('materials')->where('id', $matCleanB->id)->value('stock_quantity'), 0.0001);
    }

    public function test_erp_lot_relocation_reconciles_both_stores_preserves_metadata_and_revives_consumed_stock(): void
    {
        $material = Material::factory()->create(['stock_quantity' => 0, 'unit_of_measure' => 'kg']);
        $old = Warehouse::factory()->rawMaterial()->create();
        $new = Warehouse::factory()->rawMaterial()->create();
        $service = app(MaterialLotImportService::class);
        $base = ['material_code' => $material->code, 'lot_number' => 'RELOCATE', 'quantity_available' => '1.2345'];
        $initial = $service->import([
            [...$base, 'warehouse_code' => $old->code, 'supplier_lot_no' => 'ORIGINAL', 'supplier_reference' => 'PO-001',
                'expiry_date' => today()->toDateString(), 'manufacturing_date' => today()->subDays(3)->toDateString()],
            [...$base, 'warehouse_code' => $old->code, 'lot_number' => 'STAYS', 'quantity_available' => '2.5678'],
        ]);
        $this->assertSame([], $initial['errors']);
        $lot = MaterialLot::where('lot_number', 'RELOCATE')->sole();
        $lot->update(['status' => MaterialLot::STATUS_CONSUMED, 'quantity_available' => 0]);
        $this->assertSame(1, $service->import([['warehouse_code' => $new->code] + $base])['updated']);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lot->refresh()->status);
        $this->assertSame($new->id, $lot->warehouse_id);
        $this->assertSame('ORIGINAL', $lot->supplier_lot_no);
        $this->assertSame('PO-001', $lot->supplier_reference);
        $this->assertTrue($lot->expiry_date->isToday());
        $this->assertSame(today()->subDays(3)->toDateString(), $lot->manufacturing_date->toDateString());
        $balance = fn ($warehouse, $id = null) => (float) DB::table('warehouse_stocks')->where('warehouse_id', $warehouse->id)
            ->where('material_id', $material->id)->where('material_lot_id', $id)->value('quantity');
        $this->assertSame(0.0, $balance($old, $lot->id));
        $this->assertSame(2.5678, $balance($old));
        $this->assertSame(1.2345, $balance($new));
        $this->assertSame(1.2345, $balance($new, $lot->id));
        $this->assertSame(1, $service->import([[...$base, 'quantity_available' => 3.4567, 'supplier_reference' => null]])['updated']);
        $this->assertNull($lot->refresh()->supplier_reference);
        $this->assertSame($new->id, $lot->warehouse_id);
        $this->assertSame(3.4567, $balance($new));
        $this->assertSame(6.0245, (float) $material->refresh()->getRawOriginal('stock_quantity'));
        $this->assertSame(6.0245, round((float) StockMovement::where('material_id', $material->id)->where('affects_global', true)->sum('quantity'), 4));
        $this->assertSame(1, $service->import([$base], 'skip_existing')['skipped']);
        $this->assertSame(3.4567, $balance($new));
    }

    public function test_erp_stock_cannot_resolve_foreign_or_deleted_warehouse_by_either_code(): void
    {
        $tenant = Tenant::factory()->create();
        $foreign = Warehouse::factory()->rawMaterial()->create(['tenant_id' => Tenant::factory()->create()->id, 'erp_code' => 'FOREIGN-ERP']);
        $deleted = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $tenant->id, 'erp_code' => 'DELETED-ERP']);
        $deleted->delete();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_quantity' => 0]);
        $codes = [$foreign->code, $foreign->erp_code, $deleted->code, $deleted->erp_code];
        $report = app(TenantContext::class)->within($tenant->id, fn () => app(StockImportService::class)->import(
            array_map(fn ($code) => ['material_code' => $material->code, 'quantity' => 2, 'warehouse_code' => $code], $codes)
        ));
        $this->assertCount(4, $report['errors']);
        $this->assertSame(['warehouse_code'], array_unique(array_column($report['errors'], 'field')));
        $this->assertDatabaseMissing('warehouse_stocks', ['material_id' => $material->id]);
    }

    public function test_consumed_lot_returns_to_expired_on_the_day_after_issue(): void
    {
        $warehouse = Warehouse::factory()->rawMaterial()->create();
        $material = Material::factory()->create(['stock_quantity' => 0, 'unit_of_measure' => 'kg']);
        $service = app(MaterialLotImportService::class);
        $this->assertSame(1, $service->import([['material_code' => $material->code, 'warehouse_code' => $warehouse->code,
            'lot_number' => 'LAST-DAY', 'quantity_available' => 1, 'expiry_date' => today()->toDateString()]])['imported']);
        $lot = MaterialLot::where('lot_number', 'LAST-DAY')->sole();
        $docs = app(StockDocumentService::class);
        $issue = $docs->post($docs->createDraft(['type' => StockDocument::TYPE_MATERIAL_ISSUE, 'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'material_lot_id' => $lot->id, 'quantity' => 1, 'unit_of_measure' => 'kg']]]));
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->refresh()->status);
        $this->travelTo(today()->addDay());
        $docs->cancel($issue);
        $this->assertSame(MaterialLot::STATUS_EXPIRED, $lot->refresh()->status);
        $this->assertEquals(1, $lot->quantity_available);
        $this->assertEquals(1, $material->refresh()->stock_quantity);
        $this->assertFalse($lot->isAvailable());
    }
}
