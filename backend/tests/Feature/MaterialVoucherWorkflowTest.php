<?php

namespace Tests\Feature;

use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Models\Warehouse;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Warehouse\StockDocumentService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\MaterialVoucherFixture;
use Tests\TestCase;

class MaterialVoucherWorkflowTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
    }

    public function test_release_queues_the_locked_bom_once_and_empty_direct_bom_needs_no_voucher(): void
    {
        $order = $this->releaseOrder(4);
        $service = app(MaterialVoucherService::class);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $this->assertMatchesRegularExpression('/^ISS-\d{6}-[A-Z0-9]{26}$/', $voucher->voucher_no);
        $this->assertSame('auto_on_release', $voucher->voucher_type);
        $this->assertSame("release:{$order->id}:{$order->execution_release_id}", $voucher->source_key);
        $this->assertSame($this->fixture['users']['pmc']->id, $voucher->requested_by);
        $this->assertSame($this->fixture['line']->warehouse_id, $voucher->warehouse_id);
        $line = $voucher->lines()->sole();
        $this->assertSame('CDU-PUMP', $line->material_code);
        $this->assertSame('A', $line->material_revision);
        $this->assertSame(1, $line->step_no);
        $this->assertSame('4.0000', $line->qty_requested);
        $this->assertTrue($voucher->is($service->ensureReleaseVoucher($order)));
        $queue = $service->listQueue($order->tenant_id, ['warehouse_id' => $voucher->warehouse_id]);
        $this->assertSame(['requested' => 1, 'picking' => 0, 'issued' => 0, 'discrepancy' => 0, 'urgent' => 0], $queue['counts']);
        $this->assertTrue($queue['vouchers']->sole()->is($voucher));

        $voucher->delete();
        $this->assertSoftDeleted($voucher);
        $this->assertSoftDeleted($line);
        $this->assertSame($this->fixture['users']['pmc']->id, $voucher->fresh()->deleted_by_id);
        $replacement = $service->ensureReleaseVoucher($order);
        $this->assertNotSame($voucher->id, $replacement->id);
        $this->assertSame($voucher->source_key, $replacement->source_key);
        $replacement->delete();
        $plan = Execution::plan($order->execution_release_id);
        $plan['direct_bom'] = [];
        DB::table('execution_releases')->where('id', $order->execution_release_id)->update(['plan' => Execution::json($plan)]);
        $this->assertNull($service->ensureReleaseVoucher($order));
    }

    public function test_warehouse_dispatch_and_production_receipt_use_stock_handoff_and_keep_shortages(): void
    {
        $order = $this->releaseOrder(4);
        $service = app(MaterialVoucherService::class);
        $warehouse = $this->fixture['users']['receiving'];
        $operator = $this->fixture['users']['operator'];
        $warehouse->givePermissionTo(Execution::MATERIAL_SIGN);
        $plainOperator = \App\Models\User::factory()->create(['tenant_id' => $order->tenant_id])->assignRole('Operator')->givePermissionTo(Execution::OPERATE);
        $plainOperator->lines()->syncWithoutDetaching([$order->line_id]);
        $lot = $this->stockLot('VOUCHER-LOT');
        $voucher = $service->createProductionRequest($order, [['material_id' => $lot->material_id, 'qty_requested' => 4]], $operator, 'Stage next batch', 'urgent');
        $this->assertSame('production_request', $voucher->voucher_type);
        $line = $voucher->lines()->sole();

        $first = ['lot' => $lot->lot_number, 'quantity' => 2, 'reference' => 'PICK-1'];
        try {
            $service->issueLine($voucher, $line, $first, $operator);
            $this->fail('A production operator issued warehouse stock.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $line = $service->issueLine($voucher, $line, $first, $warehouse);
        $service->issueLine($voucher, $line, $first, $warehouse);
        $this->assertSame('picking', $voucher->fresh()->status);
        $this->assertCount(1, $line->linked_transfer_ids);
        $this->assertSame('2.0000', $line->qty_issued);
        $line = $service->issueLine($voucher, $line, [...$first, 'reference' => 'PICK-2'], $warehouse);
        $this->assertSame('issued', $voucher->fresh()->status);
        $this->assertSame($warehouse->id, $voucher->fresh()->issued_by);
        $this->assertSame(6.0, (float) $lot->fresh()->quantity_available);
        $this->assertCount(2, $line->linked_stock_document_ids);
        $firstTransfer = DB::table('execution_transfers')->where('id', $line->linked_transfer_ids[0])->first();
        $this->assertStringStartsWith($voucher->voucher_no.'/', $firstTransfer->reference);
        $this->assertSame($line->linked_stock_document_ids[0], $firstTransfer->stock_document_id);
        $this->assertSame(StockDocument::STATUS_POSTED, StockDocument::findOrFail($firstTransfer->stock_document_id)->status);

        $receipt = ['lot' => $lot->lot_number, 'quantity' => 2, 'transfer_id' => $firstTransfer->id];
        try {
            $service->receiveLine($voucher, $line, $receipt, $plainOperator);
            $this->fail('An operator without execution.material_sign signed material receipt.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertNull(DB::table('execution_transfers')->where('id', $firstTransfer->id)->value('signed_at'));
        }
        try {
            $service->receiveLine($voucher, $line, $receipt, $warehouse);
            $this->fail('The issuing actor signed their own delivery.');
        } catch (ValidationException) {
            $this->assertNull(DB::table('execution_transfers')->where('id', $firstTransfer->id)->value('signed_at'));
        }
        try {
            $service->receiveLine($voucher, $line, [...$receipt, 'quantity' => 3], $operator);
            $this->fail('Production signed for more than was issued.');
        } catch (ValidationException) {
            $this->assertSame('0.0000', $line->fresh()->qty_received);
        }
        $service->receiveLine($voucher, $line, $receipt, $operator);
        $service->receiveLine($voucher, $line, $receipt, $operator);
        $this->assertSame('partial_received', $voucher->fresh()->status);
        $this->assertSame('2.0000', $line->fresh()->qty_received);
        $line = $service->receiveLine($voucher, $line, [
            ...$receipt, 'transfer_id' => $line->linked_transfer_ids[1], 'quantity' => 1, 'discrepancy_reason' => 'One piece absent',
        ], $operator);
        $this->assertSame('discrepancy', $voucher->fresh()->status);
        $this->assertSame($operator->id, $voucher->fresh()->received_by);
        $this->assertSame('3.0000', $line->qty_received);
        $this->assertSame('1.0000', $line->qty_discrepancy);
        $this->assertSame('One piece absent', $line->discrepancy_reason);
        $queue = $service->listQueue($order->tenant_id, ['status' => 'discrepancy']);
        $this->assertSame(1, $queue['counts']['urgent']);
        $this->assertTrue($queue['vouchers']->sole()->is($voucher));

        try {
            app(\App\Services\Execution\MaterialHandoffService::class)->adjustDiscrepancy(
                $order, $line->linked_transfer_ids[1], $lot->lot_number, 1, 'SUPPLEMENT-DENIED', 'Plain operator', $plainOperator, false
            );
            $this->fail('An operator without execution.material_sign supplemented material discrepancy.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->executionAction('operator', 'supplement-material', [
            'order_id' => $order->id, 'lot' => $lot->lot_number, 'transfer_id' => $line->linked_transfer_ids[1],
            'quantity' => 1, 'reference' => 'SUPPLEMENT', 'reason' => 'Count confirmed',
        ]);
        $this->assertSame('received', $voucher->fresh()->status);
        $this->assertSame('4.0000', $line->fresh()->qty_received);
        $this->assertSame('0.0000', $line->fresh()->qty_discrepancy);

        $secondDocument = StockDocument::findOrFail($line->linked_stock_document_ids[1]);
        $secondDocument->update(['erp_reference' => 'EXISTING-EXTERNAL-REF']);
        $erpNumber = str_repeat('A', 128);
        $stamped = $service->stampErpVoucher($voucher, ['erp_voucher_no' => $erpNumber, 'erp_notes' => 'Posted by warehouse'], $warehouse);
        $this->assertSame('posted', $stamped->erp_sync_status);
        $this->assertNotNull($stamped->erp_synced_at);
        $this->assertSame('Posted by warehouse', $stamped->erp_notes);
        $this->assertSame($erpNumber, StockDocument::findOrFail($firstTransfer->stock_document_id)->erp_reference);
        $this->assertSame('EXISTING-EXTERNAL-REF', $secondDocument->fresh()->erp_reference);
        $this->assertSame('closed', $service->closeVoucher($voucher, $warehouse)->status);
    }

    public function test_voucher_can_be_cancelled_only_before_any_issue(): void
    {
        $order = $this->releaseOrder(2);
        $service = app(MaterialVoucherService::class);
        $warehouse = $this->fixture['users']['receiving'];
        $operator = $this->fixture['users']['operator'];
        $lot = $this->stockLot('CANCEL-LOT');
        $request = [['material_id' => $lot->material_id, 'step_no' => 1, 'quantity' => 1]];
        $cancelled = $service->createProductionRequest($order, $request, $operator);
        $this->assertSame('cancelled', $service->cancelVoucher($cancelled, $operator, 'Duplicate request')->status);
        $this->assertSame('Duplicate request', $cancelled->fresh()->cancelled_reason);

        $issued = $service->createProductionRequest($order, $request, $operator);
        $service->issueLine($issued, $issued->lines()->sole(), ['lot' => $lot->lot_number, 'quantity' => 1], $warehouse);
        $this->expectException(ValidationException::class);
        $service->cancelVoucher($issued, $operator, 'Already transferred');
    }

    public function test_voucher_is_invisible_to_another_tenant(): void
    {
        $order = $this->releaseOrder(2);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $other = $this->userInOtherTenant(Execution::OPERATE);
        $service = app(MaterialVoucherService::class);
        $this->assertCount(0, $service->listQueue($other->tenant_id, [])['vouchers']);
        $this->expectException(ModelNotFoundException::class);
        $service->cancelVoucher($voucher, $other, 'Cross-tenant request');
    }

    public function test_an_approved_substitute_is_counted_in_primary_bom_units(): void
    {
        $order = $this->releaseOrder(1);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $alternate = Material::where('code', 'CDU-WRONG')->sole();
        $lot = $this->stockLot('ALTERNATE-LOT', $alternate, 'R2');
        $substitutes = app(SubstituteApprovals::class);
        $substitutes->register($order, [
            'step_no' => 1, 'primary_material_id' => $voucher->lines()->sole()->material_id, 'primary_revision' => 'A',
            'actual_material_code' => $alternate->code, 'actual_revision' => 'R2', 'scope' => 'order',
            'primary_quantity' => 1, 'actual_quantity' => 2, 'valid_from' => today()->toDateString(), 'valid_until' => today()->toDateString(),
            'requires_quality' => true, 'reason' => 'Verified alternate', 'engineering_reference' => 'ENG-ALT',
        ], $this->fixture['users']['engineer']);
        $approval = DB::table('execution_substitute_approvals')->sole();
        $substitutes->confirmQuality($order, $approval->id, 'QA-ALT', $this->fixture['users']['quality']);

        $service = app(MaterialVoucherService::class);
        $line = $service->issueLine($voucher, $voucher->lines()->sole(), [
            'lot' => $lot->lot_number, 'quantity' => 2, 'substitute_approval_id' => $approval->id,
        ], $this->fixture['users']['receiving']);
        $this->assertSame('1.0000', $line->qty_issued);
        $this->assertSame('issued', $voucher->fresh()->status);
        $line = $service->receiveLine($voucher, $line, ['lot' => $lot->lot_number, 'quantity' => 2], $this->fixture['users']['operator']);
        $this->assertSame('1.0000', $line->qty_received);
        $this->assertSame('received', $voucher->fresh()->status);
        $this->assertSame(8.0, (float) $lot->fresh()->quantity_available);
    }

    public function test_erp_stamp_uses_transfer_foreign_keys_and_preserves_independent_references(): void
    {
        $order = $this->releaseOrder(3);
        $service = app(MaterialVoucherService::class);
        $warehouse = $this->fixture['users']['receiving'];
        $operator = $this->fixture['users']['operator'];
        $lot = $this->stockLot('PROVENANCE-LOT');
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        $other = $service->createProductionRequest($order, [['material_id' => $lot->material_id, 'quantity' => 1]], $operator);
        $dispatch = ['lot' => $lot->lot_number, 'quantity' => 1];
        $service->issueLine($voucher, $line, [...$dispatch, 'reference' => 'INDEPENDENT'], $warehouse);
        $line = $service->issueLine($voucher, $line, [...$dispatch, 'reference' => 'OWNED'], $warehouse);
        $otherLine = $service->issueLine($other, $other->lines()->sole(), $dispatch, $warehouse);
        [$independent, $owned] = $line->linked_stock_document_ids;
        $unrelated = $otherLine->linked_stock_document_ids[0];
        StockDocument::findOrFail($independent)->update(['erp_reference' => 'SAME-NUMBER']);
        $line->update(['linked_stock_document_ids' => [$unrelated, $independent], 'linked_transfer_ids' => []]);

        $service->stampErpVoucher($voucher, ['erp_voucher_no' => 'SAME-NUMBER'], $warehouse);
        $this->assertSame('SAME-NUMBER', StockDocument::findOrFail($owned)->erp_reference);
        $service->stampErpVoucher($voucher, ['erp_voucher_no' => 'OWNED-CORRECTION'], $warehouse);
        $this->assertSame('OWNED-CORRECTION', StockDocument::findOrFail($owned)->erp_reference);
        $this->assertSame('SAME-NUMBER', StockDocument::findOrFail($independent)->erp_reference);
        $this->assertNull(StockDocument::findOrFail($unrelated)->erp_reference);

        DB::table('execution_transfers')->where('stock_document_id', $owned)->update(['voucher_line_id' => $otherLine->id]);
        $service->stampErpVoucher($other, ['erp_voucher_no' => 'OTHER-VOUCHER'], $warehouse);
        $this->assertSame('OWNED-CORRECTION', StockDocument::findOrFail($owned)->erp_reference);
        DB::table('execution_transfers')->where('stock_document_id', $owned)->update(['voucher_line_id' => $line->id]);
        app(StockDocumentService::class)->acknowledge(StockDocument::findOrFail($owned), 'OWNED-CORRECTION');
        $service->stampErpVoucher($voucher, ['erp_voucher_no' => 'AFTER-INDEPENDENT-ACK'], $warehouse);
        $this->assertSame('OWNED-CORRECTION', StockDocument::findOrFail($owned)->erp_reference);
        $this->assertNull(StockDocument::findOrFail($owned)->voucher_erp_stamp);
    }

    public function test_line_numbers_are_unique_among_live_lines_only(): void
    {
        $voucher = Voucher::where('work_order_id', $this->releaseOrder(1)->id)->sole();
        $line = $voucher->lines()->sole();
        try {
            DB::transaction(fn () => $line->replicate()->save());
            $this->fail('The voucher accepted a duplicate active line number.');
        } catch (UniqueConstraintViolationException) {
            $this->assertCount(1, $voucher->lines()->get());
        }
        $line->delete();
        $this->assertSoftDeleted($line);
        $replacement = $line->replicate(['deleted_at', 'deleted_by_id']);
        $replacement->save();
        $this->assertSame($line->line_no, $voucher->lines()->sole()->line_no);
    }

    public function test_issue_line_allows_cross_warehouse_lot_and_rejects_inactive_or_finished_goods_warehouse_lot(): void
    {
        $order = $this->releaseOrder(2);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        $issuer = $this->fixture['users']['receiving'];
        $tenantId = $order->tenant_id;

        $altRaw = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $tenantId, 'code' => 'ALT-WF']);
        $inactive = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $tenantId, 'code' => 'OFF-WF', 'is_active' => false]);
        $fg = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $tenantId, 'code' => 'FG-WF']);
        $stockInto = function (Warehouse $wh, string $code) use ($issuer): MaterialLot {
            $material = $this->fixture['material'];
            $lot = MaterialLot::factory()->create([
                'tenant_id' => $wh->tenant_id, 'material_id' => $material->id, 'lot_number' => $code,
                'warehouse_id' => $wh->id, 'quantity_received' => 5, 'quantity_available' => 0, 'extra_data' => ['revision' => 'A'],
            ]);
            $stock = app(StockDocumentService::class);
            $stock->post($stock->createDraft([
                'tenant_id' => $issuer->tenant_id, 'type' => StockDocument::TYPE_MATERIAL_RECEIPT, 'warehouse_id' => $wh->id,
                'lines' => [['material_id' => $material->id, 'material_lot_id' => $lot->id, 'quantity' => 5]],
            ], $issuer), $issuer);

            return $lot->fresh();
        };

        $altLot = $stockInto($altRaw, 'WF-ALT-LOT');
        $offLot = $stockInto($inactive, 'WF-OFF-LOT');
        $fgLot = $stockInto($fg, 'WF-FG-LOT');
        $fg->update(['kind' => Warehouse::KIND_FINISHED_GOODS]);

        $service = app(MaterialVoucherService::class);
        $updated = $service->issueLine($voucher, $line, ['lot' => $altLot->lot_number, 'quantity' => 1, 'reference' => 'WF-CROSS'], $issuer);
        $this->assertSame('1.0000', $updated->qty_issued);
        $this->assertSame($altRaw->id, StockDocument::findOrFail($updated->linked_stock_document_ids[0])->warehouse_id);

        foreach ([$offLot->lot_number, $fgLot->lot_number] as $rejectedLot) {
            try {
                $service->issueLine($voucher, $line->fresh(), ['lot' => $rejectedLot, 'quantity' => 1, 'reference' => 'WF-BAD-'.$rejectedLot], $issuer);
                $this->fail("Expected inactive/finished-goods lot {$rejectedLot} to be rejected.");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('仓库', collect($e->errors())->flatten()->first());
            }
        }
    }
}
