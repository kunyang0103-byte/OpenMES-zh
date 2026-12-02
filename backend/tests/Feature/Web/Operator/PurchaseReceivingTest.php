<?php

namespace Tests\Feature\Web\Operator;

use App\Models\Inspection;
use App\Models\InspectionPlan;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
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
