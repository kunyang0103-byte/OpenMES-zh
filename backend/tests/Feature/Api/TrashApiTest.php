<?php

namespace Tests\Feature\Api;

use App\Models\MaterialLot;
use App\Models\MaterialSublot;
use App\Models\ScrapReason;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TrashApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    public function test_admin_sees_soft_deleted_rows(): void
    {
        $reason = ScrapReason::factory()->create();
        $reason->delete();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/trash')
            ->assertStatus(200)
            ->assertJsonStructure(['data' => ['items', 'counts', 'selected_type']])
            ->assertJsonFragment(['type' => 'scrap_reasons', 'id' => $reason->id]);
    }

    public function test_admin_can_restore(): void
    {
        $reason = ScrapReason::factory()->create();
        $reason->delete();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/trash/scrap_reasons/{$reason->id}/restore")
            ->assertStatus(200);

        $this->assertDatabaseHas('scrap_reasons', ['id' => $reason->id, 'deleted_at' => null]);
    }

    public function test_sublot_trash_uses_parent_ownership_even_when_the_parent_is_deleted(): void
    {
        [$first, $second] = Tenant::factory()->count(2)->create();
        $sublots = [];
        foreach ([$first->id, $second->id, null] as $tenantId) {
            $lot = MaterialLot::factory()->create(['tenant_id' => $tenantId]);
            $sublot = $lot->sublots()->create(['sublot_number' => $lot->lot_number.'-1', 'quantity' => 1, 'unit_of_measure' => 'pcs']);
            $lot->delete();
            $this->assertSoftDeleted($sublot);
            $sublots[] = $sublot;
        }
        [$own, $other, $standalone] = $sublots;
        $tenantAdmin = User::factory()->admin()->create(['tenant_id' => $first->id]);
        $this->actingAs($tenantAdmin)->get('/admin/trash?type=material_sublots')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 1)->where('items.0.id', $own->id)->where('counts.material_sublots', 1));
        $this->postJson("/admin/trash/material_sublots/$other->id/restore")->assertNotFound();
        $this->postJson("/admin/trash/material_sublots/$standalone->id/restore")->assertNotFound();

        $api = '/api/v1/trash';
        $this->getJson("$api?type=material_sublots")->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $own->id)->assertJsonPath('data.counts.material_sublots', 1);
        $this->postJson("$api/material_sublots/$other->id/restore")->assertNotFound();
        $this->assertSame(0, MaterialSublot::forceDestroy([$other->id, $standalone->id]));
        $this->postJson("$api/material_sublots/$own->id/restore")->assertOk();
        $this->assertNotSoftDeleted($own);

        $this->actingAs($this->admin)->getJson("$api?type=material_sublots")->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $standalone->id);
        $this->postJson("$api/material_sublots/$other->id/restore")->assertNotFound();
    }

    public function test_guest_cannot_access(): void
    {
        $this->getJson('/api/v1/trash')->assertStatus(401);
    }

    public function test_operator_cannot_access(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole('Operator');

        $this->actingAs($operator, 'sanctum')
            ->getJson('/api/v1/trash')
            ->assertStatus(403);
    }
}
