<?php

namespace Tests\Feature\Web\Operator;

use App\Enums\ApiScope;
use App\Models\ApiKey;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\OpeningStockCount;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\InspectionPermissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OpeningStockTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/operator/receiving/opening-stock';

    private User $warehouseOperator;

    private User $qualityOperator;

    private Material $material;

    private ReceivingLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->warehouseOperator = $this->operator(InspectionPermissions::RECEIVE);
        $this->qualityOperator = $this->operator(InspectionPermissions::DISPOSITION);
        $this->material = Material::factory()->create(['stock_quantity' => 0, 'unit_of_measure' => 'pcs', 'tracking_type' => 'lot']);
        $this->location = ReceivingLocation::create([
            'warehouse_id' => Warehouse::factory()->rawMaterial()->create()->id,
            'code' => 'A-01', 'name' => 'Shelf A-01', 'is_active' => true,
        ]);
    }

    public function test_pending_count_is_previewed_without_stock_then_quality_reviews_the_same_source(): void
    {
        $this->actingAs($this->warehouseOperator);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('operator/receiving/OpeningStock')->where('canClear', false));
        $this->post(self::URL.'/preview', $this->countData())->assertForbidden();
        $pending = ['source_reference' => 'COUNT-17', 'source_row' => '1', 'quality_state' => 'pending', 'notes' => '标签部分破损'];
        $token = $this->preview($pending);
        $this->assertDatabaseCount('opening_stock_counts', 0);
        $this->confirm($token);
        $this->confirm($token);
        $count = OpeningStockCount::sole();
        $this->assertSame('pending', $count->quality_state);
        $this->assertNull($count->initial_count['quantity']);
        $this->assertDatabaseCount('material_lots', 0);
        $this->assertDatabaseCount('warehouse_stocks', 0);
        $this->assertDatabaseCount('stock_documents', 0);
        $this->post(self::URL.'/preview', [...$pending, 'quantity' => 2])->assertSessionHasErrors('source_row');

        $review = $this->countData(['review_id' => $count->id]);
        $token = $this->actingAs($this->qualityOperator)->preview($review);
        $this->assertDatabaseCount('stock_documents', 0);
        $this->confirm($token);
        $this->confirm($token);

        $count->refresh();
        $lot = $count->lot;
        $this->assertSame('cleared', $count->quality_state);
        $this->assertSame('标签部分破损', $count->initial_count['notes']);
        $this->assertSame('Q-RELEASE-9', $count->review_count['quality_reference']);
        $this->assertSame('原标签 A#17', $count->review_count['original_label']);
        $this->assertSame('pcs', $count->review_unit);
        $this->assertSame($this->warehouseOperator->id, $count->recorded_by_id);
        $this->assertSame($this->qualityOperator->id, $count->reviewed_by_id);
        $this->assertSame('ORIGINAL-LOT-17', $lot->lot_number);
        $this->assertSame('R2', $lot->extra_data['revision']);
        $this->assertSame($this->location->id, $lot->extra_data['receiving_location_id']);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lot->status);
        $this->assertEquals(2.125, $lot->quantity_available);
        $this->assertEquals(2.125, $this->material->fresh()->stock_quantity);
        $this->assertDatabaseHas('warehouse_stocks', ['material_lot_id' => $lot->id, 'warehouse_id' => $lot->warehouse_id, 'quantity' => 2.125]);
        $this->assertDatabaseHas('warehouse_stocks', ['material_lot_id' => null, 'warehouse_id' => $lot->warehouse_id, 'quantity' => 2.125]);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inspections', 0);
        $this->assertDatabaseCount('stock_documents', 1);
        $this->assertSame(StockDocument::STATUS_POSTED, $count->stockDocument->status);
        $this->assertNull($count->stockDocument->erp_synced_at);
        $this->assertNull($count->stockDocument->erp_reference);
    }

    public function test_existing_freeze_creates_no_stock_and_cannot_be_used_as_release_evidence(): void
    {
        $frozen = $this->countData(['quality_state' => 'frozen', 'quality_reference' => 'HOLD-44']);
        $this->actingAs($this->warehouseOperator)->confirm($this->preview($frozen));
        $count = OpeningStockCount::sole();
        $this->assertSame('frozen', $count->quality_state);
        $this->assertSame('HOLD-44', $count->initial_count['quality_reference']);
        $this->assertDatabaseCount('material_lots', 0);
        $this->assertDatabaseCount('warehouse_stocks', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->actingAs($this->qualityOperator)->post(self::URL.'/preview', [
            ...$frozen, 'quality_state' => 'cleared', 'review_id' => $count->id,
        ])->assertSessionHasErrors('quality_reference');
    }

    public function test_serials_are_counted_normalized_and_reused_as_identifiers(): void
    {
        $this->material->update(['tracking_type' => 'serial']);
        $serial = $this->countData(['lot_number' => null, 'quantity' => 1, 'serial_labels' => 'sn 17']);
        $this->actingAs($this->qualityOperator)->post(self::URL.'/preview', [...$serial, 'quantity' => 2])
            ->assertSessionHasErrors('serial_labels');
        $this->post(self::URL.'/preview', [...$serial, 'quantity' => 2, 'serial_labels' => "sn 17\nSN17"])
            ->assertSessionHasErrors('serial_labels');
        $this->confirm($this->preview($serial));
        $lot = MaterialLot::sole();
        $this->assertSame('SN17', $lot->lot_number);
        $this->assertSame('sn 17', OpeningStockCount::sole()->initial_count['serial_labels']);
        $this->assertSame($lot->id, SerialUnit::findByIdentifier('SN17')->extra_data['received_lot_id']);
        $this->post(self::URL.'/preview', [...$serial, 'source_row' => '2', 'lot_number' => 'LOT-NEW'])->assertSessionHasErrors('serial_labels');
        $this->assertDatabaseCount('stock_documents', 1);
    }

    public function test_preview_belongs_to_its_user_and_warehouse_context_is_rechecked(): void
    {
        $token = $this->actingAs($this->qualityOperator)->preview($this->countData());
        $this->actingAs($this->warehouseOperator)->post(self::URL.'/confirm', ['token' => $token])->assertSessionHasErrors('token');
        $this->location->update(['is_active' => false]);
        $this->actingAs($this->qualityOperator)->post(self::URL.'/confirm', ['token' => $token])->assertSessionHasErrors('location_code');
        $this->assertDatabaseCount('opening_stock_counts', 0);
        $this->assertDatabaseCount('stock_documents', 0);
    }

    public function test_confirmed_unversioned_material_uses_a_null_bom_revision(): void
    {
        $data = $this->countData(['revision' => null]);
        $this->actingAs($this->qualityOperator)->post(self::URL.'/preview', $data)->assertSessionHasErrors('revision');
        $this->confirm($this->preview([...$data, 'no_revision' => true]));
        $this->assertTrue(OpeningStockCount::sole()->initial_count['no_revision']);
        $this->assertNull(MaterialLot::sole()->extra_data['revision']);
    }

    public function test_erp_stock_document_export_and_acknowledgement_skip_the_local_opening_document(): void
    {
        $tenant = Tenant::create(['name' => 'Inventory tenant']);
        $this->qualityOperator->update(['tenant_id' => $tenant->id]);
        $this->material->update(['tenant_id' => $tenant->id]);
        $this->location->warehouse->update(['tenant_id' => $tenant->id]);
        $this->location->update(['tenant_id' => $tenant->id]);
        $this->actingAs($this->qualityOperator)->confirm($this->preview($this->countData()));
        $document = OpeningStockCount::sole()->stockDocument;
        [, $key] = ApiKey::issue([
            'name' => 'Inventory read/write', 'tenant_id' => $tenant->id, 'scopes' => [ApiScope::StockRead->value, ApiScope::StockWrite->value],
        ]);
        $this->withHeader('X-Api-Key', $key)->getJson('/api/v1/erp/stock-documents')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/erp/stock-documents/{$document->id}/ack", ['erp_reference' => 'ERP-001'])->assertNotFound();
        $this->assertNull($document->fresh()->erp_synced_at);
    }

    private function operator(string $permission): User
    {
        $user = User::factory()->create();
        $user->assignRole('Operator');
        $user->givePermissionTo($permission);

        return $user;
    }

    private function countData(array $overrides = []): array
    {
        return array_replace([
            'source_reference' => 'COUNT-17', 'source_row' => '1', 'material_code' => $this->material->code,
            'revision' => 'R2', 'location_code' => $this->location->code, 'lot_number' => 'ORIGINAL-LOT-17',
            'original_label' => '原标签 A#17', 'quantity' => 2.125, 'quality_state' => 'cleared', 'quality_reference' => 'Q-RELEASE-9',
        ], $overrides);
    }

    private function preview(array $data): string
    {
        $this->from(self::URL)->post(self::URL.'/preview', $data)->assertRedirect(self::URL)->assertSessionHasNoErrors();

        return session('opening_stock_preview.token');
    }

    private function confirm(string $token): void
    {
        $this->from(self::URL)->post(self::URL.'/confirm', ['token' => $token])->assertRedirect()->assertSessionHasNoErrors();
    }
}
