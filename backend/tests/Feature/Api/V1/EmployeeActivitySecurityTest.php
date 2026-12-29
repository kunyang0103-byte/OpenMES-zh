<?php

namespace Tests\Feature\Api\V1;

use App\Models\EmployeeActivity;
use App\Models\EmployeeActivityCustomType;
use App\Models\Line;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkOrder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeActivitySecurityTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIVITIES = '/api/v1/employee-activities';

    private const TYPES = '/api/v1/employee-activity-custom-types';

    private User $manager;

    private User $employee;

    private EmployeeActivity $own;

    private EmployeeActivity $peer;

    private EmployeeActivity $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        [$tenant, $other] = Tenant::factory()->count(2)->create();
        $create = fn ($id) => EmployeeActivity::factory()->create([
            'tenant_id' => $id,
            'worker_id' => Worker::factory()->create(['tenant_id' => $id])->id,
        ]);
        $this->own = $create($tenant->id);
        $this->peer = $create($tenant->id);
        $this->foreign = $create($other->id);
        $this->manager = User::factory()->supervisor()->create(['tenant_id' => $tenant->id]);
        $this->employee = User::factory()->operator()->create(['tenant_id' => $tenant->id, 'worker_id' => $this->own->worker_id]);
    }

    public function test_only_own_activities_are_readable_without_hr_access(): void
    {
        $this->getJson(self::ACTIVITIES)->assertUnauthorized();
        $this->actingAs(User::factory()->operator()->create())->getJson(self::ACTIVITIES)->assertForbidden();
        $this->actingAs($this->employee)->getJson(self::ACTIVITIES)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->own->id);
        $this->getJson(self::ACTIVITIES.'?worker_id='.$this->peer->worker_id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::ACTIVITIES.'/'.$this->own->id)->assertOk();
        $this->getJson(self::ACTIVITIES.'/'.$this->peer->id)->assertNotFound();
        $this->getJson(self::ACTIVITIES.'/'.$this->foreign->id)->assertNotFound();
        $this->getJson(self::ACTIVITIES.'/team-day')->assertForbidden();
        $this->postJson(self::ACTIVITIES)->assertForbidden();
        $this->patchJson(self::ACTIVITIES.'/'.$this->own->id, ['label' => '代写'])->assertForbidden();
        $this->deleteJson(self::ACTIVITIES.'/'.$this->own->id)->assertForbidden();
        $this->postJson(self::TYPES)->assertForbidden();
        $this->assertNotSoftDeleted($this->own);
    }

    public function test_manager_may_edit_only_own_tenant_and_may_not_reparent_across_tenants(): void
    {
        $tenant = $this->foreign->tenant_id;
        $line = Line::factory()->create(['tenant_id' => $tenant]);
        $order = WorkOrder::factory()->create(['tenant_id' => $tenant, 'line_id' => $line->id, 'process_snapshot' => []]);
        $this->actingAs($this->manager)->getJson(self::ACTIVITIES.'/team-day')->assertOk()->assertJsonCount(2, 'data.rows');
        $this->getJson(self::ACTIVITIES)->assertOk()->assertJsonCount(2, 'data');
        $this->postJson(self::ACTIVITIES, [])->assertUnprocessable()->assertJsonValidationErrors('worker_id');
        $payload = ['worker_id' => $this->peer->worker_id, 'type' => 'work',
            'starts_at' => now()->subHour(), 'ends_at' => now()];
        $id = $this->postJson(self::ACTIVITIES, $payload)->assertCreated()->json('data.id');
        $path = self::ACTIVITIES.'/'.$id;
        $this->patchJson($path, ['label' => '返工'])->assertOk()->assertJsonPath('data.label', '返工');
        $this->patchJson($path, ['worker_id' => $this->foreign->worker_id, 'line_id' => $line->id, 'work_order_id' => $order->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['worker_id', 'line_id', 'work_order_id']);
        $this->patchJson(self::ACTIVITIES.'/'.$this->foreign->id, ['label' => '越权'])->assertNotFound();
        $this->deleteJson(self::ACTIVITIES.'/'.$this->foreign->id)->assertNotFound();
        $this->deleteJson($path)->assertOk();
        $this->deleteJson($path)->assertNotFound();
        $this->assertSoftDeleted('employee_activities', ['id' => $id, 'tenant_id' => $this->manager->tenant_id]);
    }

    public function test_custom_catalog_is_scoped_for_read_write_and_unique_validation(): void
    {
        $other = EmployeeActivityCustomType::create(['tenant_id' => $this->foreign->tenant_id, 'label' => '外厂', 'code' => 'review']);
        $this->actingAs($this->manager)->patchJson(self::ACTIVITIES.'/'.$this->own->id, ['custom_code' => 'review'])
            ->assertUnprocessable()->assertJsonValidationErrors('custom_code');
        $payload = ['label' => '复核', 'code' => 'review'];
        $id = $this->postJson(self::TYPES, $payload)->assertCreated()->json('data.id');
        $this->postJson(self::TYPES, $payload)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson(self::TYPES.'/'.$id, ['label' => '复审'])->assertOk();
        $this->patchJson(self::TYPES.'/'.$other->id, $payload)->assertNotFound();
        $this->deleteJson(self::TYPES.'/'.$other->id)->assertNotFound();
        $this->actingAs($this->employee)->getJson(self::ACTIVITIES.'/types')->assertOk()->assertJsonCount(1, 'data.custom')
            ->assertJsonPath('data.custom.0.label', '复审');
        $this->patchJson(self::TYPES.'/'.$id, $payload)->assertForbidden();
        $this->deleteJson(self::TYPES.'/'.$id)->assertForbidden();
        $this->actingAs($this->manager)->deleteJson(self::TYPES.'/'.$id)->assertOk();
        $this->assertDatabaseHas('employee_activity_custom_types', ['id' => $other->id]);
    }
}
