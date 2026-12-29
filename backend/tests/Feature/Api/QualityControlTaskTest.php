<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\Line;
use App\Models\QualityControlTask;
use App\Models\QualityControlTrigger;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QualityControlTaskTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->user = User::factory()->create();
        $this->user->assignRole('Operator');
        $this->supervisor = User::factory()->create();
        $this->supervisor->assignRole('Supervisor');
    }

    public function test_authenticated_user_can_list_open_quality_tasks(): void
    {
        $line = Line::factory()->create();
        $this->user->lines()->attach($line->id);
        QualityControlTask::factory()->create(['line_id' => $line->id, 'status' => QualityControlTask::STATUS_DUE]);
        QualityControlTask::factory()->create(['line_id' => $line->id, 'status' => QualityControlTask::STATUS_DONE]); // excluded

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/quality-control-tasks')
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => [['id', 'status', 'trigger_name', 'is_blocking', 'due_reason', 'quality_control_trigger_id', 'parameters', 'samples_per_check']],
                'meta' => ['roaming_triggers', 'active_batches', 'pallets'],
            ])
            ->assertJsonCount(1, 'data');
    }

    public function test_guest_cannot_access(): void
    {
        $this->getJson('/api/v1/quality-control-tasks')->assertStatus(401);
    }

    public function test_can_skip_open_task(): void
    {
        $task = QualityControlTask::factory()->create(['status' => QualityControlTask::STATUS_DUE]);

        $url = "/api/v1/quality-control-tasks/{$task->id}/skip";
        $this->actingAs($this->user, 'sanctum')->postJson($url)->assertForbidden();
        $this->assertSame(QualityControlTask::STATUS_DUE, $task->fresh()->status);
        $this->actingAs($this->supervisor, 'sanctum')->postJson($url)->assertOk();
        $this->postJson($url)->assertUnprocessable();

        $this->assertEquals(QualityControlTask::STATUS_SKIPPED, $task->fresh()->status);
    }

    public function test_supervisor_can_perform_a_control(): void
    {
        $batch = Batch::factory()->inProgress()->create();
        $task = QualityControlTask::factory()->create([
            'status' => QualityControlTask::STATUS_DUE,
            'batch_id' => $batch->id,
            'work_order_id' => $batch->work_order_id,
        ]);

        $this->actingAs($this->supervisor, 'sanctum')
            ->postJson("/api/v1/quality-control-tasks/{$task->id}/perform", [
                'samples' => [
                    ['sample_number' => 1, 'parameter_name' => 'Result', 'parameter_type' => 'pass_fail', 'is_passed' => true],
                ],
                'notes' => 'Looks good',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', QualityControlTask::STATUS_DONE)
            ->assertJsonPath('data.all_passed', true);

        $this->assertEquals(QualityControlTask::STATUS_DONE, $task->fresh()->status);
    }

    public function test_operator_cannot_perform_a_control(): void
    {
        $batch = Batch::factory()->inProgress()->create();
        $task = QualityControlTask::factory()->create([
            'status' => QualityControlTask::STATUS_DUE,
            'batch_id' => $batch->id,
            'work_order_id' => $batch->work_order_id,
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/quality-control-tasks/{$task->id}/perform", [
                'samples' => [
                    ['sample_number' => 1, 'parameter_name' => 'Result', 'parameter_type' => 'pass_fail', 'is_passed' => true],
                ],
            ])
            ->assertStatus(403);
    }

    public function test_perform_requires_samples(): void
    {
        $batch = Batch::factory()->inProgress()->create();
        $task = QualityControlTask::factory()->create([
            'status' => QualityControlTask::STATUS_DUE,
            'batch_id' => $batch->id,
            'work_order_id' => $batch->work_order_id,
        ]);

        $this->actingAs($this->supervisor, 'sanctum')
            ->postJson("/api/v1/quality-control-tasks/{$task->id}/perform", ['notes' => 'no samples'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('samples');
    }

    public function test_supervisor_can_raise_roaming_control(): void
    {
        $trigger = QualityControlTrigger::factory()->create([
            'trigger_type' => QualityControlTrigger::TYPE_ROAMING,
            'is_active' => true,
        ]);
        $batch = Batch::factory()->inProgress()->create();

        $this->actingAs($this->supervisor, 'sanctum')
            ->postJson('/api/v1/quality-control-tasks', [
                'quality_control_trigger_id' => $trigger->id,
                'batch_id' => $batch->id,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', QualityControlTask::STATUS_DUE);

        $this->assertDatabaseHas('quality_control_tasks', [
            'quality_control_trigger_id' => $trigger->id,
            'batch_id' => $batch->id,
        ]);
    }

    public function test_operator_cannot_raise_roaming_control(): void
    {
        $trigger = QualityControlTrigger::factory()->create([
            'trigger_type' => QualityControlTrigger::TYPE_ROAMING,
            'is_active' => true,
        ]);
        $batch = Batch::factory()->inProgress()->create();

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/quality-control-tasks', [
                'quality_control_trigger_id' => $trigger->id,
                'batch_id' => $batch->id,
            ])
            ->assertStatus(403);
    }

    public function test_roaming_rejects_non_roaming_trigger(): void
    {
        $trigger = QualityControlTrigger::factory()->create([
            'trigger_type' => QualityControlTrigger::TYPE_IN_PRODUCTION,
            'is_active' => true,
        ]);
        $batch = Batch::factory()->inProgress()->create();

        $this->actingAs($this->supervisor, 'sanctum')
            ->postJson('/api/v1/quality-control-tasks', [
                'quality_control_trigger_id' => $trigger->id,
                'batch_id' => $batch->id,
            ])
            ->assertStatus(422);
    }

    public function test_roaming_requires_trigger(): void
    {
        $this->actingAs($this->supervisor, 'sanctum')
            ->postJson('/api/v1/quality-control-tasks', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quality_control_trigger_id');
    }

    public function test_perform_and_roaming_do_not_leak_cross_tenant_ids(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $supA = User::factory()->supervisor()->create(['tenant_id' => $tenantA->id]);
        $lineB = Line::factory()->create(['tenant_id' => $tenantB->id]);
        $orderB = WorkOrder::factory()->create(['tenant_id' => $tenantB->id, 'line_id' => $lineB->id]);
        $batchB = Batch::factory()->inProgress()->create(['work_order_id' => $orderB->id]);
        $triggerB = QualityControlTrigger::factory()->create([
            'trigger_type' => QualityControlTrigger::TYPE_ROAMING,
            'line_id' => $lineB->id,
            'is_active' => true,
        ]);
        $taskB = QualityControlTask::factory()->create([
            'quality_control_trigger_id' => $triggerB->id,
            'line_id' => $lineB->id,
            'work_order_id' => $orderB->id,
            'batch_id' => null,
        ]);

        // Cross-tenant task (even with batch_id=null) must return 404, never 422.
        $this->actingAs($supA, 'sanctum')
            ->postJson("/api/v1/quality-control-tasks/{$taskB->id}/perform", [
                'samples' => [['sample_number' => 1, 'parameter_name' => '外观', 'parameter_type' => 'pass_fail', 'is_passed' => true]],
            ])
            ->assertNotFound();

        // Both cross-tenant and non-existent roaming triggers return identical 404 (no oracle).
        $this->actingAs($supA, 'sanctum')
            ->postJson('/api/v1/quality-control-tasks', [
                'quality_control_trigger_id' => $triggerB->id,
                'batch_id' => $batchB->id,
            ])
            ->assertNotFound();
        $this->actingAs($supA, 'sanctum')
            ->postJson('/api/v1/quality-control-tasks', [
                'quality_control_trigger_id' => 999999,
                'batch_id' => 999999,
            ])
            ->assertNotFound();
    }
}
