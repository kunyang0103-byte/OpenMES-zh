<?php

namespace Tests\Feature\Production;

use App\Models\BatchStep;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\OpeningStockCount;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StationTerminal;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\Worker;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Material\StockMovementService;
use App\Services\Warehouse\OpeningStockService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\InspectionPermissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class LoadtestP0P1FixesTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1';

    private function setupFixture(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($fixture);

        return $fixture;
    }

    private function twoStepDesign(array $fixture, array $sheet): array
    {
        return ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['visual', 'inspection_sheet', $sheet], ['finish', 'finish_step', []]]],
        ]);
    }

    public function test_r01_ng_hold_blocks_ordinary_operator_across_all_4_entries_and_allows_quality_and_factory_admin(): void
    {
        $fixture = $this->setupFixture();
        $sheet = [
            'title' => '过程自检表',
            'sign_policy' => 'none',
            'items' => [
                ['id' => 'pressure', 'label' => '保压值', 'type' => 'numeric', 'unit' => 'bar', 'min' => 10, 'max' => 20, 'precision' => 2, 'required' => true, 'photo_policy' => 'none'],
            ],
        ];
        $design = $this->twoStepDesign($fixture, $sheet);
        ProcessInspectionFixture::publish($fixture, $design);
        [$order, $lot] = ProcessInspectionFixture::order($fixture, 'R01-NG-HOLD', 2);
        [$first, $station] = $fixture['stations'];
        $operator = $fixture['users']['operator'];
        $quality = $fixture['users']['quality'];

        // Factory admin WITHOUT explicit execution.quality synced (verifies Admin explicit bypass).
        $admin = User::factory()->admin()->create([
            'tenant_id' => $operator->tenant_id,
            'account_type' => 'user',
            'force_password_change' => false,
        ]);
        $admin->lines()->syncWithoutDetaching([$fixture['line']->id]);

        // Launch unit 1, finish step 1, record NG on step 2 as ordinary operator.
        $serial1 = 'R01-SN-01';
        $this->actingAs($operator, 'web');
        $unit1Id = $this->postJson(self::API."/orders/{$order->id}/units/launch", [
            'station_id' => $first->id, 'sn' => $serial1, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/{$unit1Id}/label-confirm", ['station_id' => $first->id, 'scan' => $serial1])->assertOk();
        $this->postJson(self::API.'/orders/execution/bind', ['unit_id' => $unit1Id, 'station_id' => $first->id, 'step' => 1, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', ['unit_id' => $unit1Id, 'station_id' => $first->id, 'step' => 1, 'checks' => []])->assertOk();

        $focus1 = ['station_id' => $station->id, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id];
        $this->postJson(self::API."/orders/units/{$unit1Id}/inspection/record", [
            ...$focus1, 'action_id' => 'visual', 'items' => [['item_id' => 'pressure', 'value' => '99.90']],
        ])->assertOk();

        // Recording NG never auto-holds.
        $this->assertSame(0, DB::table('execution_holds')->where('kind', ProcessInspectionService::HOLD_KIND)->count());

        // Entry 1: BFF ng-hold -> ordinary operator gets 403.
        $this->postJson(self::API."/orders/units/{$unit1Id}/inspection/ng-hold", [...$focus1, 'reason' => '越权测试'])
            ->assertForbidden();

        // Entry 4: Web operator process-inspection -> ordinary operator gets 403.
        $this->postJson("/operator/execution/process-inspection/{$unit1Id}", [...$focus1, 'kind' => 'inspection_ng_hold'])
            ->assertForbidden();

        // Entries 2 & 3: Fixed terminal inline ng-hold + action(inspection_ng_hold) -> ordinary operator gets 403.
        $badges = app(StationBadgeAccess::class);
        $operator->update(['worker_id' => Worker::factory()->create(['tenant_id' => $operator->tenant_id])->id]);
        $quality->update(['worker_id' => Worker::factory()->create(['tenant_id' => $operator->tenant_id])->id]);
        $quality->givePermissionTo(Execution::OPERATE);
        $badges->assign($admin, $operator->id, '70010001');
        $badges->assign($admin, $quality->id, '70010002');
        $cookie = $badges->bind($admin, $station->id, null, label: 'R01-TERM');
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        $enterOp = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/badge', ['code' => '70010001', 'intent' => 'enter', 'revision' => 0])->assertOk();
        $opHeaders = ['X-Station-Session' => $enterOp->json('worker.session_id')];
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/scan', ['code' => $serial1, 'operation' => (string) Str::uuid()], $opHeaders)->assertOk();
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->getJson('/station-terminal/work?unit='.$unit1Id, $opHeaders)
            ->assertOk()
            ->assertJsonPath('job.next.can_ng_hold', false);

        $termFocus = ['unit_id' => $unit1Id, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id];
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/inline/inspection/ng-hold', $termFocus, $opHeaders)
            ->assertForbidden();
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/action', [
                'kind' => 'inspection_ng_hold', 'unit' => $unit1Id, 'step' => 2, 'cycle' => 1,
                'release' => $order->execution_release_id, 'operation' => (string) Str::uuid(),
            ], $opHeaders)
            ->assertForbidden();
        $this->assertSame(0, DB::table('execution_holds')->where('kind', ProcessInspectionService::HOLD_KIND)->count());

        // Quality inspector badges in on terminal -> can_ng_hold = true on self-check NG, and inline ng-hold returns 200!
        $enterQa = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/badge', ['code' => '70010002', 'intent' => 'enter', 'revision' => 1])->assertOk();
        $qaHeaders = ['X-Station-Session' => $enterQa->json('worker.session_id')];
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/scan', ['code' => $serial1, 'operation' => (string) Str::uuid()], $qaHeaders)
            ->assertOk()
            ->assertJsonPath('status', 'signer')
            ->assertJsonPath('job.next.can_ng_hold', true);
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/inline/inspection/ng-hold', $termFocus + ['reason' => '质量复判冻结'], $qaHeaders)
            ->assertOk();
        $this->assertDatabaseHas('execution_holds', [
            'kind' => ProcessInspectionService::HOLD_KIND,
            'raised_by' => $quality->id,
            'cleared_at' => null,
        ]);

        // Factory Admin (without explicit execution.quality permission) can also trigger BFF ng-hold on unit 2!
        $this->withCredentials = false;
        unset($this->defaultCookies[StationBadgeAccess::COOKIE]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($operator, 'web');
        $serial2 = 'R01-SN-02';
        $unit2Id = $this->postJson(self::API."/orders/{$order->id}/units/launch", [
            'station_id' => $first->id, 'sn' => $serial2, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/{$unit2Id}/label-confirm", ['station_id' => $first->id, 'scan' => $serial2])->assertOk();
        $this->postJson(self::API.'/orders/execution/bind', ['unit_id' => $unit2Id, 'station_id' => $first->id, 'step' => 1, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', ['unit_id' => $unit2Id, 'station_id' => $first->id, 'step' => 1, 'checks' => []])->assertOk();
        $this->postJson(self::API."/orders/units/{$unit2Id}/inspection/record", [
            ...$focus1, 'action_id' => 'visual', 'items' => [['item_id' => 'pressure', 'value' => '5.00']],
        ])->assertOk();

        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'web');
        $this->postJson(self::API."/orders/units/{$unit2Id}/inspection/ng-hold", [...$focus1, 'reason' => '管理员复判冻结'])
            ->assertOk();
        $this->assertDatabaseHas('execution_holds', [
            'kind' => ProcessInspectionService::HOLD_KIND,
            'raised_by' => $admin->id,
            'cleared_at' => null,
        ]);
    }

    public function test_r01_warehouse_operator_cannot_clear_opening_stock(): void
    {
        $fixture = $this->setupFixture();
        $whUser = User::factory()->operator()->create([
            'tenant_id' => $fixture['users']['operator']->tenant_id,
            'account_type' => 'user',
            'force_password_change' => false,
        ]);
        $whUser->givePermissionTo(InspectionPermissions::RECEIVE);
        $warehouse = Warehouse::create([
            'tenant_id' => $whUser->tenant_id, 'code' => 'WH-R01', 'name' => '原料仓', 'kind' => Warehouse::KIND_RAW_MATERIAL, 'is_active' => true,
        ]);
        $bin = ReceivingLocation::create([
            'tenant_id' => $whUser->tenant_id, 'warehouse_id' => $warehouse->id, 'code' => 'BIN-R01', 'name' => 'A01', 'is_active' => true, 'is_quarantine' => false,
        ]);
        $mat = Material::factory()->create(['tenant_id' => $whUser->tenant_id, 'code' => 'MAT-R01', 'tracking_type' => 'batch', 'is_active' => true]);

        $this->actingAs($whUser, 'web')
            ->postJson(self::API.'/warehouse/opening-stock/preview', [
                'source_reference' => 'R01-WH', 'source_row' => '1', 'material_code' => $mat->code, 'no_revision' => true,
                'location_code' => $bin->code, 'lot_number' => 'LOT-R01-1', 'original_label' => 'LBL-1',
                'quantity' => '10', 'quality_state' => OpeningStockCount::CLEARED, 'quality_reference' => 'FAKE',
            ])
            ->assertForbidden();
    }

    public function test_r02_atomic_document_numbers_continue_above_legacy_and_soft_deleted_rows(): void
    {
        $fixture = $this->setupFixture();
        $tenantId = $fixture['users']['operator']->tenant_id;
        $user = $fixture['users']['operator'];
        $warehouse = Warehouse::create([
            'tenant_id' => $tenantId, 'code' => 'WH-R02', 'name' => '发料仓', 'kind' => Warehouse::KIND_RAW_MATERIAL, 'is_active' => true,
        ]);
        $material = Material::factory()->create(['tenant_id' => $tenantId, 'code' => 'MAT-R02', 'unit_of_measure' => 'pcs']);
        $year = now()->year;

        // Seed a legacy soft-deleted stock document #0050 and clear sequence table to test lazy backfill.
        $legacy = StockDocument::create([
            'tenant_id' => $tenantId, 'warehouse_id' => $warehouse->id,
            'type' => StockDocument::TYPE_MATERIAL_ISSUE, 'document_no' => "MI/{$year}/0050",
            'status' => StockDocument::STATUS_DRAFT, 'created_by_id' => $user->id,
        ]);
        $legacy->delete();
        DB::table('stock_document_sequences')->truncate();

        $service = app(StockDocumentService::class);
        $numbers = [];
        for ($i = 0; $i < 25; $i++) {
            $doc = $service->createDraft([
                'tenant_id' => $tenantId,
                'warehouse_id' => $warehouse->id,
                'type' => StockDocument::TYPE_MATERIAL_ISSUE,
                'lines' => [['material_id' => $material->id, 'quantity' => 1, 'unit_of_measure' => 'pcs']],
            ], $user);
            $numbers[] = $doc->document_no;
        }

        $this->assertCount(25, array_unique($numbers));
        $this->assertSame("MI/{$year}/0051", $numbers[0]);
        $this->assertSame("MI/{$year}/0075", $numbers[24]);

        // Explicit external document_no advances counter so next auto number does not collide.
        $service->createDraft([
            'tenant_id' => $tenantId,
            'warehouse_id' => $warehouse->id,
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'document_no' => "MI/{$year}/0200",
            'lines' => [['material_id' => $material->id, 'quantity' => 1, 'unit_of_measure' => 'pcs']],
        ], $user);
        $afterExplicit = $service->createDraft([
            'tenant_id' => $tenantId,
            'warehouse_id' => $warehouse->id,
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'lines' => [['material_id' => $material->id, 'quantity' => 1, 'unit_of_measure' => 'pcs']],
        ], $user);
        $this->assertSame("MI/{$year}/0201", $afterExplicit->document_no);
    }

    public function test_r04_terminal_readonly_routes_execute_without_exclusive_lock_or_write_side_effects(): void
    {
        $fixture = $this->setupFixture();
        $station = $fixture['stations'][0];
        $operator = $fixture['users']['operator'];
        $admin = User::factory()->admin()->create([
            'tenant_id' => $operator->tenant_id, 'account_type' => 'user', 'force_password_change' => false,
        ]);
        $operator->update(['worker_id' => Worker::factory()->create(['tenant_id' => $operator->tenant_id])->id]);
        $operator->givePermissionTo(Execution::MATERIAL_SIGN);

        $badges = app(StationBadgeAccess::class);
        $badges->assign($admin, $operator->id, '70040001');
        $cookie = $badges->bind($admin, $station->id, null, label: 'R04-TERM');
        $enter = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/badge', ['code' => '70040001', 'intent' => 'enter', 'revision' => 0])
            ->assertOk();
        $sessionId = $enter->json('worker.session_id');
        $headers = ['X-Station-Session' => $sessionId];

        DB::flushQueryLog();
        DB::enableQueryLog();
        $workRes = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->getJson('/station-terminal/work', $headers)
            ->assertOk();
        $queueRes = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->getJson('/station-terminal/material-sign/queue', $headers)
            ->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertStringContainsString('no-store', (string) $workRes->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $queueRes->headers->get('Cache-Control'));
        foreach ($queries as $q) {
            $sql = strtolower($q['query']);
            $this->assertStringNotContainsString('for update', $sql, 'Read-only terminal GET must not execute FOR UPDATE: '.$q['query']);
            $this->assertFalse(
                str_starts_with(trim($sql), 'update') && str_contains($sql, 'station_terminals'),
                'Read-only terminal GET must not write station_terminals: '.$q['query']
            );
        }

        // Stale session header still rejected with 409; expired session still rejected with 401.
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->getJson('/station-terminal/work', ['X-Station-Session' => (string) Str::uuid()])
            ->assertConflict();
        StationTerminal::where('workstation_id', $station->id)->update([
            'last_activity_at' => now()->subHours(10)->timestamp,
            'expires_at' => now()->subMinute()->timestamp,
        ]);
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->getJson('/station-terminal/work', $headers)
            ->assertUnauthorized();
    }

    public function test_r03_non_final_step_skips_order_lock_and_keeps_step_and_order_counts_exact(): void
    {
        $fixture = $this->setupFixture();
        $sheet = ['title' => '简化自检', 'sign_policy' => 'none', 'items' => [
            ['id' => 'ok_flag', 'label' => '外观', 'type' => 'boolean', 'required' => true, 'photo_policy' => 'none'],
        ]];
        $design = $this->twoStepDesign($fixture, $sheet);
        ProcessInspectionFixture::publish($fixture, $design);
        [$order, $lot] = ProcessInspectionFixture::order($fixture, 'R03-SPLIT', 2);
        [$first, $second] = $fixture['stations'];
        $operator = $fixture['users']['operator'];
        $production = app(UnitProductionService::class);
        $stepMaterials = app(StepMaterials::class);

        $this->actingAs($operator, 'web');
        $unit1Id = $this->postJson(self::API."/orders/{$order->id}/units/launch", [
            'station_id' => $first->id, 'sn' => 'R03-SN-01', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $unit1 = SerialUnit::findOrFail($unit1Id);
        $this->postJson(self::API."/orders/units/{$unit1Id}/label-confirm", ['station_id' => $first->id, 'scan' => 'R03-SN-01'])->assertOk();

        // Step 1 is non-final -> shouldLockOrderForFinish MUST return false!
        $this->assertFalse($production->shouldLockOrderForFinish($unit1, 1));

        $this->postJson(self::API.'/orders/execution/bind', [
            'unit_id' => $unit1Id, 'station_id' => $first->id, 'step' => 1, 'lot' => $lot->lot_number, 'quantity' => '1',
        ])->assertOk();

        // StepMaterials::forUnit() matches StepMaterials::forOrder() for step 1 progress.
        $plan = Execution::plan(Execution::card($unit1)->release_id);
        $this->assertSame(
            $stepMaterials->progress($plan, 1, $unit1->id, $stepMaterials->forOrder($order)),
            $stepMaterials->progress($plan, 1, $unit1->id, $stepMaterials->forUnit($order, $unit1))
        );

        // Non-final finish updates step 1 batch_steps.passed_qty = 1 while work_orders.produced_qty stays 0.
        $this->postJson(self::API.'/orders/execution/finish', [
            'unit_id' => $unit1Id, 'station_id' => $first->id, 'step' => 1, 'checks' => [],
        ])->assertOk();
        $this->assertSame(1, (int) BatchStep::where('batch_id', $unit1->batch_id)->where('step_number', 1)->value('passed_qty'));
        $this->assertSame(0, (int) $order->fresh()->produced_qty);

        // Step 2 is final -> shouldLockOrderForFinish MUST return true!
        $this->assertTrue($production->shouldLockOrderForFinish($unit1, 2));

        $this->postJson(self::API."/orders/units/{$unit1Id}/inspection/record", [
            'station_id' => $second->id, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id,
            'action_id' => 'visual', 'items' => [['item_id' => 'ok_flag', 'value' => true]],
        ])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', [
            'unit_id' => $unit1Id, 'station_id' => $second->id, 'step' => 2, 'checks' => [],
        ])->assertOk();

        // Final finish increments batch_steps(2), batches.produced_qty, and work_orders.produced_qty to 1.
        $this->assertSame(1, (int) BatchStep::where('batch_id', $unit1->batch_id)->where('step_number', 2)->value('passed_qty'));
        $this->assertSame(1, (int) $order->fresh()->produced_qty);
        $this->assertSame(1, (int) $unit1->batch->fresh()->produced_qty);
    }

    public function test_r05_reverse_order_batch_issue_and_opening_stock_preserve_inventory_conservation(): void
    {
        $fixture = $this->setupFixture();
        $tenantId = $fixture['users']['operator']->tenant_id;
        $admin = User::factory()->admin()->create([
            'tenant_id' => $tenantId, 'account_type' => 'user', 'force_password_change' => false,
        ]);
        $admin->givePermissionTo([InspectionPermissions::RECEIVE, InspectionPermissions::DISPOSITION]);
        $admin->lines()->syncWithoutDetaching([$fixture['line']->id]);

        $sheet = ['title' => 'R05检', 'sign_policy' => 'none', 'items' => [
            ['id' => 'ok', 'label' => 'OK', 'type' => 'boolean', 'required' => true, 'photo_policy' => 'none'],
        ]];
        $design = $this->twoStepDesign($fixture, $sheet);
        ProcessInspectionFixture::publish($fixture, $design);
        $order = app(WorkOrderPlanService::class)->create(
            ['order_no' => 'R05-BATCH', 'line_id' => $fixture['line']->id, 'quantity' => 4],
            $fixture['revisions']['A'],
            $fixture['users']['pmc']
        )['order'];
        $mat1 = $fixture['material'];
        $warehouse = Warehouse::findOrFail($fixture['line']->warehouse_id);
        $bin = ReceivingLocation::where('warehouse_id', $warehouse->id)->first()
            ?? ReceivingLocation::create([
                'tenant_id' => $tenantId, 'warehouse_id' => $warehouse->id, 'code' => 'BIN-R05', 'name' => 'R05', 'is_active' => true, 'is_quarantine' => false,
            ]);

        // Opening stock confirmation on same material + bin obeys global lock order and increases stock.
        $opening = app(OpeningStockService::class);
        $beforeGlobal = (float) $mat1->fresh()->stock_quantity;
        $preview = $opening->preview([
            'source_reference' => 'R05-OS', 'source_row' => '1', 'material_code' => $mat1->code, 'revision' => 'A',
            'location_code' => $bin->code, 'lot_number' => 'LOT-R05-OS-1', 'original_label' => 'LBL-R05',
            'quantity' => '10', 'quality_state' => OpeningStockCount::CLEARED, 'quality_reference' => 'QA-R05',
        ], $admin);
        $count = $opening->confirm($preview, $admin);
        $this->assertSame(OpeningStockCount::CLEARED, $count->quality_state);
        $this->assertEqualsWithDelta($beforeGlobal + 10.0, (float) $mat1->fresh()->stock_quantity, 0.0001);

        // Batch issue via MaterialVoucherService pre-locks material/lot/bin and conserves balances.
        $vouchers = app(MaterialVoucherService::class);
        $voucher = $vouchers->createProductionRequest($order, [
            ['material_id' => $mat1->id, 'qty_requested' => 2],
        ], $fixture['users']['operator']);
        $line = $voucher->lines->first();
        $issuedIds = collect();
        $vouchers->batchIssue($voucher, [
            ['line_id' => $line->id, 'lot' => 'LOT-R05-OS-1', 'quantity' => 2],
        ], 'R05-BI-01', $admin, $issuedIds);

        $this->assertCount(1, $issuedIds);
        $osLot = MaterialLot::where('lot_number', 'LOT-R05-OS-1')->sole();
        $this->assertEqualsWithDelta(8.0, (float) $osLot->quantity_available, 0.0001);
        $wsQty = (float) WarehouseStock::where([
            'warehouse_id' => $warehouse->id, 'material_id' => $mat1->id, 'material_lot_id' => $osLot->id,
        ])->value('quantity');
        $this->assertEqualsWithDelta(8.0, $wsQty, 0.0001);
    }

    public function test_bug01_and_p2_1_parent_table_locks_use_for_no_key_update_without_upgrade(): void
    {
        $fixture = $this->setupFixture();
        $material = $fixture['material'];
        $user = $fixture['users']['operator'];

        // Verify PostgresGrammar compiles FOR NO KEY UPDATE cleanly (never FOR UPDATE).
        $pgQuery = new QueryBuilder(DB::connection(), new PostgresGrammar(DB::connection()), new PostgresProcessor);
        $pgSql = strtolower($pgQuery->from('batch_steps')->where('id', 1)->lock('for no key update')->toSql());
        $this->assertStringContainsString('for no key update', $pgSql);
        $this->assertStringNotContainsString('for update', $pgSql);

        // Guard against regressions back to lockForUpdate() in the hot parent-table paths.
        $filesToCheck = [
            app_path('Services/Execution/UnitProductionService.php'),
            app_path('Http/Controllers/Api/Mes/Execution/OrderTravelerController.php'),
            app_path('Services/Execution/ProcessInspectionService.php'),
            app_path('Services/Execution/StationTerminalExecution.php'),
            app_path('Services/Material/StockMovementService.php'),
        ];
        foreach ($filesToCheck as $path) {
            $source = file_get_contents($path);
            $this->assertIsString($source);
            $this->assertStringNotContainsString(
                '->lockForUpdate()',
                $source,
                basename($path).' must use Execution::lockForNoKeyUpdate() instead of lockForUpdate() on FK-referenced parent tables.'
            );
        }

        // Verify P2-1 StockMovementService::record() still updates balance atomically.
        $before = (float) $material->fresh()->stock_quantity;
        $movement = app(StockMovementService::class)->record(
            $material,
            'manual_adjustment',
            3.5,
            $user,
            reason: 'P2-1 FOR NO KEY UPDATE 校验'
        );
        $this->assertEqualsWithDelta($before + 3.5, (float) $movement->balance_after, 0.0001);
        $this->assertEqualsWithDelta($before + 3.5, (float) $material->fresh()->stock_quantity, 0.0001);
    }

    public function test_bug03_unbind_component_avoids_reverse_order_lock_on_bff_and_terminal(): void
    {
        $fixture = $this->setupFixture();
        $sheet = ['title' => '解绑检验', 'sign_policy' => 'none', 'items' => [
            ['id' => 'ok_flag', 'label' => '外观', 'type' => 'boolean', 'required' => true, 'photo_policy' => 'none'],
        ]];
        $design = $this->twoStepDesign($fixture, $sheet);
        ProcessInspectionFixture::publish($fixture, $design);
        [$order, $lot] = ProcessInspectionFixture::order($fixture, 'BUG03-UNBIND', 2);
        [$first] = $fixture['stations'];
        $operator = $fixture['users']['operator'];
        $admin = User::factory()->admin()->create([
            'tenant_id' => $operator->tenant_id, 'account_type' => 'user', 'force_password_change' => false,
        ]);

        // Launch unit & bind component on step 1 (non-final).
        $this->actingAs($operator, 'web');
        $unitId = $this->postJson(self::API."/orders/{$order->id}/units/launch", [
            'station_id' => $first->id, 'sn' => 'BUG03-SN-01', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/{$unitId}/label-confirm", ['station_id' => $first->id, 'scan' => 'BUG03-SN-01'])->assertOk();
        $bindingId = $this->postJson(self::API.'/orders/execution/bind', [
            'unit_id' => $unitId, 'station_id' => $first->id, 'step' => 1, 'lot' => $lot->lot_number, 'quantity' => '1',
        ])->assertOk()->json('data.result.id');

        // Verify SerialTraceService::unbindComponent() uses Execution::order(..., lock: false) and BFF remove succeeds.
        $traceSource = file_get_contents(app_path('Services/Traceability/SerialTraceService.php'));
        $this->assertIsString($traceSource);
        $unbindPos = strpos($traceSource, 'function unbindComponent(');
        $this->assertNotFalse($unbindPos);
        $unbindBody = substr($traceSource, $unbindPos, 1000);
        $this->assertStringContainsString('lock: false', $unbindBody);

        $this->postJson(self::API.'/orders/execution/remove', [
            'unit_id' => $unitId, 'station_id' => $first->id, 'step' => 1,
            'component_id' => $bindingId, 'reason' => 'BFF 错绑拆除',
        ])->assertOk();
        $this->assertNotNull(SerialUnitComponent::findOrFail($bindingId)->unbound_at);

        // Re-bind via terminal and verify terminal action(kind=unbind_mistake) succeeds with restore_quota=true.
        $operator->update(['worker_id' => Worker::factory()->create(['tenant_id' => $operator->tenant_id])->id]);
        $badges = app(StationBadgeAccess::class);
        $badges->assign($admin, $operator->id, '70030001');
        $cookie = $badges->bind($admin, $first->id, null, label: 'BUG03-TERM');
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        $enter = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/badge', ['code' => '70030001', 'intent' => 'enter', 'revision' => 0])->assertOk();
        $headers = ['X-Station-Session' => $enter->json('worker.session_id')];

        $scanUnit = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/scan', ['code' => 'BUG03-SN-01', 'operation' => (string) Str::uuid()], $headers)
            ->assertOk();
        $focus = $scanUnit->json('focus');
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/scan', [
                'code' => $lot->lot_number, 'unit' => $unitId, ...$focus, 'operation' => (string) Str::uuid(),
            ], $headers)->assertOk();
        $termBinding = SerialUnitComponent::where('serial_unit_id', $unitId)->whereNull('unbound_at')->sole();

        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/action', [
                'kind' => 'unbind_mistake', 'unit' => $unitId, ...$focus,
                'component_id' => $termBinding->id, 'reason' => '终端误扫撤销', 'operation' => (string) Str::uuid(),
            ], $headers)->assertOk()->assertJsonPath('status', 'material_saved');

        $termBinding->refresh();
        $this->assertNotNull($termBinding->unbound_at);
        $this->assertTrue((bool) $termBinding->restores_lot_quota);
    }

    public function test_bug04_terminal_completed_semi_finished_putaway_prelocks_order_before_unit(): void
    {
        $fixture = $this->setupFixture();
        $tenantId = $fixture['users']['operator']->tenant_id;
        $operator = $fixture['users']['operator'];
        $first = $fixture['stations'][0];
        $admin = User::factory()->admin()->create([
            'tenant_id' => $tenantId, 'account_type' => 'user', 'force_password_change' => false,
        ]);

        $sfWarehouse = Warehouse::factory()->isDefault()->create([
            'tenant_id' => $tenantId, 'code' => 'SF-WH-B04', 'name' => '半成品仓B04', 'kind' => Warehouse::KIND_SEMI_FINISHED,
        ]);
        ReceivingLocation::create([
            'tenant_id' => $tenantId, 'warehouse_id' => $sfWarehouse->id, 'code' => 'SF-BIN-B04', 'name' => 'SF-BIN-B04',
            'is_active' => true, 'is_quarantine' => false,
        ]);

        $product = ProductType::factory()->create(['tenant_id' => $tenantId, 'code' => 'SF-PROD-B04', 'name' => '半成品B04', 'product_kind' => 'semi_finished']);
        $template = ProcessTemplate::factory()->create(['tenant_id' => $tenantId, 'product_type_id' => $product->id]);
        $revision = ProductRevision::factory()->released()->create([
            'product_type_id' => $product->id, 'process_template_id' => $template->id, 'revision_code' => 'R1',
        ]);
        Material::factory()->manufactured($template->id)->create([
            'tenant_id' => $tenantId, 'code' => $product->code, 'name' => $product->name, 'tracking_type' => 'serial', 'unit_of_measure' => '件',
        ]);

        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []], ['finish', 'finish_step', []]]],
        ]);
        $design['end_mode'] = 'semi_finished';
        $design['fqc'] = [];
        ProcessInspectionFixture::publish([...$fixture, 'revisions' => ['A' => $revision]], $design);

        $order = app(WorkOrderPlanService::class)->create([
            'order_no' => 'WO-BUG04-SF', 'line_id' => $fixture['line']->id, 'quantity' => 1,
        ], $revision, $fixture['users']['pmc'])['order'];
        $vouchers = app(MaterialVoucherService::class);
        $voucher = $vouchers->ensureReleaseVoucher($order, $fixture['users']['pmc']);
        $line = $voucher->lines->sole();
        $rawWarehouseId = $fixture['line']->warehouse_id;
        $fixture['material']->update(['stock_quantity' => 5]);
        $lot = MaterialLot::factory()->create([
            'tenant_id' => $tenantId, 'material_id' => $fixture['material']->id, 'warehouse_id' => $rawWarehouseId,
            'lot_number' => 'LOT-BUG04-1', 'quantity_received' => 5, 'quantity_available' => 5,
            'unit_of_measure' => $fixture['material']->unit_of_measure, 'extra_data' => ['revision' => 'A'],
        ]);
        WarehouseStock::factory()->create([
            'tenant_id' => $tenantId, 'warehouse_id' => $rawWarehouseId, 'material_id' => $fixture['material']->id,
            'material_lot_id' => $lot->id, 'quantity' => 5, 'unit_of_measure' => $fixture['material']->unit_of_measure,
        ]);
        $issued = $vouchers->issueLine($voucher, $line, ['lot' => $lot->lot_number, 'quantity' => 1], $fixture['users']['receiving']);
        $vouchers->receiveLine($voucher, $issued, ['lot' => $lot->lot_number, 'quantity' => 1], $operator);

        // Launch and complete step 1 so execution_cards.completed_at is populated.
        $this->actingAs($operator, 'web');
        $unitId = $this->postJson(self::API."/orders/{$order->id}/units/launch", [
            'station_id' => $first->id, 'sn' => 'SF-SN-B04-01', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/{$unitId}/label-confirm", ['station_id' => $first->id, 'scan' => 'SF-SN-B04-01'])->assertOk();
        $this->postJson(self::API.'/orders/execution/bind', [
            'unit_id' => $unitId, 'station_id' => $first->id, 'step' => 1, 'lot' => $lot->lot_number, 'quantity' => '1',
        ])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', [
            'unit_id' => $unitId, 'station_id' => $first->id, 'step' => 1, 'checks' => [],
        ])->assertOk();
        $this->assertNotNull(DB::table('execution_cards')->where('serial_unit_id', $unitId)->value('completed_at'));

        // Switch to fixed terminal, scan unit SN then scan semi-finished bin code.
        $operator->update(['worker_id' => Worker::factory()->create(['tenant_id' => $tenantId])->id]);
        $badges = app(StationBadgeAccess::class);
        $badges->assign($admin, $operator->id, '70040009');
        $cookie = $badges->bind($admin, $first->id, null, label: 'BUG04-TERM');
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        $enter = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/badge', ['code' => '70040009', 'intent' => 'enter', 'revision' => 0])->assertOk();
        $headers = ['X-Station-Session' => $enter->json('worker.session_id')];

        $scanUnit = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/scan', ['code' => 'SF-SN-B04-01', 'operation' => (string) Str::uuid()], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'pending');
        $focus = $scanUnit->json('focus');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $storeRes = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie)
            ->postJson('/station-terminal/scan', [
                'code' => 'SF-BIN-B04', 'unit' => $unitId, ...$focus, 'operation' => (string) Str::uuid(),
            ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'completed');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotNull($storeRes->json('semi_finished_stock.document.document_no'));
        $this->assertTrue(SemiFinishedStockService::stored((int) DB::table('execution_cards')->where('serial_unit_id', $unitId)->value('id')));

        // Prove lockUnit() pre-locked work_orders + batches BEFORE locking serial_units / calling SemiFinishedStockService::store().
        $batchLockIndex = null;
        $receiptInsertIndex = null;
        foreach ($queries as $idx => $entry) {
            $sql = strtolower($entry['query']);
            if ($batchLockIndex === null && str_contains($sql, 'from "batches"') && str_contains($sql, '"batches"."id" = ?')) {
                $batchLockIndex = $idx;
            }
            if ($receiptInsertIndex === null && str_contains($sql, 'insert into "execution_semi_finished_receipts"')) {
                $receiptInsertIndex = $idx;
            }
        }
        $this->assertNotNull($batchLockIndex, 'Expected lockUnit() to pre-lock work_orders + batches for completed semi-finished putaway.');
        $this->assertNotNull($receiptInsertIndex);
        $this->assertLessThan($receiptInsertIndex, $batchLockIndex);
    }

    public function test_bug05_should_lock_order_for_finish_closes_linear_and_dag_toctou_boundaries(): void
    {
        $fixture = $this->setupFixture();
        $sheet = ['title' => 'BUG05检', 'sign_policy' => 'none', 'items' => [
            ['id' => 'ok_flag', 'label' => '外观', 'type' => 'boolean', 'required' => true, 'photo_policy' => 'none'],
        ]];
        $design = $this->twoStepDesign($fixture, $sheet);
        ProcessInspectionFixture::publish($fixture, $design);
        [$order] = ProcessInspectionFixture::order($fixture, 'BUG05-TOCTOU', 2);
        [$first] = $fixture['stations'];
        $operator = $fixture['users']['operator'];
        $production = app(UnitProductionService::class);

        $this->actingAs($operator, 'web');
        $unitId = $this->postJson(self::API."/orders/{$order->id}/units/launch", [
            'station_id' => $first->id, 'sn' => 'BUG05-LIN-01', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $unit = SerialUnit::findOrFail($unitId);

        // Linear route (hasGraph = false) with 2 pending steps [1, 2]:
        // - non-final step 1 => false
        // - final step 2 even while step 1 is still pending => true (prevents linear TOCTOU!)
        // - null step with 2 pending steps => false
        $this->assertFalse($production->shouldLockOrderForFinish($unit, 1));
        $this->assertTrue($production->shouldLockOrderForFinish($unit, 2));
        $this->assertFalse($production->shouldLockOrderForFinish($unit, null));

        // After step 1 finishes (pending = [2]): both step 2 and null return true.
        $card = Execution::card($unit);
        DB::table('execution_passes')->insert([
            'card_id' => $card->id, 'step_no' => 1, 'cycle' => 1, 'started_by' => $operator->id,
            'started_at' => now(), 'finished_by' => $operator->id, 'finished_at' => now(),
        ]);
        $this->assertTrue($production->shouldLockOrderForFinish($unit, 2));
        $this->assertTrue($production->shouldLockOrderForFinish($unit, null));

        // DAG route (hasGraph = true): parallel branches 10 -> 20 (leaf) and 30 -> 40 (leaf).
        $dagUnitId = $this->postJson(self::API."/orders/{$order->id}/units/launch", [
            'station_id' => $first->id, 'sn' => 'BUG05-DAG-01', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $dagUnit = SerialUnit::findOrFail($dagUnitId);
        $dagCard = Execution::card($dagUnit);

        $dagPlan = [
            'version' => 99,
            'graph' => ['version' => 1],
            'steps' => [
                ['id' => 's10', 'number' => 10, 'depends_on' => [], 'actions' => [['kind' => 'finish_step']]],
                ['id' => 's20', 'number' => 20, 'depends_on' => ['s10'], 'actions' => [['kind' => 'finish_step']]],
                ['id' => 's30', 'number' => 30, 'depends_on' => [], 'actions' => [['kind' => 'finish_step']]],
                ['id' => 's40', 'number' => 40, 'depends_on' => ['s30'], 'actions' => [['kind' => 'finish_step']]],
            ],
        ];
        $dagReleaseId = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id,
            'product_revision_id' => $order->product_revision_id,
            'version' => 99,
            'plan' => Execution::json($dagPlan),
            'created_at' => now(),
        ]);
        DB::table('execution_cards')->where('id', $dagCard->id)->update(['release_id' => $dagReleaseId]);

        // Initial DAG state: pending=[10,20,30,40], ready=[10,30] (neither ready step is a leaf).
        $this->assertFalse($production->shouldLockOrderForFinish($dagUnit, 10));
        $this->assertFalse($production->shouldLockOrderForFinish($dagUnit, 30));
        $this->assertFalse($production->shouldLockOrderForFinish($dagUnit, null));
        $this->assertTrue($production->shouldLockOrderForFinish($dagUnit, 20));
        $this->assertTrue($production->shouldLockOrderForFinish($dagUnit, 40));

        // Finish step 10: pending=[20,30,40], ready=[20,30].
        // Step 20 is a ready terminal leaf, so $number === null MUST return true to prevent DAG TOCTOU!
        DB::table('execution_passes')->insert([
            'card_id' => $dagCard->id, 'step_no' => 10, 'cycle' => 1, 'started_by' => $operator->id,
            'started_at' => now(), 'finished_by' => $operator->id, 'finished_at' => now(),
        ]);
        $this->assertFalse($production->shouldLockOrderForFinish($dagUnit, 30));
        $this->assertTrue($production->shouldLockOrderForFinish($dagUnit, 20));
        $this->assertTrue($production->shouldLockOrderForFinish($dagUnit, null));

        // Rework edge case: finish 20, 30, 40 and invalidate 10 => pending=[10], ready=[10] => count(ready)===count(pending) => true!
        foreach ([20, 30, 40] as $doneStep) {
            DB::table('execution_passes')->insert([
                'card_id' => $dagCard->id, 'step_no' => $doneStep, 'cycle' => 1, 'started_by' => $operator->id,
                'started_at' => now(), 'finished_by' => $operator->id, 'finished_at' => now(),
            ]);
        }
        DB::table('execution_passes')->where('card_id', $dagCard->id)->where('step_no', 10)
            ->update(['invalidated_at' => now()]);
        $this->assertTrue($production->shouldLockOrderForFinish($dagUnit, 10));
        $this->assertTrue($production->shouldLockOrderForFinish($dagUnit, null));
    }
}
