<?php

namespace Tests\Feature\Api\V1;

use App\Models\BomItem;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialTrackingChange;
use App\Models\ProcessTemplate;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Material\MaterialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MaterialApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Admin', 'web');
        $this->user = User::factory()->create();
        $this->user->assignRole('Admin');
    }

    public function test_index_includes_bom_items_count_per_material(): void
    {
        $material = Material::factory()->create(['tenant_id' => $this->user->tenant_id]);
        // Unique (process_template_id, material_id) — one line per distinct template.
        BomItem::factory()->create([
            'material_id' => $material->id,
            'process_template_id' => ProcessTemplate::factory()->create()->id,
        ]);
        BomItem::factory()->create([
            'material_id' => $material->id,
            'process_template_id' => ProcessTemplate::factory()->create()->id,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/materials');

        $response->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $material->id);
        $this->assertNotNull($row);
        $this->assertSame(2, $row['bom_items_count']);
    }

    public function test_tracking_update_allows_an_optional_reason_but_still_requires_current_stock_confirmation(): void
    {
        $this->actingAs($this->user, 'sanctum');
        $material = Material::factory()->create(['tracking_type' => 'batch']);
        MaterialLot::factory()->create(['material_id' => $material->id]);
        $url = '/api/v1/materials/'.$material->id;
        $this->patchJson($url, ['tracking_type' => 'serial'])->assertUnprocessable()
            ->assertJsonValidationErrors('confirm_impact')->assertJsonMissingValidationErrors('tracking_reason');
        $this->patchJson($url, ['tracking_type' => 'serial', 'tracking_reason' => str_repeat('件', 501)])
            ->assertUnprocessable()->assertJsonValidationErrors('tracking_reason');
        $payload = ['tracking_type' => 'serial', 'name' => '关键件'];
        $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirm_impact');
        $this->assertSame($material->name, $material->fresh()->name);
        $this->assertDatabaseCount('material_tracking_changes', 0);

        $this->patchJson($url, [...$payload, 'confirm_impact' => true])->assertOk()
            ->assertJsonPath('data.tracking_type', 'serial')->assertJsonPath('data.name', '关键件')
            ->assertJsonMissingPath('data.tracking_reason')->assertJsonMissingPath('data.confirm_impact');
        $this->patchJson($url, ['tracking_type' => 'serial'])->assertOk();
        $change = MaterialTrackingChange::sole();
        $this->assertSame('api_v1', $change->source);
        $this->assertSame('', $change->reason);
        $this->assertSame($this->user->id, $change->performed_by);
        $this->assertSame('batch', $change->from_type);
        $this->assertSame(1, $change->impact['counts']['active_lots_count']);
        $this->assertDatabaseHas('audit_logs', [
            'entity_id' => $material->id, 'action' => 'material.tracking_type_changed', 'user_id' => $this->user->id,
        ]);
        $this->patchJson($url, ['tracking_type' => 'batch', 'tracking_reason' => '   ', 'confirm_impact' => true])
            ->assertOk()->assertJsonPath('data.tracking_type', 'batch');
        $this->assertSame('', MaterialTrackingChange::where('to_type', 'batch')->sole()->reason);
    }

    public function test_a_stale_caller_uses_the_current_locked_type_for_no_op_and_reason_checks(): void
    {
        $this->actingAs($this->user, 'sanctum');
        $stale = Material::factory()->create(['tracking_type' => 'none']);
        $url = '/api/v1/materials/'.$stale->id;
        $this->patchJson($url, ['tracking_type' => 'batch', 'tracking_reason' => '按批号管理'])->assertOk();

        $service = app(MaterialService::class);
        $this->assertSame('batch', $service->update($stale, ['tracking_type' => 'batch'], $this->user)->tracking_type);
        $this->assertDatabaseCount('material_tracking_changes', 1);
        $service->update($stale, ['tracking_type' => 'none', 'tracking_reason' => '取消按批追溯'], $this->user);
        $this->assertSame(['none', 'batch'], MaterialTrackingChange::orderBy('id')->pluck('from_type')->all());
        $this->assertSame('none', $stale->fresh()->tracking_type);
    }

    public function test_show_includes_reserved_and_available_quantities(): void
    {
        $material = Material::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'stock_quantity' => 70,
            'reserved_quantity' => 30,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/materials/{$material->id}");

        $response->assertOk();
        $this->assertEqualsWithDelta(30.0, (float) $response->json('data.reserved_quantity'), 0.0001);
        $this->assertEqualsWithDelta(70.0, (float) $response->json('data.available_quantity'), 0.0001);
        $this->assertEqualsWithDelta(100.0, (float) $response->json('data.on_hand_quantity'), 0.0001);
    }

    public function test_show_returns_lots_movements_and_bom_usage_payload(): void
    {
        $material = Material::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'stock_quantity' => 100,
        ]);

        MaterialLot::factory()->create([
            'tenant_id' => $this->user->tenant_id,
            'material_id' => $material->id,
            'quantity_received' => 50,
            'quantity_available' => 40,
        ]);

        StockMovement::create([
            'material_id' => $material->id,
            'tenant_id' => $this->user->tenant_id,
            'movement_type' => StockMovement::TYPE_RECEIPT,
            'quantity' => 50,
            'balance_after' => 100,
            'performed_at' => now(),
            'performed_by' => $this->user->id,
        ]);

        $template = ProcessTemplate::factory()->create();
        BomItem::factory()->create([
            'material_id' => $material->id,
            'process_template_id' => $template->id,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/materials/{$material->id}");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'lots' => [['id', 'lot_number', 'quantity_received', 'quantity_available', 'status', 'is_expired']],
                    'recent_movements' => [['id', 'movement_type', 'quantity', 'balance_after', 'performed_at']],
                    'bom_usage' => [['id', 'quantity_per_unit', 'scrap_percentage', 'process_template']],
                ],
            ]);

        $this->assertCount(1, $response->json('data.lots'));
        $this->assertCount(1, $response->json('data.recent_movements'));
        $this->assertCount(1, $response->json('data.bom_usage'));
    }
}
