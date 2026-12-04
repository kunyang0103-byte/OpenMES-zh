<?php

namespace Tests\Feature\Web\Admin;

use App\Models\Line;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\StationAssignments;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EngineeringLineSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_engineer_logs_in_and_configures_a_native_line_with_executable_station_capabilities(): void
    {
        $tenant = Tenant::factory()->create();
        $engineer = User::factory()->create(['tenant_id' => $tenant->id]);
        $engineer->assignRole('Operator')->givePermissionTo(Execution::ENGINEER);
        $primary = WorkstationType::factory()->create(['is_active' => true]);
        $additional = WorkstationType::factory()->create(['is_active' => true]);
        $product = ProductType::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);

        $this->post('/login', ['username' => $engineer->username, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($engineer);
        $this->assertFalse($engineer->hasRole('Admin'));
        $this->assertFalse($engineer->can('tab:production'));
        $this->get('/admin/lines/create')->assertInertia(fn (Assert $page) => $page
            ->component('admin/lines/Create')->where('canAdministerProduction', false)->missing('warehouses'));
        $this->post('/admin/lines', [
            'code' => 'ENG-LINE', 'name' => 'Engineering line', 'warehouse_id' => 99999,
        ])->assertRedirect('/admin/lines')->assertSessionHasNoErrors();
        $line = Line::where('code', 'ENG-LINE')->sole();
        $this->assertSame($tenant->id, $line->tenant_id);
        $this->assertNull($line->warehouse_id);
        $lineUrl = "/admin/lines/{$line->id}";

        $this->put($lineUrl, ['code' => 'ENG-LINE', 'name' => 'Updated line'])
            ->assertRedirect('/admin/lines')->assertSessionHasNoErrors();
        $this->assertTrue($line->fresh()->is_active);
        $this->get('/admin/lines')->assertInertia(fn (Assert $page) => $page
            ->component('admin/lines/Index')->where('lines.0.name', 'Updated line'));
        $this->post("{$lineUrl}/product-types/sync", ['product_type_ids' => [$product->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($lineUrl)->assertInertia(fn (Assert $page) => $page
            ->component('admin/lines/Show')->where('line.product_types.0.id', $product->id)
            ->missing('line.users')->missing('workOrders'));

        $stationUrl = "{$lineUrl}/workstations";
        $this->get("{$stationUrl}/create")->assertInertia(fn (Assert $page) => $page
            ->component('admin/workstations/Create')->has('executionCapabilities', 2));
        $this->post($stationUrl, [
            'code' => 'ENG-BENCH', 'name' => 'Engineering bench', 'workstation_type_id' => $primary->id,
            'execution_capability_ids' => [$additional->id], 'execution_capacity' => 3,
        ])->assertRedirect($stationUrl)->assertSessionHasNoErrors();
        $station = $line->workstations()->sole();
        $this->get($stationUrl)->assertInertia(fn (Assert $page) => $page
            ->component('admin/workstations/Index')->where('workstations.0.workstation_type_id', $primary->id)
            ->where('workstations.0.execution_capability_ids', [$additional->id])->has('workers', 0));

        $worker = Worker::factory()->create(['tenant_id' => $tenant->id, 'workstation_id' => $station->id]);
        $this->put("{$stationUrl}/{$station->id}", [
            'code' => $station->code, 'name' => 'Updated bench', 'workstation_type_id' => $additional->id,
            'execution_capability_ids' => [$primary->id], 'execution_capacity' => 4,
        ])->assertRedirect($stationUrl)->assertSessionHasNoErrors();
        $this->assertSame($station->id, $worker->fresh()->workstation_id);
        $this->assertDatabaseHas('workstations', [
            'id' => $station->id, 'line_id' => $line->id, 'name' => 'Updated bench',
            'workstation_type_id' => $additional->id, 'execution_capacity' => 4, 'is_active' => true,
        ]);

        $order = new WorkOrder(['line_id' => $line->id, 'tenant_id' => $line->tenant_id]);
        foreach ([$primary, $additional] as $type) {
            $rule = ['number' => 1, 'name' => 'Engineering validation', 'capability_id' => $type->id];
            $this->assertSame([$station->id], app(StationAssignments::class)->freeze($order, $rule)['stations']);
        }
    }

    public function test_engineering_grant_is_scoped_and_excludes_staff_global_dictionaries_and_deletes(): void
    {
        $foreign = Tenant::factory()->create();
        $foreignLine = Line::factory()->create(['tenant_id' => $foreign->id]);
        $foreignStation = Workstation::factory()->create(['line_id' => $foreignLine->id]);
        $foreignProduct = ProductType::factory()->create(['tenant_id' => $foreign->id]);
        $line = Line::factory()->create();
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $engineer = User::factory()->create();
        $engineer->givePermissionTo(Execution::ENGINEER);
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $operator->lines()->attach($line);
        $worker = Worker::factory()->create();
        $lineUrl = "/admin/lines/{$line->id}";
        $stationUrl = "{$lineUrl}/workstations/{$station->id}";

        $this->actingAs($engineer)->get('/admin/lines')->assertInertia(fn (Assert $page) => $page
            ->has('lines', 1)->where('lines.0.id', $line->id));
        $this->get("/admin/lines/{$foreignLine->id}")->assertNotFound();
        $this->putJson("/admin/lines/{$foreignLine->id}/workstations/{$foreignStation->id}", [
            'code' => $foreignStation->code, 'name' => 'Cross-tenant write',
        ])->assertNotFound();
        $this->get("{$lineUrl}/workstations/{$foreignStation->id}/edit")->assertNotFound();
        $this->postJson("{$lineUrl}/product-types/sync", ['product_type_ids' => [$foreignProduct->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('product_type_ids.0');
        $this->putJson($stationUrl, ['code' => $station->code, 'name' => $station->name, 'worker_ids' => [$worker->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('worker_ids');
        $this->assertNull($worker->fresh()->workstation_id);

        $this->deleteJson($stationUrl)->assertForbidden();
        $this->deleteJson($lineUrl)->assertForbidden();
        $this->postJson("{$lineUrl}/assign-operator", ['user_id' => $operator->id])->assertForbidden();
        $this->postJson('/admin/workstation-types', ['code' => 'NEW-TYPE', 'name' => 'Global type'])->assertForbidden();
        $this->getJson('/admin/users')->assertForbidden();

        $this->actingAs($operator)->getJson('/admin/lines')->assertForbidden();
        $this->postJson("{$lineUrl}/workstations", ['code' => 'UNAUTHORIZED', 'name' => 'Blocked station'])->assertForbidden();
        $this->assertDatabaseMissing('workstations', ['code' => 'UNAUTHORIZED']);
    }
}
