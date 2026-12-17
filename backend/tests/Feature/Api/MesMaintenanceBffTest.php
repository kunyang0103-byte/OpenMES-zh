<?php

namespace Tests\Feature\Api;

use App\Events\Mes\MesWorkspaceUpdated;
use App\Models\Line;
use App\Models\MaintenanceEvent;
use App\Models\MaintenanceSchedule;
use App\Models\Tenant;
use App\Models\Tool;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesMaintenanceBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/maintenance';

    private const TOOL = ['name' => '数显卡尺', 'code' => 'CAL-01'];

    private function actor(string $role = 'Admin', ?int $tenantId = null, string $type = 'user'): User
    {
        return User::factory()->create(['tenant_id' => $tenantId, 'account_type' => $type])
            ->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function plan(): array
    {
        return [
            'name' => '每日点检', 'frequency' => 'daily', 'interval_value' => 1,
            'event_type' => 'inspection', 'next_due_at' => now()->subDays(3)->format('Y-m-d H:i:s'),
        ];
    }

    private function event(): array
    {
        return ['title' => '临时检修', 'event_type' => 'corrective', 'scheduled_at' => now()->format('Y-m-d H:i:s')];
    }

    public function test_standalone_tools_crud_and_calibration_windows_exclude_retired_and_deleted_tools(): void
    {
        $this->freezeTime();
        $type = WorkstationType::factory()->create(['tenant_key' => 0]);
        $this->actingAs($this->actor());
        $base = self::API.'/tools';
        $this->getJson(self::API.'/options')->assertOk()->assertJsonPath('data.requires_type', false);
        $id = $this->postJson($base, self::TOOL)->assertCreated()->assertJsonPath('data.status', 'available')
            ->assertJsonPath('data.calibration_status', 'unscheduled')->json('data.id');
        $this->postJson($base, self::TOOL)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->putJson($base.'/'.$id, ['workstation_type_id' => $type->id, 'next_service_at' => today()->subDay()->toDateString()])
            ->assertOk()->assertJsonPath('data.calibration_status', 'overdue')->assertJsonPath('data.workstation_type_name', $type->name);
        foreach ([7 => 'due_soon', 8 => 'ok'] as $days => $state) {
            $date = today()->addDays($days)->toDateString();
            $this->postJson($base, [...self::TOOL, 'code' => 'CAL-'.$days, 'next_service_at' => $date])
                ->assertCreated()->assertJsonPath('data.calibration_status', $state)->assertJsonPath('data.next_service_at', $date);
        }
        $this->postJson($base, [...self::TOOL, 'code' => 'OLD', 'status' => 'retired', 'next_service_at' => today()->subYear()->toDateString()])
            ->assertCreated()->assertJsonPath('data.calibration_status', 'unscheduled');
        $this->getJson($base.'?q=OLD')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'retired')->assertJsonPath('data.0.calibration_status', 'unscheduled');
        $this->patchJson($base.'/'.$id, ['code' => 'CAL-7'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->getJson($base.'?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 4);
        $this->getJson(self::API.'/calibration-alerts')->assertOk()
            ->assertJsonPath('data.overdue_count', 1)->assertJsonPath('data.due_soon_count', 1)
            ->assertJsonCount(2, 'data.alerts')->assertJsonPath('data.alerts.0.id', $id)->assertJsonPath('data.alerts.1.code', 'CAL-7');
        $this->deleteJson($base.'/'.$id)->assertOk();
        $this->assertSoftDeleted('tools', ['id' => $id]);
        $this->deleteJson($base.'/'.$id)->assertNotFound();
        $this->getJson(self::API.'/calibration-alerts')->assertJsonPath('data.overdue_count', 0);
        $this->postJson($base, self::TOOL)->assertCreated();
    }

    public function test_calibration_due_today_is_overdue_only_from_the_next_day(): void
    {
        $this->travelTo(today()->endOfDay());
        $this->actingAs($this->actor())->postJson(self::API.'/tools', self::TOOL + ['next_service_at' => today()->toDateString()])
            ->assertCreated()->assertJsonPath('data.calibration_status', 'due_soon');
        $this->getJson(self::API.'/calibration-alerts')->assertOk()->assertJsonPath('data.due_soon_count', 1);
        $this->travelTo(today()->addDay());
        $this->getJson(self::API.'/calibration-alerts')->assertOk()->assertJsonPath('data.overdue_count', 1);
    }

    public function test_schedule_generation_broadcasts_once_per_nonempty_batch(): void
    {
        $this->actingAs($this->actor());
        foreach (Line::factory()->count(2)->create() as $line) {
            MaintenanceSchedule::create($this->plan() + ['line_id' => $line->id]);
        }
        Event::fake([MesWorkspaceUpdated::class]);
        $this->postJson(self::API.'/schedules/generate')->assertOk()->assertJsonPath('data.generated_count', 2);
        Event::assertDispatched(MesWorkspaceUpdated::class, fn ($event) => $event->topic === 'maintenance'
            && $event->reason === 'schedule_updated' && $event->entityId === null);
        $this->postJson(self::API.'/schedules/generate')->assertOk()->assertJsonPath('data.generated_count', 0);
        Event::assertDispatchedTimes(MesWorkspaceUpdated::class, 1);
    }

    public function test_schedule_generation_respects_lead_time_open_events_and_already_generated_cycles(): void
    {
        $this->freezeTime();
        $actor = $this->actor('Supervisor');
        $this->actingAs($actor);
        $tool = Tool::create(self::TOOL);
        $base = self::API.'/schedules';
        $plan = $this->plan() + ['tool_id' => $tool->id, 'assigned_to_id' => $actor->id];
        $id = $this->postJson($base, $plan)->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
        $this->deleteJson(self::API.'/tools/'.$tool->id)->assertUnprocessable();
        $this->patchJson($base.'/'.$id, ['tool_id' => null])->assertUnprocessable()->assertJsonValidationErrors('tool_id');
        $this->patchJson($base.'/'.$id, ['name' => '定期校准'])->assertOk()->assertJsonPath('data.name', '定期校准');
        $this->getJson($base)->assertOk()->assertJsonPath('data.0.assigned_to_name', $actor->name);
        $this->postJson($base.'/'.$id.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson($base.'/generate')->assertOk()->assertJsonPath('data.generated_count', 0);
        $this->postJson($base.'/'.$id.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', true);
        $this->postJson($base.'/generate')->assertOk()->assertJsonPath('data.generated_count', 1);
        $schedule = MaintenanceSchedule::findOrFail($id);
        $this->assertNotNull($schedule->last_executed_at);
        $this->assertSame(now()->subDays(2)->toDateTimeString(), $schedule->next_due_at->toDateTimeString());
        $event = $schedule->events()->sole();
        $this->assertSame('定期校准', $event->title);
        $this->assertSame($tool->id, $event->tool_id);
        $this->assertSame($plan['next_due_at'], $event->scheduled_at->toDateTimeString());
        $this->postJson($base.'/generate')->assertOk()->assertJsonPath('data.generated_count', 0);
        $this->assertSame(1, $schedule->events()->count());
        $this->postJson(self::API.'/events/'.$event->id.'/cancel')->assertOk();
        $this->putJson($base.'/'.$id, ['next_due_at' => $plan['next_due_at']])->assertOk();
        $this->postJson($base.'/generate')->assertOk()->assertJsonPath('data.generated_count', 0);
        $this->patchJson($base.'/'.$id, ['next_due_at' => now()->addDays(15)->toDateTimeString(), 'lead_time_days' => 14])->assertOk();
        $this->postJson($base.'/generate')->assertJsonPath('data.generated_count', 0);
        $this->patchJson($base.'/'.$id, ['lead_time_days' => 15])->assertOk();
        $this->postJson($base.'/generate')->assertJsonPath('data.generated_count', 1);
        $this->deleteJson($base.'/'.$id)->assertOk();
        $this->assertSoftDeleted('maintenance_schedules', ['id' => $id]);
        $this->postJson($base.'/'.$id.'/toggle-active')->assertNotFound();
    }

    public function test_completion_requires_start_and_updates_the_instrument_atomically(): void
    {
        $tool = Tool::create(self::TOOL);
        $this->actingAs($this->actor());
        $base = self::API.'/events';
        $id = $this->postJson($base, $this->event() + ['tool_id' => $tool->id])->assertCreated()
            ->assertJsonPath('data.status', 'pending')->json('data.id');
        $path = $base.'/'.$id;
        $this->deleteJson(self::API.'/tools/'.$tool->id)->assertUnprocessable();
        $this->patchJson($path, ['tool_id' => null])->assertUnprocessable();
        $this->patchJson($path, ['status' => 'completed'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson($path, ['title' => '计量校准'])->assertOk()->assertJsonPath('data.title', '计量校准');
        $this->postJson($path.'/complete')->assertUnprocessable();
        $this->postJson($path.'/start')->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->assertNotNull(MaintenanceEvent::findOrFail($id)->started_at);
        $this->assertSame('maintenance', $tool->refresh()->status);
        $this->postJson($path.'/start')->assertUnprocessable();
        $this->deleteJson($path)->assertUnprocessable();
        $this->putJson($path, ['title' => '改名'])->assertUnprocessable();
        $this->patchJson(self::API.'/tools/'.$tool->id, ['status' => 'available'])->assertUnprocessable();
        $this->postJson($path.'/complete', ['actual_cost' => -1, 'next_service_at' => '无效'])
            ->assertUnprocessable()->assertJsonValidationErrors(['actual_cost', 'next_service_at']);
        $date = today()->addMonths(6)->toDateString();
        $this->postJson($path.'/complete', ['resolution_notes' => '校准合格', 'actual_cost' => '30.20', 'next_service_at' => $date])
            ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.actual_cost', '30.20')
            ->assertJsonPath('data.resolution_notes', '校准合格');
        $this->assertNotNull(MaintenanceEvent::findOrFail($id)->completed_at);
        $this->assertSame('available', $tool->refresh()->status);
        $this->assertSame($date, $tool->next_service_at->toDateString());
        foreach (['start', 'cancel', 'complete'] as $action) {
            $this->postJson($path.'/'.$action)->assertUnprocessable();
        }
        $this->getJson($base.'?status=pending')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($base.'?status=completed')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->deleteJson(self::API.'/tools/'.$tool->id)->assertOk();
        $this->getJson($base)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->deleteJson($path)->assertOk();
        $this->assertSoftDeleted('maintenance_events', ['id' => $id]);
    }

    public function test_instrument_stays_under_maintenance_until_last_running_event_closes(): void
    {
        $this->actingAs($this->actor());
        $tool = Tool::create(self::TOOL);
        $base = self::API.'/events';
        $body = $this->event() + ['tool_id' => $tool->id];
        $first = $base.'/'.$this->postJson($base, $body)->assertCreated()->json('data.id');
        $second = $base.'/'.$this->postJson($base, $body)->assertCreated()->json('data.id');
        $this->postJson($first.'/start')->assertOk();
        $this->postJson($second.'/start')->assertOk();
        $this->postJson($first.'/complete')->assertOk();
        $this->assertSame('maintenance', $tool->refresh()->status);
        $this->postJson($second.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('available', $tool->refresh()->status);
        $this->postJson($second.'/cancel')->assertUnprocessable();
        $this->postJson($second.'/start')->assertUnprocessable();
    }

    public function test_target_and_recurrence_validation_and_valid_workstation_only_events(): void
    {
        $line = Line::factory()->create();
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $disabled = User::factory()->create(['workbench_login_enabled' => false]);
        $this->actingAs($this->actor());
        $this->postJson(self::API.'/tools', ['name' => '', 'code' => '', 'status' => 'lost', 'tenant_id' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors(['code', 'name', 'status', 'tenant_id']);
        $this->postJson(self::API.'/events', $this->event())->assertUnprocessable()->assertJsonValidationErrors('tool_id');
        $this->postJson(self::API.'/schedules', $this->plan())->assertUnprocessable()->assertJsonValidationErrors('tool_id');
        $this->postJson(self::API.'/schedules', [...$this->plan(), 'line_id' => $line->id,
            'interval_value' => 3651, 'lead_time_days' => 91, 'frequency' => 'sometimes'])
            ->assertUnprocessable()->assertJsonValidationErrors(['interval_value', 'lead_time_days', 'frequency']);
        $this->postJson(self::API.'/events', $this->event() + ['line_id' => $line->id, 'assigned_to_id' => $disabled->id])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to_id');
        $invalid = MaintenanceSchedule::create($this->plan() + ['line_id' => $line->id, 'assigned_to_id' => $disabled->id]);
        $this->postJson(self::API.'/schedules', $this->plan() + ['line_id' => $line->id])->assertCreated();
        $this->postJson(self::API.'/schedules/generate')->assertOk()->assertJsonPath('data.generated_count', 1);
        $this->assertNull($invalid->refresh()->last_executed_at);
        $this->postJson(self::API.'/events', $this->event() + ['workstation_id' => $station->id])->assertCreated();
        $this->getJson(self::API.'/events')->assertJsonPath('data.0.workstation_name', $station->name);
        $this->getJson(self::API.'/events?status=unknown')->assertUnprocessable();
    }

    public function test_maintenance_audits_without_a_session_follow_the_target_owner(): void
    {
        $tenant = Tenant::factory()->create()->id;
        $line = Line::factory()->create(['tenant_id' => $tenant]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $assignee = User::factory()->create(['tenant_id' => $tenant]);
        $targets = [
            [['line_id' => $line->id], $tenant],
            [['workstation_id' => $station->id], $tenant],
            [['assigned_to_id' => $assignee->id], $tenant],
            [[], null],
        ];
        foreach ([$tenant, 0, null] as $index => $key) {
            $type = WorkstationType::factory()->create(['tenant_key' => $key]);
            $tool = Tool::create(['code' => 'AUDIT-'.$index, 'name' => '量具', 'workstation_type_id' => $type->id]);
            $targets[] = [['tool_id' => $tool->id], $key ?: null];
        }
        foreach ($targets as [$links, $owner]) {
            $event = MaintenanceEvent::create($this->event() + $links);
            $this->assertDatabaseHas('audit_logs', [
                'entity_type' => MaintenanceEvent::class, 'entity_id' => $event->id, 'action' => 'created', 'tenant_id' => $owner,
            ]);
        }
    }

    public function test_only_organization_owned_types_and_unambiguously_owned_records_are_visible_and_generated(): void
    {
        $tenant = Tenant::factory()->create()->id;
        $other = Tenant::factory()->create()->id;
        $local = WorkstationType::factory()->create(['tenant_key' => $tenant]);
        $foreign = WorkstationType::factory()->create(['tenant_key' => $other]);
        $standalone = WorkstationType::factory()->create(['tenant_key' => 0]);
        $shared = WorkstationType::factory()->create(['tenant_key' => null]);
        $line = Line::factory()->create(['tenant_id' => $tenant]);
        $otherLine = Line::factory()->create(['tenant_id' => $other]);
        $station = Workstation::factory()->create(['line_id' => $otherLine->id]);
        $user = $this->actor('Admin', $other);
        $outside = Tool::create(self::TOOL + ['workstation_type_id' => $foreign->id, 'next_service_at' => today()->subDay()]);
        $own = Tool::create(['code' => 'OWN', 'name' => '千分尺', 'workstation_type_id' => $local->id]);
        $schedule = MaintenanceSchedule::create($this->plan() + ['line_id' => $otherLine->id]);
        $mixed = MaintenanceSchedule::create($this->plan() + ['line_id' => $line->id, 'tool_id' => $outside->id]);
        $event = MaintenanceEvent::create($this->event() + ['workstation_id' => $station->id]);
        MaintenanceEvent::create($this->event() + ['tool_id' => $own->id, 'line_id' => $otherLine->id]);
        MaintenanceEvent::create($this->event());
        Tool::create(['code' => 'N', 'name' => '未分配']);
        $this->actingAs($this->actor('Admin', $tenant));
        $this->getJson(self::API.'/options')->assertOk()->assertJsonPath('data.requires_type', true)
            ->assertJsonCount(1, 'data.workstation_types')->assertJsonPath('data.workstation_types.0.id', $local->id)
            ->assertJsonCount(1, 'data.tools')->assertJsonCount(1, 'data.lines')->assertJsonCount(0, 'data.workstations');
        $this->getJson(self::API.'/tools')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
        $this->getJson(self::API.'/calibration-alerts')->assertJsonCount(0, 'data.alerts');
        $this->getJson(self::API.'/events')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API.'/schedules')->assertOk()->assertJsonCount(0, 'data');
        $tool = ['name' => '塞尺', 'code' => 'NEW'];
        $this->postJson(self::API.'/tools', $tool)->assertUnprocessable()->assertJsonValidationErrors('workstation_type_id');
        foreach ([$shared, $standalone, $foreign] as $type) {
            $this->postJson(self::API.'/tools', $tool + ['workstation_type_id' => $type->id])
                ->assertUnprocessable()->assertJsonValidationErrors('workstation_type_id');
        }
        $this->postJson(self::API.'/tools', $tool + ['workstation_type_id' => $local->id])->assertCreated();
        $this->patchJson(self::API.'/tools/'.$own->id, ['workstation_type_id' => null])->assertUnprocessable();
        $this->patchJson(self::API.'/tools/'.$outside->id, ['name' => '越权'])->assertNotFound();
        $this->deleteJson(self::API.'/tools/'.$outside->id)->assertNotFound();
        foreach (['tool_id' => $outside->id, 'line_id' => $otherLine->id, 'workstation_id' => $station->id, 'assigned_to_id' => $user->id] as $key => $value) {
            $links = ['tool_id' => $own->id, 'line_id' => $line->id, $key => $value];
            $this->postJson(self::API.'/schedules', $this->plan() + $links)->assertUnprocessable()->assertJsonValidationErrors($key);
            $this->postJson(self::API.'/events', $this->event() + $links)->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $this->postJson(self::API.'/events/'.$event->id.'/start')->assertNotFound();
        $this->deleteJson(self::API.'/events/'.$event->id)->assertNotFound();
        $this->postJson(self::API.'/schedules/'.$schedule->id.'/toggle-active')->assertNotFound();
        $this->deleteJson(self::API.'/schedules/'.$mixed->id)->assertNotFound();
        $id = $this->postJson(self::API.'/schedules', $this->plan() + ['line_id' => $line->id])->assertCreated()->json('data.id');
        $this->postJson(self::API.'/schedules/generate')->assertOk()->assertJsonPath('data.generated_count', 1);
        $this->assertDatabaseHas('maintenance_events', ['schedule_id' => $id, 'line_id' => $line->id]);
        foreach ([$mixed, $schedule] as $excluded) {
            $this->assertNull($excluded->refresh()->last_executed_at);
            $this->assertDatabaseMissing('maintenance_events', ['schedule_id' => $excluded->id]);
        }
    }

    public function test_guest_workstation_after_sales_operator_and_quality_permissions(): void
    {
        $this->getJson(self::API.'/options')->assertUnauthorized();
        $this->postJson(self::API.'/tools', self::TOOL)->assertUnauthorized();
        $quality = $this->actor('Operator')->givePermissionTo(Permission::findOrCreate(Execution::QUALITY, 'web'));
        $afterSales = $this->actor(ShippedUnitTrace::ROLE)->givePermissionTo(Permission::findOrCreate(Execution::ENGINEER, 'web'));
        foreach ([$this->actor('Operator'), $this->actor(type: 'workstation'), $afterSales] as $blocked) {
            $this->actingAs($blocked)->getJson(self::API.'/tools')->assertForbidden();
            $this->postJson(self::API.'/schedules/generate')->assertForbidden();
        }
        $this->actingAs($quality)->getJson(self::API.'/options')->assertOk()->assertJsonPath('data.can_manage', false);
        foreach (['tools', 'events', 'schedules', 'calibration-alerts'] as $path) {
            $this->getJson(self::API.'/'.$path)->assertOk();
        }
        foreach (['tools', 'events/1/start', 'schedules/generate'] as $path) {
            $this->postJson(self::API.'/'.$path)->assertForbidden();
        }
        foreach ([Execution::ENGINEER, Execution::SUPERVISE, 'manage system settings'] as $index => $permission) {
            $writer = $this->actor('Operator')->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            $this->actingAs($writer)->postJson(self::API.'/tools', [...self::TOOL, 'code' => 'TOOL-'.$index])->assertCreated();
        }
    }
}
