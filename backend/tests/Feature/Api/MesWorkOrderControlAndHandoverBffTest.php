<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\EnsurePasswordChanged;
use App\Models\Batch;
use App\Models\ExecutionBadPartCase;
use App\Models\Issue;
use App\Models\Line;
use App\Models\PackagingScanLog;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\ShiftHandover;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Models\WorkOrderShiftEntry;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesWorkOrderControlAndHandoverBffTest extends TestCase
{
    use RefreshDatabase;

    private const ORDERS = '/api/mes/v1/work-orders';

    private const CHANGES = self::ORDERS.'/change-requests';

    private const HANDOVERS = '/api/mes/v1/shift-handovers';

    private const STOP = ['type' => 'OPERATIONAL', 'reason' => '交接换班'];

    private const DRAFT = ['type' => 'CHANGE', 'title' => '调整交期', 'reason' => '物料延期', 'proposed' => ['due_date' => '2027-05-12']];

    public function test_normal_pause_and_resume_reject_replays_and_keep_history(): void
    {
        $order = WorkOrder::factory()->inProgress()->create();
        $path = self::ORDERS.'/'.$order->id;
        $this->actingAs($this->actor('Supervisor'));
        $this->postJson($path.'/stop', ['type' => 'INVALID'])->assertUnprocessable()->assertJsonValidationErrors(['type', 'reason']);
        $this->postJson($path.'/resume')->assertUnprocessable();
        $id = $this->postJson($path.'/stop', self::STOP)->assertOk()->assertJsonPath('data.requires_change', false)->json('data.id');
        $this->postJson($path.'/stop', self::STOP)->assertUnprocessable();
        $this->getJson($path.'/control')->assertOk()->assertJsonPath('data.work_order.status', 'PAUSED')
            ->assertJsonPath('data.active_stop.id', $id)->assertJsonCount(1, 'data.stops');
        $this->postJson($path.'/resume', ['notes' => '人员已到岗'])->assertOk()->assertJsonPath('data.resume_notes', '人员已到岗');
        $this->postJson($path.'/resume')->assertUnprocessable();
        $this->getJson($path.'/control')->assertOk()->assertJsonPath('data.work_order.status', 'IN_PROGRESS')
            ->assertJsonPath('data.active_stop', null)->assertJsonPath('data.stops.0.resulting_status', 'IN_PROGRESS');
    }

    public function test_change_hold_requires_an_applied_change_and_independent_reviewer(): void
    {
        $author = $this->actor('Admin');
        $reviewer = $this->actor('Supervisor');
        $order = WorkOrder::factory()->inProgress()->create();
        $path = self::ORDERS.'/'.$order->id;
        $this->actingAs($author)->postJson($path.'/stop', [
            'type' => 'ENGINEERING_CHANGE', 'requires_change' => true, 'reason' => '等待变更',
        ])->assertOk()->assertJsonPath('data.requires_change', true);
        $this->assertSame('CHANGE_HOLD', $order->fresh()->status);
        $this->postJson($path.'/resume')->assertUnprocessable()->assertJsonValidationErrors('control');
        $id = $this->postJson($path.'/change-requests', self::DRAFT)->assertCreated()
            ->assertJsonPath('data.status', 'DRAFT')->assertJsonPath('data.work_order_stop_id', $order->openStop()->id)->json('data.id');
        $change = self::CHANGES.'/'.$id;
        $this->putJson($change, ['title' => '变更交货日期'])->assertOk()->assertJsonPath('data.title', '变更交货日期');
        $this->patchJson($change, ['proposed' => ['planned_qty' => 120]])->assertOk()->assertJsonPath('data.proposed.planned_qty', 120);
        $this->postJson($change.'/submit')->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
        $this->getJson(self::CHANGES.'?status=SUBMITTED')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson($change)->assertOk()->assertJsonPath('data.work_order.id', $order->id);
        $this->patchJson($change, ['title' => '禁止修改'])->assertUnprocessable();
        $this->postJson($change.'/apply')->assertUnprocessable();
        $this->postJson($change.'/reject')->assertUnprocessable()
            ->assertJsonPath('errors.change_request.0', '变更申请人不能自行审批，请由其他有权限人员审批。');
        foreach (['approve', 'reject'] as $action) {
            $this->postJson($change.'/'.$action, $action === 'reject' ? ['reason' => '自行驳回'] : [])
                ->assertUnprocessable()->assertJsonPath('errors.change_request.0', '变更申请人不能自行审批，请由其他有权限人员审批。');
        }
        $this->actingAs($reviewer)->postJson($change.'/approve')->assertOk()->assertJsonPath('data.approved_by_id', $reviewer->id);
        $this->postJson($path.'/resume', ['change_request_id' => $id])->assertUnprocessable();
        $this->postJson($change.'/apply')->assertOk()->assertJsonPath('data.status', 'APPLIED');
        $this->postJson($change.'/apply')->assertUnprocessable();
        $this->postJson($path.'/resume')->assertOk()->assertJsonPath('data.applied_change_request_id', $id);
        $this->assertSame(120.0, (float) $order->fresh()->planned_qty);
        $this->assertSame('IN_PROGRESS', $order->fresh()->status);
    }

    public function test_permission_split_draft_validation_rejection_and_withdrawal(): void
    {
        $editor = $this->actor('计划员')->givePermissionTo(Permission::findOrCreate('edit work orders', 'web'));
        $reviewer = $this->actor('审批员')->givePermissionTo(Permission::findOrCreate('approve work order changes', 'web'));
        $reader = $this->actor('调度员')->givePermissionTo(Permission::findOrCreate('view work orders', 'web'));
        $order = WorkOrder::factory()->create();
        $reader->lines()->attach($order->line_id);
        $editor->lines()->attach($order->line_id);
        $reviewer->lines()->attach($order->line_id);
        $path = self::ORDERS.'/'.$order->id;
        $this->actingAs($reader)->getJson($path.'/control')->assertOk()->assertJsonPath('data.can.edit', false);
        $this->postJson($path.'/change-requests', self::DRAFT)->assertForbidden();
        $this->actingAs($editor)->postJson($path.'/change-requests', [...self::DRAFT, 'proposed' => ['tenant_id' => 5]])
            ->assertUnprocessable()->assertJsonValidationErrors('proposed');
        $this->postJson($path.'/change-requests', [...self::DRAFT, 'proposed' => ['planned_qty' => 0, 'due_date' => '错误']])
            ->assertUnprocessable()->assertJsonValidationErrors(['proposed.planned_qty', 'proposed.due_date']);
        $id = $this->postJson($path.'/change-requests', self::DRAFT)->assertCreated()->json('data.id');
        $change = self::CHANGES.'/'.$id;
        $this->postJson($change.'/submit')->assertOk();
        $this->postJson($change.'/approve')->assertForbidden();
        $this->postJson($change.'/apply')->assertForbidden();
        $this->actingAs($reviewer)->postJson($change.'/cancel')->assertForbidden();
        $this->postJson($change.'/reject')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($change.'/reject', ['reason' => '需复核'])->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->postJson($change.'/approve')->assertUnprocessable();
        $next = $this->actingAs($editor)->postJson($path.'/change-requests', self::DRAFT)->assertCreated()->json('data.id');
        $this->postJson(self::CHANGES.'/'.$next.'/cancel')->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->postJson(self::CHANGES.'/'.$next.'/submit')->assertUnprocessable();
    }

    public function test_read_only_operator_sees_control_and_changes_only_for_assigned_lines(): void
    {
        $tenant = Tenant::factory()->create()->id;
        $reader = $this->actor('Operator', $tenant)->givePermissionTo(Permission::findOrCreate('view work orders', 'web'));
        $own = $this->order($tenant);
        $other = $this->order($tenant);
        $reader->lines()->attach($own->line_id);
        $visible = WorkOrderChangeRequest::factory()->create(['tenant_id' => $tenant, 'work_order_id' => $own->id]);
        $hidden = WorkOrderChangeRequest::factory()->create(['tenant_id' => $tenant, 'work_order_id' => $other->id]);

        $this->actingAs($reader)->getJson(self::ORDERS.'/'.$own->id.'/control')->assertOk();
        $this->getJson(self::ORDERS.'/'.$other->id.'/control')->assertNotFound();
        $this->getJson(self::CHANGES)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $visible->id);
        $this->getJson(self::CHANGES.'/'.$visible->id)->assertOk();
        $this->getJson(self::CHANGES.'/'.$hidden->id)->assertNotFound();
    }

    public function test_only_the_requester_or_a_supervisor_can_edit_submit_and_cancel_a_change(): void
    {
        $edit = Permission::findOrCreate('edit work orders', 'web');
        $author = $this->actor('计划员')->givePermissionTo($edit);
        $peer = $this->actor('计划员')->givePermissionTo($edit);
        $order = $this->order(null);
        $author->lines()->attach($order->line_id);
        $peer->lines()->attach($order->line_id);
        $path = self::ORDERS.'/'.$order->id.'/change-requests';

        foreach (['Supervisor', 'Admin'] as $role) {
            $id = $this->actingAs($author)->postJson($path, self::DRAFT)->assertCreated()->json('data.id');
            $change = self::CHANGES.'/'.$id;
            $this->actingAs($peer)->patchJson($change, ['title' => '他人修改'])->assertForbidden();
            $this->postJson($change.'/submit')->assertForbidden();
            $this->postJson($change.'/cancel')->assertForbidden();
            $this->getJson($change)->assertOk()->assertJsonPath('data.can.edit', false)
                ->assertJsonPath('data.status', 'DRAFT')->assertJsonPath('data.title', self::DRAFT['title']);

            $this->actingAs($this->actor($role))->patchJson($change, ['title' => '复核交期'])->assertOk();
            $this->postJson($change.'/submit')->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
            $this->postJson($change.'/cancel')->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        }
    }

    public function test_change_proposals_require_a_released_revision_of_the_product(): void
    {
        $order = $this->order(null);
        $path = self::ORDERS.'/'.$order->id.'/change-requests';
        $product = ['product_type_id' => $order->product_type_id];
        $draft = ProductRevision::factory()->create($product);
        $obsolete = ProductRevision::factory()->obsolete()->create($product);
        $released = ProductRevision::factory()->released()->create($product);

        $this->actingAs($this->actor('Supervisor'));
        foreach ([$draft, $obsolete] as $revision) {
            $this->postJson($path, [...self::DRAFT, 'proposed' => ['product_revision_id' => $revision->id]])
                ->assertUnprocessable()->assertJsonValidationErrors('proposed.product_revision_id');
        }
        $this->postJson($path, [...self::DRAFT, 'proposed' => ['product_revision_id' => $released->id]])->assertCreated();
    }

    public function test_foreign_order_change_and_proposal_references_are_inaccessible(): void
    {
        $tenant = Tenant::factory()->create()->id;
        $foreign = Tenant::factory()->create()->id;
        $order = $this->order($tenant);
        $other = $this->order($foreign);
        $foreignChange = WorkOrderChangeRequest::factory()->submitted()->create([
            'tenant_id' => $foreign, 'work_order_id' => $other->id, 'code' => 'CR/'.now()->year.'/0001',
        ]);
        $revision = ProductRevision::factory()->released()->create(['product_type_id' => $other->product_type_id]);
        $template = ProcessTemplate::factory()->create(['tenant_id' => $foreign, 'product_type_id' => $other->product_type_id]);
        $this->actingAs($this->actor('Admin', $tenant));
        $this->getJson(self::ORDERS.'/'.$other->id.'/control')->assertNotFound();
        $this->postJson(self::ORDERS.'/'.$other->id.'/stop', self::STOP)->assertNotFound();
        $this->getJson(self::CHANGES.'/'.$foreignChange->id)->assertNotFound();
        $this->patchJson(self::CHANGES.'/'.$foreignChange->id, ['title' => '调整计划'])->assertNotFound();
        $this->postJson(self::CHANGES.'/'.$foreignChange->id.'/submit')->assertNotFound();
        $this->postJson(self::CHANGES.'/'.$foreignChange->id.'/cancel')->assertNotFound();
        $this->postJson(self::CHANGES.'/'.$foreignChange->id.'/approve')->assertNotFound();
        $this->getJson(self::CHANGES)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::ORDERS.'/'.$order->id.'/control')->assertOk()->assertJsonCount(1, 'data.form_options.lines')
            ->assertJsonCount(0, 'data.form_options.product_revisions');
        $path = self::ORDERS.'/'.$order->id.'/change-requests';
        $payload = ['proposed' => ['line_id' => $other->line_id, 'product_revision_id' => $revision->id, 'bom_template_ids' => [$template->id]]];
        $errors = ['proposed.line_id', 'proposed.product_revision_id', 'proposed.bom_template_ids.0'];
        $this->postJson($path, [...self::DRAFT, ...$payload])->assertUnprocessable()->assertJsonValidationErrors($errors);
        $id = $this->postJson($path, self::DRAFT)->assertCreated()->assertJsonPath('data.code', 'CR/'.now()->year.'/0002')->json('data.id');
        $this->patchJson(self::CHANGES.'/'.$id, $payload)->assertUnprocessable()->assertJsonValidationErrors($errors);
        $this->assertSame(self::DRAFT['proposed'], WorkOrderChangeRequest::findOrFail($id)->proposed);
    }

    public function test_anonymous_operator_workstation_and_after_sales_are_denied(): void
    {
        $path = self::ORDERS.'/1/control';
        $this->getJson($path)->assertUnauthorized();
        $this->getJson(self::HANDOVERS)->assertUnauthorized();
        $afterSales = $this->actor(ShippedUnitTrace::ROLE)->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $restricted = User::factory()->forcePasswordChange()->create()->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->withoutMiddleware(EnsurePasswordChanged::class);
        foreach ([$afterSales, $restricted, $this->actor('Operator'), $this->actor('Admin', null, 'workstation')] as $actor) {
            $this->actingAs($actor)->getJson($path)->assertForbidden();
            $this->getJson(self::CHANGES)->assertForbidden();
            $this->postJson(self::ORDERS.'/1/stop', self::STOP)->assertForbidden();
            $this->postJson(self::CHANGES.'/1/approve')->assertForbidden();
            $this->getJson(self::HANDOVERS)->assertForbidden();
            $this->getJson(self::HANDOVERS.'/preview')->assertForbidden();
            $this->postJson(self::HANDOVERS)->assertForbidden();
        }
    }

    public function test_plant_and_line_balances_snapshots_and_history_are_isolated_for_each_tenant_including_null(): void
    {
        $this->travelTo(Carbon::create(2026, 6, 10, 10));
        $shift = Shift::create(['code' => 'DAY', 'name' => '白班', 'start_time' => '06:00:00', 'end_time' => '18:00:00',
            'is_active' => true, 'days_of_week' => range(1, 7)]);
        $plants = [];
        foreach ([null, Tenant::factory()->create()->id, Tenant::factory()->create()->id] as $i => $tenant) {
            $actor = $this->actor('Supervisor', $tenant);
            $order = $this->order($tenant);
            $qty = 10 + $i;
            WorkOrderShiftEntry::create(['work_order_id' => $order->id, 'shift_id' => $shift->id, 'quantity' => $qty,
                'production_date' => '2026-06-10', 'user_id' => $actor->id]);
            PackagingScanLog::create(['work_order_id' => $order->id, 'ean' => 'E'.$i, 'product_name' => '整机', 'scanned_at' => now()]);
            $unit = SerialUnit::factory()->create(['tenant_id' => $tenant, 'work_order_id' => $order->id]);
            SerialUnit::factory()->create(['tenant_id' => $tenant, 'work_order_id' => $order->id, 'status' => SerialUnit::STATUS_SCRAPPED]);
            ExecutionBadPartCase::create(['tenant_id' => $tenant, 'work_order_id' => $order->id, 'case_no' => 'BP-'.$i,
                'serial_unit_id' => $unit->id, 'defect_reason' => '划伤', 'reported_by' => $actor->id, 'reported_at' => now()]);
            Issue::factory()->create(['work_order_id' => $order->id, 'reported_by_id' => $actor->id]);
            $plants[] = [$actor, $order, $qty];
        }

        foreach ($plants as $i => [$actor, $order, $qty]) {
            $this->actingAs($actor);
            $foreign = $plants[($i + 1) % count($plants)][1]->line_id;
            $this->getJson(self::HANDOVERS.'/preview?line_id='.$foreign)->assertNotFound();
            $this->postJson(self::HANDOVERS, ['line_id' => $foreign])->assertNotFound();
            foreach (['', '?line_id='.$order->line_id] as $filter) {
                $this->getJson(self::HANDOVERS.'/preview'.$filter)->assertOk()
                    ->assertJsonPath('data.shift.name', '白班')->assertJsonPath('data.window.business_date', '2026-06-10')
                    ->assertJsonPath('data.produced_qty', $qty)->assertJsonPath('data.packed_qty', 1)
                    ->assertJsonPath('data.discrepancies.unpacked.value', $qty - 1)
                    ->assertJsonPath('data.mes_snapshot.wip_units', 1)->assertJsonPath('data.mes_snapshot.open_issues', 1)
                    ->assertJsonPath('data.mes_snapshot.open_bad_parts', 1);
            }
            $this->postJson(self::HANDOVERS, ['notes' => '需复核', 'produced_qty' => 999])->assertCreated()
                ->assertJsonPath('data.produced_qty', $qty)->assertJsonPath('data.confirmed_by_id', $actor->id)
                ->assertJsonPath('data.breakdown.mes_snapshot.wip_units', 1);
            $this->postJson(self::HANDOVERS)->assertUnprocessable()->assertJsonPath('errors.shift_id.0', '该班次本营业日已提交过交接班记录。');
            $this->assertDatabaseHas('shift_handovers', ['tenant_id' => $actor->tenant_id, 'confirmed_by' => $actor->id, 'notes' => '需复核']);
            $this->postJson(self::HANDOVERS, ['line_id' => $order->line_id])->assertCreated();
            $this->getJson(self::HANDOVERS)->assertOk()->assertJsonCount(2, 'data')->assertJsonCount(1, 'meta.lines');
            $this->getJson(self::HANDOVERS.'?line_id='.$order->line_id)->assertOk()->assertJsonCount(1, 'data');
        }
    }

    public function test_fallback_shifts_distinguish_night_from_day_and_reject_a_stale_preview(): void
    {
        $this->travelTo(Carbon::create(2026, 6, 10, 10));
        $actor = $this->actor('调度员')->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $this->actingAs($actor)->postJson(self::HANDOVERS, ['notes' => str_repeat('长', 2001)])->assertUnprocessable();
        $this->getJson(self::HANDOVERS.'/preview?line_id=0')->assertUnprocessable();
        $this->getJson(self::HANDOVERS.'/preview')->assertUnprocessable()->assertJsonValidationErrors('line_id');
        $line = Line::factory()->create();
        $actor->lines()->attach($line);
        $start = $this->getJson(self::HANDOVERS.'/preview?line_id='.$line->id)->assertOk()->json('data.window.start');
        $this->postJson(self::HANDOVERS, ['line_id' => $line->id, 'window_start' => $start])->assertCreated();
        $this->travelTo(Carbon::create(2026, 6, 10, 19));
        $this->postJson(self::HANDOVERS, ['line_id' => $line->id, 'window_start' => $start])->assertUnprocessable()->assertJsonValidationErrors('window_start');
        $this->postJson(self::HANDOVERS, ['line_id' => $line->id])->assertCreated();
        $this->assertSame(2, ShiftHandover::count());
    }

    private function order(?int $tenant): WorkOrder
    {
        return WorkOrder::factory()->create([
            'tenant_id' => $tenant,
            'line_id' => Line::factory()->create(['tenant_id' => $tenant])->id,
            'product_type_id' => ProductType::factory()->create(['tenant_id' => $tenant])->id,
            'process_snapshot' => [],
        ]);
    }

    private function actor(string $role, ?int $tenant = null, string $type = 'user'): User
    {
        return User::factory()->create(['tenant_id' => $tenant, 'account_type' => $type])->assignRole(Role::findOrCreate($role, 'web'));
    }

    public function test_serial_output_is_counted_once_at_the_card_time_or_production_fallback_for_line_and_plant(): void
    {
        $this->travelTo(Carbon::create(2026, 6, 10, 10));
        $actor = $this->actor('Supervisor');
        $order = $this->order(null);
        $revision = ProductRevision::factory()->create(['product_type_id' => $order->product_type_id]);
        $release = DB::table('execution_releases')->insertGetId(['work_order_id' => $order->id,
            'product_revision_id' => $revision->id, 'version' => 1, 'plan' => '{}', 'created_at' => now()]);
        DB::table('work_orders')->where('id', $order->id)->update(['execution_release_id' => $release]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        foreach (['06:00:00', null, '18:00:00', '05:59:59'] as $i => $time) {
            $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'produced_at' => now()]);
            DB::table('execution_cards')->insert(['work_order_id' => $order->id, 'batch_id' => $batch->id,
                'release_id' => $release, 'serial_unit_id' => $unit->id, 'ordinal' => $i + 1,
                'completed_at' => $time ? "2026-06-10 {$time}" : null]);
        }
        SerialUnit::factory()->create(['work_order_id' => $order->id, 'produced_at' => now(), 'status' => SerialUnit::STATUS_SCRAPPED]);
        PackagingScanLog::create(['work_order_id' => $order->id, 'ean' => 'PACK', 'product_name' => '整机', 'scanned_at' => now()]);
        foreach (['', '?line_id='.$order->line_id] as $filter) {
            $data = $this->actingAs($actor)->getJson(self::HANDOVERS.'/preview'.$filter)->assertOk()->json('data');
            $this->assertSame(2, $data['produced_qty']);
            $this->assertSame(1, $data['packed_qty']);
            $this->assertArrayNotHasKey('over_packed', $data['discrepancies']);
            $this->assertEquals(12, Carbon::parse($data['window']['start'])->diffInHours($data['window']['end']));
        }
    }
}
