<?php

namespace Tests\Feature\Production;

use App\Enums\PalletStatus;
use App\Events\CollectionChanged;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionBadPartCase;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\TemplateStep;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\SalesDispatchService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Packaging\UnitPackingService;
use App\Services\Traceability\SerialTraceService;
use App\Support\InspectionPermissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class ExecutionQualityPalletGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_refresh_progress_locks_order_and_never_overwrites_held_or_terminal_statuses(): void
    {
        $production = app(UnitProductionService::class);
        $product = ProductType::factory()->create();

        foreach ([...WorkOrder::HELD_STATUSES, ...WorkOrder::TERMINAL_STATUSES] as $status) {
            $order = WorkOrder::factory()->create([
                'product_type_id' => $product->id,
                'planned_qty' => 2,
                'produced_qty' => 0,
                'status' => $status,
            ]);
            $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 2]);

            $production->refreshProgress($order, $batch);

            $this->assertSame($status, $order->fresh()->status, "Status {$status} must not be overwritten.");
            $this->assertSame('0.00', (string) $order->fresh()->produced_qty);
        }

        foreach ([WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS] as $status) {
            $revision = ProductRevision::factory()->create(['product_type_id' => $product->id]);
            $order = WorkOrder::factory()->create([
                'product_type_id' => $product->id,
                'planned_qty' => 1,
                'produced_qty' => 0,
                'status' => $status,
            ]);
            $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
            $unit = SerialUnit::factory()->for($order)->for($batch)->create(['status' => SerialUnit::STATUS_IN_PRODUCTION]);
            $releaseId = DB::table('execution_releases')->insertGetId([
                'work_order_id' => $order->id,
                'product_revision_id' => $revision->id,
                'version' => 1,
                'plan' => Execution::json(['revision' => 'A', 'steps' => [], 'bom' => [], 'fqc' => []]),
                'created_at' => now(),
            ]);
            $order->forceFill(['execution_release_id' => $releaseId])->saveQuietly();
            DB::table('execution_cards')->insert([
                'work_order_id' => $order->id,
                'release_id' => $releaseId,
                'batch_id' => $batch->id,
                'serial_unit_id' => $unit->id,
                'ordinal' => 1,
                'completed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $production->refreshProgress($order, $batch);

            $this->assertSame(WorkOrder::STATUS_DONE, $order->fresh()->status);
            $this->assertSame('1.00', (string) $order->fresh()->produced_qty);
        }
    }

    public function test_open_rework_and_capture_block_held_and_terminal_work_orders_and_db_forbids_duplicate_open_rework(): void
    {
        $fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($fixture);
        $fixture['users']['tester']->givePermissionTo(Execution::OPERATE);
        DB::table('execution_qualifications')->insert([
            'user_id' => $fixture['users']['tester']->id,
            'workstation_id' => $fixture['stations'][1]->id,
            'assigned_by' => $fixture['users']['supervisor']->id,
            'approved_by' => $fixture['users']['engineer']->id,
            'valid_until' => today()->addMonth(),
        ]);

        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['test', 'device_test', []], ['finish', 'finish_step', []]]],
        ]);
        ProcessInspectionFixture::publish($fixture, $design);
        [$order, $lot] = $this->createOrderWithSignedTransfer($fixture, 'GATE-REWORK-01');
        $station0 = $fixture['stations'][0]->id;
        $station1 = $fixture['stations'][1]->id;

        $production = app(UnitProductionService::class);
        $quality = app(UnitQualityService::class);
        $unit = $production->launch($order, '', $fixture['users']['operator'], $station0, 'GATE-SN-1', (string) Str::uuid());
        app(\App\Services\Execution\UnitLabelService::class)->confirm($unit, $station0, 'GATE-SN-1', $fixture['users']['operator']);
        app(SerialTraceService::class)->bindComponent($unit, $lot->lot_number, $fixture['users']['operator'], [
            'workstation_id' => $station0,
            'step_number' => 1,
            'quantity' => 1,
        ]);
        $production->finish($unit, 1, $station0, [], $fixture['users']['operator']);

        $entry = $unit->history()->create([
            'operator_id' => $fixture['users']['tester']->id,
            'workstation_id' => $station1,
            'result' => 'pass',
            'processed_at' => now(),
            'parameters' => ['event' => 'test', 'run_id' => 'RUN-BLOCKED', 'ended_at' => now()->toIso8601String()],
        ]);

        foreach ([WorkOrder::STATUS_CHANGE_HOLD, WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_BLOCKED, WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_DONE] as $blockedStatus) {
            DB::table('work_orders')->where('id', $order->id)->update(['status' => $blockedStatus]);
            try {
                $quality->openRework($unit->fresh(), 1, 2, 'Should fail when order blocked', $fixture['users']['quality']);
                $this->fail("openRework succeeded under status {$blockedStatus}");
            } catch (ValidationException) {
            }

            try {
                $quality->capture($unit->fresh(), $entry, $fixture['users']['tester']);
                $this->fail("capture succeeded under status {$blockedStatus}");
            } catch (ValidationException) {
            }
        }

        DB::table('work_orders')->where('id', $order->id)->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $quality->openRework($unit->fresh(), 1, 2, 'Legitimate rework', $fixture['users']['quality']);
        $card = Execution::card($unit);

        $this->expectException(QueryException::class);
        DB::table('execution_reworks')->insert([
            'card_id' => $card->id,
            'target_step' => 1,
            'test_step' => 2,
            'reason' => 'Duplicate open rework',
            'status' => 'open',
            'opened_by' => $fixture['users']['quality']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_concession_defaults_fail_closed_and_batch_hold_release_verifies_all_active_cards(): void
    {
        $fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($fixture);
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['test', 'device_test', []], ['finish', 'finish_step', []]]],
        ]);
        ProcessInspectionFixture::publish($fixture, $design);
        [$order] = $this->createOrderWithSignedTransfer($fixture, 'BATCH-HOLD-01', 2);

        $station0 = $fixture['stations'][0]->id;
        $production = app(UnitProductionService::class);
        $quality = app(UnitQualityService::class);
        $u1 = $production->launch($order, '', $fixture['users']['operator'], $station0, 'BATCH-SN-1', (string) Str::uuid());
        app(\App\Services\Execution\UnitLabelService::class)->confirm($u1, $station0, 'BATCH-SN-1', $fixture['users']['operator']);
        $u2 = $production->launch($order, '', $fixture['users']['operator'], $station0, 'BATCH-SN-2', (string) Str::uuid());
        app(\App\Services\Execution\UnitLabelService::class)->confirm($u2, $station0, 'BATCH-SN-2', $fixture['users']['operator']);

        // Batch-scope IPQC failure on step 1 creates a batch hold (card_id = null).
        $quality->ipqc($u1, 1, false, true, 'Batch IPQC check failed', $fixture['users']['quality'], $station0);
        $hold = DB::table('execution_holds')->where('batch_id', $u1->batch_id)->whereNull('card_id')->sole();

        // Fail-closed concession: step has no allow_concession = true configured.
        $fixture['users']['supervisor']->givePermissionTo(Execution::QUALITY);
        $this->asActor($fixture['users']['supervisor'])
            ->postJson('/api/mes/v1/quality/holds/clear/signature', [
                'unit_id' => $u1->id,
                'hold_id' => $hold->id,
                'reason' => 'Try default concession',
                'disposition' => 'concession',
                'concession_ref' => 'CONC-DEFAULT-OFF',
            ])
            ->assertUnprocessable();

        // Open a rework on u2 (making u2 have an open rework AND advancing its cycle).
        $quality->openRework($u2->fresh(), 1, 2, 'Rework second unit in batch', $fixture['users']['quality']);

        // Releasing the batch hold on u1 must fail because u2 has an open rework / mismatched cycle.
        $this->asActor($fixture['users']['quality'])
            ->postJson('/api/mes/v1/quality/holds/clear/signature', [
                'unit_id' => $u1->id,
                'hold_id' => $hold->id,
                'reason' => 'Attempt release despite open rework',
            ])
            ->assertUnprocessable();

        // Even after closing the rework on u2, u2's step 1 cycle (2) mismatches hold cycle (1) / u1 cycle (1).
        DB::table('execution_reworks')->where('card_id', Execution::card($u2)->id)->update([
            'status' => 'closed',
            'closed_at' => now(),
        ]);

        $this->asActor($fixture['users']['quality'])
            ->postJson('/api/mes/v1/quality/holds/clear/signature', [
                'unit_id' => $u1->id,
                'hold_id' => $hold->id,
                'reason' => 'Attempt release with cycle mismatch',
            ])
            ->assertUnprocessable();
    }

    public function test_open_bad_part_case_blocks_fqc_packing_storage_document_validation_and_dispatch(): void
    {
        $fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($fixture);
        $fixture['users']['fqc']->givePermissionTo(Execution::FINAL);
        $fixture['users']['receiving']->givePermissionTo(InspectionPermissions::RECEIVE);
        $fixture['users']['shipping']->givePermissionTo(Execution::SHIP);
        DB::table('execution_qualifications')->insert([
            'user_id' => $fixture['users']['fqc']->id,
            'workstation_id' => $fixture['stations'][0]->id,
            'assigned_by' => $fixture['users']['supervisor']->id,
            'approved_by' => $fixture['users']['engineer']->id,
            'valid_until' => today()->addMonth(),
        ]);

        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []], ['finish1', 'finish_step', []]]],
            ['station' => 1, 'actions' => [['pack', 'pack_to_stock', []]]],
        ]);
        $design['fqc'] = ['Appearance check'];
        ProcessInspectionFixture::publish($fixture, $design);
        [$order, $lot] = $this->createOrderWithSignedTransfer($fixture, 'BAD-GATE-01');
        $station0 = $fixture['stations'][0]->id;

        $production = app(UnitProductionService::class);
        $unit = $production->launch($order, '', $fixture['users']['operator'], $station0, 'BAD-SN-1', (string) Str::uuid());
        app(\App\Services\Execution\UnitLabelService::class)->confirm($unit, $station0, 'BAD-SN-1', $fixture['users']['operator']);
        app(SerialTraceService::class)->bindComponent($unit, $lot->lot_number, $fixture['users']['operator'], [
            'workstation_id' => $station0,
            'step_number' => 1,
            'quantity' => 1,
        ]);
        $production->finish($unit, 1, $station0, [], $fixture['users']['operator']);
        $card = Execution::card($unit);

        // Create an open bad-part case for this unit.
        $case = ExecutionBadPartCase::create([
            'tenant_id' => $unit->tenant_id,
            'case_no' => 'BAD-GATE-CASE-1',
            'work_order_id' => $order->id,
            'card_id' => $card->id,
            'serial_unit_id' => $unit->id,
            'step_no' => 1,
            'cycle' => 1,
            'quantity' => 1,
            'defect_reason' => 'Pending closure',
            'status' => ExecutionBadPartCase::REGISTERED,
            'reported_by' => $fixture['users']['operator']->id,
            'reported_at' => now(),
        ]);

        try {
            BadPartWorkflowService::assertNoOpenCases($unit);
            $this->fail('Expected open bad-part case to fail.');
        } catch (ValidationException) {
        }

        // FQC signFinal must reject open bad-part case.
        $this->asActor($fixture['users']['fqc'])
            ->withCredentials()
            ->withCookie(config('session.cookie'), Str::random(40));
        $challenge = $this->postJson('/api/mes/v1/quality/fqc/signature', [
            'serial' => $unit->serial_no,
            'station_id' => $station0,
            'checks' => ['Appearance check'],
        ])
            ->assertOk()
            ->json('data.challenge');
        $fqcResponse = $this->postJson('/api/mes/v1/quality/fqc', [
            'serial' => $unit->serial_no,
            'station_id' => $station0,
            'checks' => ['Appearance check'],
            'quality_challenge' => $challenge,
            'quality_method' => 'password',
            'quality_credential' => ProcessInspectionFixture::PASSWORD,
        ]);
        $this->assertSame(422, $fqcResponse->status(), $fqcResponse->getContent());
        $this->asActor($fixture['users']['fqc']);

        // Simulate FQC & packing/storage bypass to verify FinishedGoodsService & SalesDispatchService gates independently.
        DB::table('execution_cards')->where('id', $card->id)->update(['fqc_at' => now(), 'fqc_by' => $fixture['users']['fqc']->id, 'fqc_results' => '[]', 'completed_at' => now()]);
        $fg = app(FinishedGoodsService::class);

        try {
            $fg->assertPackable($unit->fresh());
            $this->fail('assertPackable allowed unit with open bad-part case');
        } catch (ValidationException) {
        }

        $warehouse = Warehouse::where('code', 'CDU-FG')->sole();
        $bin = ReceivingLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'FG-GATE', 'name' => 'FG Gate', 'is_active' => true]);
        $pallet = Pallet::create(['work_order_id' => $order->id, 'batch_id' => $unit->batch_id, 'status' => PalletStatus::Closed->value, 'quality_status' => Pallet::QUALITY_PASS, 'qty' => 1]);
        $unit->update(['pallet_id' => $pallet->id, 'packed_at' => now(), 'status' => SerialUnit::STATUS_COMPLETED]);

        try {
            $fg->store($unit->fresh(), $bin->code, $fixture['users']['receiving']);
            $this->fail('FinishedGoodsService::store allowed unit with open bad-part case');
        } catch (ValidationException) {
        }

        $doc = StockDocument::create([
            'document_no' => 'PR-GATE-001',
            'type' => StockDocument::TYPE_PRODUCT_RECEIPT,
            'status' => StockDocument::STATUS_POSTED,
            'warehouse_id' => $warehouse->id,
            'work_order_id' => $order->id,
            'created_by_id' => $fixture['users']['receiving']->id,
            'posted_by_id' => $fixture['users']['receiving']->id,
            'posted_at' => now(),
            'tenant_id' => $order->tenant_id,
        ]);
        StockDocumentLine::create([
            'stock_document_id' => $doc->id,
            'product_type_id' => $order->product_type_id,
            'quantity' => 1,
            'unit_of_measure' => '台',
            'sort_order' => 0,
        ]);
        DB::table('execution_stock_units')->insert(['card_id' => $card->id, 'stock_document_id' => $doc->id, 'location_id' => $bin->id]);

        try {
            $fg->validateDocument($doc->fresh('lines'));
            $this->fail('FinishedGoodsService::validateDocument allowed unit with open bad-part case');
        } catch (ValidationException) {
        }

        DB::table('execution_sales_lines')->insert([
            'tenant_key' => $unit->tenant_id ?? 0,
            'order_no' => 'GATE-SO',
            'line_no' => '10',
            'customer_code' => 'CUST-1',
            'product_type_id' => $order->product_type_id,
            'revision' => 'A',
            'quantity' => 1,
            'active' => true,
            'snapshot_at' => now(),
        ]);

        try {
            app(SalesDispatchService::class)->create('SHIP-GATE-1', 'GATE-SO', [['line' => '10', 'serial' => $unit->serial_no]], $fixture['users']['shipping']);
            $this->fail('SalesDispatchService::create allowed unit with open bad-part case');
        } catch (ValidationException) {
        }

        // Closing the bad-part case clears the gate.
        $case->update(['status' => ExecutionBadPartCase::CLOSED, 'closed_at' => now()]);
        BadPartWorkflowService::assertNoOpenCases($unit->fresh());
        $fg->validateDocument($doc->fresh('lines'));
    }

    public function test_pallet_status_transitions_ship_gate_and_controller_validation(): void
    {
        $this->assertTrue(PalletStatus::Open->canTransitionTo(PalletStatus::Open));
        $this->assertTrue(PalletStatus::Open->canTransitionTo(PalletStatus::Closed));
        $this->assertFalse(PalletStatus::Open->canTransitionTo(PalletStatus::Shipped));
        $this->assertTrue(PalletStatus::Closed->canTransitionTo(PalletStatus::Open));
        $this->assertTrue(PalletStatus::Closed->canTransitionTo(PalletStatus::Closed));
        $this->assertTrue(PalletStatus::Closed->canTransitionTo(PalletStatus::Shipped));
        $this->assertFalse(PalletStatus::Shipped->canTransitionTo(PalletStatus::Open));
        $this->assertFalse(PalletStatus::Shipped->canTransitionTo(PalletStatus::Closed));
        $this->assertTrue(PalletStatus::Shipped->canTransitionTo(PalletStatus::Shipped));

        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $wo = WorkOrder::factory()->create();

        // Brand-new pallet cannot be created directly as shipped (model, FormRequest, API).
        try {
            Pallet::create(['work_order_id' => $wo->id, 'status' => PalletStatus::Shipped->value, 'quality_status' => Pallet::QUALITY_PASS]);
            $this->fail('Creating a new pallet directly with status=shipped must fail.');
        } catch (\DomainException) {
        }

        try {
            Pallet::create(['work_order_id' => $wo->id, 'status' => PalletStatus::Shipped->value, 'quality_status' => Pallet::QUALITY_PENDING]);
            $this->fail('Creating a new pallet directly with status=shipped & pending quality must fail.');
        } catch (\DomainException) {
        }

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/pallets', ['work_order_id' => $wo->id, 'status' => PalletStatus::Shipped->value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $pallet = Pallet::create(['work_order_id' => $wo->id, 'status' => PalletStatus::Open->value, 'quality_status' => Pallet::QUALITY_PASS]);

        // Open -> Shipped forbidden on model and API.
        try {
            $pallet->update(['status' => PalletStatus::Shipped->value]);
            $this->fail('Open -> Shipped must fail.');
        } catch (\DomainException) {
        }

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/pallets/{$pallet->id}", ['work_order_id' => $wo->id, 'status' => PalletStatus::Shipped->value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        // Open -> Closed allowed, and Closed -> Closed idempotent.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/pallets/{$pallet->id}", ['work_order_id' => $wo->id, 'status' => PalletStatus::Closed->value])
            ->assertOk();
        $pallet->refresh();
        $pallet->update(['status' => PalletStatus::Closed->value, 'location' => 'C-1']);

        // Closed -> Open is allowed for non-shipped warehouse reopening, then re-close before shipping.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/pallets/{$pallet->id}", ['work_order_id' => $wo->id, 'status' => PalletStatus::Open->value])
            ->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/pallets/{$pallet->id}", ['work_order_id' => $wo->id, 'status' => PalletStatus::Closed->value])
            ->assertOk();
        $pallet->refresh();

        // Closed -> Shipped forbidden when quality_status !== pass (#106 gate).
        $pendingPallet = Pallet::create(['work_order_id' => $wo->id, 'status' => PalletStatus::Closed->value, 'quality_status' => Pallet::QUALITY_PENDING]);
        try {
            $pendingPallet->update(['status' => PalletStatus::Shipped->value]);
            $this->fail('Closed -> Shipped must fail when quality_status is pending.');
        } catch (\DomainException) {
        }

        // Closed -> Shipped allowed when quality_status === pass and no blocked/scrapped units.
        $pallet->update(['status' => PalletStatus::Shipped->value]);
        $this->assertSame(PalletStatus::Shipped, $pallet->fresh()->status);

        // Shipped -> Shipped idempotent, Shipped -> Closed|Open forbidden.
        $pallet->refresh()->update(['status' => PalletStatus::Shipped->value, 'location' => 'DOCK-1']);
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/pallets/{$pallet->id}", ['work_order_id' => $wo->id, 'status' => PalletStatus::Closed->value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_scan_unit_auto_closes_full_pallet_in_transaction_and_flushes_broadcaster(): void
    {
        Role::findOrCreate('Operator', 'web');
        $operator = User::factory()->create();
        $operator->assignRole('Operator');

        $product = ProductType::factory()->create();
        $wo = WorkOrder::factory()->create(['product_type_id' => $product->id, 'planned_qty' => 2, 'status' => WorkOrder::STATUS_IN_PROGRESS]);
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $wo->id, 'target_qty' => 2]);
        BatchStep::factory()->create([
            'batch_id' => $batch->id,
            'step_number' => 1,
            'kind' => TemplateStep::KIND_PACKING,
            'status' => BatchStep::STATUS_READY,
            'config' => ['unit' => 'pallet', 'pallet_capacity' => 2],
        ]);
        $pallet = Pallet::create(['work_order_id' => $wo->id, 'batch_id' => $batch->id, 'status' => PalletStatus::Open->value, 'qty' => 0]);
        $u1 = SerialUnit::create(['work_order_id' => $wo->id, 'batch_id' => $batch->id, 'psn' => 'AUTO-P1', 'serial_no' => 'AUTO-S1']);
        $u2 = SerialUnit::create(['work_order_id' => $wo->id, 'batch_id' => $batch->id, 'psn' => 'AUTO-P2', 'serial_no' => 'AUTO-S2']);

        Event::fake([CollectionChanged::class]);

        $this->actingAs($operator)->postJson(route('packaging.scan-unit'), ['psn' => 'AUTO-P1', 'pallet_id' => $pallet->id])
            ->assertOk()
            ->assertJsonPath('pallet_closed', null);
        $this->assertSame(PalletStatus::Open, $pallet->fresh()->status);

        $this->actingAs($operator)->postJson(route('packaging.scan-unit'), ['psn' => 'AUTO-P2', 'pallet_id' => $pallet->id])
            ->assertOk()
            ->assertJsonPath('pallet_closed.id', $pallet->id);
        $this->assertSame(PalletStatus::Closed, $pallet->fresh()->status);

        Event::assertDispatched(CollectionChanged::class, fn (CollectionChanged $e) => $e->collection === 'pallets');
    }

    public function test_mark_pallet_shipped_rejects_pallets_with_blocked_or_scrapped_units(): void
    {
        $wo = WorkOrder::factory()->create();
        $packing = app(UnitPackingService::class);

        $blockedPallet = Pallet::create(['work_order_id' => $wo->id, 'status' => PalletStatus::Closed->value, 'quality_status' => Pallet::QUALITY_PASS, 'qty' => 1]);
        $carton = UnitCarton::create(['work_order_id' => $wo->id, 'pallet_id' => $blockedPallet->id, 'status' => UnitCarton::STATUS_CLOSED]);
        SerialUnit::create(['work_order_id' => $wo->id, 'carton_id' => $carton->id, 'serial_no' => 'BLK-1', 'status' => SerialUnit::STATUS_BLOCKED]);

        try {
            $packing->markPalletShipped($blockedPallet);
            $this->fail('markPalletShipped must reject pallets carrying blocked units.');
        } catch (\DomainException) {
        }

        try {
            $blockedPallet->update(['status' => PalletStatus::Shipped->value]);
            $this->fail('Pallet::saving must reject shipping pallets carrying blocked units.');
        } catch (\DomainException) {
        }
        $this->assertSame(PalletStatus::Closed, $blockedPallet->fresh()->status);

        $scrappedPallet = Pallet::create(['work_order_id' => $wo->id, 'status' => PalletStatus::Closed->value, 'quality_status' => Pallet::QUALITY_PASS, 'qty' => 1]);
        SerialUnit::create(['work_order_id' => $wo->id, 'pallet_id' => $scrappedPallet->id, 'serial_no' => 'SCR-1', 'status' => SerialUnit::STATUS_SCRAPPED]);

        try {
            $packing->markPalletShipped($scrappedPallet);
            $this->fail('markPalletShipped must reject pallets carrying scrapped units.');
        } catch (\DomainException) {
        }

        try {
            $scrappedPallet->update(['status' => PalletStatus::Shipped->value]);
            $this->fail('Pallet::saving must reject shipping pallets carrying scrapped units.');
        } catch (\DomainException) {
        }
        $this->assertSame(PalletStatus::Closed, $scrappedPallet->fresh()->status);
    }

    /** Create an execution work order and signed transfer without calling StockDocumentService (isolated from sibling $sourceKey regression). */
    private function createOrderWithSignedTransfer(array $fixture, string $number, int $quantity = 1): array
    {
        $users = $fixture['users'];
        $order = app(WorkOrderPlanService::class)->create(
            ['order_no' => $number, 'line_id' => $fixture['line']->id, 'quantity' => $quantity],
            $fixture['revisions']['A'],
            $users['pmc'],
        )['order'];
        $material = $fixture['material'];
        $material->update(['stock_quantity' => $quantity]);
        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id,
            'warehouse_id' => $fixture['line']->warehouse_id,
            'quantity_received' => $quantity,
            'quantity_available' => $quantity,
            'unit_of_measure' => $material->unit_of_measure,
            'status' => MaterialLot::STATUS_RELEASED,
            'extra_data' => ['revision' => 'A'],
        ]);
        WarehouseStock::factory()->create([
            'warehouse_id' => $lot->warehouse_id,
            'material_id' => $material->id,
            'material_lot_id' => $lot->id,
            'quantity' => $quantity,
            'unit_of_measure' => $material->unit_of_measure,
        ]);
        $order->forceFill(['consumption_mode' => 'execution_handoff'])->save();
        $issueDoc = StockDocument::create([
            'document_no' => 'MI-'.$number,
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'status' => StockDocument::STATUS_POSTED,
            'warehouse_id' => $lot->warehouse_id,
            'work_order_id' => $order->id,
            'created_by_id' => $users['receiving']->id,
            'posted_by_id' => $users['receiving']->id,
            'posted_at' => now(),
            'tenant_id' => $order->tenant_id,
        ]);
        StockDocumentLine::create([
            'stock_document_id' => $issueDoc->id,
            'material_id' => $material->id,
            'material_lot_id' => $lot->id,
            'lot_number' => $lot->lot_number,
            'quantity' => $quantity,
            'unit_of_measure' => $material->unit_of_measure,
            'sort_order' => 0,
        ]);
        DB::table('execution_transfers')->insert([
            'work_order_id' => $order->id,
            'release_id' => $order->execution_release_id,
            'material_lot_id' => $lot->id,
            'stock_document_id' => $issueDoc->id,
            'quantity' => $quantity,
            'received_qty' => $quantity,
            'reference' => 'GATE-XFER-'.$number,
            'issued_by' => $users['receiving']->id,
            'signed_by' => $users['operator']->id,
            'signed_at' => now(),
            'actual_revision' => 'A',
            'created_at' => now(),
        ]);

        return [$order, $lot];
    }

    private function asActor(User $user): self
    {
        unset($this->defaultCookies[config('session.cookie')]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    public function test_pallet_with_fqc_signed_process_inspection_units_and_no_test_bench_passes_quality_and_loads_for_shipping(): void
    {
        $fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($fixture);
        $fixture['users']['fqc']->givePermissionTo(Execution::FINAL);
        $fixture['users']['receiving']->givePermissionTo(InspectionPermissions::RECEIVE);
        $fixture['users']['shipping']->givePermissionTo(Execution::SHIP);
        DB::table('execution_qualifications')->insert([
            'user_id' => $fixture['users']['fqc']->id,
            'workstation_id' => $fixture['stations'][0]->id,
            'assigned_by' => $fixture['users']['supervisor']->id,
            'approved_by' => $fixture['users']['engineer']->id,
            'valid_until' => today()->addMonth(),
        ]);

        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []], ['finish1', 'finish_step', []]]],
            ['station' => 1, 'actions' => [['pack', 'pack_to_stock', []]]],
        ]);
        $design['fqc'] = ['Appearance check'];
        ProcessInspectionFixture::publish($fixture, $design);
        [$order, $lot] = $this->createOrderWithSignedTransfer($fixture, 'PALLET-FQC-01');
        $station0 = $fixture['stations'][0]->id;
        $station1 = $fixture['stations'][1]->id;

        $production = app(UnitProductionService::class);
        $unit = $production->launch($order, '', $fixture['users']['operator'], $station0, 'FQC-PAL-SN-1', (string) Str::uuid());
        app(\App\Services\Execution\UnitLabelService::class)->confirm($unit, $station0, 'FQC-PAL-SN-1', $fixture['users']['operator']);
        app(SerialTraceService::class)->bindComponent($unit, $lot->lot_number, $fixture['users']['operator'], [
            'workstation_id' => $station0,
            'step_number' => 1,
            'quantity' => 1,
        ]);
        $production->finish($unit, 1, $station0, [], $fixture['users']['operator']);

        // Confirm no automatic device_test history with result = 'pass' exists.
        $this->assertFalse($unit->history()->whereNotNull('result')->exists());

        $this->asActor($fixture['users']['fqc'])
            ->withCredentials()
            ->withCookie(config('session.cookie'), Str::random(40));
        $challenge = $this->postJson('/api/mes/v1/quality/fqc/signature', [
            'unit_id' => $unit->id,
            'station_id' => $station0,
            'checks' => ['Appearance check'],
        ])->assertOk()->json('data.challenge');
        $this->postJson('/api/mes/v1/quality/fqc', [
            'unit_id' => $unit->id,
            'station_id' => $station0,
            'checks' => ['Appearance check'],
            'quality_challenge' => $challenge,
            'quality_method' => 'password',
            'quality_credential' => ProcessInspectionFixture::PASSWORD,
        ])->assertOk();

        $pallet = Pallet::create([
            'work_order_id' => $order->id,
            'batch_id' => $unit->batch_id,
            'status' => PalletStatus::Open->value,
            'qty' => 0,
            'tenant_id' => $order->tenant_id,
        ]);
        app(UnitPackingService::class)->packUnit($unit->fresh(), $fixture['users']['operator'], null, $pallet, $station1);
        $pallet->fresh()->update(['status' => PalletStatus::Closed]);
        app(UnitPackingService::class)->palletClosed($pallet->fresh());
        $pallet->refresh();

        $this->assertSame(Pallet::QUALITY_PASS, $pallet->quality_status);

        $warehouse = Warehouse::where('code', 'CDU-FG')->sole();
        $bin = ReceivingLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'FG-FQC-PAL', 'name' => 'FG FQC Pallet', 'is_active' => true]);
        app(FinishedGoodsService::class)->store($unit->fresh(), $bin->code, $fixture['users']['operator'], [], [], [], $station1);

        $salesLine = DB::table('execution_sales_lines')->insertGetId([
            'tenant_key' => $order->tenant_id ?? 0,
            'order_no' => 'SO-FQC-PAL-01',
            'line_no' => '10',
            'customer_code' => 'CUST-1',
            'product_type_id' => $order->product_type_id,
            'revision' => 'A',
            'quantity' => 1,
            'active' => true,
            'snapshot_at' => now(),
        ]);
        $order->update(['execution_sales_line_id' => $salesLine, 'customer_order_no' => 'SO-FQC-PAL-01']);

        $this->asActor($fixture['users']['shipping']);
        $shipmentId = $this->postJson('/api/mes/v1/shipping/shipments', [
            'sales_order' => 'SO-FQC-PAL-01',
            'rows' => [['line' => '10', 'serial' => $unit->serial_no]],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/mes/v1/shipping/shipments/{$shipmentId}/scan", [
            'code' => $pallet->pallet_no,
            'workstation_id' => $station1,
        ])->assertOk()->assertJsonPath('data.scan.result', 'loaded');
    }
}
