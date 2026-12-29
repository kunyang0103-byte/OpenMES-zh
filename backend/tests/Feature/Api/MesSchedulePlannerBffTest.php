<?php

namespace Tests\Feature\Api;

use App\Events\Mes\MesWorkspaceUpdated;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Models\Line;
use App\Models\MaintenanceEvent;
use App\Models\MaintenanceSchedule;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\ScheduleChangeLog;
use App\Models\ScheduledOperation;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesSchedulePlannerBffTest extends TestCase
{
    use RefreshDatabase;

    private const BOARD = '/api/mes/v1/planning/schedule';

    private const ORDERS = self::BOARD.'/orders/';

    private const CHANGES = self::BOARD.'/changes';

    private const CAPACITY = '/api/mes/v1/planning/capacity';

    private const WINDOW = ['planned_start_at' => '2026-12-14T08:00', 'planned_end_at' => '2026-12-14T10:00'];

    private function actor(string $role = 'Supervisor', ?int $tenant = null, string $type = 'user'): User
    {
        return User::factory()->create(['tenant_id' => $tenant, 'account_type' => $type])->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function order(Line $line, array $attributes = []): WorkOrder
    {
        return WorkOrder::factory()->create([
            'tenant_id' => $line->tenant_id, 'line_id' => $line->id, 'priority' => 2, 'due_date' => null,
            'product_type_id' => ProductType::factory()->create(['tenant_id' => $line->tenant_id])->id,
            'process_snapshot' => [], ...$attributes,
        ]);
    }

    private function shift(Line $line): Shift
    {
        return Shift::create([
            'code' => 'S'.$line->id, 'name' => '日班'.$line->id, 'line_id' => $line->id,
            'start_time' => '08:00:00', 'end_time' => '16:00:00', 'is_active' => true, 'days_of_week' => range(1, 7),
        ]);
    }

    public function test_board_includes_held_orders_inclusive_end_dates_and_maintenance_but_separates_backlog(): void
    {
        $line = Line::factory()->create();
        $pool = $this->order($line);
        $this->order($line, ['status' => 'PAUSED', 'due_date' => '2026-12-12', 'end_date' => '2026-12-14']);
        $this->order($line, ['status' => 'CHANGE_HOLD', ...self::WINDOW]);
        $split = $this->order($line, ['due_date' => '2026-12-09']);
        $split->extraPlacements()->create(['line_id' => $line->id, 'due_date' => '2026-12-13', 'end_date' => '2026-12-14']);
        $this->order($line, ['status' => 'CANCELLED']);
        MaintenanceEvent::create(['line_id' => $line->id, 'title' => '跨日检修', 'scheduled_at' => '2026-12-13 23:30']);
        MaintenanceSchedule::factory()->create(['line_id' => $line->id, 'name' => '设备点检', 'next_due_at' => '2026-12-14 11:00']);

        $this->actingAs($this->actor())->getJson(self::BOARD.'?view_mode=daily&start_date=2026-12-14')
            ->assertOk()->assertJsonPath('data.nav_next', '2026-12-15')->assertJsonCount(3, 'data.work_orders')
            ->assertJsonFragment(['status' => 'CHANGE_HOLD'])->assertJsonFragment(['status' => 'PAUSED'])
            ->assertJsonCount(1, 'data.backlog_orders')->assertJsonPath('data.backlog_orders.0.id', $pool->id)
            ->assertJsonCount(2, 'data.maintenance_events')->assertJsonFragment(['title' => '设备点检'])
            ->assertJsonFragment(['title' => '跨日检修']);
    }

    public function test_conflict_requires_confirmation_and_resizing_is_audited_reversible_and_replay_safe(): void
    {
        $line = Line::factory()->create();
        $this->order($line, self::WINDOW);
        $order = $this->order($line);
        $path = self::ORDERS.$order->id;
        $this->actingAs($this->actor('Admin'));
        Event::fake([MesWorkspaceUpdated::class]);
        $this->putJson($path, self::WINDOW)->assertStatus(409)->assertJson([
            'ok' => false, 'code' => 'SCHEDULE_CONFLICT', 'conflict' => true,
            'message' => '该时段与同产线的另一张工单重叠，请调整时段或确认强制排入。',
        ]);
        $this->assertNull($order->fresh()->planned_start_at);
        Event::assertNotDispatched(MesWorkspaceUpdated::class);
        $first = $this->patchJson($path, [...self::WINDOW, 'priority' => 5, 'force_conflict' => true])
            ->assertOk()->json('data.change_log_id');
        foreach (['orders', 'wallboard'] as $topic) {
            Event::assertDispatched(MesWorkspaceUpdated::class, fn ($e) => $e->topic === $topic
                && $e->reason === 'schedule_updated' && $e->entityId === $order->id);
        }
        $resize = ['planned_end_at' => '2026-12-14T12:00'];
        $this->patchJson($path.'/resize', $resize)->assertStatus(409);
        $second = $this->patchJson($path.'/resize', $resize + ['force_conflict' => true])->assertOk()->json('data.change_log_id');
        $this->assertSame('12:00', $order->fresh()->planned_end_at->format('H:i'));
        $this->getJson(self::CHANGES.'?limit=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $second)->assertJsonPath('data.0.before.priority', 5);
        $this->postJson(self::CHANGES."/$first/undo")->assertUnprocessable();
        $undo = self::CHANGES."/$second/undo";
        $this->postJson($undo)->assertStatus(409);
        $this->postJson($undo, ['force_conflict' => true])->assertOk();
        $this->assertSame('10:00', $order->fresh()->planned_end_at->format('H:i'));
        $this->postJson($undo)->assertUnprocessable();
        $this->postJson(self::CHANGES."/$first/undo")->assertOk();
        $this->assertNull($order->fresh()->planned_start_at);
        $this->assertSame(2, $order->fresh()->priority);
        $this->assertDatabaseCount('schedule_change_logs', 4);
    }

    public function test_extra_segments_respect_shift_boundaries_and_invalid_segment_edits_roll_back(): void
    {
        $primary = Line::factory()->create();
        $other = Line::factory()->create();
        $this->shift($other);
        $order = $this->order($primary, self::WINDOW);
        $target = $this->order($other);
        $segment = ['line_id' => $other->id, 'due_date' => '2026-12-14', 'shift_number' => 1];
        $this->actingAs($this->actor())->patchJson(self::ORDERS.$order->id, ['extra_placements' => [$segment]])->assertOk();
        $this->getJson(self::BOARD.'?line_id='.$other->id.'&start_date=2026-12-14')
            ->assertOk()->assertJsonPath('data.work_orders.0.placements.0.line_id', $other->id);
        $this->patchJson(self::ORDERS.$target->id, self::WINDOW)->assertStatus(409);
        $this->patchJson(self::ORDERS.$target->id, [
            'planned_start_at' => '2026-12-14T16:00', 'planned_end_at' => '2026-12-14T17:00',
        ])->assertOk();
        $this->patchJson(self::ORDERS.$target->id, [
            'priority' => 4, 'extra_placements' => [['id' => $order->extraPlacements()->firstOrFail()->id] + $segment],
            'force_conflict' => true,
        ])->assertUnprocessable();
        $this->assertSame(2, $target->fresh()->priority);
        $this->assertDatabaseCount('work_order_placements', 1);
        $this->assertDatabaseCount('schedule_change_logs', 2);
    }

    public function test_locked_release_cannot_change_lines_or_create_legacy_batches_and_started_work_cannot_be_postponed(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 14, 9));
        $line = Line::factory()->create();
        $other = Line::factory()->create();
        $order = $this->order($line, ['process_snapshot' => ['steps' => [['step_number' => 1, 'name' => '装配']]]]);
        $revision = ProductRevision::factory()->create(['product_type_id' => $order->product_type_id]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1,
            'plan' => Execution::json(['steps' => [['number' => 1, 'name' => '装配']]]), 'created_at' => now(),
        ]);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $path = self::ORDERS.$order->id;
        $this->actingAs($this->actor())->patchJson($path, ['line_id' => $other->id])->assertUnprocessable()
            ->assertJsonPath('errors.line_id.0', '该工单已锁版下达，不能跨产线拖拽调整；请前往工单控制发起在制变更申请，或仅调整本产线排程时段。');
        $this->patchJson($path, ['extra_placements' => [['line_id' => $other->id, 'due_date' => '2026-12-14']]])->assertUnprocessable();
        $this->patchJson($path, ['line_id' => $line->id, ...self::WINDOW])->assertOk();
        $this->assertSame(0, $order->batches()->count());
        $this->assertSame($line->id, $order->fresh()->line_id);
        $started = $this->order($line, ['status' => 'IN_PROGRESS']);
        $this->patchJson(self::ORDERS.$started->id, ['planned_start_at' => '2026-12-15T09:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('planned_start_at');
        $this->assertDatabaseCount('schedule_change_logs', 1);
    }

    public function test_load_and_drill_down_count_committed_operations_once_and_subtract_maintenance(): void
    {
        $line = Line::factory()->create();
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $this->shift($line);
        $order = $this->order($line, self::WINDOW);
        $this->order($line, ['due_date' => '2026-12-14']);
        ScheduledOperation::create([
            'line_id' => $line->id, 'workstation_id' => $station->id, 'work_order_id' => $order->id,
            'step_number' => 1, 'status' => 'scheduled', 'planned_start_at' => '2026-12-14 09:00', 'planned_end_at' => '2026-12-14 12:00',
        ]);
        MaintenanceEvent::create(['line_id' => $line->id, 'title' => '巡检', 'scheduled_at' => '2026-12-14 13:00']);
        $this->actingAs($this->actor());
        foreach (['line' => $line, 'workstation' => $station] as $axis => $resource) {
            $this->getJson(self::CAPACITY."?axis=$axis&granularity=day&days=1&start_date=2026-12-14")
                ->assertOk()->assertJsonPath('data.grid.buckets.0.label', '12-14 周一')
                ->assertJsonPath('data.grid.resources.0.id', $resource->id)
                ->assertJsonPath('data.grid.resources.0.cells.2026-12-14.planned_h', 3)
                ->assertJsonPath('data.grid.resources.0.cells.2026-12-14.available_h', 7)
                ->assertJsonPath('data.grid.resources.0.cells.2026-12-14.unestimated_count', $axis === 'line' ? 1 : 0);
        }
        $this->getJson(self::CAPACITY.'?granularity=week&weeks=1&start_date=2026-12-14')
            ->assertOk()->assertJsonPath('data.grid.buckets.0.label', '第 51 周 (12-14)');
        $this->getJson(self::CAPACITY."/cell-orders?line_id=$line->id&start=2026-12-14&end=2026-12-14")
            ->assertOk()->assertJsonCount(2, 'data.orders')->assertJsonFragment(['hours' => 3, 'order_no' => $order->order_no])
            ->assertJsonFragment(['unestimated' => true]);
    }

    public function test_standalone_and_tenant_factories_have_disjoint_lines_shifts_maintenance_and_history(): void
    {
        $plants = [];
        foreach ([null, Tenant::factory()->create()->id, Tenant::factory()->create()->id] as $tenant) {
            $actor = $this->actor('Supervisor', $tenant);
            $line = Line::factory()->create(['tenant_id' => $tenant]);
            $station = Workstation::factory()->create(['line_id' => $line->id]);
            $shift = $this->shift($line);
            $order = $this->order($line, self::WINDOW);
            $log = ScheduleChangeLog::create(['work_order_id' => $order->id, 'user_id' => $actor->id, 'before' => [], 'after' => []]);
            $event = MaintenanceEvent::create(['workstation_id' => $station->id, 'scheduled_at' => '2026-12-14 11:00', 'title' => '检修'.$line->id]);
            $schedule = MaintenanceSchedule::factory()->create(['line_id' => $line->id, 'next_due_at' => '2027-01-01']);
            $plants[] = compact('line', 'actor', 'shift', 'order', 'log', 'event', 'schedule');
        }
        foreach ($plants as $index => $plant) {
            $other = $plants[($index + 1) % count($plants)];
            $board = $this->actingAs($plant['actor'])->getJson(self::BOARD.'?start_date=2026-12-14')->assertOk();
            foreach (['lines' => 'line', 'work_orders' => 'order', 'shifts' => 'shift', 'maintenance_events' => 'event', 'maintenance_schedules' => 'schedule'] as $key => $model) {
                $board->assertJsonCount(1, "data.$key")->assertJsonPath("data.$key.0.id", $plant[$model]->id);
            }
            $this->getJson(self::CHANGES)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $plant['log']->id);
            $this->postJson(self::CHANGES.'/'.$other['log']->id.'/undo')->assertNotFound();
            $this->patchJson(self::ORDERS.$other['order']->id, self::WINDOW)->assertNotFound();
            $this->getJson(self::CAPACITY.'?axis=workstation&start_date=2026-12-14&days=1')
                ->assertOk()->assertJsonCount(1, 'data.grid.resources')->assertJsonPath('data.grid.resources.0.line_id', $plant['line']->id)
                ->assertJsonPath('data.grid.resources.0.cells.2026-12-14.available_h', 7);
            $foreign = $other['line']->id;
            $this->getJson(self::BOARD."?line_id=$foreign")->assertUnprocessable();
            $this->getJson(self::CAPACITY."/cell-orders?line_id=$foreign&start=2026-12-14&end=2026-12-14")->assertUnprocessable();
            $this->patchJson(self::ORDERS.$plant['order']->id, ['line_id' => $foreign])->assertUnprocessable();
            $this->patchJson(self::ORDERS.$plant['order']->id, ['extra_placements' => [['line_id' => $foreign, 'due_date' => '2026-12-14']]])
                ->assertUnprocessable()->assertJsonValidationErrors('extra_placements.0.line_id');
        }
    }

    public function test_planning_options_are_scoped_for_viewers_and_editors_and_edits_keep_plant_time(): void
    {
        config(['app.timezone' => 'Asia/Shanghai']);
        $own = Line::factory()->create();
        $other = Line::factory()->create();
        $order = $this->order($own);
        $url = '/api/mes/v1/planning';
        $this->getJson("$url/options")->assertUnauthorized();
        foreach (['view work orders', 'edit work orders'] as $grant) {
            $actor = $this->actor('排程权限测试')->givePermissionTo(Permission::findOrCreate($grant, 'web'));
            $actor->lines()->attach($own->id);
            $this->actingAs($actor)->getJson("$url/options")->assertOk()->assertJsonCount(1, 'data.lines')
                ->assertJsonPath('data.lines.0.id', $own->id)->assertJsonCount(0, 'data.revisions');
            $this->getJson("$url/orders?active_only=invalid")->assertUnprocessable()->assertJsonValidationErrors(['active_only']);
            $this->getJson("$url/orders?active_only=1&line_id=$other->id")->assertOk()->assertJsonCount(0, 'data');
            $this->postJson("$url/orders", [])->assertForbidden();
        }
        $path = self::ORDERS.$order->id;
        $this->patchJson($path, self::WINDOW)->assertOk();
        $this->patchJson($path, self::WINDOW)->assertOk();
        $this->assertSame('08:00', $order->fresh()->planned_start_at->format('H:i'));
        $this->assertDatabaseCount('schedule_change_logs', 1);
    }

    public function test_line_assignment_read_only_permissions_and_input_bounds(): void
    {
        $line = Line::factory()->create();
        $other = Line::factory()->create();
        $inactive = Line::factory()->inactive()->create();
        $own = $this->order($line);
        $hidden = $this->order($other);
        $actor = $this->actor('调度员')->givePermissionTo(Permission::findOrCreate('view work orders', 'web'));
        $actor->lines()->attach([$line->id, $inactive->id]);
        $this->actingAs($actor)->getJson(self::BOARD)->assertOk()->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.can_edit', false)->assertJsonPath('data.backlog_orders.0.id', $own->id);
        $this->patchJson(self::ORDERS.$own->id, self::WINDOW)->assertForbidden();
        $actor->givePermissionTo(Permission::findOrCreate('edit work orders', 'web'));
        $this->patchJson(self::ORDERS.$hidden->id, self::WINDOW)->assertNotFound();
        foreach ([$other, $inactive] as $invalid) {
            $this->patchJson(self::ORDERS.$own->id, ['line_id' => $invalid->id])->assertUnprocessable();
        }
        $this->getJson(self::BOARD.'?view_mode=hourly')->assertUnprocessable();
        $this->getJson(self::CHANGES.'?limit=101')->assertUnprocessable();
        $this->getJson(self::CAPACITY.'?days=91&weeks=0&granularity=hour&axis=crew')
            ->assertUnprocessable()->assertJsonValidationErrors(['days', 'weeks', 'granularity', 'axis']);
        $this->patchJson(self::ORDERS.$own->id, ['priority' => 6, 'force_conflict' => 'yes', 'tenant_id' => 9])
            ->assertUnprocessable()->assertJsonValidationErrors(['priority', 'force_conflict', 'tenant_id']);
        $this->patchJson(self::ORDERS.$own->id.'/resize', ['planned_end_at' => '2026-12-14 07:30'] + self::WINDOW)->assertUnprocessable();
        $this->patchJson(self::ORDERS.$own->id, self::WINDOW)->assertOk();
    }

    public function test_guests_operators_restricted_accounts_and_after_sales_cannot_use_planner(): void
    {
        $this->getJson(self::BOARD)->assertUnauthorized();
        $this->getJson(self::CAPACITY)->assertUnauthorized();
        $afterSales = $this->actor(ShippedUnitTrace::ROLE)->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $restricted = User::factory()->forcePasswordChange()->create()->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->withoutMiddleware(EnsurePasswordChanged::class);
        foreach ([$this->actor('Operator'), $afterSales, $restricted, $this->actor('Admin', null, 'workstation')] as $actor) {
            $this->actingAs($actor)->getJson(self::BOARD)->assertForbidden();
            $this->getJson(self::CAPACITY)->assertForbidden();
            $this->getJson(self::CHANGES)->assertForbidden();
            $this->postJson(self::CHANGES.'/1/undo')->assertForbidden();
            $this->patchJson(self::ORDERS.'1', self::WINDOW)->assertForbidden();
            $this->patchJson(self::ORDERS.'1/resize', self::WINDOW)->assertForbidden();
        }
    }

    public function test_resize_validation_refuses_equal_and_inverted_windows_before_writing(): void
    {
        $order = $this->order(Line::factory()->create(), self::WINDOW);
        $this->actingAs($this->actor('Admin'));
        foreach (['2026-12-14T08:00', '2026-12-14T07:59'] as $end) {
            $this->patchJson(self::ORDERS.$order->id.'/resize', [
                ...self::WINDOW, 'planned_end_at' => $end, 'force_conflict' => true,
            ])->assertUnprocessable();
            $this->assertSame('10:00', $order->fresh()->planned_end_at->format('H:i'));
        }
        $this->assertDatabaseCount('schedule_change_logs', 0);
    }
}
