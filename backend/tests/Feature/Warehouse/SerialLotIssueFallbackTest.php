<?php

namespace Tests\Feature\Warehouse;

use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\PurchaseOrderLine;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Services\Execution\Execution;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\UnitProductionService;
use App\Services\Traceability\BindingException;
use App\Services\Traceability\SerialTraceService;
use App\Services\Warehouse\PurchaseReceivingService;
use App\Support\InspectionPermissions;
use App\Support\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\ProcessInspectionFixture;
use Tests\TestCase;

class SerialLotIssueFallbackTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const WAREHOUSE = '/api/mes/v1/warehouse';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
    }

    private function voucher(int $quantity, bool $serial = true, ?string $secondMode = null): Voucher
    {
        if ($serial) {
            $this->fixture['material']->update(['tracking_type' => 'serial']);
        }
        if ($secondMode !== null) {
            $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
            $items = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR);
            $items[] = [...$items[0], 'step' => 2, 'supply_mode' => $secondMode];
            $bom->update(['materials' => Execution::json($items)]);
        }
        $order = $this->releaseOrder($quantity);

        return Voucher::with('lines')->where('work_order_id', $order->id)->sole();
    }

    private function part(MaterialLot $lot, string $sn): SerialUnit
    {
        $part = SerialUnit::factory()->create([
            'serial_no' => $sn, 'tenant_id' => $lot->tenant_id, 'material_id' => $lot->material_id,
            'status' => SerialUnit::STATUS_COMPLETED, 'extra_data' => ['received_lot_id' => (string) $lot->id],
        ]);
        Execution::claim($part, $sn);

        return $part;
    }

    public function test_purchase_put_away_serials_cover_issue_without_duplicate_registration(): void
    {
        $voucher = $this->voucher(2);
        $receiver = $this->fixture['users']['receiving'];
        $purchase = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        $receipt = $purchase->receipts()->create([
            'supplier_code' => $purchase->supplier_code, 'delivery_no' => 'DEL-SN', 'delivery_line_no' => '1',
            'material_revision' => $purchase->revision, 'received_qty' => 3, 'received_by_id' => $receiver->id, 'intake_code' => 'LOT-1A',
        ]);
        app(PurchaseReceivingService::class)->putAway($receipt, 'LOT-1A', 'CDU-R01', $receiver, ['PA-1', 'PA-2', 'PA-3']);

        $base = self::WAREHOUSE."/vouchers/$voucher->id";
        $path = "$base/lines/{$voucher->lines[0]->id}/issue";
        $issue = ['lot' => 'LOT-1A', 'quantity' => 2, 'reference' => 'PRE-REGISTERED'];
        $this->useFixtureRole('receiving')->getJson($base)->assertOk()
            ->assertJsonPath('data.lines.0.capture_mode', 'serial')
            ->assertJsonPath('data.lines.0.material_tracking_type', 'serial')
            ->assertJsonPath('data.lines.0.available_lots.0.tracking_type', 'serial')
            ->assertJsonPath('data.lines.0.available_lots.0.registered_serial_count', 3)
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 3);
        $this->postJson($path, $issue + ['serials' => ['REDUNDANT']])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该批次已登记足够零件序列号，无需重复录入。');
        $this->postJson($path, $issue)->assertOk()
            ->assertJsonPath('data.lines.0.available_lots.0.registered_serial_count', 3)
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 1);
        $this->postJson($path, $issue)->assertOk()->assertJsonCount(1, 'data.execution_transfers');
        $this->assertDatabaseCount('serial_units', 3);
        $this->assertSame($receipt->id, SerialUnit::findByIdentifier('PA-1')->extra_data['purchase_receipt_id']);
    }

    public function test_issue_registers_only_the_missing_parts_and_the_same_reference_requires_the_same_serials(): void
    {
        ProcessInspectionFixture::qualify($this->fixture);
        $voucher = $this->voucher(2);
        $line = $voucher->lines->sole();
        $lot = $this->stockLot('LOT-SN');
        $base = self::WAREHOUSE."/vouchers/$voucher->id/lines/$line->id";
        $issue = ['lot' => $lot->lot_number, 'quantity' => 2, 'reference' => 'FALLBACK'];
        $this->useFixtureRole('receiving')->postJson("$base/issue", $issue)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该核心件批次（LOT-SN）缺少零件序列号，发料须补录 2 个零件 SN。');
        $this->assertDatabaseCount('execution_transfers', 0);
        $transfer = $this->postJson("$base/issue", $issue + ['serials' => [' part- b ', 'part-a']])->assertOk()
            ->assertJsonPath('data.lines.0.available_lots.0.registered_serial_count', 2)
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 0)->json('data.execution_transfers.0.id');
        foreach (['PART-A', 'PART-B'] as $sn) {
            $unit = SerialUnit::where('serial_no', $sn)->sole();
            $this->assertSame($lot->material_id, $unit->material_id);
            $this->assertSame(SerialUnit::STATUS_COMPLETED, $unit->status);
            $this->assertEquals([
                'revision' => 'A', 'received_lot_id' => $lot->id, 'issue_transfer_id' => $transfer,
                'issue_voucher_line_id' => $line->id, 'registered_at_issue' => true,
            ], $unit->extra_data);
            $this->assertDatabaseHas('execution_identifiers', [
                'tenant_key' => $lot->tenant_id, 'identifier' => $sn, 'serial_unit_id' => $unit->id,
            ]);
        }

        $this->postJson("$base/issue", $issue + ['serials' => ['PART-A', 'PART-B']])->assertOk()
            ->assertJsonCount(1, 'data.execution_transfers')->assertJsonPath('data.execution_transfers.0.id', $transfer);
        $this->postJson("$base/issue", [...$issue, 'quantity' => 1, 'serials' => ['PART-C']])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '同一发料凭据的批号、数量或替代批准不一致。');
        foreach ([[], ['PART-A', 'PART-C']] as $changed) {
            $this->postJson("$base/issue", $issue + ['serials' => $changed])->assertUnprocessable()
                ->assertJsonPath('errors.execution.0', '重复发料的零件序列号与首笔不一致。');
        }
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertSame('8.0000', $lot->fresh()->quantity_available);
        $this->assertDatabaseCount('serial_units', 2);
        $this->useFixtureRole('operator')->postJson("$base/receive", [
            'lot' => $lot->lot_number, 'transfer_id' => $transfer, 'quantity' => 2,
        ])->assertOk();

        $operator = $this->fixture['users']['operator'];
        $operator->givePermissionTo('view work orders');
        $station = $this->fixture['stations'][0]->id;
        $production = app(UnitProductionService::class);
        $first = $production->launch($voucher->workOrder, 'FG-1', $operator, $station);
        $second = $production->launch($voucher->workOrder, 'FG-2', $operator, $station);
        $trace = app(SerialTraceService::class);
        $context = ['workstation_id' => $station, 'step_number' => 1, 'quantity' => 1];
        $binding = $trace->bindComponent($first, 'PART-A', $operator, $context);
        $this->assertSame($lot->id, $binding->material_lot_id);
        $this->getJson('/api/mes/v1/trace/search?type=component_sn&q=part-a')->assertOk()
            ->assertJsonPath('data.component.status', 'bound')->assertJsonPath('data.component.lot_id', $lot->id)
            ->assertJsonPath('data.bindings.0.unit.id', $first->id)->assertJsonPath('data.bindings.0.unit.psn', 'FG-1');
        $this->assertSame([
            'available_registered' => 1, 'outstanding_binding' => 1.0, 'free_serials' => 0, 'serial_deficit' => 0,
        ], app(LotSerialRegistry::class)->poolsForLots($lot->tenant_id, collect([$lot]))[$lot->id]);
        $this->expectException(BindingException::class);
        $trace->bindComponent($second, 'PART-A', $operator, $context);
    }

    public function test_one_more_piece_requires_serials_for_both_the_historical_deficit_and_new_issue(): void
    {
        $voucher = $this->voucher(3);
        $lot = $this->stockLot('LOT-LEGACY', stockQuantity: 5);
        $this->executionAction('receiving', 'dispatch-material', [
            'order_id' => $voucher->work_order_id, 'lot' => $lot->lot_number, 'quantity' => 2, 'reference' => 'LEGACY',
        ]);
        $base = self::WAREHOUSE."/vouchers/$voucher->id";
        $path = "$base/lines/{$voucher->lines[0]->id}/issue";
        $this->getJson($base)->assertOk()
            ->assertJsonPath('data.lines.0.available_lots.0.registered_serial_count', 0)
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 0)
            ->assertJsonPath('data.lines.0.available_lots.0.serial_deficit', 2);

        $issue = ['lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'CATCH-UP'];
        $this->postJson($path, $issue + ['serials' => ['NEW-1']])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该核心件批次（LOT-LEGACY）缺少零件序列号，发料须补录 3 个零件 SN。');
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertDatabaseCount('serial_units', 0);
        $this->postJson($path, $issue + ['serials' => ['OLD-1', 'OLD-2', 'NEW-1']])->assertOk()
            ->assertJsonPath('data.lines.0.available_lots.0.registered_serial_count', 3)
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 0)
            ->assertJsonPath('data.lines.0.available_lots.0.serial_deficit', 0);
        $this->assertDatabaseCount('execution_transfers', 2);
        $this->assertSame('2.0000', $lot->fresh()->quantity_available);
    }

    public function test_pending_issues_reserve_serials_and_returning_a_piece_frees_one_for_reissue(): void
    {
        $voucher = $this->voucher(5);
        $lot = $this->stockLot('LOT-REUSE', stockQuantity: 5);
        $base = self::WAREHOUSE."/vouchers/$voucher->id";
        $line = "$base/lines/{$voucher->lines[0]->id}";
        $issue = ['lot' => $lot->lot_number, 'quantity' => 2];
        $transfer = $this->useFixtureRole('receiving')->postJson("$line/issue", $issue + [
            'reference' => 'FIRST', 'serials' => ['A1', 'A2'],
        ])->assertOk()->json('data.execution_transfers.0.id');
        $this->postJson("$line/issue", $issue + ['reference' => 'SECOND', 'serials' => ['B1']])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该核心件批次（LOT-REUSE）缺少零件序列号，发料须补录 2 个零件 SN。');
        $this->postJson("$line/issue", $issue + ['reference' => 'SECOND', 'serials' => ['B1', 'B2']])->assertOk()
            ->assertJsonPath('data.lines.0.available_lots.0.registered_serial_count', 4)
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 0);
        $this->useFixtureRole('operator')->postJson("$line/receive", $issue + ['transfer_id' => $transfer])->assertOk();
        $this->useFixtureRole('receiving')->postJson(self::WAREHOUSE.'/returns', [
            'transfer_id' => $transfer, 'voucher_id' => $voucher->id, 'lot' => $lot->lot_number,
            'quantity' => 1, 'reference' => 'RETURN-1', 'reason' => '余料退库',
        ])->assertCreated();
        $this->getJson($base)->assertOk()->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 1);
        $this->postJson("$line/issue", ['lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'REISSUE'])->assertOk()
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 0);
        $this->assertDatabaseCount('serial_units', 4);
        $this->assertSame('1.0000', $lot->fresh()->quantity_available);
    }

    public function test_actual_substitute_tracking_and_physical_quantity_determine_the_partial_shortfall(): void
    {
        $voucher = $this->voucher(1, serial: false);
        $line = $voucher->lines->sole();
        $primary = $this->stockLot('LOT-BATCH');
        $alternate = Material::where('code', 'CDU-WRONG')->sole();
        $alternate->update(['tracking_type' => 'serial']);
        $lot = $this->stockLot('LOT-ALT', $alternate, 'R2');
        $this->part($lot, 'ALT-1');
        $approvals = app(SubstituteApprovals::class);
        $approvals->register($voucher->workOrder, [
            'step_no' => 1, 'primary_material_id' => $primary->material_id, 'primary_revision' => 'A',
            'actual_material_code' => $alternate->code, 'actual_revision' => 'R2', 'scope' => 'order',
            'primary_quantity' => 1, 'actual_quantity' => 2, 'valid_from' => today()->toDateString(), 'valid_until' => today()->toDateString(),
            'requires_quality' => true, 'reason' => '替代件已核定', 'engineering_reference' => 'ENG-ALT',
        ], $this->fixture['users']['engineer']);
        $approval = DB::table('execution_substitute_approvals')->sole();
        $approvals->confirmQuality($voucher->workOrder, $approval->id, 'QA-ALT', $this->fixture['users']['quality']);
        $base = self::WAREHOUSE."/vouchers/$voucher->id";
        $path = "$base/lines/$line->id/issue";
        $this->useFixtureRole('receiving')->postJson($path, ['lot' => $primary->lot_number, 'quantity' => 1, 'serials' => ['WRONG']])
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', '仅需逐台绑码的序列号物料需要录入零件 SN。');
        $lots = $this->getJson($base)->assertOk()->assertJsonPath('data.lines.0.tracking_type', 'batch')
            ->assertJsonPath('data.lines.0.capture_mode', 'batch')
            ->assertJsonPath('data.lines.0.material_tracking_type', 'batch')
            ->json('data.lines.0.available_lots');
        $candidate = collect($lots)->firstWhere('lot_number', 'LOT-ALT');
        $this->assertSame('serial', $candidate['tracking_type']);
        $this->assertSame(1, $candidate['registered_serial_count']);
        $this->assertSame(1, $candidate['free_serial_count']);
        $issue = ['lot' => $lot->lot_number, 'quantity' => 2, 'substitute_approval_id' => $approval->id];
        $this->postJson($path, $issue)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该核心件批次（LOT-ALT）缺少零件序列号，发料须补录 1 个零件 SN。');
        $this->postJson($path, $issue + ['serials' => ['ALT-2']])->assertOk()->assertJsonPath('data.lines.0.qty_issued', '1.0000');
        $part = SerialUnit::findByIdentifier('ALT-2');
        $this->assertSame($alternate->id, $part->material_id);
        $this->assertSame('R2', $part->extra_data['revision']);
    }

    public function test_consumables_neither_require_nor_reserve_serials_from_the_same_lot(): void
    {
        $voucher = $this->voucher(1, secondMode: 'factory_consumable');
        [$core, $consumable] = $voucher->lines;
        $lot = $this->stockLot('LOT-CONSUMABLE');
        $this->part($lot, 'SHARED-1');
        $base = self::WAREHOUSE."/vouchers/$voucher->id/lines";
        $issue = ['lot' => $lot->lot_number, 'quantity' => 1];
        $this->useFixtureRole('receiving')->postJson("$base/$consumable->id/issue", $issue + ['serials' => ['EXTRA']])
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', '仅需逐台绑码的序列号物料需要录入零件 SN。');
        $this->postJson("$base/$consumable->id/issue", $issue)->assertOk()
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 1);
        $this->postJson("$base/$core->id/issue", $issue)->assertOk()
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 0);
        $this->assertDatabaseCount('serial_units', 1);
    }

    public function test_batch_shares_a_lot_and_rolls_back_stock_serials_and_identifiers_on_conflict(): void
    {
        $voucher = $this->voucher(1, secondMode: 'factory_bind');
        [$first, $second] = $voucher->lines;
        $lot = $this->stockLot('LOT-SHARED');
        $path = self::WAREHOUSE."/vouchers/$voucher->id/batch-issue";
        $payload = ['reference' => 'BATCH', 'items' => [
            ['line_id' => $first->id, 'lot' => $lot->lot_number, 'quantity' => 1, 'serials' => ['B-1']],
            ['line_id' => $second->id, 'lot' => $lot->lot_number, 'quantity' => 1, 'serials' => ['b -1']],
        ]];
        $this->useFixtureRole('receiving')->postJson($path, $payload)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', "第 2 行（{$second->material_code}）：零件序列号 B-1 已登记，请核对后重新录入。");
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->assertDatabaseCount('serial_units', 0);
        $this->assertDatabaseMissing('execution_identifiers', ['identifier' => 'B-1']);
        $this->assertDatabaseMissing('stock_documents', ['type' => StockDocument::TYPE_MATERIAL_ISSUE]);
        $this->assertSame('10.0000', $lot->fresh()->quantity_available);
        $this->assertSame('0.0000', $first->fresh()->qty_issued);

        $payload['items'][1]['serials'] = [str_repeat('X', 101)];
        $this->postJson($path, $payload)->assertUnprocessable()->assertJsonValidationErrors('items.1.serials.0');
        $payload['items'][1]['serials'] = ['B-2'];
        $this->postJson($path, $payload)->assertOk()->assertJsonCount(2, 'data.execution_transfers')
            ->assertJsonPath('data.lines.0.available_lots.0.registered_serial_count', 2)
            ->assertJsonPath('data.lines.1.available_lots.0.free_serial_count', 0);
        $this->postJson($path, $payload)->assertOk()->assertJsonCount(2, 'data.execution_transfers');
        $this->assertDatabaseCount('serial_units', 2);
        $this->assertSame('8.0000', $lot->fresh()->quantity_available);
    }

    public function test_invalid_or_reserved_identifiers_and_unauthorized_issues_cannot_move_stock(): void
    {
        $voucher = $this->voucher(2);
        $lot = $this->stockLot('LOT-CHECK');
        $path = self::WAREHOUSE."/vouchers/$voucher->id/lines/{$voucher->lines[0]->id}/issue";
        $issue = ['lot' => $lot->lot_number, 'quantity' => 2, 'serials' => ['P-1', 'P-2']];
        $this->actingAsGuest('web')->postJson($path, $issue)->assertUnauthorized();
        $this->useFixtureRole('operator')->postJson($path, $issue)->assertForbidden();
        $other = $this->fixture['users']['other'] = $this->userInOtherTenant(InspectionPermissions::RECEIVE);
        $this->useFixtureRole('other');
        app(TenantContext::class)->within($other->tenant_id, fn () => $this->postJson($path, $issue)->assertNotFound());

        $this->useFixtureRole('receiving');
        $owner = SerialUnit::factory()->create(['tenant_id' => $lot->tenant_id, 'serial_no' => 'USED-SN', 'psn' => 'USED-PSN']);
        Execution::reserveFinalSerial($owner, 'RESERVED', 1);
        $this->postJson($path, [...$issue, 'quantity' => '1.5'])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '序列号物料发料数量须为正整数。');
        foreach (['USED-SN', 'USED-PSN', 'RESERVED'] as $taken) {
            $this->postJson($path, [...$issue, 'serials' => ['P-1', $taken]])->assertUnprocessable()
                ->assertJsonPath('errors.execution.0', "零件序列号 {$taken} 已登记，请核对后重新录入。");
        }
        foreach ([['P-1', 'p -1'], ['P-1', 'PA-U-'.str_repeat('0', 26)], ['P-1', ' '], ['P-1', str_repeat('X', 101)],
            ['P-1', 2], ['key' => 'P-1'], 'P-1', array_fill(0, 501, 'X')] as $invalid) {
            $this->postJson($path, [...$issue, 'serials' => $invalid])->assertUnprocessable();
        }
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'P-1']);
        $this->assertSame('10.0000', $lot->fresh()->quantity_available);
    }

    public function test_pool_filters_quality_holds_recoveries_and_mismatched_lot_metadata_in_bulk(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $alternate = Material::where('code', 'CDU-WRONG')->sole();
        $alternate->update(['tracking_type' => 'serial']);
        $lot = $this->stockLot('LOT-POOL');
        $other = $this->stockLot('LOT-OTHER', $alternate);
        $this->part($lot, 'READY');
        $this->part($other, 'OTHER');
        $this->part($lot, 'WRONG-MATERIAL')->update(['extra_data' => ['received_lot_id' => $other->id]]);
        $this->part($lot, 'BAD-ID')->update(['extra_data' => ['received_lot_id' => $lot->id.'x']]);
        $this->part($lot, 'BLOCKED')->update(['status' => SerialUnit::STATUS_BLOCKED]);
        $held = $this->part($lot, 'HELD');
        $stop = DB::table('execution_lot_stops')->insertGetId([
            'material_lot_id' => $other->id, 'previous_status' => $other->status, 'reason' => '待复检',
            'stopped_by' => $this->fixture['users']['quality']->id, 'stopped_at' => now(),
        ]);
        DB::table('execution_lot_stop_units')->insert([
            'stop_id' => $stop, 'serial_unit_id' => $held->id, 'status_at_stop' => $held->status, 'held' => true,
        ]);
        $parent = SerialUnit::factory()->create(['tenant_id' => $lot->tenant_id]);
        foreach (['PENDING' => null, 'REJECTED' => 'rejected'] as $sn => $decision) {
            $part = $this->part($lot, $sn);
            $binding = SerialUnitComponent::create([
                'tenant_id' => $lot->tenant_id, 'serial_unit_id' => $parent->id, 'component_serial_unit_id' => $part->id,
                'material_lot_id' => $lot->id, 'identifier' => $sn, 'bound_at' => now()->subMinute(), 'unbound_at' => now(),
            ]);
            DB::table('execution_component_recoveries')->insert(['binding_id' => $binding->id, 'removed_at' => now(), 'decision' => $decision]);
        }

        $holdQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$holdQueries) {
            if (str_contains($query->sql, 'execution_lot_stop_units')) {
                $holdQueries++;
            }
        });
        $pools = app(LotSerialRegistry::class)->poolsForLots($lot->tenant_id, collect([$lot, $other]));
        $this->assertSame(1, $holdQueries);
        $this->assertSame(1, $pools[$lot->id]['available_registered']);
        $this->assertSame(1, $pools[$other->id]['free_serials']);
    }
}
