<?php

namespace Tests\Feature;

use App\Exceptions\InsufficientStockException;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionReceipt;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Inspection;
use App\Models\InspectionPlan;
use App\Models\IssueType;
use App\Models\LinesideBalance;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\PackagingScanLog;
use App\Models\Pallet;
use App\Models\ProductRevision;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockMovement;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Erp\ErpReadSyncService;
use App\Services\Erp\WorkOrderSettlementPresenter;
use App\Services\Execution\Execution;
use App\Services\Execution\LinesideLedger;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Material\ConsumptionLocationService;
use App\Services\Material\LotPickingService;
use App\Services\Material\MaterialAllocationService;
use App\Services\Packaging\ShiftHandoverCalculator;
use App\Services\Packaging\UnitPackingService;
use App\Services\Production\PalletBackflushService;
use App\Services\Quality\ComponentRecoveryService;
use App\Services\Quality\InboundInspectionService;
use App\Services\Traceability\BindingException;
use App\Services\Traceability\SerialTraceService;
use App\Support\CurrencyRegistry;
use Database\Seeders\IssueTypesSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PreProdConcurrencyAndAccountingTest extends TestCase
{
    use RefreshDatabase;

    private function setting(string $key, mixed $value): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
    }

    private function operator(?int $tenant = null): User
    {
        return User::factory()->create(['tenant_id' => $tenant, 'account_type' => 'user'])
            ->assignRole(Role::findOrCreate('Operator', 'web'));
    }

    public function test_receipt_retries_only_the_whole_transaction_and_rolls_back_rendered_deadlocks(): void
    {
        // RefreshDatabase holds a transaction on the main connection. Use a session-local table
        // on a separate connection to exercise the real commit boundary on either database.
        $default = DB::getDefaultConnection();
        config(['database.connections.receipt_test' => config("database.connections.$default")]);
        $receipt = app(ExecutionReceipt::class);
        $request = Request::create('/receipt', 'POST');
        DB::setDefaultConnection('receipt_test');
        try {
            DB::statement('create temporary table receipt_attempts (attempt integer)');
            $calls = 0;
            $response = $receipt->handle($request, function () use (&$calls) {
                DB::table('receipt_attempts')->insert(['attempt' => ++$calls]);
                if ($calls === 1) {
                    $sql = new \PDOException('deadlock detected');
                    $sql->errorInfo = ['40P01'];

                    return response()->json([], 500)->withException($sql);
                }
                if ($calls === 2) {
                    // Laravel converts this inner failure to DeadlockException and leaves the retry to the owner.
                    return DB::transaction(fn () => throw new \PDOException('deadlock detected'), attempts: 3);
                }

                return ExecutionJson::success();
            });
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame([3], DB::table('receipt_attempts')->pluck('attempt')->all());
            $calls = 0;
            $fail = function () use (&$calls) {
                $calls++;
                throw new DeadlockException('deadlock detected');
            };
            $response = app(ExecutionJson::class)->handle($request, fn ($r) => $receipt->handle($r, $fail), 'terminal');
            $this->assertSame(3, $calls);
            $this->assertSame(409, $response->getStatusCode());
            $this->assertSame('STATE_CONFLICT', $response->getData()->code);
            $this->assertSame('并发操作冲突，请重试。', $response->getData()->message);
            $this->assertSame(0, DB::transactionLevel());
            DB::beginTransaction();
            $this->assertThrows(fn () => $receipt->handle($request, $fail), DeadlockException::class);
            $this->assertSame(4, $calls);
            $this->assertSame(1, DB::transactionLevel());
            DB::rollBack();
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('receipt_test');
        }
    }

    public function test_upward_adjustment_charges_only_new_demand_and_rejects_insufficient_stock_atomically(): void
    {
        $this->setting('block_negative_stock', true);
        $actor = User::factory()->create();
        $material = Material::factory()->create(['stock_quantity' => 1, 'reserved_quantity' => 2]);
        $allocation = MaterialAllocation::factory()->create([
            'material_id' => $material->id, 'allocated_qty' => 2, 'consumed_qty' => 3, 'consumption_recorded' => true,
        ]);
        $service = app(MaterialAllocationService::class);
        $this->assertThrows(fn () => $service->adjustAllocation($allocation, 2.0001, $actor), InsufficientStockException::class);
        $this->assertEquals(1, $material->fresh()->stock_quantity);
        $this->assertEquals(2, $material->fresh()->reserved_quantity);
        $this->assertEquals(2, $allocation->fresh()->allocated_qty);
        $this->assertDatabaseCount('stock_movements', 0);
        $service->adjustAllocation($allocation, 2, $actor);
        $this->assertEquals(0, $material->fresh()->stock_quantity);
        $this->assertEquals(4, $allocation->fresh()->allocated_qty);
    }

    public function test_reversed_bom_and_code_only_rows_charge_and_release_each_material_once(): void
    {
        $this->setting('lot_tracking_enabled', false);
        $this->setting('block_negative_stock', false);
        $actor = $this->operator();
        [$first, $last] = Material::factory()->count(2)->create(['stock_quantity' => 10, 'reserved_quantity' => 0]);
        $order = WorkOrder::factory()->inProgress()->create(['process_snapshot' => ['bom' => [
            ['material_id' => $last->id, 'quantity_per_unit' => 1],
            ['material_code' => $first->code, 'quantity_per_unit' => 2],
        ]]]);
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 2]);
        $service = app(MaterialAllocationService::class);
        DB::enableQueryLog();
        try {
            $rows = $service->allocateForBatch($batch, $actor);
            $this->assertSame([$last->id, $first->id], $rows->pluck('material_id')->all());
            $this->assertSame($rows->pluck('id')->all(), $service->allocateForBatch($batch, $actor)->pluck('id')->all());
            $service->consumeForBatch($batch);
            $service->consumeForBatch($batch);
            if (DB::getDriverName() === 'pgsql') {
                $locks = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'from "materials"')
                    && str_contains($q, 'for update'))->values();
                $this->assertStringContainsString('order by "id" asc for update', $locks->first());
                $this->assertGreaterThanOrEqual(3, $locks->filter(fn ($q) => str_contains($q, 'order by "id" asc for update'))->count());
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertEquals(6, $first->fresh()->stock_quantity);
        $this->assertEquals(8, $last->fresh()->stock_quantity);
        $this->assertEquals(0, $first->fresh()->reserved_quantity);
        $this->assertEquals(0, $last->fresh()->reserved_quantity);
        $this->assertSame(2, MaterialAllocation::where('status', MaterialAllocation::STATUS_CONSUMED)->count());
    }

    public function test_location_consumption_locks_material_before_warehouse_and_books_only_the_delta(): void
    {
        $warehouse = Warehouse::factory()->rawMaterial()->create();
        $material = Material::factory()->create(['stock_quantity' => 10]);
        $stock = WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id,
            'material_lot_id' => null, 'quantity' => 10]);
        $allocation = MaterialAllocation::factory()->create(['material_id' => $material->id, 'consumption_warehouse_id' => $warehouse->id]);
        $service = app(ConsumptionLocationService::class);
        DB::enableQueryLog();
        try {
            $service->deduct($allocation, 2);
            if (DB::getDriverName() === 'pgsql') {
                $locks = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'for update')
                    && (str_contains($q, 'from "materials"') || str_contains($q, 'from "warehouse_stocks"')))->values();
                $this->assertStringContainsString('from "materials"', $locks->first());
                $this->assertStringContainsString('from "warehouse_stocks"', $locks[1]);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame([], $service->deduct($allocation, 2));
        $this->assertEquals(8, $stock->fresh()->quantity);
        $this->assertEquals(10, $material->fresh()->stock_quantity);
    }

    public function test_parent_and_older_child_lock_in_the_same_order_and_reverse_binding_fails(): void
    {
        $actor = $this->operator();
        $child = SerialUnit::factory()->create(['work_order_id' => WorkOrder::factory()->create()->id]);
        $parent = SerialUnit::factory()->create(['work_order_id' => WorkOrder::factory()->create()->id]);
        $trace = app(SerialTraceService::class);
        foreach ([[$parent, $child], [$child, $parent]] as [$root, $part]) {
            $locked = $trace->lockBindingUnits($root, $part->serial_no, $actor);
            $this->assertSame([$child->id, $parent->id], $locked->keys()->all());
        }
        $binding = $trace->bindComponent($parent, $child->serial_no, $actor);
        $this->assertSame($child->id, $binding->component_serial_unit_id);
        $this->assertThrows(fn () => $trace->bindComponent($child, $parent->serial_no, $actor), BindingException::class);
        $this->assertDatabaseCount('serial_unit_components', 1);
    }

    #[TestWith(['fifo', 0])]
    #[TestWith(['lifo', 1])]
    #[TestWith(['fefo', 1])]
    public function test_pick_strategy_is_independent_of_lock_order_and_replay_is_idempotent(string $strategy, int $first): void
    {
        $material = Material::factory()->create();
        $allocation = MaterialAllocation::factory()->create(['material_id' => $material->id, 'allocated_qty' => 3]);
        $lots = [];
        foreach ([2, 1] as $age) {
            $lots[] = MaterialLot::factory()->create([
                'material_id' => $material->id, 'quantity_received' => 2, 'quantity_available' => 2,
                'received_at' => now()->subDays($age), 'expiry_date' => $age === 1 ? today()->addMonth() : null,
            ]);
        }
        $picker = app(LotPickingService::class);
        $picked = $picker->pickForAllocation($allocation, $material, 3, $strategy);
        $this->assertSame($lots[$first]->id, $picked[0]->material_lot_id);
        $this->assertEquals(2, $picked[0]->picked_qty);
        $again = $picker->pickForAllocation($allocation, $material, 3, $strategy);
        $this->assertSame(array_column($picked, 'id'), array_column($again, 'id'));
        $this->assertDatabaseCount('allocation_lot_picks', 2);
        $this->assertEquals(1, MaterialLot::where('material_id', $material->id)->sum('quantity_available'));
        $this->assertThrows(fn () => $picker->pickForAllocation($allocation, $material, 1, $strategy), \DomainException::class);
    }

    public function test_explicit_backflush_is_once_per_pallet_and_a_refusal_keeps_the_previous_bench(): void
    {
        $this->setting(PalletBackflushService::SETTING_KEY, true);
        $this->setting('block_negative_stock', false);
        $actor = $this->operator();
        $material = Material::factory()->create(['stock_quantity' => 10]);
        $order = WorkOrder::factory()->create(['process_snapshot' => [
            'bom' => [['material_id' => $material->id, 'quantity_per_unit' => 2, 'scrap_percentage' => 0]],
        ]]);
        $pallet = Pallet::factory()->create(['work_order_id' => $order->id, 'active_by_id' => $actor->id]);
        $service = app(PalletBackflushService::class);
        $this->assertCount(1, $service->backflushForPallet($pallet, 2, $actor));
        $this->assertCount(0, $service->backflushForPallet($pallet, 2, $actor));
        $this->assertEquals(6, $material->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::where('source_type', StockMovement::SOURCE_PALLET)->count());
        $this->setting('block_negative_stock', true);
        $this->actingAs($actor)->postJson(route('packaging.pallets.create'), ['work_order_id' => $order->id, 'produced_qty' => 20])
            ->assertUnprocessable();
        $this->assertSame(1, $order->pallets()->count());
        $this->assertSame($actor->id, $pallet->fresh()->active_by_id);
        $this->assertEquals(6, $material->fresh()->stock_quantity);
    }

    public function test_stale_pallet_cannot_overfill_by_unit_or_carton_and_batches_stay_separate(): void
    {
        $actor = $this->operator();
        $order = WorkOrder::factory()->inProgress()->create(['process_snapshot' => [
            'steps' => [['kind' => TemplateStep::KIND_PACKING, 'config' => ['unit' => 'pallet', 'pallet_capacity' => 2]]],
        ]]);
        $actor->lines()->attach($order->line_id);
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id]);
        $other = Batch::factory()->inProgress()->create(['work_order_id' => $order->id]);
        $pallet = Pallet::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id]);
        $carton = UnitCarton::factory()->create(['work_order_id' => $order->id]);
        [$first, $second, $third] = SerialUnit::factory()->count(3)->create(['work_order_id' => $order->id, 'batch_id' => $batch->id]);
        $replacement = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $other->id]);
        $packing = app(UnitPackingService::class);
        $packing->packUnit($first, $actor, $carton);
        $this->assertThrows(fn () => $packing->packUnit($replacement, $actor, $carton), BindingException::class);
        $packing->packUnit($second, $actor, $carton);
        $packing->packUnit($third, $actor, pallet: $pallet);
        $packing->packUnit($third, $actor, pallet: $pallet);
        $this->assertEquals(3, $order->fresh()->packed_qty);
        $this->assertThrows(fn () => $packing->assignCartonToPallet($carton, $pallet, $actor), BindingException::class);
        $this->assertNull($carton->fresh()->pallet_id);
        $this->assertSame(1, $pallet->fresh()->qty);
        $packing->unpackUnit($third, $actor, '更换包装');
        $this->assertEquals(2, $order->fresh()->packed_qty);
        $packing->assignCartonToPallet($carton, $pallet, $actor);
        $this->assertThrows(fn () => $packing->packUnit($third, $actor, pallet: $pallet), BindingException::class);
        $this->assertSame(2, $pallet->fresh()->qty);
        $this->assertNull($third->fresh()->packed_at);
        $this->assertNull($replacement->fresh()->carton_id);
    }

    public function test_psn_ownership_survives_a_competing_connection_and_conflicting_label(): void
    {
        $this->setting('unit_psn_unique', true);
        $actor = $this->operator();
        $trace = app(SerialTraceService::class);
        $unit = $trace->startUnit('QA-LOCK-1', $actor);
        if (DB::getDriverName() === 'pgsql') {
            config(['database.connections.psn_probe' => config('database.connections.'.DB::getDefaultConnection())]);
            try {
                $probe = DB::connection('psn_probe');
                $this->assertFalse((bool) $probe->selectOne('select pg_try_advisory_xact_lock(hashtext(?)) as acquired',
                    ['serial_psn:0:QA-LOCK-1'])->acquired);
                $this->assertTrue((bool) $probe->selectOne('select pg_try_advisory_xact_lock(hashtext(?)) as acquired',
                    ['serial_psn:1:QA-LOCK-1'])->acquired);
            } finally {
                DB::purge('psn_probe');
            }
        }
        $this->assertThrows(fn () => $trace->startUnit('QA-LOCK-1', $actor), BindingException::class);
        $result = $trace->bindProcessSerial('QA-SN-1', 'QA-LOCK-1', $actor);
        $this->assertSame($unit->id, $result['unit']->id);
        $this->assertThrows(fn () => $trace->bindProcessSerial('QA-SN-2', 'QA-LOCK-1', $actor), BindingException::class);
        $this->assertSame(1, SerialUnit::where('psn', 'QA-LOCK-1')->count());
    }

    public function test_long_running_erp_sync_keeps_ownership_past_the_cache_lease_on_postgres(): void
    {
        $key = 'erp-read-sync:0';
        $cache = Cache::lock($key, 120);
        $this->assertTrue($cache->get());
        $sync = app(ErpReadSyncService::class);
        $attempt = fn () => $sync->sync(scope: 'inventory', file: 'qa-snapshot.json');
        try {
            $this->assertThrows($attempt, \DomainException::class);
        } finally {
            $cache->release();
        }
        if (DB::getDriverName() === 'pgsql') {
            config(['database.connections.erp_owner' => config('database.connections.'.DB::getDefaultConnection())]);
            $owner = DB::connection('erp_owner');
            try {
                $owner->selectOne('select pg_advisory_lock(hashtext(?))', [$key], false);
                $this->assertThrows($attempt, \DomainException::class);
            } finally {
                $owner->selectOne('select pg_advisory_unlock(hashtext(?))', [$key], false);
                DB::purge('erp_owner');
            }
            $this->assertTrue($cache->get());
            $cache->release();
        }
        $this->assertDatabaseCount('execution_erp_sync_runs', 0);
    }

    public function test_tenant_inspection_failure_uses_the_global_seed_without_widening_issue_type_writes(): void
    {
        $this->seed(IssueTypesSeeder::class);
        $global = IssueType::whereNull('tenant_id')->where('code', 'INBOUND_QC_FAIL')->sole();
        $actor = $this->operator(Tenant::factory()->create()->id);
        $this->actingAs($actor);
        $material = Material::factory()->create();
        $plan = InspectionPlan::create([
            'name' => '来料外观检查', 'material_id' => $material->id, 'is_active' => true,
            'criteria' => [['name' => '表面', 'type' => 'pass_fail', 'required' => true]],
        ]);
        $qc = app(InboundInspectionService::class);
        $inspection = $qc->start($material, 'QA-IQC', 1, $plan, $actor);
        $qc->recordResult($inspection->results->sole(), ['value_boolean' => false]);
        $failed = $qc->complete($inspection, null);
        $this->assertSame(Inspection::STATUS_FAIL, $failed->status);
        $this->assertSame($global->id, $failed->issue->issue_type_id);
        $this->assertTrue($failed->issue->blocks_work_order);
        $this->assertSame(0, IssueType::whereKey($global->id)->update(['is_active' => false]));
        $this->assertDatabaseHas('issue_types', ['id' => $global->id, 'is_active' => true]);
    }

    public function test_scan_history_and_stats_stay_tenant_scoped_and_step_access_requires_the_line(): void
    {
        $tenant = Tenant::factory()->create();
        $actor = $this->operator($tenant->id);
        $foreign = WorkOrder::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $this->actingAs($actor);
        $order = WorkOrder::factory()->inProgress()->create();
        foreach (['LOCAL' => $order, 'FOREIGN' => $foreign] as $code => $item) {
            PackagingScanLog::create(['work_order_id' => $item->id, 'ean' => $code, 'scanned_at' => now()]);
        }
        foreach (['packaging.history', 'packaging.history.poll'] as $route) {
            $this->getJson(route($route))->assertOk()->assertJsonCount(1, 'history')->assertJsonPath('history.0.ean', 'LOCAL');
        }
        $this->getJson(route('packaging.stats'))->assertOk()->assertJsonPath('today_packed', 1);
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id]);
        $step = BatchStep::factory()->inProgress()->create(['kind' => TemplateStep::KIND_PACKING, 'batch_id' => $batch->id]);
        $path = route('packaging.packing-steps.materials', $step);
        $this->getJson($path)->assertNotFound();
        $this->postJson(route('packaging.packing-steps.start', $step))->assertNotFound();
        $actor->lines()->attach($order->line_id);
        $this->getJson($path)->assertOk();
    }

    public function test_consumable_returns_are_limited_to_the_unspent_order_balance_and_ledger_batches_are_atomic(): void
    {
        $order = WorkOrder::factory()->create();
        $warehouse = app(LinesideWarehouseService::class)->resolveForLine($order->line);
        $lot = MaterialLot::factory()->create();
        $ledger = app(LinesideLedger::class);
        $entry = ['material_id' => $lot->material_id, 'material_revision' => 'B', 'material_lot_id' => $lot->id,
            'work_order_id' => $order->id, 'category' => 'consumable', 'uom' => 'pcs'];
        $ledger->post($warehouse, [
            [...$entry, 'movement_type' => 'receive_transfer', 'quantity_delta' => 5, 'idempotency_key' => 'received'],
            [...$entry, 'movement_type' => 'consumable_backflush', 'quantity_delta' => '-4.7500', 'idempotency_key' => 'used'],
        ]);
        $row = (object) ['is_consumable' => true, 'actual_revision' => 'B', 'signed_at' => now(), 'quantity' => 5,
            'supplemented_qty' => 0, 'written_off_qty' => 0, 'returned_qty' => 0];
        $handoff = app(MaterialHandoffService::class);
        $this->assertSame(0.25, $handoff->returnable($order, $lot, $row));
        $this->assertThrows(fn () => $ledger->post($warehouse, [
            [...$entry, 'movement_type' => 'return_to_warehouse', 'quantity_delta' => '-0.25', 'idempotency_key' => 'first'],
            [...$entry, 'movement_type' => 'return_to_warehouse', 'quantity_delta' => '-0.0001', 'idempotency_key' => 'second'],
        ]), ValidationException::class);
        $this->assertDatabaseCount('lineside_movements', 2);
        $this->assertEquals(0.25, LinesideBalance::sole()->on_hand_qty);
        $ledger->post($warehouse, [[...$entry, 'movement_type' => 'manual_consume', 'quantity_delta' => '-0.25', 'idempotency_key' => 'last']]);
        $this->assertSame(0.0, $handoff->returnable($order, $lot, $row));
    }

    public function test_reconciliation_flags_line_balance_and_lot_anomalies_without_guessing_repairs(): void
    {
        $actor = $this->operator(Tenant::factory()->create()->id);
        $this->actingAs($actor);
        $order = WorkOrder::factory()->create();
        $material = Material::factory()->create(['stock_quantity' => 0, 'reserved_quantity' => 0]);
        $warehouse = app(LinesideWarehouseService::class)->resolveForLine($order->line);
        app(LinesideLedger::class)->post($warehouse, [[
            'material_id' => $material->id, 'material_revision' => null, 'work_order_id' => $order->id, 'uom' => 'pcs',
            'category' => 'consumable', 'movement_type' => 'receive_transfer', 'quantity_delta' => 1, 'idempotency_key' => 'opening',
        ]]);
        $lot = MaterialLot::factory()->create(['material_id' => $material->id, 'quantity_received' => 1, 'quantity_available' => 1]);
        $args = ['--tenant' => $actor->tenant_id];
        $this->artisan('mes:reconcile-inventory', $args)->assertExitCode(0);
        LinesideBalance::sole()->update(['on_hand_qty' => '-0.0001']);
        DB::table('material_lots')->where('id', $lot->id)->update(['quantity_available' => 2]);
        $this->artisan('mes:reconcile-inventory', $args + ['--fix' => true])
            ->expectsOutputToContain('线边仓结余')->assertExitCode(1);
        $this->assertEquals(-0.0001, LinesideBalance::sole()->on_hand_qty);
        LinesideBalance::sole()->update(['on_hand_qty' => 1]);
        $this->artisan('mes:reconcile-inventory', $args)->expectsOutputToContain('可用量异常')->assertExitCode(1);
        DB::table('material_lots')->where('id', $lot->id)->update(['quantity_available' => 1]);
        $this->artisan('mes:reconcile-inventory', $args)->assertExitCode(0);
    }

    public function test_recovery_cannot_release_a_component_to_a_quarantine_bin(): void
    {
        $actor = $this->operator()->givePermissionTo(Permission::findOrCreate(Execution::QUALITY, 'web'));
        $lot = MaterialLot::factory()->create();
        $unit = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_SCRAPPED]);
        $part = $unit->components()->create(['identifier' => $lot->lot_number, 'material_id' => $lot->material_id,
            'material_lot_id' => $lot->id, 'captured_tracking_type' => 'batch', 'quantity' => 1, 'bound_at' => now(), 'unbound_at' => now()]);
        $service = app(ComponentRecoveryService::class);
        $service->recordRemoval($part, $actor);
        $location = ReceivingLocation::create(['warehouse_id' => Warehouse::factory()->rawMaterial()->create()->id,
            'code' => 'QA-QUAR', 'name' => '待判区', 'is_active' => true, 'is_quarantine' => true]);
        $this->assertThrows(fn () => $service->decide($part, true, $location->code, '拆回复检', $actor), ValidationException::class);
        $this->assertDatabaseHas('execution_component_recoveries', ['binding_id' => $part->id, 'decided_at' => null]);
        $this->assertDatabaseCount('stock_documents', 0);
    }

    public function test_execution_output_scrap_and_material_costs_agree_across_shift_quality_and_erp(): void
    {
        $this->freezeSecond();
        $actor = User::factory()->create(['account_type' => 'user'])->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($actor);
        $order = WorkOrder::factory()->inProgress()->create(['produced_qty' => 1]);
        $revision = ProductRevision::factory()->create(['product_type_id' => $order->product_type_id]);
        $release = DB::table('execution_releases')->insertGetId(['work_order_id' => $order->id,
            'product_revision_id' => $revision->id, 'version' => 1, 'plan' => '{}', 'created_at' => now()]);
        DB::table('work_orders')->where('id', $order->id)->update(['execution_release_id' => $release]);
        $order->refresh();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id]);
        $attrs = ['work_order_id' => $order->id, 'batch_id' => $batch->id];
        $good = SerialUnit::factory()->create([...$attrs, 'packed_at' => now(), 'status' => SerialUnit::STATUS_COMPLETED]);
        $bad = SerialUnit::factory()->create([...$attrs, 'status' => SerialUnit::STATUS_SCRAPPED]);
        foreach ([$good, $bad] as $i => $unit) {
            $card = DB::table('execution_cards')->insertGetId([...$attrs, 'release_id' => $release, 'ordinal' => $i + 1,
                'serial_unit_id' => $unit->id, 'created_at' => now(), 'completed_at' => $i === 0 ? now() : null]);
        }
        DB::table('execution_scrap_decisions')->insert(['original_card_id' => $card, 'approval_reference' => 'QA-SCRAP',
            'approved_by_name' => '质量主管', 'approved_on' => today(), 'reason' => '壳体变形', 'created_at' => now()]);
        $material = Material::factory()->create(['unit_price' => 2, 'price_currency' => 'CNY']);
        $lot = MaterialLot::factory()->create(['material_id' => $material->id]);
        $part = ['identifier' => $lot->lot_number, 'material_id' => $material->id, 'material_lot_id' => $lot->id,
            'quantity' => 2, 'bound_at' => now()];
        $good->components()->create($part);
        $bad->components()->create([...$part, 'unbound_at' => now(), 'restores_lot_quota' => true]);
        $entry = ['material_id' => $material->id, 'material_revision' => null, 'work_order_id' => $order->id,
            'serial_unit_id' => $good->id, 'category' => 'consumable', 'uom' => 'pcs'];
        $warehouse = app(LinesideWarehouseService::class)->resolveForLine($order->line);
        app(LinesideLedger::class)->post($warehouse, [
            [...$entry, 'movement_type' => 'consumable_backflush', 'quantity_delta' => '-0.5000', 'idempotency_key' => 'used'],
            [...$entry, 'movement_type' => 'component_bind', 'category' => 'main_material', 'quantity_delta' => -2, 'idempotency_key' => 'binding'],
        ]);
        $shift = app(ShiftHandoverCalculator::class)->compute($order->line_id);
        $this->assertSame(2, $shift['produced_qty']);
        $this->assertSame(1, $shift['scrap_qty']);
        $this->assertSame(1, $shift['good_qty']);
        $this->assertSame(1, $shift['packed_qty']);
        $day = today()->toDateString();
        $this->getJson("/api/mes/v1/quality/analytics/overview?from=$day&to=$day")->assertOk()
            ->assertJsonPath('data.fpy.scrapped_units', 1)->assertJsonPath('data.fpy.daily_trend.0.scrap_qty', 1)
            ->assertJsonPath('data.scrap.total_qty', 1)->assertJsonPath('data.scrap.by_reason.0.name', '壳体变形');
        CurrencyRegistry::save('CNY');
        $erp = app(WorkOrderSettlementPresenter::class)->sections($order, ['scrap', 'consumption', 'costs']);
        $this->assertEquals(1, $erp['scrap']['total_qty']);
        $this->assertSame('壳体变形', $erp['scrap']['entries'][0]['reason']['name']);
        $this->assertCount(1, $erp['consumption']);
        $this->assertSame(2.5, $erp['consumption'][0]['consumed_qty']);
        $this->assertSame([['lot_number' => $lot->lot_number, 'quantity' => 2.0]], $erp['consumption'][0]['lots']);
        $this->assertSame('CNY', $erp['costs']['currency']);
        $this->assertFalse($erp['costs']['mixed_currency']);
        $this->assertEquals(5, $erp['costs']['materials']['total']);
        CurrencyRegistry::save('PLN');
        $pln = app(WorkOrderSettlementPresenter::class)->sections($order, ['costs']);
        $this->assertSame('PLN', $pln['costs']['currency']);
        $this->assertTrue($pln['costs']['mixed_currency']);
        CurrencyRegistry::save('EUR');
        $configured = app(WorkOrderSettlementPresenter::class)->sections($order, ['costs']);
        $this->assertSame('EUR', $configured['costs']['currency']);
        $this->assertTrue($configured['costs']['mixed_currency']);
    }
}
