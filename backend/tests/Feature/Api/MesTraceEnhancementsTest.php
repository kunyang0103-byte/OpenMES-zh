<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionMaterialVoucher;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\ShipmentItem;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedPackingList;
use App\Services\Traceability\ShippedUnitTrace;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MesTraceEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private const SEARCH = '/api/mes/v1/trace/search';

    private const AFTER_SALES = '/api/mes/v1/after-sales/unit?serial=';

    private int $tenantId;

    private User $issuer;

    private User $signer;

    private WorkOrder $order;

    private SerialUnit $unit;

    private CarbonImmutable $signedAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->tenantId = Tenant::factory()->create()->id;
        $this->issuer = User::factory()->create(['tenant_id' => $this->tenantId, 'name' => '发料员甲'])->givePermissionTo('view work orders');
        $this->signer = User::factory()->create(['tenant_id' => $this->tenantId, 'name' => '签收员乙']);
        $this->order = $this->makeOrder('WO-TRACE');
        $this->issuer->lines()->attach($this->order->line_id);
        $this->unit = SerialUnit::factory()->create([
            'tenant_id' => $this->tenantId, 'work_order_id' => $this->order->id, 'serial_no' => 'FG-TRACE',
            'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now(),
        ]);
        $this->signedAt = CarbonImmutable::now()->subDay()->startOfSecond();
    }

    public function test_carton_only_pallet_search_and_packing_list_use_business_codes_and_localized_html(): void
    {
        $pallet = Pallet::factory()->closed()->for($this->order)->create(['tenant_id' => $this->tenantId, 'pallet_no' => 'PL-TRACE']);
        $box = UnitCarton::factory()->closed()->create(['tenant_id' => $this->tenantId, 'pallet_id' => $pallet->id, 'carton_no' => 'CT-TRACE']);
        $this->unit->update(['carton_id' => $box->id, 'pallet_id' => null, 'packed_at' => now()]);
        $this->signInAs($this->issuer)->getJson(self::SEARCH.'?type=work_order&q=wo-trace')->assertOk()
            ->assertJsonPath('data.order.line_code', $this->order->line->code)
            ->assertJsonPath('data.units.0.order_no', 'WO-TRACE');
        $this->getJson(self::SEARCH.'?type=pallet&q=pl-trace')->assertOk()->assertJsonCount(1, 'data.units')
            ->assertJsonPath('data.units.0.sn', 'FG-TRACE')->assertJsonPath('data.units.0.order_no', 'WO-TRACE');
        $this->unit->history()->create(['result' => 'pass', 'processed_at' => now(), 'parameters' => ['event' => 'test', 'source' => 'device']]);
        $result = $this->getJson(self::SEARCH.'?type=serial&q=FG-TRACE')->assertOk()
            ->assertJsonPath('data.packing.carton', 'CT-TRACE')->assertJsonPath('data.packing.pallet', 'PL-TRACE')
            ->assertJsonPath('data.tests.0.source', 'device')->assertJsonPath('data.reworks', []);
        $this->assertMatchesRegularExpression('/T.*(Z|[+-]\\d{2}:\\d{2})$/', $result->json('data.tests.0.tested_at'));
        $packing = app(ShippedPackingList::class);
        $item = ShipmentItem::factory()->forPallet($pallet)->make(['tenant_id' => $this->tenantId, 'loaded_at' => now()]);
        $matches = new \ReflectionMethod($packing, 'matches');
        $this->assertTrue($matches->invoke($packing, $item, $this->unit->refresh()));
        $item->tenant_id = null;
        $this->assertFalse($matches->invoke($packing, $item, $this->unit));
        $html = (new \ReflectionMethod($packing, 'html'))->invoke($packing, [
            'serial' => 'FG-<TRACE>', 'shipment' => 'SHIP-01', 'shipped_at' => now()->toIso8601String(),
            'carton' => 'CT-TRACE', 'pallet' => 'PL-TRACE',
        ]);
        foreach (['出厂装箱单', '成品序列号', '发运单号', '发运时间', '托盘号', '箱号', '数量', 'FG-&lt;TRACE&gt;', 'Noto Sans CJK SC', 'DejaVu Sans'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $bytes = $packing->download($this->unit)->getContent();
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertSame($bytes, $packing->download($this->unit)->getContent());
        $this->issuer->lines()->detach();
        $this->getJson(self::SEARCH.'?type=pallet&q=pl-trace')->assertNotFound();
    }

    public function test_shipped_serial_separates_consumable_batches_from_installed_parts_and_redacts_after_sales(): void
    {
        $core = $this->lot('CORE');
        $this->bind($this->unit, $core);
        $this->issue($core, 'V-CORE', mode: 'factory_bind');
        $glue = $this->lot('GLUE');
        $transfer = $this->issue($glue, 'V-GLUE');
        $this->assertDatabaseHas('execution_transfers', ['id' => $transfer, 'written_off_qty' => 0.25]);
        $this->issue($glue, 'V-WAIT', signed: false);
        $this->issue($glue, 'V-CANCEL', cancelled: true);
        $this->issue($glue, 'V-DRAFT', posted: false);
        $this->issue($glue, 'V-OTHER', order: $this->makeOrder('WO-OTHER'));
        $afterSales = User::factory()->create(['tenant_id' => $this->tenantId])->assignRole(ShippedUnitTrace::ROLE);
        $afterSales->givePermissionTo('view work orders');
        $afterSales->lines()->attach($this->order->line_id);
        $search = self::SEARCH.'?q=FG-TRACE';
        $sales = self::AFTER_SALES.'FG-TRACE';
        $this->getJson($search)->assertUnauthorized();
        $this->getJson($sales)->assertUnauthorized();
        $this->signInAs($this->issuer)->getJson($search)->assertOk()->assertJsonPath('data.type', 'serial')
            ->assertJsonCount(1, 'data.materials')->assertJsonPath('data.materials.0.identifier', $core->lot_number)
            ->assertJsonCount(1, 'data.order_consumable_batches')
            ->assertJsonPath('data.order_consumable_batches.0.transfer_id', $transfer)
            ->assertJsonPath('data.order_consumable_batches.0.step_no', 10)
            ->assertJsonPath('data.order_consumable_batches.0.material_id', $glue->material_id)
            ->assertJsonPath('data.order_consumable_batches.0.material_code', 'GLUE')
            ->assertJsonPath('data.order_consumable_batches.0.material_name', $glue->material->name)
            ->assertJsonPath('data.order_consumable_batches.0.uom', '件')
            ->assertJsonPath('data.order_consumable_batches.0.lot_id', $glue->id)
            ->assertJsonPath('data.order_consumable_batches.0.lot_number', $glue->lot_number)
            ->assertJsonPath('data.order_consumable_batches.0.supplier_lot', $glue->supplier_lot_no)
            ->assertJsonPath('data.order_consumable_batches.0.supply_mode', 'factory_consumable')
            ->assertJsonPath('data.order_consumable_batches.0.qty_issued', 10)
            ->assertJsonPath('data.order_consumable_batches.0.qty_received', 8.1256)
            ->assertJsonPath('data.order_consumable_batches.0.qty_returned', 1.1255)
            ->assertJsonPath('data.order_consumable_batches.0.net_qty', 7.0001)
            ->assertJsonPath('data.order_consumable_batches.0.signed_at', $this->signedAt->toAtomString())
            ->assertJsonPath('data.order_consumable_batches.0.voucher_no', 'V-GLUE')
            ->assertJsonPath('data.order_consumable_batches.0.issued_by_name', $this->issuer->name)
            ->assertJsonPath('data.order_consumable_batches.0.signed_by_name', $this->signer->name);
        $this->getJson($sales)->assertForbidden();
        $this->signInAs($afterSales)->getJson($search)->assertForbidden();
        $this->getJson($sales)->assertOk()->assertJsonCount(1, 'data.materials')->assertJsonPath('data.materials.0.material', 'CORE')
            ->assertJsonCount(1, 'data.order_consumable_batches')
            ->assertJsonPath('data.order_consumable_batches.0.lot_number', $glue->lot_number)
            ->assertJsonPath('data.order_consumable_batches.0.net_qty', 7.0001)
            ->assertJsonMissingPath('data.order_consumable_batches.0.voucher_no')
            ->assertJsonMissingPath('data.order_consumable_batches.0.issued_by_name')
            ->assertJsonMissingPath('data.order_consumable_batches.0.signed_by_name');
        $this->unit->update(['status' => SerialUnit::STATUS_COMPLETED, 'shipped_at' => null]);
        $this->getJson($sales)->assertNotFound();
    }

    public function test_historical_consumable_flag_remains_traceable_after_soft_deletion_and_net_quantity_has_a_floor(): void
    {
        $lot = $this->lot('SEAL');
        $transfer = $this->issue($lot, 'V-OLD', mode: 'factory_bind');
        $row = DB::table('execution_transfers')->where('id', $transfer)->first();
        DB::table('execution_transfers')->where('id', $transfer)->update(['received_qty' => 1, 'returned_qty' => 1]);
        DB::table('execution_material_voucher_lines')->where('id', $row->voucher_line_id)->update(['is_consumable' => true, 'deleted_at' => now()]);
        DB::table('execution_material_vouchers')->where('voucher_no', 'V-OLD')->update(['deleted_at' => now()]);
        DB::table('stock_documents')->where('id', $row->stock_document_id)->update(['deleted_at' => now()]);
        DB::table('material_lots')->where('id', $lot->id)->update(['deleted_at' => now()]);
        DB::table('materials')->where('id', $lot->material_id)->update(['deleted_at' => now()]);
        $this->signInAs($this->issuer)->getJson(self::SEARCH.'?type=unit&q=FG-TRACE')->assertOk()->assertJsonPath('data.type', 'serial')
            ->assertJsonCount(1, 'data.order_consumable_batches')->assertJsonPath('data.order_consumable_batches.0.material_code', 'SEAL')
            ->assertJsonPath('data.order_consumable_batches.0.supply_mode', 'factory_consumable')
            ->assertJsonPath('data.order_consumable_batches.0.net_qty', 0);
        $this->assertSame([], app(ShippedUnitTrace::class)->orderConsumableBatches(SerialUnit::factory()->make()));
    }

    public function test_transfer_joins_reject_mismatched_tenants_and_do_not_expose_foreign_staff_names(): void
    {
        $lot = $this->lot('GASKET');
        $id = $this->issue($lot, 'V-GASKET');
        $transfer = DB::table('execution_transfers')->where('id', $id)->first();
        $foreign = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $trace = app(ShippedUnitTrace::class);
        $this->assertCount(1, $trace->orderConsumableBatches($this->unit));
        foreach ([
            'materials' => $lot->material_id, 'material_lots' => $lot->id, 'stock_documents' => $transfer->stock_document_id,
            'execution_material_voucher_lines' => $transfer->voucher_line_id,
            'execution_material_vouchers' => ExecutionMaterialVoucher::where('voucher_no', 'V-GASKET')->value('id'),
        ] as $table => $rowId) {
            DB::table($table)->where('id', $rowId)->update(['tenant_id' => $foreign->tenant_id]);
            $this->assertSame([], $trace->orderConsumableBatches($this->unit), $table);
            DB::table($table)->where('id', $rowId)->update(['tenant_id' => $this->tenantId]);
        }
        DB::table('execution_transfers')->where('id', $id)->update([
            'issued_by' => $foreign->id, 'signed_by' => $foreign->id, 'supplemented_qty' => 0.5,
        ]);
        $this->signInAs($this->issuer)->getJson(self::SEARCH.'?q=LOT-GASKET')->assertOk()
            ->assertJsonPath('data.order_issues.0.qty_received', 8.6256)
            ->assertJsonPath('data.order_issues.0.issued_by_name', null)->assertJsonPath('data.order_issues.0.signed_by_name', null);
        $this->getJson(self::SEARCH.'?q=FG-TRACE')->assertOk()->assertJsonPath('data.order_consumable_batches.0.net_qty', 7.5001)
            ->assertJsonPath('data.order_consumable_batches.0.issued_by_name', null)
            ->assertJsonPath('data.order_consumable_batches.0.signed_by_name', null);
    }

    public function test_consumable_lot_shows_visible_issues_and_only_signed_orders_units_in_both_search_modes(): void
    {
        $lot = $this->lot('TAPE');
        $transfer = $this->issue($lot, 'V-TAPE');
        $waiting = $this->makeOrder('WO-WAIT', $this->order->line_id);
        $hidden = $this->makeOrder('WO-HIDDEN');
        foreach ([$waiting, $hidden, $this->order] as $order) {
            SerialUnit::factory()->create(['tenant_id' => $this->tenantId, 'work_order_id' => $order->id]);
        }
        $this->issue($lot, 'V-WAIT', signed: false, order: $waiting);
        $this->issue($lot, 'V-HIDDEN', order: $hidden);
        $this->issue($lot, 'V-CANCEL', cancelled: true);
        $this->issue($lot, 'V-DRAFT', posted: false);
        $this->signInAs($this->issuer);
        foreach (['?type=lot&q=', '?q='] as $query) {
            $this->getJson(self::SEARCH.$query.$lot->lot_number)->assertOk()->assertJsonPath('data.type', 'lot')
                ->assertJsonPath('data.lot.material_code', 'TAPE')->assertJsonPath('data.lot.material_name', $lot->material->name)
                ->assertJsonPath('data.lot.tracking_type', 'batch')->assertJsonCount(0, 'data.where_used')
                ->assertJsonCount(2, 'data.order_issues')->assertJsonPath('data.order_issues.0.transfer_id', $transfer)
                ->assertJsonPath('data.order_issues.0.work_order_id', $this->order->id)
                ->assertJsonPath('data.order_issues.0.order_no', $this->order->order_no)
                ->assertJsonPath('data.order_issues.0.order_status', $this->order->status)
                ->assertJsonPath('data.order_issues.0.product_code', $this->order->productType->code)
                ->assertJsonPath('data.order_issues.0.product_name', $this->order->productType->name)
                ->assertJsonPath('data.order_issues.0.voucher_no', 'V-TAPE')->assertJsonPath('data.order_issues.0.step_no', 10)
                ->assertJsonPath('data.order_issues.0.supply_mode', 'factory_consumable')
                ->assertJsonPath('data.order_issues.0.qty_issued', 10)->assertJsonPath('data.order_issues.0.qty_received', 8.1256)
                ->assertJsonPath('data.order_issues.0.qty_returned', 1.1255)
                ->assertJsonPath('data.order_issues.0.signed_at', $this->signedAt->toAtomString())
                ->assertJsonPath('data.order_issues.0.issued_by_name', $this->issuer->name)
                ->assertJsonPath('data.order_issues.0.signed_by_name', $this->signer->name)
                ->assertJsonPath('data.order_issues.0.unit_count', 2)
                ->assertJsonPath('data.order_issues.1.order_no', $waiting->order_no)
                ->assertJsonPath('data.order_issues.1.signed_at', null)->assertJsonPath('data.order_issues.1.qty_received', 0)
                ->assertJsonCount(2, 'data.order_units')->assertJsonPath('data.order_units.0.sn', $this->unit->serial_no)
                ->assertJsonPath('data.order_units.1.order_no', $this->order->order_no)
                ->assertJsonMissing(['order_no' => $hidden->order_no]);
        }
    }

    public function test_batch_binding_identifier_does_not_override_lot_detection_or_duplicate_a_unit(): void
    {
        $lot = $this->lot('PUMP');
        $this->issue($lot, 'V-PUMP', mode: 'factory_bind');
        $second = SerialUnit::factory()->create(['tenant_id' => $this->tenantId, 'work_order_id' => $this->order->id]);
        $this->signInAs($this->issuer);
        $url = self::SEARCH.'?q='.$lot->lot_number;
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.order_units');
        $binding = $this->bind($this->unit, $lot);
        $this->getJson($url)->assertOk()->assertJsonPath('data.type', 'lot')
            ->assertJsonPath('data.where_used.0.binding_id', $binding->id)->assertJsonPath('data.where_used.0.identifier', $lot->lot_number)
            ->assertJsonPath('data.where_used.0.captured_tracking_type', 'batch')
            ->assertJsonPath('data.where_used.0.unit.sn', $this->unit->serial_no)
            ->assertJsonPath('data.order_issues.0.supply_mode', 'factory_bind')->assertJsonCount(0, 'data.order_units');
        $transfer = $this->issue($lot, 'V-SHARED', mode: 'factory_bind');
        $lineId = DB::table('execution_transfers')->where('id', $transfer)->value('voucher_line_id');
        DB::table('execution_material_voucher_lines')->where('id', $lineId)->update(['is_consumable' => true]);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.where_used')
            ->assertJsonPath('data.order_issues.1.supply_mode', 'factory_consumable')
            ->assertJsonCount(1, 'data.order_units')->assertJsonPath('data.order_units.0.id', $second->id);
    }

    public function test_lot_detection_normalizes_case_and_spaces_only_after_exact_lookup(): void
    {
        $lot = $this->lot('RELAY');
        $this->bind($this->unit, $lot);
        $this->signInAs($this->issuer);
        foreach (['?q=lot-relay', '?q=Lot-%20Re%20lay', '?type=lot&q=lot-re%20lay'] as $query) {
            $this->getJson(self::SEARCH.$query)->assertOk()->assertJsonPath('data.type', 'lot')
                ->assertJsonPath('data.lot.id', $lot->id)->assertJsonPath('data.where_used.0.identifier', $lot->lot_number);
        }
        $exact = MaterialLot::factory()->create([
            'tenant_id' => $this->tenantId, 'material_id' => $lot->material_id, 'lot_number' => 'LOT-RE LAY',
        ]);
        $this->getJson(self::SEARCH.'?q=LOT-RE%20LAY')->assertOk()->assertJsonPath('data.lot.id', $exact->id);
    }

    public function test_order_units_are_capped_without_truncating_the_reported_unit_count(): void
    {
        $lot = $this->lot('BULK');
        $this->issue($lot, 'V-BULK');
        foreach (array_chunk(range(1, 500), 100) as $numbers) {
            DB::table('serial_units')->insert(array_map(fn (int $number) => [
                'tenant_id' => $this->tenantId, 'work_order_id' => $this->order->id,
                'serial_no' => 'BULK-'.$number, 'status' => SerialUnit::STATUS_IN_PRODUCTION,
            ], $numbers));
        }
        $this->signInAs($this->issuer)->getJson(self::SEARCH.'?q='.$lot->lot_number)->assertOk()
            ->assertJsonPath('data.order_issues.0.unit_count', 501)->assertJsonCount(500, 'data.order_units')
            ->assertJsonPath('data.order_units.0.sn', 'FG-TRACE')->assertJsonPath('data.order_units.499.sn', 'BULK-499');
    }

    public function test_numeric_zero_is_a_valid_serial_and_component_identifier(): void
    {
        $this->unit->update(['serial_no' => '0']);
        $this->signInAs($this->issuer)->getJson(self::SEARCH.'?type=serial&q=0')->assertOk()
            ->assertJsonPath('data.unit.sn', '0')->assertJsonFragment(['aliases' => ['0']]);
        $this->unit->update(['serial_no' => 'FG-TRACE']);
        $lot = $this->lot('PUMP', 'serial');
        $part = $this->receivedPart($lot);
        $part->update(['serial_no' => '0']);
        $this->bind($this->unit, $lot, $part);
        $this->getJson(self::SEARCH.'?type=component_sn&q=0')->assertOk()->assertJsonPath('data.component.identifier', '0');
    }

    public function test_component_search_follows_receipt_removal_and_reinstallation_by_serial_or_psn(): void
    {
        $lot = $this->lot('MOTOR', 'serial');
        $part = $this->receivedPart($lot);
        $this->signInAs($this->issuer);
        $this->getJson(self::SEARCH.'?q=part-01')->assertOk()->assertJsonPath('data.type', 'component_sn')
            ->assertJsonPath('data.component.identifier', $part->serial_no)->assertJsonPath('data.component.status', 'received_unbound')
            ->assertJsonPath('data.component.material_id', $lot->material_id)->assertJsonPath('data.component.material_code', 'MOTOR')
            ->assertJsonPath('data.component.material_name', $lot->material->name)->assertJsonPath('data.component.tracking_type', 'serial')
            ->assertJsonPath('data.component.captured_tracking_type', null)->assertJsonPath('data.component.material_tracking_type', 'serial')
            ->assertJsonPath('data.component.lot_id', $lot->id)->assertJsonPath('data.component.lot_number', $lot->lot_number)
            ->assertJsonPath('data.component.supplier_lot', $lot->supplier_lot_no)->assertJsonCount(0, 'data.bindings');

        $station = Workstation::factory()->create(['line_id' => $this->order->line_id]);
        $batch = Batch::factory()->create(['work_order_id' => $this->order->id]);
        $step = BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 10]);
        $binding = $this->bind($this->unit, $lot, $part, ['workstation_id' => $station->id, 'batch_step_id' => $step->id]);
        foreach (['?q=PART-01', '?type=component_sn&q=part-%2001', '?type=component&q=PSN-01', '?type=part_sn&q=PART-01'] as $query) {
            $this->getJson(self::SEARCH.$query)->assertOk()->assertJsonPath('data.type', 'component_sn')
                ->assertJsonPath('data.component.identifier', $part->serial_no)->assertJsonPath('data.component.status', 'bound')
                ->assertJsonPath('data.component.captured_tracking_type', 'serial')->assertJsonPath('data.bindings.0.captured_tracking_type', 'serial')
                ->assertJsonPath('data.component.lot_number', $lot->lot_number)->assertJsonPath('data.component.material_code', 'MOTOR')
                ->assertJsonCount(1, 'data.bindings')->assertJsonPath('data.bindings.0.binding_id', $binding->id)
                ->assertJsonPath('data.bindings.0.identifier', $part->serial_no)->assertJsonPath('data.bindings.0.unit.sn', $this->unit->serial_no)
                ->assertJsonPath('data.bindings.0.order_no', $this->order->order_no)->assertJsonPath('data.bindings.0.step_no', 10)
                ->assertJsonPath('data.bindings.0.workstation_name', $station->name)
                ->assertJsonPath('data.bindings.0.bound_by_name', $this->signer->name)
                ->assertJsonPath('data.bindings.0.quantity', '1.0000')->assertJsonPath('data.bindings.0.removed', false);
        }
        $binding->update(['unbound_at' => now()->subMinutes(15), 'unbind_reason' => '返工拆下']);
        $this->getJson(self::SEARCH.'?q=PART-01')->assertOk()->assertJsonPath('data.component.status', 'unbound')
            ->assertJsonPath('data.bindings.0.removed', true)->assertJsonPath('data.bindings.0.unbind_reason', '返工拆下');
        $next = SerialUnit::factory()->create(['tenant_id' => $this->tenantId, 'work_order_id' => $this->order->id]);
        $newLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenantId, 'material_id' => $lot->material_id, 'lot_number' => 'LOT-MOTOR-NEW',
        ]);
        $newBinding = $this->bind($next, $newLot, $part, ['bound_at' => now()]);
        DB::table('workstations')->where('id', $station->id)->update(['deleted_at' => now()]);
        DB::table('users')->where('id', $this->signer->id)->update(['deleted_at' => now()]);
        DB::table('material_lots')->whereIn('id', [$lot->id, $newLot->id])->update(['deleted_at' => now()]);
        DB::table('materials')->where('id', $lot->material_id)->update(['deleted_at' => now()]);
        $this->getJson(self::SEARCH.'?type=component_sn&q=PSN-01')->assertOk()->assertJsonPath('data.component.status', 'bound')
            ->assertJsonPath('data.component.material_code', 'MOTOR')->assertJsonPath('data.component.lot_number', $newLot->lot_number)
            ->assertJsonPath('data.bindings.0.workstation_name', $station->name)->assertJsonPath('data.bindings.0.bound_by_name', $this->signer->name)
            ->assertJsonCount(2, 'data.bindings')->assertJsonPath('data.bindings.0.removed', true)
            ->assertJsonPath('data.bindings.1.removed', false)->assertJsonPath('data.bindings.1.unit.sn', $next->serial_no);
        $newBinding->update(['unbound_at' => now()]);
        $this->getJson(self::SEARCH.'?q=PART-01')->assertOk()->assertJsonPath('data.component.status', 'unbound')
            ->assertJsonPath('data.component.lot_id', $newLot->id);
    }

    public function test_component_history_keeps_the_latest_thousand_visible_bindings_in_order(): void
    {
        $lot = $this->lot('BINDINGS');
        $row = [
            'tenant_id' => $this->tenantId, 'serial_unit_id' => $this->unit->id, 'material_lot_id' => $lot->id,
            'identifier' => $lot->lot_number, 'bound_at' => now()->subHour(), 'unbound_at' => now()->subMinute(),
        ];
        for ($i = 0; $i < 10; $i++) {
            DB::table('serial_unit_components')->insert(array_fill(0, 100, $row));
        }
        $latest = $this->bind($this->unit, $lot, attributes: ['bound_at' => now()]);
        $this->signInAs($this->issuer)->getJson(self::SEARCH.'?type=component_sn&q=LOT-BINDINGS')->assertOk()
            ->assertJsonCount(1000, 'data.bindings')->assertJsonPath('data.component.status', 'bound')
            ->assertJsonPath('data.bindings.0.removed', true)->assertJsonPath('data.bindings.999.binding_id', $latest->id);
    }

    public function test_received_part_uses_its_lots_line_visibility_even_without_a_direct_binding(): void
    {
        $lot = $this->lot('SENSOR', 'serial');
        $part = $this->receivedPart($lot);
        $hidden = $this->makeOrder('WO-OTHER');
        $other = SerialUnit::factory()->create(['tenant_id' => $this->tenantId, 'work_order_id' => $hidden->id]);
        $query = self::SEARCH.'?type=component_sn&q='.$part->serial_no;
        $this->signInAs($this->issuer)->getJson($query)->assertOk()->assertJsonPath('data.component.status', 'received_unbound');
        $this->issue($lot, 'V-OTHER', mode: 'factory_bind', order: $hidden);
        $this->getJson($query)->assertNotFound()->assertJsonMissingPath('data');
        $this->getJson(self::SEARCH.'?q=LOT-SENSOR')->assertNotFound();
        $this->bind($this->unit, $lot);
        $this->getJson($query)->assertOk()->assertJsonPath('data.component.lot_id', $lot->id);

        $secondLot = $this->lot('SENSOR2', 'serial');
        $part->update(['material_id' => $secondLot->material_id, 'extra_data' => ['received_lot_id' => $secondLot->id]]);
        $this->bind($other, $secondLot);
        $this->getJson(self::SEARCH.'?q=PSN-01')->assertNotFound()->assertJsonMissingPath('data');
        $this->issue($secondLot, 'V-HERE', mode: 'factory_bind');
        $this->getJson($query)->assertOk()->assertJsonPath('data.component.lot_id', $secondLot->id);
    }

    public function test_search_rejects_invalid_types_and_hides_inaccessible_lots_and_received_parts_bound_elsewhere(): void
    {
        $lot = $this->lot('FILTER', 'serial');
        $part = $this->receivedPart($lot);
        $this->bind($this->unit, $lot, $part);
        $this->issue($lot, 'V-FILTER', mode: 'factory_bind');
        $this->issue($this->lot('FLUID'), 'V-FLUID');
        $otherLine = User::factory()->create(['tenant_id' => $this->tenantId])->givePermissionTo('view work orders');
        $otherLine->lines()->attach(Line::factory()->create(['tenant_id' => $this->tenantId])->id);
        $foreign = User::factory()->supervisor()->create(['tenant_id' => Tenant::factory()->create()->id])->givePermissionTo('view work orders');
        $this->signInAs($this->signer)->getJson(self::SEARCH.'?q=PART-01')->assertForbidden();
        $this->signInAs($this->issuer)->getJson(self::SEARCH.'?type=unknown&q=PART-01')
            ->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->getJson(self::SEARCH.'?type=component_sn')->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->getJson(self::SEARCH.'?type=component_sn&q=NOT-REGISTERED')->assertNotFound();
        $this->getJson(self::SEARCH.'?type=component_sn&q=PART-01')->assertOk()->assertJsonPath('data.component.status', 'bound');
        foreach ([$otherLine, $foreign] as $actor) {
            $this->signInAs($actor);
            foreach (['?type=lot&q=LOT-FILTER', '?q=LOT-FLUID', '?type=component_sn&q=PART-01', '?q=PSN-01', '?q=FG-TRACE'] as $query) {
                $this->getJson(self::SEARCH.$query)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND')->assertJsonMissingPath('data');
            }
        }
        $foreign->assignRole(ShippedUnitTrace::ROLE);
        $this->signInAs($foreign)->getJson(self::AFTER_SALES.'FG-TRACE')->assertNotFound();
    }

    public function test_invisible_reinstallation_cannot_change_the_visible_binding_history_or_status(): void
    {
        $lot = $this->lot('PART', 'serial');
        $part = $this->receivedPart($lot);
        $this->bind($this->unit, $lot, $part, ['unbound_at' => now()->subMinutes(10), 'unbind_reason' => '更换']);
        $hidden = $this->makeOrder('WO-HIDDEN');
        $next = SerialUnit::factory()->create(['tenant_id' => $this->tenantId, 'work_order_id' => $hidden->id]);
        $this->bind($next, $lot, $part, ['bound_at' => now()]);
        $this->signInAs($this->issuer)->getJson(self::SEARCH.'?q=PART-01')->assertOk()
            ->assertJsonPath('data.component.status', 'unbound')->assertJsonCount(1, 'data.bindings')
            ->assertJsonPath('data.bindings.0.unit.id', $this->unit->id)->assertJsonMissing(['sn' => $next->serial_no]);
        $this->getJson(self::SEARCH.'?q=LOT-PART')->assertOk()->assertJsonCount(1, 'data.where_used')
            ->assertJsonMissing(['sn' => $next->serial_no]);
    }

    private function makeOrder(string $number, ?int $lineId = null): WorkOrder
    {
        $product = ProductType::factory()->create(['tenant_id' => $this->tenantId]);
        $revision = ProductRevision::factory()->released()->create(['product_type_id' => $product->id]);
        $order = WorkOrder::factory()->create([
            'tenant_id' => $this->tenantId, 'order_no' => $number, 'product_type_id' => $product->id,
            'product_revision_id' => $revision->id, 'process_snapshot' => ['steps' => []],
            'line_id' => $lineId ?? Line::factory()->create(['tenant_id' => $this->tenantId])->id,
        ]);
        DB::table('execution_releases')->insert([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1,
            'plan' => Execution::json(['steps' => []]), 'created_at' => now(),
        ]);

        return $order;
    }

    private function lot(string $code, string $tracking = 'batch'): MaterialLot
    {
        $material = Material::factory()->create([
            'tenant_id' => $this->tenantId, 'code' => $code, 'name' => '物料'.$code, 'tracking_type' => $tracking, 'unit_of_measure' => '件',
        ]);

        return MaterialLot::factory()->create([
            'tenant_id' => $this->tenantId, 'material_id' => $material->id, 'lot_number' => 'LOT-'.$code, 'supplier_lot_no' => 'SUP-'.$code,
        ]);
    }

    private function issue(
        MaterialLot $lot,
        string $number,
        string $mode = 'factory_consumable',
        bool $signed = true,
        bool $cancelled = false,
        bool $posted = true,
        ?WorkOrder $order = null,
    ): int {
        $order ??= $this->order;
        $release = DB::table('execution_releases')->where('work_order_id', $order->id)->value('id');
        $voucher = ExecutionMaterialVoucher::create([
            'tenant_id' => $this->tenantId, 'voucher_no' => $number, 'voucher_type' => ExecutionMaterialVoucher::AUTO_ON_RELEASE,
            'work_order_id' => $order->id, 'execution_release_id' => $release, 'requested_at' => now()->subDays(2),
            'status' => $cancelled ? ExecutionMaterialVoucher::CANCELLED : ($signed ? ExecutionMaterialVoucher::RECEIVED : ExecutionMaterialVoucher::ISSUED),
        ]);
        $line = $voucher->lines()->create([
            'tenant_id' => $this->tenantId, 'line_no' => 1, 'step_no' => 10, 'material_id' => $lot->material_id,
            'material_code' => $lot->material->code, 'material_name' => $lot->material->name, 'uom' => '件',
            'qty_requested' => 10, 'supply_mode' => $mode,
        ]);
        $documents = StockDocument::factory();
        $document = ($posted ? $documents->posted() : $documents)->create(['tenant_id' => $this->tenantId, 'work_order_id' => $order->id]);

        return DB::table('execution_transfers')->insertGetId([
            'work_order_id' => $order->id, 'release_id' => $release, 'material_lot_id' => $lot->id, 'stock_document_id' => $document->id,
            'quantity' => 10, 'received_qty' => $signed ? 8.1256 : null, 'returned_qty' => $signed ? 1.1255 : 0,
            'written_off_qty' => $signed ? 0.25 : 0, 'reference' => $number, 'voucher_line_id' => $line->id,
            'issued_by' => $this->issuer->id, 'signed_by' => $signed ? $this->signer->id : null, 'signed_at' => $signed ? $this->signedAt : null,
            'created_at' => now()->subDays(2),
        ]);
    }

    private function receivedPart(MaterialLot $lot): SerialUnit
    {
        return SerialUnit::factory()->create([
            'tenant_id' => $this->tenantId, 'serial_no' => 'PART-01', 'psn' => 'PSN-01', 'material_id' => $lot->material_id,
            'status' => SerialUnit::STATUS_COMPLETED, 'extra_data' => ['received_lot_id' => $lot->id],
        ]);
    }

    private function bind(SerialUnit $unit, MaterialLot $lot, ?SerialUnit $part = null, array $attributes = []): SerialUnitComponent
    {
        return SerialUnitComponent::create([
            'tenant_id' => $this->tenantId, 'serial_unit_id' => $unit->id, 'identifier' => $part?->serial_no ?? $lot->lot_number,
            'component_serial_unit_id' => $part?->id, 'material_lot_id' => $lot->id, 'material_id' => $lot->material_id,
            'captured_tracking_type' => $part ? 'serial' : 'batch',
            'bound_by_id' => $this->signer->id, 'bound_at' => now()->subHour(), ...$attributes,
        ]);
    }

    private function signInAs(User $actor): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($actor);
    }
}
