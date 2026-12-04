<?php

namespace Tests\Feature\Web\Operator;

use App\Models\Inspection;
use App\Models\InspectionPlan;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\PurchaseIntakeStandard;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Execution\Execution;
use App\Support\InspectionPermissions;
use Database\Seeders\IssueTypesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PurchaseReceivingTest extends TestCase
{
    use RefreshDatabase;

    private User $receiver;

    private PurchaseOrderLine $line;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(IssueTypesSeeder::class);
        $this->receiver = $this->operator(InspectionPermissions::RECEIVE, InspectionPermissions::PERFORM);
        $this->material = Material::factory()->create(['code' => 'SYN-M-15', 'stock_quantity' => 0, 'is_active' => true]);
        InspectionPlan::create([
            'name' => 'Synthetic dimensions', 'material_id' => $this->material->id,
            'criteria' => [['name' => 'Diameter', 'type' => 'measurement', 'spec_min' => 9.8, 'spec_max' => 10.2]],
            'is_active' => true, 'published_at' => now(),
        ]);
        $this->line = $this->purchaseLine('1', '8.000');
    }

    public function test_identical_material_barcodes_match_distinct_purchase_and_delivery_lines(): void
    {
        $second = $this->purchaseLine('2', '4.000');
        $this->actingAs($this->receiver)
            ->get('/operator/receiving?order_no=SYN-PO-1&material_code=SYN-M-15')
            ->assertInertia(fn (Assert $page) => $page->component('operator/receiving/Index')
                ->has('purchaseLines', 2)->where('purchaseLines.0.line_no', '1')->where('purchaseLines.1.line_no', '2'));

        $this->post('/operator/receiving', $this->body($this->line))->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/operator/receiving', $this->body($this->line))->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/operator/receiving', $this->body($second))->assertSessionHasErrors('delivery_line_no');
        $this->post('/operator/receiving', $this->body($second, ['delivery_line_no' => '2']))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('purchase_receipts', 2);
        $this->assertDatabaseCount('inspections', 2);
        $this->assertDatabaseCount('stock_documents', 0);
    }

    public function test_partial_receipt_blocks_excess_and_wrong_revision_and_buyer_can_close_the_remainder(): void
    {
        $this->actingAs($this->receiver);
        $this->post('/operator/receiving', $this->body($this->line, ['material_revision' => 'B']))
            ->assertSessionHasErrors('purchase_line_id');
        $this->post('/operator/receiving', $this->body($this->line))->assertSessionHasNoErrors();
        $this->post('/operator/receiving', $this->body($this->line, ['delivery_no' => 'SYN-D2', 'received_qty' => 5]))
            ->assertSessionHasErrors('received_qty');

        $url = "/operator/receiving/purchase-lines/{$this->line->id}/close";
        $this->post($url, ['close_reason' => 'Supplier confirmed'])->assertForbidden();
        $this->actingAs($this->operator(InspectionPermissions::CLOSE_RECEIVING))
            ->post($url, ['close_reason' => 'Supplier confirmed'])->assertSessionHasNoErrors();
        $this->assertSame(4.0, $this->line->fresh()->remainingQuantity());
        $this->actingAs($this->receiver)->post('/operator/receiving', $this->body($this->line, ['delivery_no' => 'SYN-D2']))
            ->assertSessionHasErrors('purchase_line_id');
    }

    public function test_required_result_and_barcode_gates_then_one_stock_post_for_repeat_scan(): void
    {
        $warehouse = Warehouse::factory()->rawMaterial()->create();
        $location = ReceivingLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'BIN-A1', 'name' => 'A1']);
        $this->actingAs($this->receiver)->post('/operator/receiving', $this->body($this->line));
        $receipt = PurchaseReceipt::firstOrFail();
        $inspection = $receipt->inspection;
        $base = "/operator/inspections/{$inspection->id}";
        $putAway = "/operator/receiving/{$receipt->id}/put-away";
        $scans = ['lot_code' => $inspection->lot_number, 'location_code' => $location->code];

        $this->post($putAway, $scans)->assertSessionHasErrors('lot_code');
        $this->post("$base/complete")->assertSessionHasErrors('notes');
        $this->assertSame(Inspection::STATUS_PENDING, $inspection->fresh()->status);
        $this->patch("$base/results/{$inspection->results->sole()->id}", ['value_numeric' => 10])->assertRedirect();
        $this->post("$base/complete")->assertSessionHasNoErrors();

        $this->assertSame(Inspection::STATUS_PASS, $inspection->fresh()->status);
        $this->assertDatabaseCount('material_lots', 0);
        $this->post($putAway, ['lot_code' => 'WRONG', ...['location_code' => $location->code]])->assertSessionHasErrors('lot_code');
        $this->post($putAway, ['lot_code' => $inspection->lot_number, 'location_code' => 'WRONG'])->assertSessionHasErrors('location_code');
        $this->post($putAway, $scans)->assertSessionHasNoErrors();
        $this->post($putAway, $scans)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('stock_documents', 1);
        $this->assertSame(StockDocument::STATUS_POSTED, $receipt->fresh()->stockDocument->status);
        $this->assertSame($location->id, $receipt->fresh()->receiving_location_id);
        $this->assertSame('4.0000', MaterialLot::firstOrFail()->quantity_available);
        $this->assertEquals(4, $this->material->fresh()->stock_quantity);
    }

    public function test_failed_batch_cannot_be_released_through_generic_disposition_or_put_away(): void
    {
        $this->actingAs($this->operator())->get('/operator/receiving')->assertForbidden();
        $receiver = $this->operator(InspectionPermissions::RECEIVE);
        $this->actingAs($receiver)->post('/operator/receiving', $this->body($this->line))->assertSessionHasNoErrors();
        $receipt = PurchaseReceipt::firstOrFail();
        $inspection = $receipt->inspection;
        $base = "/operator/inspections/{$inspection->id}";
        $this->get($base)->assertForbidden();

        $this->actingAs($this->operator(InspectionPermissions::DISPOSITION));
        $this->patch("$base/results/{$inspection->results->sole()->id}", ['value_numeric' => 11])->assertRedirect();
        $this->post("$base/complete")->assertSessionHasNoErrors();
        $this->assertSame(Inspection::STATUS_FAIL, $inspection->fresh()->status);
        $this->post("$base/disposition", ['disposition' => Inspection::DISPOSITION_ACCEPT_WITH_DEVIATION])
            ->assertSessionHas('error');
        $this->post("$base/disposition", ['disposition' => Inspection::DISPOSITION_QUARANTINE])->assertSessionHasNoErrors();

        $location = ReceivingLocation::create(['warehouse_id' => Warehouse::factory()->rawMaterial()->create()->id, 'code' => 'B', 'name' => 'B']);
        $this->actingAs($receiver)->post("/operator/receiving/{$receipt->id}/put-away", [
            'lot_code' => $inspection->lot_number, 'location_code' => $location->code,
        ])->assertSessionHasErrors('lot_code');
        $this->assertDatabaseCount('stock_documents', 0);
    }

    public function test_paper_delivery_independently_records_short_and_complete_rows_and_supports_rescans(): void
    {
        $second = $this->purchaseLine('2', '4.000');
        $this->actingAs($this->receiver);
        $short = $this->paper(['purchase_line_no' => '1', 'received_qty' => 2]);
        $this->post('/operator/receiving/intake', $short)->assertSessionHasNoErrors();
        $this->post('/operator/receiving/intake', $short)->assertSessionHasNoErrors();
        $this->post('/operator/receiving/intake', [...$short, 'received_qty' => 1])->assertSessionHasErrors('delivery_line_no');
        $this->post('/operator/receiving/intake', $this->paper(['delivery_line_no' => '2', 'purchase_line_no' => '2']))
            ->assertSessionHasNoErrors();
        $this->post('/operator/receiving/intake', $this->paper(['delivery_no' => 'SYN-D2', 'purchase_line_no' => '1']))
            ->assertSessionHasNoErrors();

        $held = PurchaseReceipt::where('intake_hold', 'short')->sole();
        $this->assertNull($held->inspection_id);
        $this->assertSame('2.000', $held->received_qty);
        $this->assertSame($second->id, PurchaseReceipt::where('delivery_line_no', '2')->sole()->purchase_order_line_id);
        $this->assertDatabaseCount('inspections', 2);
        $this->assertSame(2.0, $this->line->remainingQuantity());

        $path = "/operator/receiving/{$held->id}/review";
        $this->post($path, ['purchase_review_note' => 'Supplier confirmed delivered quantity'])->assertForbidden();
        $buyer = $this->operator(InspectionPermissions::CLOSE_RECEIVING);
        $this->actingAs($buyer)->post($path, ['purchase_review_note' => 'Supplier confirmed delivered quantity'])->assertSessionHasNoErrors();
        $this->assertSame($buyer->id, $held->fresh()->purchase_reviewed_by_id);
        $this->assertNotNull($held->fresh()->inspection_id);
        $this->assertDatabaseCount('purchase_receipts', 3);
    }

    public function test_entire_delivery_is_atomic_and_idempotent_across_distinct_purchase_lines_and_supplier_batches(): void
    {
        $second = $this->purchaseLine('2', '4.000');
        $second->update(['revision' => 'B', 'project_no' => 'SYN-PROJECT-B']);
        PurchaseIntakeStandard::create([
            'material_id' => $this->material->id, 'revision' => 'B',
            'mode' => PurchaseIntakeStandard::MODE_ORDINARY, 'published_by_id' => $this->receiver->id,
        ]);
        $this->actingAs($this->receiver)->getJson('/operator/receiving/intake/purchase-lines?'.http_build_query([
            'supplier_code' => 'SYN-SUP', 'order_no' => $this->line->order_no, 'material_code' => $this->material->code,
        ]))->assertOk()->assertJsonCount(2)->assertJsonPath('1.project_no', 'SYN-PROJECT-B');

        $header = ['supplier_code' => 'SYN-SUP', 'delivery_no' => 'SYN-D1'];
        $first = array_diff_key($this->paper(['purchase_line_no' => '1', 'supplier_lots' => [
            ['reference' => 'SYN-B-1', 'quantity' => 3], ['reference' => 'SYN-B-2', 'quantity' => 1],
        ]]), $header);
        $next = [...$first, 'delivery_line_no' => '2', 'purchase_line_no' => '2', 'supplier_lots' => [
            ['reference' => 'SYN-B-1', 'quantity' => 4],
        ]];
        $url = '/operator/receiving/intake-delivery';
        $this->post($url, [...$header, 'rows' => [$first, [...$next, 'received_qty' => 3]]])
            ->assertSessionHasErrors('rows.1.supplier_lots');
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inspections', 0);
        $this->assertDatabaseCount('inspection_results', 0);
        $this->assertDatabaseCount('material_lots', 0);
        $this->assertDatabaseCount('stock_documents', 0);

        $this->post($url, [...$header, 'rows' => [$first, [...$next, 'delivery_line_no' => '1']]])
            ->assertSessionHasErrors(['rows.0.delivery_line_no', 'rows.1.delivery_line_no']);
        $this->post($url, [...$header, 'rows' => [$first, $next]])->assertSessionHasNoErrors();
        $this->post($url, [...$header, 'rows' => [$next, $first]])->assertSessionHasNoErrors();
        $this->post($url, [...$header, 'rows' => [$first, [...$next, 'expected_qty' => 5]]])
            ->assertSessionHasErrors('rows.1.delivery_line_no');

        $this->assertDatabaseCount('purchase_receipts', 2);
        $this->assertDatabaseCount('inspections', 1);
        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertSame($this->line->id, PurchaseReceipt::where('delivery_line_no', '1')->sole()->purchase_order_line_id);
        $this->assertSame($second->id, PurchaseReceipt::where('delivery_line_no', '2')->sole()->purchase_order_line_id);
        $this->get('/operator/receiving?supplier_code=SYN-SUP&delivery_no=SYN-D1')
            ->assertInertia(fn (Assert $page) => $page->has('receipts', 2)
                ->where('receipts.0.receiving_state', 'inspection_pending')->where('receipts.0.can_put_away', false)
                ->where('receipts.0.supplier_lots.1.reference', 'SYN-B-2')
                ->where('receipts.1.receiving_state', 'ready_to_put_away')->where('receipts.1.can_put_away', true));
    }

    public function test_electronic_delivery_line_matches_exact_purchase_line_and_unknown_rows_remain_on_hold(): void
    {
        $second = $this->purchaseLine('2', '4.000');
        $unknown = [...$this->paper(), 'delivery_line_no' => '3'];
        $this->actingAs($this->receiver)->post('/operator/receiving/intake', $unknown)->assertSessionHasNoErrors();
        $ambiguous = PurchaseReceipt::sole();
        $this->assertSame('unmatched', $ambiguous->intake_hold);
        $this->assertNull($ambiguous->purchase_order_line_id);

        app(\App\Console\Commands\ImportPurchaseReceivingSnapshot::class)->importData([
            'snapshot_at' => now()->format('Y-m-d H:i:s'),
            'delivery_lines' => [[
                'supplier_code' => 'SYN-SUP', 'delivery_no' => 'SYN-D1', 'delivery_line_no' => '1',
                'organization_code' => 'SYN-ORG', 'order_no' => 'SYN-PO-1', 'purchase_line_no' => '2',
                'material_code' => $this->material->code, 'material_revision' => 'A', 'expected_qty' => 4,
            ]],
        ], $this->receiver->tenant_id);
        $this->getJson('/operator/receiving/delivery?supplier_code=SYN-SUP&delivery_no=SYN-D1')
            ->assertOk()->assertJsonPath('rows.0.purchase_line_no', '2')->assertJsonPath('recorded.0', '3');
        $this->post('/operator/receiving/intake', $this->paper())->assertSessionHasNoErrors();
        $this->post('/operator/receiving/intake', $this->paper(['delivery_line_no' => '2', 'purchase_line_no' => '1']))
            ->assertSessionHasNoErrors();
        $this->assertSame($second->id, PurchaseReceipt::where('delivery_line_no', '1')->sole()->purchase_order_line_id);
        $this->assertSame('electronic_mismatch', PurchaseReceipt::where('delivery_line_no', '2')->sole()->intake_hold);
        $this->assertDatabaseCount('inspections', 1);
    }

    public function test_required_certificate_and_quality_signature_each_gate_paper_intake(): void
    {
        $quality = $this->operator(Execution::QUALITY, InspectionPermissions::DISPOSITION);
        $this->actingAs($quality)->post("/operator/receiving/purchase-lines/{$this->line->id}/standard", [
            'mode' => PurchaseIntakeStandard::MODE_QUALITY, 'certificate_name' => 'Synthetic material certificate',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->receiver)->post('/operator/receiving/intake', $this->paper(['purchase_line_no' => '1']))
            ->assertSessionHasNoErrors();
        $receipt = PurchaseReceipt::sole();
        $this->assertSame('certificate_pending', $receipt->intake_hold);
        $this->assertNull($receipt->inspection_id);
        $doc = "/operator/receiving/{$receipt->id}/certificate";
        $this->post($doc, ['certificate_ref' => 'SYN-CERT-1'])->assertForbidden();
        $this->actingAs($quality)->post($doc, ['certificate_ref' => 'SYN-CERT-1'])->assertSessionHasNoErrors();
        $inspection = $receipt->fresh()->inspection;
        $base = "/operator/inspections/{$inspection->id}";
        $this->actingAs($this->receiver)
            ->patch("$base/results/{$inspection->results->sole()->id}", ['value_numeric' => 10])->assertSessionHasNoErrors();
        $this->post("$base/complete")->assertSessionHasNoErrors();
        $this->assertFalse($receipt->fresh()->canPutAway());
        $this->get($base)->assertInertia(fn (Assert $page) => $page->where('receivingState', 'release_pending')
            ->where('receivingDelivery.delivery_no', 'SYN-D1'));
        $this->post("$base/disposition", ['disposition' => 'accept'])->assertForbidden();
        $this->actingAs($quality)->post("$base/disposition", ['disposition' => 'accept'])->assertSessionHasNoErrors();
        $this->assertTrue($receipt->fresh()->canPutAway());
        $this->get($base)->assertInertia(fn (Assert $page) => $page->where('receivingState', 'ready_to_put_away')
            ->where('receivingDelivery', null));
        $this->assertDatabaseCount('stock_documents', 0);
    }

    public function test_ordinary_delivery_retains_multiple_supplier_batches_and_posts_to_mes_once(): void
    {
        $quality = $this->operator(Execution::QUALITY);
        $this->actingAs($quality)->post("/operator/receiving/purchase-lines/{$this->line->id}/standard", [
            'mode' => PurchaseIntakeStandard::MODE_ORDINARY,
        ])->assertSessionHasNoErrors();
        $row = $this->paper(['purchase_line_no' => '1', 'supplier_lots' => [
            ['reference' => 'SYN-B-2', 'quantity' => 3], ['reference' => 'SYN-B-1', 'quantity' => 1],
        ]]);
        $this->actingAs($this->receiver)->post('/operator/receiving/intake', $row)->assertSessionHasNoErrors();
        $this->post('/operator/receiving/intake', [...$row, 'supplier_lots' => array_reverse($row['supplier_lots'])])
            ->assertSessionHasNoErrors();
        $receipt = PurchaseReceipt::sole();
        $this->assertNull($receipt->inspection_id);
        $this->assertTrue($receipt->canPutAway());
        $this->get('/operator/receiving?supplier_code=SYN-SUP&delivery_no=SYN-D1')
            ->assertInertia(fn (Assert $page) => $page->has('receipts', 1)->where('receipts.0.supplier_lots.0.reference', 'SYN-B-1')
                ->where('receipts.0.erp_synced', false));
        $location = ReceivingLocation::create([
            'warehouse_id' => Warehouse::factory()->rawMaterial()->create()->id, 'code' => 'SYN-BIN', 'name' => 'Synthetic bin',
        ]);
        $url = "/operator/receiving/{$receipt->id}/put-away";
        $scans = ['lot_code' => $receipt->intake_code, 'location_code' => $location->code];
        $this->post($url, $scans)->assertSessionHasNoErrors();
        $this->post($url, $scans)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('inspections', 0);
        $this->assertDatabaseCount('stock_documents', 1);
        $this->assertDatabaseCount('material_lots', 2);
        $this->assertDatabaseHas('material_lots', ['supplier_lot_no' => 'SYN-B-1', 'quantity_available' => 1]);
        $this->assertDatabaseHas('material_lots', ['supplier_lot_no' => 'SYN-B-2', 'quantity_available' => 3]);
        $this->assertEquals(4, $this->material->fresh()->stock_quantity);
    }

    public function test_multi_batch_resolution_requires_explicit_quantities_and_only_releases_named_batches(): void
    {
        $quality = $this->operator(InspectionPermissions::DISPOSITION);
        $this->actingAs($this->receiver)->post('/operator/receiving/intake', $this->paper([
            'purchase_line_no' => '1', 'supplier_lots' => [
                ['reference' => 'SYN-HOLD', 'quantity' => 3], ['reference' => 'SYN-OK', 'quantity' => 1],
            ],
        ]))->assertSessionHasNoErrors();
        $receipt = PurchaseReceipt::sole();
        $inspection = $receipt->inspection;
        $inspection->update(['status' => Inspection::STATUS_FAIL]);
        $resolution = ['receipt_id' => $receipt->id, 'deviation' => false, 'reason' => 'Synthetic sorting record'];
        $path = '/operator/execution/resolution';
        $this->actingAs($quality)->post($path, [...$resolution, 'quantity' => 1])->assertSessionHasErrors('execution');
        $this->post($path, [...$resolution, 'batches' => [
            ['reference' => 'SYN-HOLD', 'accepted_qty' => 0], ['reference' => 'SYN-OTHER', 'accepted_qty' => 1],
        ]])->assertSessionHasErrors('execution');
        $this->assertDatabaseCount('material_lots', 0);
        $this->post($path, [...$resolution, 'batches' => [
            ['reference' => 'SYN-HOLD', 'accepted_qty' => 0], ['reference' => 'SYN-OK', 'accepted_qty' => 1],
        ]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('material_lots', ['supplier_lot_no' => 'SYN-HOLD', 'quantity_available' => 0,
            'lot_number' => $receipt->intake_code.'-H-B1', 'status' => MaterialLot::STATUS_QUARANTINE]);
        $location = ReceivingLocation::create([
            'warehouse_id' => Warehouse::factory()->rawMaterial()->create()->id, 'code' => 'SYN-LOT-BIN', 'name' => 'Synthetic batch bin',
        ]);
        $putAway = "/operator/receiving/{$receipt->id}/put-away";
        $this->actingAs($this->receiver)->post($putAway, ['lot_code' => $receipt->intake_code.'-P', 'location_code' => $location->code])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('material_lots', ['supplier_lot_no' => 'SYN-OK', 'quantity_available' => 1,
            'lot_number' => $receipt->intake_code.'-P-B2', 'status' => MaterialLot::STATUS_RELEASED]);
        $this->assertEquals(1, $this->material->fresh()->stock_quantity);
        $this->get("/operator/receiving/{$receipt->id}/label?batch=0")->assertNotFound();
        $this->get("/operator/receiving/{$receipt->id}/label?part=held&batch=0")->assertOk();
        $this->get("/operator/receiving/{$receipt->id}/label?batch=1")->assertOk();
    }

    public function test_quality_builds_and_publishes_web_plan_that_new_receipts_use(): void
    {
        $path = '/operator/inspections/plans';
        $original = InspectionPlan::sole();
        $this->actingAs($this->receiver)->get($path)->assertForbidden();
        $quality = $this->operator(Execution::QUALITY, InspectionPermissions::DISPOSITION);
        $data = ['material_id' => $this->material->id, 'name' => 'Synthetic visual release', 'criteria' => []];
        $this->actingAs($quality)->get($path)->assertInertia(fn (Assert $page) => $page->component('operator/inspections/Plans'));
        $this->patch("$path/{$original->id}", $data)->assertSessionHasNoErrors();
        $draft = InspectionPlan::where('root_id', $original->id)->sole();
        $this->assertTrue($draft->isDraft());
        $this->post("$path/{$draft->id}/publish")->assertSessionHasErrors('criteria');
        $this->patch("$path/{$draft->id}", [...$data, 'criteria' => [['name' => 'Synthetic visual check', 'type' => 'visual', 'required' => true]]])
            ->assertSessionHasNoErrors();
        $this->post("$path/{$draft->id}/publish")->assertSessionHasNoErrors();
        $this->assertFalse($original->fresh()->is_active);
        $this->assertTrue($draft->fresh()->is_active);

        $this->actingAs($this->receiver)->post('/operator/receiving/intake', $this->paper(['purchase_line_no' => '1']))
            ->assertSessionHasNoErrors();
        $inspection = PurchaseReceipt::sole()->inspection;
        $this->assertSame($draft->id, $inspection->inspection_plan_id);
        $this->assertSame(2, $inspection->plan_version);
        $this->assertSame('Synthetic visual check', $inspection->results->sole()->criterion_name);
    }

    public function test_newly_published_material_plan_is_used_by_new_receipts_alongside_older_plans(): void
    {
        $older = InspectionPlan::sole();
        $quality = $this->operator(Execution::QUALITY);
        $path = '/operator/inspections/plans';
        $this->actingAs($quality)->post($path, [
            'material_id' => $this->material->id, 'name' => 'Synthetic latest material plan',
            'criteria' => [['name' => 'Synthetic newest criterion', 'type' => 'visual', 'required' => true]],
        ])->assertSessionHasNoErrors();
        $new = InspectionPlan::where('name', 'Synthetic latest material plan')->sole();
        $this->post("$path/{$new->id}/publish")->assertSessionHasNoErrors();
        $this->assertTrue($older->fresh()->is_active);
        $this->actingAs($this->receiver)->post('/operator/receiving/intake', $this->paper(['purchase_line_no' => '1']))
            ->assertSessionHasNoErrors();

        $this->assertSame($new->id, PurchaseReceipt::sole()->inspection->inspection_plan_id);
    }

    private function paper(array $changes = []): array
    {
        return array_replace([
            'supplier_code' => 'SYN-SUP', 'delivery_no' => 'SYN-D1', 'delivery_line_no' => '1',
            'order_no' => 'SYN-PO-1', 'material_code' => $this->material->code, 'expected_qty' => 4, 'received_qty' => 4,
        ], $changes);
    }

    private function operator(string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole('Operator');
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function purchaseLine(string $number, string $quantity): PurchaseOrderLine
    {
        return PurchaseOrderLine::create([
            'organization_code' => 'SYN-ORG', 'order_no' => 'SYN-PO-1', 'line_no' => $number,
            'material_id' => $this->material->id, 'supplier_code' => 'SYN-SUP', 'revision' => 'A',
            'ordered_qty' => $quantity, 'snapshot_at' => now(),
        ]);
    }

    private function body(PurchaseOrderLine $line, array $changes = []): array
    {
        return array_replace([
            'purchase_line_id' => $line->id, 'order_no' => $line->order_no, 'material_code' => $this->material->code."\n",
            'supplier_code' => 'SYN-SUP', 'delivery_no' => 'SYN-D1', 'delivery_line_no' => '1',
            'material_revision' => 'A', 'received_qty' => 4,
        ], $changes);
    }
}
