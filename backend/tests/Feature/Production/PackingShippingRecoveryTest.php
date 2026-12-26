<?php

namespace Tests\Feature\Production;

use App\Enums\PalletStatus;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Issue;
use App\Models\Line;
use App\Models\Pallet;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\Shift;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentScan;
use App\Models\StationTerminal;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\WallboardService;
use App\Services\Logistics\ShipmentLoadingService;
use App\Services\Packaging\UnitPackingService;
use App\Services\Traceability\BindingException;
use App\Services\Traceability\SerialTraceService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Services\Warehouse\StockDocumentService;
use App\Services\Warehouse\WarehouseStockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class PackingShippingRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private Workstation $station;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->station = $this->fixture['stations'][0];
        $this->station->update(['execution_capacity' => 4]);
        $this->operator = $this->fixture['users']['operator'];
    }

    public function test_order_bench_keeps_open_cartons_and_only_detaches_empty_cartons_on_close(): void
    {
        [$unit] = $this->units('BOX-01');
        $path = $this->path($unit);
        DB::table('system_settings')->updateOrInsert(['key' => 'pallet_stock_documents'], ['value' => json_encode('draft')]);
        $this->actingAs($this->operator);
        $pallet = $this->postJson("$path/pallets")->assertCreated()->json('data.container.id');
        $box = $this->postJson("$path/cartons", ['pallet_id' => $pallet])->assertCreated()->json('data.container.id');
        $this->postJson("$path/pack", ['carton_id' => $box])->assertOk()->assertJsonPath('data.package.pallet_id', $pallet);
        $empty = $this->postJson("$path/cartons", ['pallet_id' => $pallet])->assertCreated()->json('data.container.id');
        $this->assertDatabaseHas('unit_cartons', ['id' => $box, 'active_by_id' => null, 'active_workstation_id' => $this->station->id]);
        $this->postJson("$path/cartons/$box/discard")->assertUnprocessable();
        $this->postJson("$path/pallets/$pallet/close")->assertConflict();
        $this->assertSame($pallet, UnitCarton::findOrFail($empty)->pallet_id);

        $unused = $this->postJson("$path/cartons", ['pallet_id' => $pallet])->assertCreated()->json('data.container.id');
        $this->postJson("$path/cartons/$unused/discard")->assertOk()->assertJsonCount(2, 'data.cartons');
        $this->assertDatabaseHas('unit_cartons', ['id' => $unused, 'status' => UnitCarton::STATUS_CANCELLED,
            'pallet_id' => null, 'active_by_id' => null, 'active_workstation_id' => null, 'activated_at' => null]);
        $this->postJson("$path/cartons/$unused/discard")->assertUnprocessable();
        $this->postJson("$path/cartons/$unused/pallet", ['pallet_id' => $pallet])->assertConflict();
        $this->postJson("$path/cartons/$box/close")->assertOk();
        $this->postJson("$path/pallets/$pallet/close")->assertOk()->assertJsonPath('data.package.state', 'sealed');
        $this->assertDatabaseHas('unit_cartons', ['id' => $empty, 'pallet_id' => null, 'active_by_id' => null,
            'active_workstation_id' => null, 'activated_at' => null]);
        $this->assertDatabaseMissing('stock_documents', ['pallet_id' => $pallet]);
        $loading = app(ShipmentLoadingService::class);
        $code = UnitCarton::findOrFail($unused)->carton_no;
        $shipment = $loading->create(['shipment_no' => 'CANCELLED-BOX'], [['identifier' => $code]]);
        $this->assertSame(ShipmentScan::RESULT_BLOCKED, $loading->scan($shipment, $code, $this->operator)->result);
    }

    public function test_reversal_unlocks_unpack_and_repack_but_loaded_units_cannot_be_reversed_or_unpacked(): void
    {
        [$unit] = $this->units('RECOVER-01');
        $path = $this->path($unit);
        $this->actingAs($this->operator);
        $box = $this->postJson("$path/cartons")->assertCreated()->json('data.container.id');
        $this->postJson("$path/pack", ['carton_id' => $box])->assertOk();
        $this->postJson("$path/cartons/$box/close")->assertOk();
        $receipt = app(FinishedGoodsService::class)->storePackage($unit->fresh(), $this->bin('FINISHED')->code, $this->operator);
        $this->assertSame(StockDocument::STATUS_POSTED, $receipt->fresh()->status);
        $this->postJson("$path/unpack", ['reason' => '  '])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("$path/unpack", ['reason' => '返修'])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '请先撤销成品入库，再移出包装容器。');

        $carton = UnitCarton::findOrFail($box);
        $shipment = Shipment::factory()->loading()->create();
        $item = $shipment->items()->create(['unit_type' => ShipmentItem::TYPE_CARTON, 'carton_id' => $box,
            'identifier' => $carton->carton_no, 'loaded_at' => now()]);
        $stock = app(StockDocumentService::class);
        $this->reject(fn () => $stock->cancel($receipt, $this->operator), '卸下');
        $this->assertDatabaseHas('execution_stock_units', ['stock_document_id' => $receipt->id]);
        $item->update(['loaded_at' => null]);
        $stock->cancel($receipt, $this->operator, '返修');
        $this->assertDatabaseMissing('execution_stock_units', ['stock_document_id' => $receipt->id]);
        $this->assertNotNull($unit->fresh()->packed_at);
        $item->update(['loaded_at' => now()]);
        $this->postJson("$path/unpack", ['reason' => '返修'])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '请先从发运装车单卸下后再移出容器。');
        app(ShipmentLoadingService::class)->cancel($shipment);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson("$path/unpack", ['reason' => '返修'], $key)->assertOk()->assertJsonPath('data.package.state', 'unassigned');
        $this->postJson("$path/unpack", ['reason' => '返修'], $key)->assertOk();
        $this->postJson("$path/unpack", ['reason' => '返修'])->assertUnprocessable();
        $this->assertSame(0, $carton->refresh()->qty);
        $this->assertSame(UnitCarton::STATUS_CLOSED, $carton->status);
        $this->assertNull($unit->refresh()->packed_at);
        $history = $unit->history()->where('parameters->event', 'unpacked')->sole();
        $this->assertSame($carton->carton_no, $history->parameters['carton_no']);
        $this->assertSame('返修', $history->notes);
        $this->postJson("$path/pack")->assertOk()->assertJsonPath('data.package.state', 'open');
    }

    public function test_multi_unit_receipt_reverses_together_only_when_all_packages_are_unloaded_and_unshipped(): void
    {
        $this->actingAs($this->operator);
        [$first, $second] = $this->units('BATCH-A', 'BATCH-B');
        $order = $first->workOrder;
        $bin = $this->bin('BATCH-RECEIPT');
        $stock = app(StockDocumentService::class);
        $balance = fn () => app(WarehouseStockService::class)->available([
            'warehouse_id' => $bin->warehouse_id, 'product_type_id' => $order->product_type_id,
        ]);
        $receipt = $stock->createDraft([
            'type' => StockDocument::TYPE_PRODUCT_RECEIPT, 'warehouse_id' => $bin->warehouse_id, 'work_order_id' => $order->id,
            'lines' => [['product_type_id' => $order->product_type_id, 'quantity' => 2, 'unit_of_measure' => 'pcs']],
        ], $this->operator);
        // Container IDs run opposite to card IDs. The second unit only links to its pallet through the carton.
        foreach ([$second, $first] as $unit) {
            $pallet = Pallet::create(['work_order_id' => $order->id, 'qty' => 1, 'status' => PalletStatus::Closed]);
            $carton = UnitCarton::factory()->closed()->create(['work_order_id' => $order->id, 'pallet_id' => $pallet->id, 'qty' => 1]);
            $unit->update(['status' => SerialUnit::STATUS_COMPLETED, 'packed_at' => now(),
                'carton_id' => $carton->id, 'pallet_id' => $unit->is($first) ? $pallet->id : null]);
            $card = Execution::card($unit);
            DB::table('execution_cards')->where('id', $card->id)->update(['completed_at' => now()]);
            DB::table('execution_stock_units')->insert(['card_id' => $card->id, 'stock_document_id' => $receipt->id, 'location_id' => $bin->id]);
        }
        $receipt = $stock->post($receipt, $this->operator);
        $this->assertSame(2.0, $balance());

        $loaded = $second->carton->pallet;
        $item = Shipment::factory()->loading()->create()->items()->create([
            'unit_type' => ShipmentItem::TYPE_PALLET, 'pallet_id' => $loaded->id, 'identifier' => $loaded->pallet_no, 'loaded_at' => now(),
        ]);
        $this->reject(fn () => $stock->cancel($receipt, $this->operator), '卸下');
        $this->assertSame(2, DB::table('execution_stock_units')->where('stock_document_id', $receipt->id)->count());
        $this->assertSame(2.0, $balance());

        $item->update(['loaded_at' => null]);
        $second->update(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $this->reject(fn () => $stock->cancel($receipt, $this->operator), '已发运');
        $this->assertSame(StockDocument::STATUS_POSTED, $receipt->fresh()->status);
        $this->assertSame(2, DB::table('execution_stock_units')->where('stock_document_id', $receipt->id)->count());
        $this->assertSame(2.0, $balance());

        $second->update(['status' => SerialUnit::STATUS_COMPLETED, 'shipped_at' => null]);
        $locks = [];
        DB::listen(function ($query) use (&$locks) {
            if (preg_match('/from "(unit_cartons|pallets|serial_units|warehouse_stocks)".*(for (?:no key )?update)\b/i', $query->sql, $match)) {
                $locks[] = [$match[1], strtolower($match[2])];
            }
        });
        $this->assertSame(StockDocument::STATUS_CANCELLED, $stock->cancel($receipt, $this->operator)->status);
        if (DB::getDriverName() === 'pgsql') {
            $this->assertSame([
                ['unit_cartons', 'for update'],
                ['pallets', 'for update'],
                ['serial_units', 'for no key update'],
                ['warehouse_stocks', 'for update'],
            ], array_slice($locks, 0, 4));
        }
        $this->assertDatabaseMissing('execution_stock_units', ['stock_document_id' => $receipt->id]);
        $this->assertSame(0.0, $balance());
        $stock->cancel($receipt, $this->operator);
        $this->assertSame(0.0, $balance());
    }

    public function test_scrap_rechecks_a_stale_unit_and_decrements_its_carton_and_indirect_pallet_only_once(): void
    {
        $this->actingAs($this->operator);
        $order = WorkOrder::factory()->inProgress()->create(['line_id' => $this->station->line_id]);
        $pallet = Pallet::create(['work_order_id' => $order->id, 'qty' => 2, 'status' => PalletStatus::Closed]);
        $carton = UnitCarton::factory()->closed()->create(['work_order_id' => $order->id, 'pallet_id' => $pallet->id, 'qty' => 2]);
        $unit = SerialUnit::factory()->create(['work_order_id' => $order->id]);
        SerialUnit::whereKey($unit->id)->update(['status' => SerialUnit::STATUS_COMPLETED, 'packed_at' => now(), 'carton_id' => $carton->id]);
        $other = SerialUnit::factory()->create(['work_order_id' => $order->id, 'status' => SerialUnit::STATUS_COMPLETED,
            'packed_at' => now(), 'carton_id' => $carton->id, 'pallet_id' => $pallet->id]);
        $other->history()->create(['parameters' => ['event' => 'test'], 'result' => 'pass', 'processed_at' => now()]);

        $trace = app(SerialTraceService::class);
        $this->assertSame(SerialUnit::STATUS_SCRAPPED, $trace->scrapUnit($unit, $this->operator, '外壳开裂')->status);
        $trace->scrapUnit($unit, $this->operator, '重复提交');
        $this->assertSame(1, $carton->refresh()->qty);
        $this->assertSame(1, $pallet->refresh()->qty);
        $this->assertSame(Pallet::QUALITY_PASS, $pallet->quality_status);
        $history = $unit->history()->where('parameters->event', 'scrapped')->sole();
        $this->assertSame($carton->carton_no, $history->parameters['carton_no']);
        $this->assertSame($pallet->pallet_no, $history->parameters['pallet_no']);
        $this->assertSame('外壳开裂', $history->notes);

        SerialUnit::whereKey($other->id)->update(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        try {
            $trace->scrapUnit($other, $this->operator, '发运后误报废');
            $this->fail('已发运整机不应被报废。');
        } catch (BindingException) {
            $this->assertSame(SerialUnit::STATUS_SHIPPED, $other->fresh()->status);
            $this->assertSame(1, $carton->fresh()->qty);
            $this->assertSame(1, $pallet->fresh()->qty);
        }
    }

    public function test_scrap_can_be_removed_without_reducing_the_count_twice_or_bypassing_shipment_limits(): void
    {
        $this->actingAs($this->operator);
        $order = WorkOrder::factory()->inProgress()->create(['line_id' => $this->station->line_id]);
        $pallet = Pallet::create(['work_order_id' => $order->id, 'qty' => 2, 'status' => PalletStatus::Closed]);
        $carton = UnitCarton::factory()->closed()->create(['work_order_id' => $order->id, 'pallet_id' => $pallet->id, 'qty' => 2]);
        [$scrap, $good] = SerialUnit::factory()->count(2)->create(['work_order_id' => $order->id,
            'status' => SerialUnit::STATUS_COMPLETED, 'carton_id' => $carton->id, 'pallet_id' => $pallet->id, 'packed_at' => now()]);
        $good->history()->create(['parameters' => ['event' => 'test'], 'result' => 'pass', 'processed_at' => now()]);
        $packing = app(UnitPackingService::class);
        app(SerialTraceService::class)->scrapUnit($scrap, $this->operator, '报废');
        $this->assertSame(1, $pallet->refresh()->qty);
        $this->assertSame(1, $carton->refresh()->qty);
        $this->reject(fn () => $packing->unpackUnit($scrap, $this->operator, ' '), '必须填写原因');
        $removed = $packing->unpackUnit($scrap, $this->operator, '清理报废件', $this->station->id);
        $this->assertSame(SerialUnit::STATUS_SCRAPPED, $removed->status);
        $this->assertNull($removed->pallet_id);
        $this->assertNull($removed->carton_id);
        $this->assertSame(1, $pallet->refresh()->qty);
        $this->assertSame(1, $carton->refresh()->qty);
        $this->assertSame(Pallet::QUALITY_PASS, $pallet->quality_status);
        $pallet->update(['status' => PalletStatus::Shipped]);
        $this->assertSame(SerialUnit::STATUS_SHIPPED, $good->fresh()->status);
        $this->reject(fn () => $packing->unpackUnit($good, $this->operator, '返修'), '已发运');
    }

    public function test_attaching_a_carton_after_scrap_keeps_the_link_without_counting_the_scrap_again(): void
    {
        $this->actingAs($this->operator);
        $order = WorkOrder::factory()->inProgress()->create(['line_id' => $this->station->line_id]);
        $carton = UnitCarton::factory()->closed()->create(['work_order_id' => $order->id, 'qty' => 2]);
        [$scrap] = SerialUnit::factory()->count(2)->create(['work_order_id' => $order->id,
            'status' => SerialUnit::STATUS_COMPLETED, 'carton_id' => $carton->id, 'packed_at' => now()]);
        app(SerialTraceService::class)->scrapUnit($scrap, $this->operator, '报废');
        $pallet = Pallet::create(['work_order_id' => $order->id, 'qty' => 0, 'status' => PalletStatus::Open]);
        $packing = app(UnitPackingService::class);
        $packing->assignCartonToPallet($carton, $pallet, $this->operator);
        $this->assertSame($pallet->id, $scrap->fresh()->pallet_id);
        $this->assertSame(1, $pallet->fresh()->qty);
        $packing->unpackUnit($scrap, $this->operator, '移出报废件');
        $this->assertSame(1, $pallet->fresh()->qty);
        $this->assertSame(1, $carton->fresh()->qty);
    }

    public function test_quarantine_and_split_location_receipts_are_rejected_before_posting(): void
    {
        [$one, $two] = $this->units('SIBLING-A', 'SIBLING-B');
        $this->actingAs($this->operator);
        $path = $this->path($one);
        $box = $this->postJson("$path/cartons")->assertCreated()->json('data.container.id');
        foreach ([$one, $two] as $unit) {
            $this->postJson($this->path($unit).'/pack', ['carton_id' => $box])->assertOk();
        }
        $this->postJson("$path/cartons/$box/close")->assertOk();
        $goods = app(FinishedGoodsService::class);
        $quarantine = $this->bin('ISOLATED', true);
        $this->reject(fn () => $goods->store($one->fresh(), $quarantine->code, $this->operator), '成品库位');
        $this->assertDatabaseCount('execution_stock_units', 0);
        $bin = $this->bin('FINISHED-A');
        $goods->store($one->fresh(), $bin->code, $this->operator);
        $other = $this->bin('FINISHED-B');
        $this->reject(fn () => $goods->storePackage($two->fresh(), $other->code, $this->operator), '其他库位');
        $this->assertDatabaseCount('execution_stock_units', 1);
        $goods->storePackage($two->fresh(), $bin->code, $this->operator);
        $this->assertSame(2, DB::table('execution_stock_units')->where('location_id', $bin->id)->count());
    }

    public function test_station_batch_and_access_boundaries_are_enforced(): void
    {
        [$unit] = $this->units('GUARDS-01');
        $path = $this->path($unit);
        $this->postJson("$path/unpack", ['reason' => '返修'])->assertUnauthorized();
        $viewer = User::factory()->create(['account_type' => 'user', 'tenant_id' => $this->operator->tenant_id]);
        $this->actingAs($viewer)->postJson("$path/unpack", ['reason' => '返修'])->assertForbidden();
        $viewer->givePermissionTo(Execution::OPERATE);
        $this->postJson("$path/unpack", ['reason' => '返修'])->assertNotFound();
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->operator);
        $foreign = UnitCarton::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'work_order_id' => $unit->work_order_id]);
        $this->postJson("$path/cartons/$foreign->id/discard")->assertNotFound();
        $other = $this->fixture['stations'][1];
        $box = UnitCarton::factory()->create(['work_order_id' => $unit->work_order_id, 'active_workstation_id' => $other->id]);
        $this->postJson("$path/pack", ['carton_id' => $box->id, 'station_id' => $this->station->id])->assertConflict();
        $box->update(['active_workstation_id' => $this->station->id]);
        $this->postJson("$path/pack", ['carton_id' => $box->id])->assertOk();
        $pallet = $this->postJson("$path/pallets")->assertCreated()->json('data.container.id');
        $batch = Batch::factory()->create(['work_order_id' => $unit->work_order_id]);
        SerialUnit::factory()->create(['work_order_id' => $unit->work_order_id, 'batch_id' => $batch->id, 'carton_id' => $box->id]);
        $this->postJson("$path/cartons/$box->id/pallet", ['pallet_id' => $pallet])->assertConflict()
            ->assertJsonPath('message', '同一托盘仅限混装同一批次的成品。');
        $this->assertNull($box->fresh()->pallet_id);
        $this->assertSame(0, Pallet::findOrFail($pallet)->qty);

        $card = Execution::card($unit);
        app(StationAssignments::class)->interrupt($card);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->fixture['users']['quality'])->postJson("$path/unpack", ['reason' => '质量复核'])->assertOk();
        $this->assertNull($unit->fresh()->carton_id);
        $this->assertDatabaseMissing('execution_station_claims', ['card_id' => $card->id, 'released_at' => null]);
    }

    public function test_shift_support_covers_terminal_cartons_recovery_labels_and_storage_until_expiry(): void
    {
        [$unit] = $this->units('SHIFT-PACK');
        $bin = $this->bin('SHIFT-BIN');
        $admin = User::factory()->admin()->create(['account_type' => 'user']);
        $this->operator->lines()->detach();
        app(StationBadgeAccess::class)->assign($admin, $this->operator->id, '70003201');
        Shift::create(['line_id' => $this->station->line_id, 'name' => '支援班', 'code' => 'PACK-SUP',
            'start_time' => '08:00', 'end_time' => '10:10', 'is_active' => true]);
        app(ShiftSupport::class)->grant($admin, $this->station->line_id, $this->operator->id, '包装工位支援');
        $token = bin2hex(random_bytes(32));
        StationTerminal::create(['workstation_id' => $this->station->id, 'tenant_id' => $this->operator->tenant_id,
            'token_hash' => hash('sha256', $token), 'bound_at' => now()]);
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);
        $session = $this->postJson('/station-terminal/badge', ['code' => '70003201', 'revision' => 0, 'intent' => 'auto'])
            ->assertOk()->assertJsonPath('status', 'entered')->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $scan = fn () => $this->postJson('/station-terminal/scan', ['code' => $unit->serial_no, 'operation' => (string) Str::uuid()], $headers);
        $job = $scan()->assertOk()->assertJsonPath('status', 'started')->json('job');
        $focus = ['focus' => Arr::only($job, ['unit', 'step', 'cycle', 'release'])];
        $path = '/station-terminal/inline/packaging';
        $post = fn (string $action, array $body = []) => $this->postJson("$path/$action", $focus + $body, $headers);
        $pallet = $post('pallets')->assertCreated()->json('data.container.id');
        $carton = $post('cartons', ['pallet_id' => $pallet])->assertCreated()->json('data.container.id');
        $empty = $post('cartons', ['pallet_id' => $pallet])->assertCreated()->json('data.container.id');
        $unused = $post('cartons')->assertCreated()->json('data.container.id');
        $this->getJson("$path?unit=$unit->id", $headers)->assertOk()->assertJsonCount(3, 'data.cartons');
        $operation = ['operation' => (string) Str::uuid()];
        $post("cartons/$unused/discard", $operation)->assertOk()->assertJsonPath('data.discarded_carton_id', $unused);
        $post("cartons/$unused/discard", $operation)->assertOk();
        $pack = ['serial' => $unit->serial_no, 'carton_id' => $carton];
        $post('scan-unit', $pack)->assertOk();
        $post('unpack')->assertUnprocessable();
        $post('unpack', ['reason' => '重新核对'])->assertOk()->assertJsonPath('data.package.state', 'unassigned');
        $post('scan-unit', $pack)->assertOk();
        $post("pallets/$pallet/close")->assertConflict();
        $post("cartons/$carton/close")->assertOk();
        $post("pallets/$pallet/close")->assertOk()->assertJsonPath('data.container.status', 'closed');
        $this->assertNull(UnitCarton::findOrFail($empty)->pallet_id);
        $this->get("$path/labels/carton/$carton/zpl", $headers)->assertOk();
        $post("labels/carton/$carton/result", ['status' => 'printed'])->assertOk();
        $this->travel(3)->seconds();
        $scan()->assertOk()->assertJsonPath('job.finish_requested', true);
        $post('put-away', ['bin' => $bin->code])->assertOk();
        $this->assertDatabaseHas('execution_stock_units', ['card_id' => Execution::card($unit)->id, 'location_id' => $bin->id]);
        $this->travel(10)->minutes();
        $this->getJson("$path?unit=$unit->id", $headers)->assertUnauthorized();
    }

    public function test_wallboard_uses_local_shift_for_utc_tests_and_filters_details_while_preserving_factory_totals(): void
    {
        config(['app.timezone' => 'Asia/Shanghai']);
        [$unit] = $this->units('BOARD-01');
        $card = Execution::card($unit);
        $line = $this->fixture['line'];
        $other = Line::factory()->create(['tenant_id' => $line->tenant_id, 'code' => 'BOARD-OTHER']);
        $order = WorkOrder::factory()->inProgress()->create(['line_id' => $other->id, 'process_snapshot' => []]);
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id]);
        DB::table('execution_holds')->insert(['batch_id' => $batch->id, 'kind' => 'quality', 'step_no' => 1,
            'reason' => '他线冻结', 'raised_by' => $this->operator->id, 'created_at' => now()]);
        Issue::factory()->create(['work_order_id' => $order->id, 'blocks_line' => false, 'blocks_work_order' => false]);
        $history = $unit->history()->create(['result' => 'fail', 'processed_at' => now(), 'parameters' => ['event' => 'test']]);
        DB::table('execution_tests')->insert(['card_id' => $card->id, 'history_id' => $history->id, 'step_no' => 1, 'cycle' => 1,
            'source' => 'file', 'run_key' => 'BOARD-TEST', 'verdict' => 'fail', 'tested_at' => '2026-12-09 23:30:00']);
        $board = app(WallboardService::class);
        $day = $board->snapshot($line->tenant_id, '2026-12-10', '白班', $line->id);
        $this->assertSame([$line->id], array_column($day['lines'], 'line_id'));
        $this->assertSame(1, $day['lines'][0]['evaluated_units']);
        $this->assertSame(0.0, $day['lines'][0]['first_pass_yield_pct']);
        $this->assertSame([], $day['holds']);
        $this->assertSame([], $day['alerts']);
        $this->assertSame(2, $day['summary']['line_count']);
        $this->assertSame(1, $day['summary']['active_holds_count']);
        $this->assertSame(1, $day['summary']['active_alerts_count']);
        $night = $board->snapshot($line->tenant_id, '2026-12-09', '夜班', $line->id);
        $this->assertSame(0, $night['lines'][0]['evaluated_units']);
        $otherPanel = $board->snapshot($line->tenant_id, '2026-12-10', '白班', $other->id);
        $this->assertSame([$other->id], array_column($otherPanel['holds'], 'line_id'));
        $this->assertSame([$other->id], array_column($otherPanel['alerts'], 'line_id'));
        $this->assertSame($day['summary'], $otherPanel['summary']);

        $admin = User::factory()->admin()->create(['tenant_id' => $line->tenant_id]);
        $export = $this->actingAs($admin)->getJson('/api/mes/v1/wallboard/staffing/export-template?date=2026-12-10&locale=zh-CN')
            ->assertOk()->json('行');
        $this->assertEqualsCanonicalizing([$line->code, $other->code], array_column($export, '产线编码'));
    }

    public function test_internal_trace_includes_nested_components_and_loose_carton_pdf_is_serial_scoped(): void
    {
        $this->operator->givePermissionTo('view work orders');
        $this->actingAs($this->operator);
        $order = WorkOrder::factory()->create(['line_id' => $this->station->line_id]);
        $carton = UnitCarton::factory()->closed()->create(['work_order_id' => $order->id, 'shipped_at' => now(), 'qty' => 2]);
        [$unit, $sibling] = SerialUnit::factory()->count(2)->create(['work_order_id' => $order->id, 'carton_id' => $carton->id,
            'status' => SerialUnit::STATUS_SHIPPED, 'packed_at' => now(), 'shipped_at' => now()]);
        Shipment::factory()->confirmed()->create()->items()->create(['unit_type' => ShipmentItem::TYPE_CARTON,
            'carton_id' => $carton->id, 'identifier' => $carton->carton_no, 'loaded_at' => now()]);
        $childOrder = WorkOrder::factory()->create(['line_id' => $this->station->line_id]);
        $child = SerialUnit::factory()->create(['work_order_id' => $childOrder->id]);
        SerialUnitComponent::create(['serial_unit_id' => $unit->id, 'identifier' => $child->serial_no,
            'component_serial_unit_id' => $child->id, 'bound_at' => now()]);
        SerialUnitComponent::create(['serial_unit_id' => $child->id, 'identifier' => 'NESTED-PART', 'bound_at' => now()]);
        $this->getJson('/api/mes/v1/trace/search?type=serial&q='.$unit->serial_no)->assertOk()
            ->assertJsonCount(2, 'data.materials')->assertJsonCount(1, 'data.material_tree')
            ->assertJsonPath('data.materials.1.identifier', 'NESTED-PART')
            ->assertJsonPath('data.material_tree.0.child_order_no', $childOrder->order_no)
            ->assertJsonPath('data.material_tree.0.children.0.identifier', 'NESTED-PART');

        $sales = User::factory()->create(['tenant_id' => $unit->tenant_id])->assignRole(ShippedUnitTrace::ROLE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($sales);
        $shipment = app(ShippedUnitTrace::class)->details($unit)['shipment'];
        $this->assertTrue($shipment['packing_list_available']);
        $this->assertSame('/after-sales/packing-list?serial='.$unit->serial_no, $shipment['packing_list_url']);
        $list = null;
        View::composer('packaging.pdf.packing-list', function ($view) use (&$list) {
            $list = $view->getData()['list'];
        });
        $this->get($shipment['packing_list_url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($carton->carton_no, $list['pallet']['pallet_no']);
        $this->assertSame(1, $list['totals']['units']);
        $this->assertSame([$unit->serial_no], array_column($list['cartons'][0]['units'], 'serial_no'));
        $this->assertStringNotContainsString($sibling->serial_no, Execution::json($list));
        $this->assertDatabaseCount('pallets', 0);
    }

    private function units(string ...$serials): array
    {
        $revision = $this->fixture['revisions']['A'];
        $station = $this->station->id;
        $step = ['id' => 'pack', 'number' => 1, 'name' => '包装', 'station' => $station, 'stations' => [$station],
            'critical' => false, 'timed' => false, 'test' => false, 'sop' => false, 'checks' => [], 'ipqc_every' => 0,
            'traveler' => ['pack_to_stock' => true],
            'actions' => [['kind' => 'pack_to_stock', 'id' => 'pack_to_stock', 'name' => '包装入库', 'parameters' => []]]];
        $order = WorkOrder::factory()->inProgress()->create([
            'line_id' => $this->station->line_id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => count($serials), 'planned_start_at' => null,
            'process_snapshot' => ['steps' => [['step_number' => 1, 'name' => '包装', 'workstation_id' => $station]]],
        ]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(),
            'plan' => Execution::json(['version' => 1, 'steps' => [$step], 'bom' => [], 'fqc' => ['外观']]),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'status' => WorkOrder::STATUS_IN_PROGRESS])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => count($serials)]);
        BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 1, 'workstation_id' => $station]);
        $units = [];
        foreach ($serials as $index => $serial) {
            $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id,
                'psn' => $serial, 'serial_no' => $serial, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
            DB::table('execution_cards')->insert(['work_order_id' => $order->id, 'release_id' => $release,
                'batch_id' => $batch->id, 'serial_unit_id' => $unit->id, 'ordinal' => $index + 1, 'created_at' => now(),
                'fqc_at' => now(), 'fqc_by' => $this->fixture['users']['fqc']->id]);
            $units[] = $unit;
        }

        return $units;
    }

    private function path(SerialUnit $unit): string
    {
        return "/api/mes/v1/orders/units/$unit->id/packaging";
    }

    private function bin(string $code, bool $quarantine = false): ReceivingLocation
    {
        return ReceivingLocation::create(['warehouse_id' => Warehouse::where('code', 'CDU-FG')->sole()->id,
            'name' => $code, 'code' => $code, 'is_active' => true, 'is_quarantine' => $quarantine]);
    }

    private function reject(callable $action, string $reason): void
    {
        try {
            $action();
            $this->fail('预期操作被拒绝。');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($reason, $exception->errors()['execution'][0]);
        }
    }
}
