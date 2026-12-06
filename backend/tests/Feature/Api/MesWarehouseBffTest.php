<?php

namespace Tests\Feature\Api;

use App\Models\OpeningStockCount;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\InspectionPermissions;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Tests\Support\MaterialVoucherFixture;
use Tests\TestCase;

class MesWarehouseBffTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const PLANNING = '/api/mes/v1/planning';

    private const WAREHOUSE = '/api/mes/v1/warehouse';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
    }

    public function test_guest_and_policy_errors_are_json_even_with_html_accept(): void
    {
        $this->get(self::PLANNING.'/options', ['Accept' => 'text/html'])->assertUnauthorized()
            ->assertJsonPath('ok', false)->assertJsonPath('code', 'UNAUTHENTICATED')->assertHeaderMissing('Location');
        $this->post(self::WAREHOUSE.'/vouchers', [], ['Accept' => 'text/html'])->assertUnauthorized()->assertHeaderMissing('Location');
        $this->useFixtureRole('tester')->get(self::WAREHOUSE.'/vouchers')->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN')->assertHeaderMissing('Location');
        $this->useFixtureRole('operator')->post(self::PLANNING.'/orders')->assertForbidden()->assertHeaderMissing('Location');
        $this->useFixtureRole('pmc')->post(self::PLANNING.'/orders', [], ['Accept' => 'text/html'])
            ->assertUnprocessable()->assertJsonValidationErrors(['revision_id', 'line_id'], 'errors')->assertHeaderMissing('Location');
        $this->get(self::WAREHOUSE.'/vouchers/not-an-id')->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND')->assertHeaderMissing('Location');
    }

    public function test_release_replays_with_the_generated_voucher_and_exposes_planning_counts(): void
    {
        $actor = $this->useFixtureRole('pmc');
        $revision = $this->fixture['revisions']['A']->id;
        $actor->getJson(self::PLANNING.'/options')->assertOk()->assertJsonPath('data.revisions.0.bom_status', 'published');
        $sales = $actor->getJson(self::PLANNING.'/sales-lines?order_no=CDU-OTHER&revision_id='.$revision)
            ->assertOk()->assertJsonPath('data.0.remaining', 20)->json('data.0.id');
        $input = $this->planInput(21) + ['sales_line_id' => $sales, 'planned_start_at' => now()->addDay()->startOfSecond()->toIso8601String()];
        $released = $actor->postJson(self::PLANNING.'/orders', $input)->assertCreated()
            ->assertJsonPath('data.orders.0.status', WorkOrder::STATUS_ACCEPTED)
            ->assertJsonPath('data.orders.0.vouchers.0.voucher_type', 'auto_on_release')
            ->assertJsonCount(1, 'data.vouchers')->json('data');
        $this->assertNotEmpty($released['warning']);
        $this->assertNotEmpty($released['orders'][0]['planned_start_at']);
        $this->assertDatabaseCount('scheduled_operations', 0);
        $actor->postJson(self::PLANNING.'/orders', $input)->assertOk()->assertJsonPath('data.voucher_ids', $released['voucher_ids']);
        $actor->postJson(self::PLANNING.'/orders', [...$input, 'quantity' => 22])->assertConflict();
        $actor->getJson(self::PLANNING.'/orders?q=BFF-WO')->assertOk()->assertJsonPath('data.0.planned_qty', 21)
            ->assertJsonPath('data.0.launched_qty', 0)->assertJsonPath('data.0.held_qty', 0);
        $id = $released['orders'][0]['id'];
        $actor->postJson(self::PLANNING."/orders/$id/reduce-quantity", ['request_key' => 'reduce-1', 'reason' => 'Demand reduced', 'new_target' => 20])
            ->assertOk()->assertJsonPath('data.removed_qty', 1);
        $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE.'/vouchers?q=BFF-WO')
            ->assertOk()->assertJsonPath('data.vouchers.0.id', $released['voucher_ids'][0])->assertJsonPath('data.counts.requested', 1);
    }

    public function test_csrf_failure_and_split_cancellation_keep_the_json_transport(): void
    {
        $this->useFixtureRole('pmc');
        $csrf = $this->app->make(ValidateCsrfToken::class);
        $this->app->instance(ValidateCsrfToken::class, new class
        {
            public function handle(): never
            {
                throw new TokenMismatchException;
            }
        });
        $this->post(self::PLANNING.'/orders', $this->planInput(), ['Accept' => 'text/html'])->assertStatus(419)
            ->assertJsonPath('code', 'CSRF_MISMATCH')->assertHeaderMissing('Location');
        $this->app->instance(ValidateCsrfToken::class, $csrf);

        $input = [
            'order_no' => 'BFF-SPLIT', 'revision_id' => $this->fixture['revisions']['A']->id,
            'splits' => [['line_id' => $this->fixture['line']->id, 'quantity' => 2]],
        ];
        $id = $this->postJson(self::PLANNING.'/orders', $input)->assertCreated()->json('data.orders.0.id');
        $this->postJson(self::PLANNING."/orders/$id/cancel", ['request_key' => 'cancel-1', 'reason' => 'Plan cancelled'])
            ->assertOk()->assertJsonPath('data.new_target', 0)->assertJsonPath('data.order.status', WorkOrder::STATUS_CANCELLED);
    }

    public function test_manual_voucher_posts_issue_and_tracks_a_short_receipt_and_erp_reference(): void
    {
        $order = $this->useFixtureRole('pmc')->postJson(self::PLANNING.'/orders', $this->planInput())->assertCreated()->json('data.orders.0.id');
        $lot = $this->stockLot('BFF-LOT');
        $operator = $this->useFixtureRole('operator');
        $voucher = $operator->postJson(self::WAREHOUSE.'/vouchers', [
            'work_order_id' => $order, 'priority' => 'urgent', 'notes' => 'Prepare material', 'lines' => [
                ['material_id' => $lot->material_id, 'quantity' => '4.000'],
            ],
        ])->assertCreated()->assertJsonPath('data.voucher_type', 'production_request')->json('data');
        $id = $voucher['id'];
        $line = $voucher['lines'][0]['id'];
        $path = self::WAREHOUSE."/vouchers/$id/lines/$line";
        $issue = ['lot' => $lot->lot_number, 'quantity' => '4.000', 'reference' => 'BFF-ISSUE'];
        $operator->postJson($path.'/issue', $issue)->assertForbidden();
        $warehouse = $this->useFixtureRole('receiving');
        $posted = $warehouse->postJson($path.'/issue', $issue)->assertOk()->assertJsonPath('data.status', 'issued')->json('data');
        $document = $posted['stock_documents'][0]['id'];
        $transfer = $posted['execution_transfers'][0]['id'];
        $warehouse->postJson($path.'/issue', $issue)->assertOk()->assertJsonCount(1, 'data.execution_transfers');
        $warehouse->postJson(self::WAREHOUSE."/vouchers/$id/cancel", ['reason' => 'Cancel issued material'])->assertUnprocessable();
        $receive = ['lot' => $lot->lot_number, 'quantity' => '3.000', 'transfer_id' => $transfer, 'discrepancy_reason' => 'One unit missing'];
        $warehouse->postJson($path.'/receive', $receive)->assertForbidden();
        $this->useFixtureRole('operator')->postJson($path.'/receive', $receive)->assertOk()->assertJsonPath('data.status', 'discrepancy')
            ->assertJsonPath('data.lines.0.qty_discrepancy', '1.0000');
        $this->getJson(self::WAREHOUSE.'/vouchers?status=discrepancy&priority=urgent')->assertOk()
            ->assertJsonPath('data.counts.discrepancy', 1)->assertJsonPath('data.counts.urgent', 1);
        $warehouse = $this->useFixtureRole('receiving');
        $warehouse->postJson(self::WAREHOUSE."/vouchers/$id/erp-voucher", ['erp_voucher_no' => 'VOUCHER-ERP-1', 'erp_sync_status' => 'posted'])
            ->assertOk()->assertJsonPath('data.stock_documents.0.erp_reference', 'VOUCHER-ERP-1');
        $reconcile = self::WAREHOUSE."/erp/stock-documents/$document/reconcile";
        $warehouse->postJson($reconcile, ['erp_reference' => 'INDEPENDENT-ERP-1'])->assertOk()
            ->assertJsonPath('data.voucher.id', $id)->assertJsonPath('data.erp_status', 'acknowledged');
        $warehouse->postJson($reconcile, ['erp_reference' => 'OVERWRITE'])->assertConflict();
        $warehouse->postJson(self::WAREHOUSE."/vouchers/$id/erp-voucher", ['erp_voucher_no' => 'VOUCHER-ERP-2'])
            ->assertOk()->assertJsonPath('data.stock_documents.0.erp_reference', 'INDEPENDENT-ERP-1');
        $warehouse->getJson(self::WAREHOUSE.'/erp/reconciliation')->assertOk()->assertJsonPath('data.stock_documents.0.erp_reference', 'INDEPENDENT-ERP-1');
        $warehouse->getJson(self::WAREHOUSE.'/erp/reconciliation?unsynced_only=true')->assertOk()->assertJsonMissing(['id' => $document, 'erp_reference' => 'INDEPENDENT-ERP-1']);
        $foreign = $this->userInOtherTenant(InspectionPermissions::RECEIVE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreign, 'web')->get(self::WAREHOUSE."/vouchers/$id")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->postJson($reconcile, ['erp_reference' => 'CROSS-TENANT'])->assertNotFound();
    }

    public function test_extra_and_substitute_requests_require_their_respective_approvers(): void
    {
        $order = $this->useFixtureRole('pmc')->postJson(self::PLANNING.'/orders', $this->planInput())->assertCreated()->json('data.orders.0');
        $material = $this->fixture['material'];
        $extraPath = self::WAREHOUSE.'/extra-requests';
        $operator = $this->useFixtureRole('operator');
        $extra = $operator->postJson($extraPath, [
            'work_order_id' => $order['id'], 'material_id' => $material->id, 'material_revision' => 'A',
            'quantity' => '1.000', 'reason' => 'Extra assembly material',
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $operator->postJson("$extraPath/$extra/approve", ['side' => 'engineering'])->assertForbidden();
        $this->useFixtureRole('engineer')->postJson("$extraPath/$extra/approve", ['side' => 'engineering'])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $this->useFixtureRole('quality')->postJson("$extraPath/$extra/approve", ['side' => 'quality'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->getJson($extraPath.'?status=approved')->assertOk()->assertJsonPath('data.0.id', $extra);

        $path = self::WAREHOUSE.'/substitutes';
        $approved = $this->useFixtureRole('engineer')->postJson($path, [
            'work_order_id' => $order['id'], 'release_id' => $order['release_id'],
            'bom_line' => ['step' => 1, 'material_id' => $material->id, 'revision' => 'A'],
            'scope' => 'long', 'actual_material_code' => $material->code, 'actual_revision' => 'B',
            'primary_quantity' => '1.000', 'actual_quantity' => '1.000', 'valid_from' => today()->toDateString(),
            'engineering_reference' => 'ENG-1', 'requires_quality' => true, 'reason' => 'Equivalent released revision',
        ])->assertCreated()->assertJsonPath('data.status', 'pending_quality')->json('data.id');
        $this->postJson("$path/$approved/confirm-quality", ['quality_reference' => 'QUALITY-1'])->assertForbidden();
        $quality = $this->useFixtureRole('quality');
        $quality->postJson("$path/$approved/confirm-quality", ['quality_reference' => 'QUALITY-1'])->assertOk()->assertJsonPath('data.status', 'active');
        $quality->getJson("$path?work_order_id={$order['id']}")->assertOk()->assertJsonPath('data.0.id', $approved);
        $quality->postJson("$path/$approved/revoke", ['reason' => 'Use primary material'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $quality->getJson("$path?work_order_id={$order['id']}&include_inactive=true")->assertOk()->assertJsonPath('data.0.status', 'revoked');
    }

    public function test_delivery_rolls_back_earlier_rows_and_returns_labels_for_recorded_receipts(): void
    {
        $line = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        $this->useFixtureRole('quality')->postJson(self::WAREHOUSE."/receiving/purchase-lines/{$line->id}/standard", ['mode' => 'ordinary'])->assertCreated();
        $row = [
            'delivery_line_no' => '1', 'order_no' => 'CDU-PO', 'purchase_line_no' => '10', 'material_code' => 'CDU-PUMP',
            'material_revision' => 'A', 'expected_qty' => '4.000', 'received_qty' => '4.000',
        ];
        $second = [...$row, 'delivery_line_no' => '2', 'supplier_lots' => [['reference' => 'SUP-LOT-2', 'quantity' => '4.000']]];
        $header = ['supplier_code' => 'CDU-SUP', 'delivery_no' => 'BFF-DELIVERY'];
        $intake = self::WAREHOUSE.'/receiving/intake-delivery';
        $warehouse = $this->useFixtureRole('receiving');
        $warehouse->postJson($intake, $header + ['rows' => [$row, [...$second, 'received_qty' => '3.000']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['rows.1.supplier_lots'], 'errors');
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inspections', 0);
        $rows = $warehouse->postJson($intake, ['header' => $header, 'rows' => [$row, $second]])->assertCreated()
            ->assertJsonCount(2, 'data.receipts')->assertJsonPath('data.receipts.0.status', 'pending_putaway')->json('data.receipts');
        $this->assertSame('/operator/receiving/'.$rows[0]['id'].'/label', $rows[0]['label_url']);
        $warehouse->postJson($intake, $header + ['rows' => [$row, $second]])->assertOk();
        $this->assertSame(2, PurchaseReceipt::count());
        $warehouse->getJson(self::WAREHOUSE.'/receiving/receipts?status=pending_putaway')->assertOk()->assertJsonCount(2, 'data');
        $warehouse->getJson(self::WAREHOUSE.'/receiving/receipts?status=held')->assertOk()->assertJsonCount(0, 'data');
        $warehouse->getJson(self::WAREHOUSE.'/receiving/delivery?barcode='.$rows[0]['lot_code'])->assertOk()->assertJsonCount(2, 'data.receipts');
        $warehouse->getJson(self::WAREHOUSE.'/receiving/purchase-lines?q=CDU-SUP')->assertOk()->assertJsonPath('data.0.remaining_qty', '92.000');
        $warehouse->postJson(self::WAREHOUSE."/receiving/receipts/{$rows[0]['id']}/put-away", [
            'lot_code' => $rows[0]['lot_code'], 'location_code' => 'CDU-R01',
        ])->assertOk()->assertJsonPath('data.receipt.status', 'put_away');
        $warehouse->getJson(self::WAREHOUSE.'/inventory/materials?q='.$rows[0]['lot_code'])->assertOk()->assertJsonPath('data.0.bin.code', 'CDU-R01');
        $warehouse->getJson(self::WAREHOUSE.'/inventory/finished-goods')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_opening_ticket_is_bound_and_bins_require_management_permission(): void
    {
        $warehouse = $this->useFixtureRole('receiving');
        $opening = self::WAREHOUSE.'/opening-stock';
        $token = $warehouse->postJson($opening.'/preview', [
            'source_reference' => 'BFF-COUNT', 'source_row' => '1', 'quality_state' => 'pending',
        ])->assertOk()->json('data.token');
        $this->assertDatabaseCount('opening_stock_counts', 0);
        $this->useFixtureRole('quality')->postJson($opening.'/confirm', ['token' => $token])->assertConflict()->assertJsonPath('code', 'STALE_PREVIEW');
        $this->useFixtureRole('receiving')->postJson($opening.'/confirm', ['token' => $token])->assertCreated()
            ->assertJsonPath('data.quality_state', OpeningStockCount::PENDING);
        $this->postJson($opening.'/confirm', ['token' => $token])->assertOk();
        $this->getJson($opening)->assertOk()->assertJsonCount(1, 'data.counts')->assertJsonStructure(['data' => ['bins', 'materials']]);
        $this->postJson(self::WAREHOUSE.'/bins', [])->assertForbidden();

        $admin = User::factory()->create(['tenant_id' => $this->fixture['users']['receiving']->tenant_id]);
        $admin->assignRole('Admin');
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $id = $this->actingAs($admin, 'web')->postJson(self::WAREHOUSE.'/bins', [
            'warehouse_id' => $this->fixture['line']->warehouse_id, 'code' => 'BFF-BIN', 'name' => 'BFF bin', 'is_quarantine' => true,
        ])->assertCreated()->assertJsonPath('data.is_quarantine', true)->json('data.id');
        $this->putJson(self::WAREHOUSE."/bins/$id", ['is_quarantine' => false])->assertOk()->assertJsonPath('data.is_quarantine', false);
        $this->getJson(self::WAREHOUSE.'/bins?q=BFF-BIN')->assertOk()->assertJsonPath('data.0.is_quarantine', false);
    }

    private function planInput(int $quantity = 4): array
    {
        return [
            'plan_ref' => 'BFF-WO', 'revision_id' => $this->fixture['revisions']['A']->id,
            'line_id' => $this->fixture['line']->id, 'quantity' => $quantity,
        ];
    }
}
