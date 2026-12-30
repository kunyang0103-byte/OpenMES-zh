<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\ReceivingLocation;
use App\Models\ScrapReason;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Execution\UnitShortageService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Quality\ComponentRecoveryService;
use App\Services\Traceability\BindingException;
use App\Services\Traceability\LotWhereUsedService;
use App\Services\Traceability\SerialTraceService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class SemiFinishedSubassemblyFlowTest extends TestCase
{
    use SemiFinishedEngineeringScenarios, SemiFinishedIntegrityScenarios, StationExecutionFixture;

    private const API = '/api/mes/v1';

    private const WAREHOUSE = self::API.'/warehouse';

    private const BENCH = self::API.'/execution/preassembly/semi-finished';

    private function boxOrder(int $quantity = 1, array $fqc = [], bool $consumablesOnly = false, bool $packing = false): WorkOrder
    {
        $raw = $this->fixture['line']->warehouse_id;
        $warehouse = Warehouse::factory()->isDefault()->create([
            'code' => 'SF-WH', 'name' => '半成品仓', 'kind' => Warehouse::KIND_SEMI_FINISHED,
        ]);
        $bins = [
            'SF-2' => $warehouse->id, 'SF-1' => $warehouse->id, 'INACTIVE' => $warehouse->id, 'SF-QUARANTINE' => $warehouse->id,
            'RAW-1' => $raw, 'QUARANTINE' => $raw, 'FG-1' => Warehouse::where('code', 'CDU-FG')->sole()->id,
            'MIXED-1' => Warehouse::factory()->create(['kind' => Warehouse::KIND_MIXED])->id,
        ];
        foreach ($bins as $code => $warehouseId) {
            ReceivingLocation::create([
                'warehouse_id' => $warehouseId, 'code' => $code, 'name' => $code,
                'is_active' => $code !== 'INACTIVE', 'is_quarantine' => str_ends_with($code, 'QUARANTINE'),
            ]);
        }
        $product = ProductType::factory()->create(['code' => 'CONTROL-BOX', 'name' => '控制箱', 'product_kind' => 'semi_finished']);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id]);
        $revision = ProductRevision::factory()->released()->create([
            'product_type_id' => $product->id, 'process_template_id' => $template->id, 'revision_code' => 'BOX-R1',
        ]);
        Material::factory()->manufactured($template->id)->create([
            'code' => $product->code, 'name' => $product->name, 'tracking_type' => 'serial', 'unit_of_measure' => '件',
        ]);
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $wrap = Material::factory()->create(['code' => 'WRAP', 'tracking_type' => 'batch', 'unit_of_measure' => '件']);
        $design = $this->assemblyDesign(nextSteps: $packing
            ? [['station' => 1, 'actions' => [['pack', 'pack_to_stock', []]]]] : []);
        $design['end_mode'] = 'semi_finished';
        $design['steps'][0]['name'] = '控制箱装配';
        $design['fqc'] = $fqc;
        if ($consumablesOnly) {
            array_splice($design['steps'][0]['actions'], 1, 1);
            $design['bom'] = [];
        }
        $design['bom'][] = ['id' => $wrap->id, 'step_id' => 'operation_1', 'qty' => 1, 'revision' => 'A', 'supply_mode' => 'factory_consumable'];
        ProcessInspectionFixture::publish([...$this->fixture, 'revisions' => ['A' => $revision]], $design);
        $order = app(WorkOrderPlanService::class)->create([
            'order_no' => 'WO-BOX', 'line_id' => $this->fixture['line']->id, 'quantity' => $quantity,
        ], $revision, $this->fixture['users']['pmc'])['order'];
        $voucher = $this->releaseVoucher($order);
        $this->assertCount($consumablesOnly ? 1 : 2, $voucher->lines);
        $materials = app(MaterialVoucherService::class);
        foreach ($voucher->lines as $line) {
            $lot = $this->stockLot($line->is_consumable ? 'WRAP-LOT' : 'CHILD-LOT', Material::findOrFail($line->material_id), stockQuantity: $quantity);
            $input = ['lot' => $lot->lot_number, 'quantity' => $quantity];
            $serials = $line->is_consumable ? [] : array_map(fn ($n) => "CHILD-$n", range(1, $quantity));
            $issued = $materials->issueLine($voucher, $line, $input + ['serials' => $serials], $this->fixture['users']['receiving']);
            $materials->receiveLine($voucher, $issued, $input, $this->operator);
        }

        return $order;
    }

    private function completeBox(WorkOrder $order, int $index = 1): SerialUnit
    {
        $unit = $this->launchUnit($order, "BOX-$index");
        $focus = $this->startUnit($unit);
        $plan = Execution::plan($order->execution_release_id);
        if (collect($plan['bom'])->contains('supply_mode', 'factory_bind')) {
            $this->scan("CHILD-$index", $focus)->assertOk()->assertJsonPath('status', 'material_saved')
                ->assertJsonPath('job.next.kind', 'finish');
        }
        $this->travel(3)->seconds();
        $response = $this->scan($unit->serial_no)->assertOk();
        if ($plan['fqc']) {
            $response->assertJsonPath('status', 'quality')->assertJsonPath('job.mode', 'fqc')
                ->assertJsonPath('job.needs_fqc', true)->assertJsonPath('job.checks', $plan['fqc']);
        } else {
            $response->assertJsonPath('status', 'pending')->assertJsonPath('job.next.kind', 'store_semi_finished')
                ->assertJsonPath('job.next.material.code', 'CONTROL-BOX');
        }
        $this->assertSame(count($plan['steps']) === 1, Execution::card($unit)->completed_at !== null);
        $this->assertDatabaseHas('lineside_movements', [
            'serial_unit_id' => $unit->id, 'category' => 'consumable', 'movement_type' => 'consumable_backflush', 'quantity_delta' => -1,
        ]);

        return $unit->refresh();
    }

    private function mainOrder(Material $box, int $quantity = 1): WorkOrder
    {
        $design = ProcessInspectionFixture::design($this->fixture, [['station' => 0, 'actions' => [
            ['main_label', 'unit_label_confirm', []], ['main_install', 'material_bind', []], ['main_finish', 'finish_step', []],
        ]]]);
        $design['bom'][0]['id'] = $box->id;
        $design['bom'][0]['revision'] = 'BOX-R1';
        $design['steps'][0]['name'] = '整机接线';

        return $this->createOrder($design, $quantity);
    }

    private function storeUrl(SerialUnit $unit): string
    {
        return self::API."/execution/units/{$unit->id}/semi-finished-store";
    }

    private function putAway(SerialUnit $unit, string $code = 'SF-1', array $headers = []): array
    {
        return $this->useFixtureRole('operator')->postJson($this->storeUrl($unit), ['location_code' => $code], $headers)
            ->assertOk()->assertJsonPath('data.unit.id', $unit->id)->assertJsonPath('data.location.code', $code)
            ->assertJsonPath('data.material.code', 'CONTROL-BOX')->json('data');
    }

    private function assertStocked(SerialUnit $unit, array $stock): void
    {
        $unit->refresh();
        $location = ReceivingLocation::where('code', 'SF-1')->sole();
        $box = Material::where('code', 'CONTROL-BOX')->sole();
        $document = StockDocument::where('document_no', $stock['document']['document_no'])->sole();
        $lot = MaterialLot::where('lot_number', 'SF-WO-BOX')->sole();
        $this->assertSame($location->warehouse_id, $stock['warehouse']['id']);
        $this->assertSame('SF-WH', $stock['warehouse']['code']);
        $this->assertSame('半成品仓', $stock['warehouse']['name']);
        $this->assertSame($location->warehouse_id, $lot->warehouse_id);
        $this->assertStringStartsWith('MR/', $document->document_no);
        $this->assertSame(StockDocument::TYPE_MATERIAL_RECEIPT, $document->type);
        $this->assertSame(StockDocument::STATUS_POSTED, $document->status);
        $this->assertSame($location->warehouse_id, $document->warehouse_id);
        $this->assertSame($unit->work_order_id, $document->work_order_id);
        $line = $document->lines->sole();
        $this->assertSame($lot->id, $line->material_lot_id);
        $this->assertSame($box->id, $line->material_id);
        $this->assertEquals(1, $line->quantity);
        $this->assertSame($lot->lot_number, $stock['lot']['lot_number']);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lot->status);
        $this->assertEquals(1, $lot->quantity_available);
        $this->assertEquals(1, $lot->quantity_received);
        $this->assertEquals(1, $box->stock_quantity);
        $this->assertSame('semi_finished_receipt', $lot->extra_data['source']);
        $this->assertSame($unit->work_order_id, $lot->extra_data['source_work_order_id']);
        $this->assertSame($unit->workOrder->product_revision_id, $lot->extra_data['product_revision_id']);
        $this->assertSame('BOX-R1', $lot->extra_data['revision']);
        $this->assertSame($location->id, $lot->extra_data['receiving_location_id']);
        $this->assertDatabaseHas('warehouse_stocks', [
            'warehouse_id' => $location->warehouse_id, 'material_id' => $box->id, 'material_lot_id' => $lot->id, 'quantity' => 1,
        ]);
        $this->assertDatabaseHas('execution_semi_finished_receipts', [
            'tenant_key' => $unit->tenant_id, 'serial_unit_id' => $unit->id, 'card_id' => Execution::card($unit)->id,
            'material_lot_id' => $lot->id, 'material_id' => $box->id, 'work_order_id' => $unit->work_order_id,
            'stock_document_id' => $document->id, 'location_id' => $location->id,
        ]);
        $this->assertSame(SerialUnit::STATUS_COMPLETED, $unit->status);
        $this->assertSame($box->id, $unit->material_id);
        $this->assertSame($lot->id, $unit->extra_data['received_lot_id']);
        $this->assertSame($location->id, $unit->extra_data['semi_finished_location_id']);
        $this->assertSame('BOX-R1', $unit->extra_data['revision']);
        $this->assertSame([
            'available_registered' => 1, 'outstanding_binding' => 0.0, 'free_serials' => 1, 'serial_deficit' => 0,
        ], app(LotSerialRegistry::class)->poolsForLots($unit->tenant_id, collect([$lot]))[$lot->id]);
        $this->assertDatabaseCount('execution_semi_finished_receipts', 1);
        $this->assertDatabaseCount('execution_stock_units', 0);
    }

    public function test_independent_subassembly_is_received_once_by_terminal_and_replayed_by_traveler_without_fqc(): void
    {
        $order = $this->boxOrder();
        $unit = $this->completeBox($order);
        $this->assertDatabaseCount('work_orders', 1);
        $this->assertNull(Execution::card($unit)->fqc_at);
        $this->assertDatabaseMissing('stock_documents', ['work_order_id' => $order->id, 'type' => StockDocument::TYPE_MATERIAL_RECEIPT]);
        $this->assertDatabaseMissing('stock_documents', ['work_order_id' => $order->id, 'type' => StockDocument::TYPE_PRODUCT_RECEIPT]);

        $this->travel(3)->seconds();
        $job = $this->scan($unit->serial_no)->assertOk()->assertJsonPath('job.next.kind', 'store_semi_finished')->json('job');
        $focus = array_intersect_key($job, array_flip(['unit', 'step', 'cycle', 'release']));
        $bins = $this->getJson('/station-terminal/inline/bins', $this->headers)->assertOk()->json('data');
        $this->assertSame(['SF-1', 'SF-2'], array_column($bins['semi_finished'], 'code'));
        $this->assertSame(['QUARANTINE'], array_column($bins['quarantine'], 'code'));
        $this->assertSame(['FG-1', 'MIXED-1'], array_column($bins['finished_goods'], 'code'));
        foreach (['RAW-1', 'MIXED-1', 'FG-1', 'SF-QUARANTINE'] as $code) {
            $this->scan($code, $focus)->assertUnprocessable();
        }
        $this->assertDatabaseCount('execution_semi_finished_receipts', 0);
        $operation = (string) Str::uuid();
        $stock = $this->scan('SF-1', $focus + compact('operation'))->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('job', null)->assertJsonPath('semi_finished_stock.unit.id', $unit->id)->json('semi_finished_stock');
        $this->scan('SF-1', $focus + compact('operation'))->assertOk()->assertJsonPath('replayed', true);
        $this->scan('SF-1', $focus)->assertOk()->assertJsonPath('already_stored', true)
            ->assertJsonPath('semi_finished_stock.document.id', $stock['document']['id']);
        $this->assertSame($stock['document']['id'], $this->putAway($unit)['document']['id']);
        $this->postJson($this->storeUrl($unit), ['location_code' => 'SF-2'])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该半成品已在其他库位入库。');
        $this->assertStocked($unit, $stock);
        $event = $unit->history()->get()->where('parameters.event', 'semi_finished_stock_received')->sole();
        $this->assertSame($this->station->id, $event->workstation_id);
        $this->assertSame('SF-WO-BOX', $event->parameters['lot']);
        $this->assertSame($stock['document']['document_no'], $event->parameters['document']);
        $this->assertSame('CONTROL-BOX', $event->parameters['material']);
        $this->assertSame('SF-1', $event->parameters['location']);
        $this->getJson(self::API."/orders/$order->id/traveler?unit_id=$unit->id")->assertOk()
            ->assertJsonPath('data.unit.semi_finished_stock.warehouse.code', 'SF-WH')
            ->assertJsonPath('data.unit.semi_finished_stock.lot.lot_number', 'SF-WO-BOX')
            ->assertJsonPath('data.unit.can_store_semi_finished', false);
        $this->useFixtureRole('fqc')->getJson(self::API.'/quality/fqc-queue')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::API.'/quality/fqc/signature', ['unit_id' => $unit->id, 'checks' => []])->assertUnprocessable();

        $this->actingAsGuest('web');
        app(StockDocumentService::class)->cancel(StockDocument::findOrFail($stock['document']['id']), $this->admin);
        $this->scan('SF-1', $focus + compact('operation'))->assertNotFound();
        $this->assertDatabaseCount('execution_semi_finished_receipts', 0);
        $replacement = $this->scan('SF-1', $focus)->assertOk()->json('semi_finished_stock');
        $this->assertNotSame($stock['document']['id'], $replacement['document']['id']);
        $this->scan('SF-1', $focus + compact('operation'))->assertNotFound();
    }

    public function test_fqc_route_requires_an_actual_signature_and_cannot_also_receive_as_finished_goods(): void
    {
        $checks = ['外观合格'];
        $order = $this->boxOrder(fqc: $checks);
        $unit = $this->completeBox($order);
        $this->useFixtureRole('operator')->postJson($this->storeUrl($unit), ['location_code' => 'SF-1'])->assertUnprocessable();
        $this->getJson(self::BENCH)->assertOk()->assertJsonPath('data.pending_units.0.can_store', false);
        $this->assertDatabaseCount('execution_semi_finished_receipts', 0);
        $this->signBoxFqc($unit, $checks);
        $this->useFixtureRole('operator')->getJson(self::API."/orders/$order->id/traveler?unit_id=$unit->id")
            ->assertOk()->assertJsonPath('data.unit.can_store_semi_finished', true);
        $this->assertThrows(fn () => app(FinishedGoodsService::class)->store($unit, 'FG-1', $this->fixture['users']['receiving']),
            ValidationException::class);
        $result = $this->useFixtureRole('receiving')->postJson($this->storeUrl($unit), ['location_code' => 'SF-1'])->assertOk();
        $this->assertStocked($unit, $result->json('data'));
        $this->assertDatabaseHas('execution_semi_finished_receipts', ['serial_unit_id' => $unit->id, 'received_by' => $this->fixture['users']['receiving']->id]);
    }

    private function signBoxFqc(SerialUnit $unit, array $checks): void
    {
        $fqc = self::API.'/quality/fqc';
        $pin = (string) random_int(100000, 999999);
        $this->fixture['users']['fqc']->update(['pin' => Hash::make($pin)]);
        $this->useFixtureRole('fqc')->getJson($fqc.'-queue')->assertOk()->assertJsonPath('data.0.unit_id', $unit->id)
            ->assertJsonPath('data.0.end_mode', 'semi_finished');
        $this->getJson($fqc.'-queue?unit_id='.$unit->id)->assertOk()->assertJsonPath('data.route.end_mode', 'semi_finished');
        $sign = ['unit_id' => $unit->id, 'checks' => $checks];
        $challenge = $this->postJson($fqc.'/signature', $sign)->assertOk()->json('data.challenge');
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson($fqc, $sign + ['quality_method' => 'pin', 'quality_challenge' => $challenge, 'quality_credential' => $pin])
            ->assertOk()->assertJsonPath('data.receipt.verified', true);
        unset($this->defaultCookies[config('session.cookie')]);
        $this->assertNotNull(Execution::card($unit)->fqc_at);
    }

    public function test_pack_to_stock_route_still_requires_sealing_and_scans_a_semi_finished_location_after_pack_completion(): void
    {
        $checks = ['电气检查'];
        $unit = $this->completeBox($this->boxOrder(fqc: $checks, packing: true));
        $this->signBoxFqc($unit, $checks);
        $this->useFixtureRole('operator')->postJson($this->storeUrl($unit), ['location_code' => 'SF-1'])->assertUnprocessable();
        $station = $this->fixture['stations'][1];
        $context = ['station_id' => $station->id];
        $base = self::API."/orders/units/$unit->id/packaging";
        $pallet = $this->postJson("$base/pallets", $context + ['code' => 'PAL-BOX'])->assertCreated()->json('data.container.id');
        $this->postJson("$base/pack", $context + ['pallet_id' => $pallet])->assertOk();
        $this->postJson("$base/pallets/$pallet/close", $context)->assertOk()->assertJsonPath('data.package.state', 'sealed');
        $this->enterStation(station: $station);
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('job.next.kind', 'finish');
        $this->travel(3)->seconds();
        $job = $this->scan($unit->serial_no)->assertOk()->assertJsonPath('job.next.kind', 'store_semi_finished')->json('job');
        $focus = array_intersect_key($job, array_flip(['unit', 'step', 'cycle', 'release']));
        $this->scan('FG-1', $focus)->assertUnprocessable();
        $stock = $this->scan('SF-1', $focus)->assertOk()->assertJsonPath('status', 'completed')->json('semi_finished_stock');
        $this->assertStocked($unit, $stock);
    }

    public function test_workbench_and_receiving_enforce_roles_tenants_lines_and_active_semi_finished_bins(): void
    {
        $this->getJson(self::BENCH)->assertUnauthorized();
        $order = $this->boxOrder(consumablesOnly: true);
        $unit = $this->completeBox($order);
        $this->assertSame(0, $unit->components()->count());
        $url = $this->storeUrl($unit);
        $input = ['location_code' => 'SF-1'];
        $this->actingAsGuest('web')->postJson($url, $input)->assertUnauthorized();
        $this->useFixtureRole('buyer')->getJson(self::BENCH)->assertForbidden();
        $this->postJson($url, $input)->assertForbidden();
        $this->useFixtureRole('operator')->getJson(self::BENCH.'?per_page=0')->assertUnprocessable();
        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('location_code');
        $inactive = Warehouse::factory()->create(['is_active' => false, 'kind' => Warehouse::KIND_SEMI_FINISHED]);
        ReceivingLocation::create(['warehouse_id' => $inactive->id, 'code' => 'CLOSED', 'name' => '已停用仓库']);
        app(TenantContext::class)->within(Tenant::factory()->create()->id, fn () => ReceivingLocation::create([
            'warehouse_id' => Warehouse::factory()->create(['kind' => Warehouse::KIND_SEMI_FINISHED])->id, 'code' => 'OTHER', 'name' => '其他组织',
        ]));
        foreach (['RAW-1', 'MIXED-1', 'FG-1', 'SF-QUARANTINE', 'INACTIVE', 'QUARANTINE', 'CLOSED', 'OTHER', 'MISSING'] as $code) {
            $this->postJson($url, ['location_code' => $code])->assertUnprocessable()
                ->assertJsonPath('errors.execution.0', '请扫描已启用的半成品仓非隔离库位。');
        }
        $this->assertDatabaseCount('execution_semi_finished_receipts', 0);
        $this->assertDatabaseMissing('material_lots', ['lot_number' => 'SF-WO-BOX']);
        $secondary = Warehouse::factory()->create(['kind' => Warehouse::KIND_SEMI_FINISHED]);
        ReceivingLocation::create(['warehouse_id' => $secondary->id, 'code' => 'A-1', 'name' => '备用库位']);
        $locations = $this->getJson(self::BENCH.'?q=BOX-1')->assertOk()->assertJsonPath('data.summary.pending', 1)
            ->assertJsonPath('data.pending_units.0.can_store', true)->assertJsonPath('data.pending_units.0.id', $unit->id)
            ->assertJsonPath('data.locations.0.warehouse_code', 'SF-WH')->assertJsonPath('data.locations.0.warehouse_name', '半成品仓')
            ->assertJsonPath('data.locations.2.warehouse_id', $secondary->id)
            ->assertJsonPath('data.pending_units.0.material.code', 'CONTROL-BOX')->json('data.locations');
        $this->assertSame(['SF-1', 'SF-2', 'A-1'], array_column($locations, 'code'));
        $this->assertTrue($locations[0]['warehouse_is_default']);
        $this->assertFalse($locations[2]['warehouse_is_default']);
        $traveler = $this->getJson(self::API."/orders/$order->id/traveler?unit_id=$unit->id")->assertOk()
            ->assertJsonPath('data.semi_finished_locations.0.warehouse_id', $locations[0]['warehouse_id'])
            ->assertJsonPath('data.semi_finished_locations.0.warehouse_code', 'SF-WH')
            ->assertJsonPath('data.semi_finished_locations.0.warehouse_name', '半成品仓')->json('data.semi_finished_locations');
        $this->assertSame(array_column($locations, 'code'), array_column($traveler, 'code'));
        $this->getJson(self::BENCH.'?q=NOMATCH')->assertOk()->assertJsonCount(0, 'data.pending_units');
        $this->operator->lines()->detach();
        $this->useFixtureRole('operator')->getJson(self::BENCH)->assertOk()->assertJsonCount(0, 'data.pending_units');
        $this->postJson($url, $input)->assertNotFound();
        $this->operator->lines()->attach($order->line_id);
        $stock = $this->putAway($unit);
        $this->assertStocked($unit, $stock);
        $this->getJson(self::BENCH)->assertOk()->assertJsonPath('data.summary.pending', 0)->assertJsonPath('data.summary.stocked', 1)
            ->assertJsonPath('data.stocked_units.0.lifecycle_status', 'stocked')->assertJsonPath('data.stocked_units.0.location.code', 'SF-1')
            ->assertJsonPath('data.stocked_units.0.warehouse.code', 'SF-WH')->assertJsonPath('data.stocked_units.0.warehouse.name', '半成品仓')
            ->assertJsonPath('data.stocked_units.0.lot.lot_number', 'SF-WO-BOX')->assertJsonPath('data.stocked_units.0.parent', null);
        $this->asForeignUser(Execution::OPERATE)->getJson(self::BENCH)->assertOk()->assertJsonCount(0, 'data.stocked_units')
            ->assertJsonCount(0, 'data.pending_units')->assertJsonCount(0, 'data.locations');
        $this->postJson($url, $input)->assertNotFound();
    }

    public function test_original_sn_goes_through_voucher_signature_and_parent_scan_with_bidirectional_trace_and_bad_part_removal(): void
    {
        $order = $this->boxOrder(2);
        $box = $this->completeBox($order);
        $stock = $this->putAway($box);
        $this->assertStocked($box, $stock);
        $this->assertDatabaseCount('work_orders', 1);
        $document = StockDocument::findOrFail($stock['document']['id']);
        $lot = MaterialLot::findOrFail($stock['lot']['id']);
        $main = $this->mainOrder($lot->material, 2);
        $voucher = $this->releaseVoucher($main);
        foreach (['material-vouchers', 'vouchers'] as $route) {
            $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE."/$route/$voucher->id")->assertOk()
                ->assertJsonPath('data.lines.0.available_lots.0.lot_number', 'SF-WO-BOX')
                ->assertJsonPath('data.lines.0.available_lots.0.registered_serial_count', 1)
                ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 1);
        }
        $this->getJson(self::WAREHOUSE."/vouchers/$voucher->id/prep-list")->assertOk()
            ->assertJsonPath('data.items.0.warehouse_available_qty', '1.0000')
            ->assertJsonPath('data.items.0.suggested_lots.0.lot_number', 'SF-WO-BOX')
            ->assertJsonPath('data.items.0.suggested_lots.0.warehouse_code', 'SF-WH')
            ->assertJsonPath('data.items.0.suggested_lots.0.bin_code', 'SF-1');
        $this->assertThrows(fn () => DB::transaction(fn () => app(MaterialHandoffService::class)->dispatch(
            $main, $lot->lot_number, 1, 'NO-VOUCHER', $this->fixture['users']['receiving']
        )), ValidationException::class);
        $this->assertDatabaseMissing('execution_transfers', ['material_lot_id' => $lot->id]);
        $this->assertEquals(1, $lot->refresh()->quantity_available);

        // Older vouchers can carry an exemption. Actual semi-finished stock always needs a line signature.
        $line = $voucher->lines->sole();
        $line->update(['requires_line_sign' => false]);
        $lineId = $line->id;
        $url = self::WAREHOUSE."/vouchers/$voucher->id/lines/$lineId";
        $input = ['lot' => $lot->lot_number, 'quantity' => 1];
        $transfer = $this->postJson("$url/issue", $input + ['reference' => 'ISSUE-1'])->assertOk()->json('data.execution_transfers.0.id');
        $this->assertDatabaseHas('execution_transfers', [
            'id' => $transfer, 'signed_at' => null, 'signed_by' => null, 'auto_signed' => false,
        ]);
        $this->assertEquals(0, $lot->refresh()->quantity_available);
        $this->assertThrows(fn () => app(StockDocumentService::class)->cancel($document, $this->admin), ValidationException::class);
        $this->assertThrows(fn () => $this->launchUnit($main, 'CDU-1'), ValidationException::class);
        $this->useFixtureRole('operator')->postJson("$url/receive", $input + ['transfer_id' => $transfer])->assertOk();
        $this->assertDatabaseHas('execution_transfers', ['id' => $transfer, 'signed_by' => $this->operator->id, 'auto_signed' => false]);
        $balances = self::API."/lineside/balances?line_id=$main->line_id&category=semi_finished";
        $this->getJson($balances)->assertOk()->assertJsonPath('data.0.category', 'semi_finished')
            ->assertJsonPath('data.0.material_code', 'CONTROL-BOX')->assertJsonPath('data.0.material_revision', 'BOX-R1');
        $parent = $this->launchUnit($main, 'CDU-1');
        $focus = $this->startUnit($parent);
        $this->scan($lot->lot_number, $focus)->assertUnprocessable();
        $this->scan($box->serial_no, $focus)->assertOk()->assertJsonPath('status', 'material_saved')
            ->assertJsonPath('job.unit', $parent->id)->assertJsonPath('job.next.kind', 'finish');
        $binding = $parent->components()->installed()->sole();
        $this->assertSame($box->id, $binding->component_serial_unit_id);
        $this->assertSame($lot->id, $binding->material_lot_id);
        $this->assertSame('serial', $binding->captured_tracking_type);
        $this->assertSame('BOX-R1', $binding->actual_revision);
        $this->assertDatabaseHas('lineside_movements', [
            'movement_type' => 'component_bind', 'category' => 'semi_finished', 'material_lot_id' => $lot->id,
            'serial_unit_id' => $parent->id, 'quantity_delta' => -1,
        ]);
        $this->travel(3)->seconds();
        $this->scan($parent->serial_no)->assertOk()->assertJsonPath('status', 'completed');
        $this->useFixtureRole('operator')->postJson($this->storeUrl($parent), ['location_code' => 'SF-1'])->assertUnprocessable();
        $this->getJson(self::API."/orders/$main->id/traveler?unit_id=$parent->id")->assertOk()
            ->assertJsonCount(0, 'data.semi_finished_locations');
        $this->getJson(self::BENCH)->assertOk()->assertJsonPath('data.summary.installed', 1)->assertJsonPath('data.summary.stocked', 0)
            ->assertJsonPath('data.stocked_units.0.lifecycle_status', 'installed')->assertJsonPath('data.stocked_units.0.parent.serial_no', 'CDU-1')
            ->assertJsonPath('data.stocked_units.0.parent.work_order_id', $main->id);
        $this->getJson(self::API.'/trace/search?type=serial&q=CDU-1')->assertOk()->assertJsonPath('data.unit.sn', 'CDU-1')
            ->assertJsonPath('data.material_tree.0.component_sn', 'BOX-1')->assertJsonPath('data.material_tree.0.lot_number', 'SF-WO-BOX')
            ->assertJsonPath('data.material_tree.0.children.0.component_sn', 'CHILD-1')
            ->assertJsonPath('data.material_tree.0.children.0.lot_number', 'CHILD-LOT');
        $child = SerialUnit::where('serial_no', 'CHILD-1')->sole();
        $this->assertThrows(fn () => app(SerialTraceService::class)->bindComponent($child, $parent->serial_no, $this->operator),
            BindingException::class, __('Unit :sn is already inside :id - it cannot also contain it.', ['sn' => 'CHILD-1', 'id' => 'CDU-1']));
        $this->assertSame(0, $child->components()->count());
        $trace = app(LotWhereUsedService::class)->whereUsed(MaterialLot::where('lot_number', 'CHILD-LOT')->sole());
        $this->assertSame('BOX-1', $trace['direct_units'][0]['serial_no']);
        $this->assertSame('CDU-1', $trace['direct_units'][0]['contained_in'][0]['serial_no']);
        $this->assertSame('CDU-1', $trace['parent_units'][0]['serial_no']);
        $this->assertSame(1, $trace['parent_units'][0]['depth']);
        $this->assertTrue($trace['parent_units'][0]['top_level']);

        // Refill the same lot. A positive balance must not permit reversing the installed SN.
        $second = $this->completeBox($order, 2);
        $this->assertSame($lot->id, $this->putAway($second)['lot']['id']);
        $this->assertEquals(2, $lot->refresh()->quantity_received);
        $this->assertEquals(1, $lot->quantity_available);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lot->status);
        $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE.'/inventory/materials?scope=semi_finished')
            ->assertOk()->assertJsonCount(1, 'data.0.semi_finished_units')
            ->assertJsonPath('data.0.semi_finished_units.0.serial_no', 'BOX-2');
        $this->assertThrows(fn () => app(StockDocumentService::class)->cancel($document, $this->admin), ValidationException::class);
        $this->assertSame(StockDocument::STATUS_POSTED, $document->refresh()->status);
        $this->assertDatabaseCount('execution_semi_finished_receipts', 2);
        $this->useFixtureRole('receiving')->postJson("$url/issue", $input + ['reference' => 'ISSUE-2'])->assertOk();
        $nextTransfer = DB::table('execution_transfers')->where('voucher_line_id', $lineId)->where('id', '!=', $transfer)->sole();
        $this->useFixtureRole('operator')->postJson("$url/receive", $input + ['transfer_id' => $nextTransfer->id])->assertOk();
        $other = $this->launchUnit($main, 'CDU-2');
        $focus = $this->startUnit($other);
        $this->scan($box->serial_no, $focus)->assertUnprocessable();
        $this->assertSame(0, $other->components()->count());
        $this->assertSame(1, SerialUnitComponent::installed()->where('component_serial_unit_id', $box->id)->count());
        $this->scan($second->serial_no, $focus)->assertOk()->assertJsonPath('status', 'material_saved');

        $bad = $other->components()->installed()->sole();
        $workflow = app(BadPartWorkflowService::class);
        $case = $workflow->register([
            'serial_unit_id' => $other->id, 'step_no' => 1, 'station_id' => $this->station->id,
            'component_id' => $bad->id, 'defect_reason' => '控制箱接线端子破损',
        ], $this->operator);
        $this->assertSame('BOX-2', $case->defective_identifier);
        $this->assertSame($lot->id, $case->material_lot_id);
        $this->assertSame('serial', $case->capture_mode);
        $this->assertNotNull($bad->refresh()->unbound_at);
        $this->useFixtureRole('operator')->getJson(self::API.'/trace/search?type=serial&q=BOX-2')->assertOk()
            ->assertJsonPath('data.installed_in', null);
        $this->assertSame('quarantined', $workflow->scanToQuarantine($case, 'QUARANTINE', $this->operator)->status);
        $this->assertDatabaseHas('lineside_movements', [
            'movement_type' => 'bad_part_quarantine', 'category' => 'semi_finished',
            'material_lot_id' => $lot->id, 'serial_unit_id' => $other->id, 'quantity_delta' => -1,
        ]);
        $this->assertSame(0, app(LotSerialRegistry::class)->poolsForLots($box->tenant_id, collect([$lot]))[$lot->id]['available_registered']);

        $released = $workflow->disposeQuarantined($case, 'reinspected_ok', $this->fixture['users']['quality']);
        $restored = StockDocument::findOrFail($released->quarantine_stock_document_id);
        $this->assertTrue($restored->isPosted());
        $this->assertSame($lot->warehouse_id, $restored->warehouse_id);
        $this->assertEquals(1, $lot->refresh()->quantity_available);
        $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE.'/inventory/materials?scope=semi_finished')
            ->assertOk()->assertJsonCount(1, 'data.0.semi_finished_units')->assertJsonPath('data.0.semi_finished_units.0.serial_no', 'BOX-2');

        // The installing order can be outside the viewer's assigned lines.
        $hiddenLine = Line::factory()->create(['tenant_id' => $order->tenant_id]);
        DB::table('work_orders')->where('id', $main->id)->update(['line_id' => $hiddenLine->id]);
        $this->useFixtureRole('operator')->getJson(self::BENCH.'?q=BOX-1')->assertOk()
            ->assertJsonPath('data.stocked_units.0.lifecycle_status', 'installed')
            ->assertJsonPath('data.stocked_units.0.parent', null)->assertJsonMissing(['serial_no' => 'CDU-1']);
        $this->getJson(self::BENCH.'?q=CDU-1')->assertOk()->assertJsonCount(0, 'data.stocked_units');
        $this->getJson(self::API.'/trace/search?type=serial&q=BOX-1')->assertOk()
            ->assertJsonPath('data.installed_in', null)->assertJsonMissing(['serial_no' => 'CDU-1']);
    }

    public function test_voucher_issue_and_replenishment_share_lock_order_and_keep_outstanding_serials_covered(): void
    {
        $order = $this->boxOrder(2);
        $first = $this->completeBox($order);
        $receipt = $this->putAway($first);
        $lot = MaterialLot::findOrFail($receipt['lot']['id']);
        $main = $this->mainOrder($lot->material);
        $voucher = $this->releaseVoucher($main);
        $service = app(MaterialVoucherService::class);
        $issuer = $this->fixture['users']['receiving'];
        $payload = ['lot' => $lot->lot_number, 'quantity' => 1];
        $pg = DB::getDriverName() === 'pgsql';
        if ($pg) {
            DB::enableQueryLog();
        }
        try {
            $line = $service->issueLine($voucher, $voucher->lines->sole(), $payload, $issuer);
            if ($pg) {
                $locks = collect(DB::getQueryLog())->pluck('query')
                    ->map(fn ($sql) => preg_match('/from "(receiving_locations|materials|material_lots)".*(for (?:no key )?update)\b/i', $sql, $m)
                        ? [$m[1], strtolower($m[2])] : null)
                    ->filter()->unique(fn ($lock) => $lock[0])->values()->all();
                $this->assertSame([
                    ['materials', 'for no key update'],
                    ['material_lots', 'for no key update'],
                    ['receiving_locations', 'for no key update'],
                ], $locks);
            }
        } finally {
            if ($pg) {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }
        $service->receiveLine($voucher, $line, $payload, $this->operator);
        $second = $this->completeBox($order, 2);
        $refill = $this->putAway($second);
        $this->assertSame($lot->id, $refill['lot']['id']);
        $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE.'/inventory/materials?scope=semi_finished')
            ->assertOk()->assertJsonCount(2, 'data.0.semi_finished_units')
            ->assertJsonPath('data.0.serial_pool.outstanding_binding', 1)->assertJsonPath('data.0.serial_pool.free_serials', 1);
        $stock = app(StockDocumentService::class);
        $stock->cancel(StockDocument::findOrFail($refill['document']['id']), $this->admin);
        $this->assertEquals(0, $lot->refresh()->quantity_available);
        $this->assertEquals(1, $lot->quantity_received);
        $this->assertSame([
            'available_registered' => 1, 'outstanding_binding' => 1.0, 'free_serials' => 0, 'serial_deficit' => 0,
        ], app(LotSerialRegistry::class)->poolsForLots($first->tenant_id, collect([$lot]))[$lot->id]);
        $this->assertThrows(fn () => $stock->cancel(StockDocument::findOrFail($receipt['document']['id']), $this->admin), ValidationException::class);
        $transfer = DB::table('execution_transfers')->where('voucher_line_id', $line->id)->sole();
        DB::transaction(fn () => app(MaterialHandoffService::class)->returnMaterial(
            $main, $transfer->id, $lot->lot_number, 1, 'RETURN-BOX', '退回未装配半成品', $issuer
        ));
        $this->assertStocked($first, $receipt);
    }

    public function test_reversing_an_unused_receipt_clears_the_sn_pool_and_old_idempotency_key(): void
    {
        $unit = $this->completeBox($this->boxOrder());
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $first = $this->putAway($unit, headers: $key);
        $url = $this->storeUrl($unit);
        $input = ['location_code' => 'SF-1'];
        $this->postJson($url, $input, $key)->assertOk()->assertJsonPath('data.document.id', $first['document']['id']);
        $this->postJson($url, ['location_code' => 'SF-2'], $key)->assertConflict();
        $document = StockDocument::findOrFail($first['document']['id']);
        $lot = MaterialLot::findOrFail($first['lot']['id']);
        $stock = app(StockDocumentService::class);
        $stock->cancel($document, $this->admin);
        $stock->cancel($document, $this->admin);
        $this->assertSame(StockDocument::STATUS_CANCELLED, $document->refresh()->status);
        $this->assertDatabaseCount('execution_semi_finished_receipts', 0);
        $this->assertNull($unit->refresh()->material_id);
        $this->assertSame(SerialUnit::STATUS_IN_PRODUCTION, $unit->status);
        $this->assertArrayNotHasKey('received_lot_id', $unit->extra_data ?? []);
        $this->assertArrayNotHasKey('semi_finished_location_id', $unit->extra_data ?? []);
        $this->assertEquals(0, $lot->refresh()->quantity_available);
        $this->assertEquals(0, $lot->quantity_received);
        $this->assertEquals(0, $lot->material->stock_quantity);
        $this->assertSame(0, app(LotSerialRegistry::class)->poolsForLots($unit->tenant_id, collect([$lot]))[$lot->id]['available_registered']);
        $this->postJson($url, $input, $key)->assertNotFound();
        $this->getJson(self::BENCH)->assertOk()->assertJsonPath('data.pending_units.0.can_store', true);
        $this->getJson(self::API.'/trace/search?type=serial&q=BOX-1')->assertOk()
            ->assertJsonPath('data.semi_finished_stock', null);
        $second = $this->putAway($unit);
        $this->assertNotSame($first['document']['id'], $second['document']['id']);
        $this->assertSame($lot->id, $second['lot']['id']);
        $this->assertStocked($unit, $second);
        $this->postJson($url, $input, $key)->assertNotFound();
    }

    private function assertBlocked(SerialUnit $unit): void
    {
        $unit->refresh();
        $card = Execution::card($unit);
        $state = app(SemiFinishedStockService::class)->canStore($unit, $card, Execution::plan($card->release_id));
        $this->assertFalse($state['eligible']);
        $this->assertNotEmpty($state['reason']);
        $this->useFixtureRole('operator')->postJson($this->storeUrl($unit), ['location_code' => 'SF-1'])
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', $state['reason']);
        $this->assertDatabaseMissing('execution_semi_finished_receipts', ['serial_unit_id' => $unit->id]);
    }

    public function test_reversing_an_unissued_held_sn_preserves_its_block_and_hold_reason(): void
    {
        $unit = $this->completeBox($this->boxOrder());
        $receipt = $this->putAway($unit);
        $unit = app(SerialTraceService::class)->blockUnit($unit, $this->operator, ScrapReason::factory()->create());
        $hold = $unit->extra_data['hold'];
        $lot = MaterialLot::findOrFail($receipt['lot']['id']);
        $this->assertSame(0, app(LotSerialRegistry::class)->listForLot($lot)['available_registered']);
        $this->assertEquals(1, $lot->quantity_available);
        $document = StockDocument::findOrFail($receipt['document']['id']);
        app(StockDocumentService::class)->cancel($document, $this->admin);
        $this->assertSame(StockDocument::STATUS_CANCELLED, $document->refresh()->status);
        $this->assertEquals(0, $lot->refresh()->quantity_received);
        $this->assertEquals(0, $lot->quantity_available);
        $this->assertNull($unit->refresh()->material_id);
        $this->assertArrayNotHasKey('received_lot_id', $unit->extra_data);
        $this->assertArrayNotHasKey('semi_finished_location_id', $unit->extra_data);
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->status);
        $this->assertSame($hold, $unit->extra_data['hold']);
        $this->assertBlocked($unit);
    }

    public function test_incomplete_work_and_authorized_but_unresolved_shortages_cannot_enter_stock(): void
    {
        $order = $this->boxOrder();
        $unit = $this->launchUnit($order);
        $this->assertBlocked($unit);
        app(UnitShortageService::class)->authorize($unit, 1, $this->fixture['material']->id, 'A', 1, 'deferred_sn',
            '待补录核心件 SN', $this->fixture['users']['quality']);
        $this->startUnit($unit);
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'completed');
        $this->assertNotNull(Execution::card($unit)->completed_at);
        $this->assertBlocked($unit);
        $this->getJson(self::BENCH)->assertOk()->assertJsonPath('data.pending_units.0.can_store', false);
    }

    public function test_clearance_is_rechecked_for_missing_sn_holds_rework_and_bad_parts_after_completion(): void
    {
        $unit = $this->completeBox($this->boxOrder());
        $card = Execution::card($unit);
        $quality = $this->fixture['users']['quality'];
        $unit->update(['serial_no' => null]);
        $this->assertBlocked($unit);
        $unit->update(['serial_no' => 'BOX-1']);
        $hold = DB::table('execution_holds')->insertGetId([
            'card_id' => $card->id, 'batch_id' => $card->batch_id, 'step_no' => 1, 'kind' => 'ipqc',
            'reason' => '暂停入库', 'raised_by' => $quality->id, 'created_at' => now(),
        ]);
        $this->assertBlocked($unit);
        DB::table('execution_holds')->where('id', $hold)->update(['cleared_at' => now(), 'cleared_by' => $quality->id]);
        $rework = DB::table('execution_reworks')->insertGetId([
            'card_id' => $card->id, 'target_step' => 1, 'test_step' => 1, 'reason' => '复核',
            'opened_by' => $quality->id, 'status' => 'open',
        ]);
        $this->assertBlocked($unit);
        DB::table('execution_reworks')->where('id', $rework)->update(['closed_at' => now(), 'status' => 'closed']);
        app(BadPartWorkflowService::class)->register(['serial_unit_id' => $unit->id, 'defect_reason' => '复检发现裂纹'], $quality);
        $this->assertBlocked($unit);
        $this->assertDatabaseMissing('material_lots', ['lot_number' => 'SF-WO-BOX']);
    }

    public function test_branch_orders_are_excluded_even_when_their_completed_route_has_a_manufactured_material(): void
    {
        $order = $this->boxOrder();
        $unit = $this->completeBox($order);
        DB::table(PreassemblyInventory::BATCHES)->insert([
            'tenant_key' => $unit->tenant_id, 'request_id' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
            'code' => 'PA-B-SOURCE', 'work_order_id' => $order->id, 'release_id' => $order->execution_release_id,
            'product_revision_id' => $order->product_revision_id, 'workstation_id' => $this->station->id,
            'location_id' => ReceivingLocation::where('code', 'RAW-1')->sole()->id, 'planned_qty' => 1,
            'requires_quality' => false, 'created_by' => $this->fixture['users']['pmc']->id,
        ]);
        $this->assertBlocked($unit);
        $this->getJson(self::BENCH)->assertOk()->assertJsonCount(0, 'data.pending_units');
    }

    public function test_producer_fallback_requires_one_active_serial_material_and_rejects_ambiguous_legacy_links(): void
    {
        $order = $this->boxOrder();
        $unit = $this->completeBox($order);
        $service = app(SemiFinishedStockService::class);
        $material = $service->resolveMaterial($order);
        $this->assertSame('CONTROL-BOX', $material->code);
        $material->update(['is_active' => false]);
        $this->assertNull($service->resolveMaterial($order));
        $this->assertBlocked($unit);
        $other = ProcessTemplate::factory()->create(['product_type_id' => $order->product_type_id, 'version' => 2]);
        $material->update(['is_active' => true, 'tracking_type' => 'batch', 'producing_process_template_id' => $other->id]);
        $this->assertBlocked($unit);
        $material->update(['tracking_type' => 'serial']);
        $this->assertSame($material->id, $service->resolveMaterial($order)->id);
        Material::factory()->manufactured($other->id)->create(['tracking_type' => 'serial']);
        $this->assertThrows(fn () => $service->resolveMaterial($order), ValidationException::class);
        $this->assertBlocked($unit);
    }

    public function test_lots_are_partitioned_by_location_and_receipt_lines_must_match_the_original_unit_and_lot(): void
    {
        $order = $this->boxOrder(2);
        $one = $this->completeBox($order);
        $two = $this->completeBox($order, 2);
        $this->useFixtureRole('operator')->getJson(self::BENCH.'?pending_page=2&per_page=1')->assertOk()
            ->assertJsonPath('data.summary.pending', 2)->assertJsonPath('data.pending_units.0.id', $two->id);
        $first = $this->putAway($one);
        $second = $this->putAway($two, 'SF-2');
        $this->assertNotSame($first['lot']['id'], $second['lot']['id']);
        $this->assertStringStartsWith('SF-WO-BOX-SF-2', $second['lot']['lot_number']);
        $this->getJson(self::BENCH.'?stocked_page=2&per_page=1')->assertOk()->assertJsonPath('data.summary.stocked', 2)
            ->assertJsonPath('data.stocked_units.0.id', $one->id);
        $document = StockDocument::with('lines')->findOrFail($first['document']['id']);
        $validator = app(FinishedGoodsService::class);
        $validator->validateDocument($document);
        foreach (['quantity' => 2, 'material_id' => $this->fixture['material']->id, 'material_lot_id' => $second['lot']['id']] as $key => $value) {
            $document->load('lines')->lines->sole()->setAttribute($key, $value);
            $this->assertThrows(fn () => $validator->validateDocument($document), ValidationException::class);
        }
        $stock = app(StockDocumentService::class);
        $forged = $stock->createDraft([
            'work_order_id' => $order->id, 'type' => StockDocument::TYPE_MATERIAL_RECEIPT, 'warehouse_id' => $document->warehouse_id,
            'lines' => [['material_id' => $first['material']['id'], 'material_lot_id' => $first['lot']['id'], 'quantity' => 1]],
        ], $this->admin);
        $this->assertThrows(fn () => $stock->post($forged, $this->admin), ValidationException::class);
        $this->assertSame(StockDocument::STATUS_DRAFT, $forged->refresh()->status);
        $this->assertEquals(2, Material::findOrFail($first['material']['id'])->stock_quantity);
    }

    public function test_recovered_subassembly_tracks_its_new_lot_and_cannot_be_issued_from_quarantine_or_reversed(): void
    {
        $box = $this->completeBox($this->boxOrder());
        $stock = $this->putAway($box);
        $box->refresh();
        $lot = MaterialLot::findOrFail($stock['lot']['id']);
        $order = $this->mainOrder($lot->material);
        $voucher = $this->releaseVoucher($order);
        $line = $voucher->lines->sole();
        $url = self::WAREHOUSE."/vouchers/$voucher->id/lines/$line->id";
        $input = ['lot' => $lot->lot_number, 'quantity' => 1];
        $transfer = $this->useFixtureRole('receiving')->postJson("$url/issue", $input + ['reference' => 'REC-ISSUE'])
            ->assertOk()->json('data.execution_transfers.0.id');
        $this->useFixtureRole('operator')->postJson("$url/receive", $input + ['transfer_id' => $transfer])->assertOk();
        $parent = $this->launchUnit($order, 'CDU-REC');
        $this->scan($box->serial_no, $this->startUnit($parent))->assertOk();
        $binding = $parent->components()->installed()->sole();
        $binding->update(['unbound_at' => now()]);
        $service = app(ComponentRecoveryService::class);
        $service->recordRemoval($binding, $this->operator);
        $this->assertThrows(
            fn () => DB::transaction(fn () => $service->decide($binding, true, 'QUARANTINE', '拆回待转库', $this->fixture['users']['quality'])),
            ValidationException::class,
        );
        DB::transaction(fn () => $service->decide($binding, true, 'RAW-1', '拆回入物料库', $this->fixture['users']['quality']));

        $recovery = DB::table('execution_component_recoveries')->where('binding_id', $binding->id)->sole();
        $returned = MaterialLot::findOrFail($recovery->recovered_lot_id);
        $this->assertSame($recovery->location_id, $returned->extra_data['receiving_location_id']);
        $this->assertSame($returned->id, $box->refresh()->extra_data['received_lot_id']);
        $this->assertSame($returned->id, LotSerialRegistry::releasedSemiFinishedLots($box->tenant_id, collect([$box->id]))->get($box->id));
        $quarantineBin = ReceivingLocation::where('code', 'QUARANTINE')->sole();
        $returned->update(['extra_data' => [...($returned->extra_data ?? []), 'receiving_location_id' => $quarantineBin->id]]);
        $this->assertTrue(MaterialHandoffService::issueLocations(collect([$returned]), $box->tenant_id)->isEmpty());
        $doc = StockDocument::findOrFail($recovery->stock_document_id);
        $this->assertThrows(fn () => app(StockDocumentService::class)->cancel($doc, $this->admin), ValidationException::class);
        $this->assertTrue($doc->refresh()->isPosted());
        $this->assertEquals(1, $returned->refresh()->quantity_available);
        $this->assertEquals(0, $lot->refresh()->quantity_available);
    }
}
