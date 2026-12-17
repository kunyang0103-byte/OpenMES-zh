<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionBadPartCase;
use App\Models\Inspection;
use App\Models\Issue;
use App\Models\IssueAction;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\ProductRevision;
use App\Models\ReworkOperation;
use App\Models\ScrapEntry;
use App\Models\ScrapReason;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\InspectionPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesQualityAnalyticsBffTest extends TestCase
{
    use RefreshDatabase;

    private const OVERVIEW = '/api/mes/v1/quality/analytics/overview';

    private const REASONS = '/api/mes/v1/quality/scrap-reasons';

    private const REASON = ['code' => 'M01', 'name' => '原料开裂', 'category' => 'material'];

    private function actor(string $role = 'Admin', ?int $tenantId = null, string $type = 'user'): User
    {
        return User::factory()->create(['tenant_id' => $tenantId, 'account_type' => $type])
            ->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function badPart(SerialUnit $unit, User $actor, string $status, string $reason): void
    {
        ExecutionBadPartCase::create([
            'tenant_id' => $unit->tenant_id, 'work_order_id' => $unit->work_order_id, 'serial_unit_id' => $unit->id,
            'case_no' => 'BP-'.$unit->id.'-'.$status, 'status' => $status, 'material_code' => 'MAT-'.$unit->id,
            'defect_reason' => $reason, 'reported_by' => $actor->id, 'reported_at' => now(),
        ]);
    }

    public function test_daily_yield_uses_local_midnight_and_only_the_granted_line(): void
    {
        config(['app.timezone' => 'Asia/Shanghai']);
        $actor = $this->actor('质检员')->givePermissionTo(Permission::findOrCreate(Execution::FINAL, 'web'));
        $order = WorkOrder::factory()->create();
        $hidden = WorkOrder::factory()->create();
        $actor->lines()->attach($order->line_id);
        foreach ([
            [$order, '2026-03-01 15:59:59'], [$order, '2026-03-01 16:00:00'],
            [$order, '2026-03-02 15:59:59'], [$order, '2026-03-02 16:00:00'],
            [$hidden, '2026-03-02 01:00:00'],
        ] as [$source, $utc]) {
            SerialUnit::factory()->create(['work_order_id' => $source->id, 'status' => SerialUnit::STATUS_COMPLETED, 'produced_at' => $utc]);
        }
        $url = self::OVERVIEW.'?from=2026-03-02&to=2026-03-02';
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.lines.0.id', $order->line_id)->assertJsonPath('data.fpy.total_units', 2)
            ->assertJsonCount(1, 'data.fpy.daily_trend')->assertJsonPath('data.fpy.daily_trend.0.date', '2026-03-02')
            ->assertJsonPath('data.fpy.daily_trend.0.total_units', 2);
        $this->getJson($url.'&line_id='.$hidden->line_id)->assertOk()->assertJsonPath('data.fpy.total_units', 0);
    }

    public function test_counts_each_serial_once_and_separates_scrap_quantity_from_scrapped_units(): void
    {
        $this->freezeTime();
        $actor = $this->actor();
        $order = WorkOrder::factory()->create();
        $other = WorkOrder::factory()->create();
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $revision = ProductRevision::factory()->create(['product_type_id' => $order->product_type_id]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => 1, 'plan' => '{}', 'created_at' => now(),
        ]);
        $attrs = ['work_order_id' => $order->id, 'batch_id' => $batch->id];
        $repaired = SerialUnit::factory()->create($attrs);
        $card = DB::table('execution_cards')->insertGetId([
            ...$attrs, 'release_id' => $release, 'ordinal' => 1, 'serial_unit_id' => $repaired->id,
            'fqc_at' => now(), 'created_at' => now(),
        ]);
        for ($i = 0; $i < 2; $i++) {
            DB::table('execution_reworks')->insert([
                'card_id' => $card, 'target_step' => 1, 'test_step' => 2, 'reason' => '复测',
                'status' => 'closed', 'opened_by' => $actor->id, 'closed_at' => now(),
            ]);
        }
        SerialUnit::factory()->create([...$attrs, 'status' => SerialUnit::STATUS_SHIPPED, 'produced_at' => today(), 'shipped_at' => now()]);
        SerialUnit::factory()->create([...$attrs, 'status' => SerialUnit::STATUS_SCRAPPED]);
        $held = SerialUnit::factory()->create([...$attrs, 'status' => SerialUnit::STATUS_COMPLETED, 'produced_at' => now()->endOfDay()]);
        $held->history()->create(['result' => 'fail', 'processed_at' => now()]);
        SerialUnit::factory()->create([...$attrs, 'status' => SerialUnit::STATUS_COMPLETED, 'produced_at' => today()->addDay()]);
        SerialUnit::factory()->create($attrs);
        SerialUnit::factory()->create(['work_order_id' => $other->id, 'status' => SerialUnit::STATUS_COMPLETED, 'produced_at' => now()]);
        $this->badPart($repaired, $actor, ExecutionBadPartCase::REGISTERED, '开裂');
        $this->badPart($repaired, $actor, ExecutionBadPartCase::CLOSED, '开裂');
        $this->badPart($repaired, $actor, ExecutionBadPartCase::CANCELLED, '误报');

        Inspection::factory()->passed()->create(['disposition' => Inspection::DISPOSITION_ACCEPT]);
        Inspection::factory()->failed()->create(['disposition' => Inspection::DISPOSITION_REJECT]);
        Inspection::factory()->create(['status' => Inspection::STATUS_CONDITIONAL, 'completed_at' => now(),
            'disposition' => Inspection::DISPOSITION_ACCEPT_WITH_DEVIATION]);
        Inspection::factory()->pending()->create();
        $type = IssueType::factory()->create(['name' => '外观异常']);
        $issue = Issue::factory()->create(['work_order_id' => $order->id, 'issue_type_id' => $type->id]);
        Issue::factory()->create(['work_order_id' => $order->id, 'issue_type_id' => $type->id]);
        Issue::factory()->create(['work_order_id' => $order->id]);
        Issue::factory()->create(['work_order_id' => $other->id]);
        IssueAction::factory()->overdue()->create(['issue_id' => $issue->id]);
        IssueAction::factory()->overdue()->verified()->create(['issue_id' => $issue->id]);
        $material = ScrapReason::create(self::REASON);
        $machine = ScrapReason::factory()->category('machine')->create();
        foreach ([[$material, 1.5], [$machine, 1], [$material, 1.5]] as [$reason, $qty]) {
            ScrapEntry::factory()->create(['work_order_id' => $order->id, 'scrap_reason_id' => $reason->id, 'quantity' => $qty]);
        }
        ScrapEntry::factory()->create(['work_order_id' => $other->id, 'quantity' => 7]);

        $this->actingAs($actor)->getJson(self::OVERVIEW)->assertOk()->assertJsonPath('data.fpy.total_units', 5)
            ->assertJsonPath('data.scrap.total_qty', 11)->assertJsonCount(2, 'data.scrap.by_line')
            ->assertJsonPath('data.from', today()->subDays(29)->toDateString())->assertJsonPath('data.to', today()->toDateString());
        $this->getJson(self::OVERVIEW.'?line_id='.$order->line_id)->assertOk()
            ->assertJsonPath('data.can_manage_reasons', true)
            ->assertJsonPath('data.fpy.total_units', 4)->assertJsonPath('data.fpy.first_pass_units', 1)
            ->assertJsonPath('data.fpy.reworked_units', 1)->assertJsonPath('data.fpy.scrapped_units', 1)
            ->assertJsonPath('data.fpy.fpy_rate', 25)->assertJsonCount(1, 'data.fpy.daily_trend')
            ->assertJsonPath('data.fpy.daily_trend.0.date', today()->toDateString())
            ->assertJsonPath('data.fpy.daily_trend.0.defective_units', 3)->assertJsonPath('data.fpy.daily_trend.0.scrap_qty', 4)
            ->assertJsonPath('data.ncr.iqc.total', 4)->assertJsonPath('data.ncr.iqc.pass_rate', 33.3)
            ->assertJsonPath('data.ncr.iqc.dispositions.accept', 1)->assertJsonPath('data.ncr.iqc.dispositions.reject', 1)
            ->assertJsonPath('data.ncr.iqc.dispositions.accept_with_deviation', 1)
            ->assertJsonPath('data.ncr.bad_parts.total', 3)->assertJsonPath('data.ncr.bad_parts.in_progress', 1)
            ->assertJsonPath('data.ncr.bad_parts.closed', 1)->assertJsonPath('data.ncr.bad_parts.cancelled', 1)
            ->assertJsonPath('data.ncr.bad_parts.top_materials.0.name', 'MAT-'.$repaired->id)
            ->assertJsonPath('data.ncr.bad_parts.top_reasons.0.name', '开裂')->assertJsonPath('data.ncr.bad_parts.top_reasons.0.count', 2)
            ->assertJsonCount(2, 'data.ncr.issues_pareto')->assertJsonPath('data.ncr.issues_pareto.0.name', '外观异常')
            ->assertJsonPath('data.ncr.issues_pareto.0.pct', 66.67)->assertJsonPath('data.ncr.issues_pareto.1.cumulative_pct', 100)
            ->assertJsonPath('data.ncr.overdue_actions_count', 1)
            ->assertJsonPath('data.scrap.total_qty', 4)->assertJsonPath('data.scrap.total_entries', 3)
            ->assertJsonPath('data.scrap.by_reason.0.code', 'M01')->assertJsonPath('data.scrap.by_reason.0.pct', 75)
            ->assertJsonPath('data.scrap.by_reason.1.cumulative_pct', 100)->assertJsonPath('data.scrap.by_category.0.category', 'material')
            ->assertJsonPath('data.scrap.by_category.0.qty', 3)->assertJsonPath('data.scrap.by_line.0.line_id', $order->line_id);
    }

    public function test_routed_legacy_rework_and_scrap_only_affect_the_linked_unit_and_scrap_only_days_have_no_rate(): void
    {
        $this->freezeTime();
        $order = WorkOrder::factory()->create();
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $step = BatchStep::factory()->create(['batch_id' => $batch->id]);
        $units = SerialUnit::factory()->count(2)->create(['work_order_id' => $order->id, 'batch_id' => $batch->id,
            'status' => SerialUnit::STATUS_COMPLETED, 'produced_at' => now()]);
        $issue = Issue::factory()->create(['work_order_id' => $order->id]);
        DB::table('execution_issue_routing')->insert(['issue_id' => $issue->id, 'serial_unit_id' => $units[0]->id,
            'owner_area' => 'quality', 'impact' => 'unit', 'created_at' => now()]);
        ReworkOperation::create(['work_order_id' => $order->id, 'issue_id' => $issue->id, 'batch_id' => $batch->id,
            'source_batch_step_id' => $step->id, 'target_batch_step_id' => $step->id, 'quantity' => 1, 'reason' => '返修']);
        ScrapEntry::factory()->create(['work_order_id' => $order->id, 'issue_id' => $issue->id, 'reported_at' => today()->subDay()]);
        $this->actingAs($this->actor())->getJson(self::OVERVIEW)->assertOk()
            ->assertJsonPath('data.fpy.total_units', 2)->assertJsonPath('data.fpy.reworked_units', 1)
            ->assertJsonPath('data.fpy.scrapped_units', 1)->assertJsonPath('data.fpy.first_pass_units', 1)
            ->assertJsonCount(2, 'data.fpy.daily_trend')->assertJsonPath('data.fpy.daily_trend.0.fpy_rate', null)
            ->assertJsonPath('data.fpy.daily_trend.1.fpy_rate', 50);
    }

    public function test_validates_inclusive_date_range_and_rejects_unknown_lines(): void
    {
        $this->actingAs($this->actor('Supervisor'));
        $this->getJson(self::OVERVIEW.'?from=2024-01-01&to=2024-12-31')->assertOk()
            ->assertJsonPath('data.fpy.fpy_rate', null)->assertJsonPath('data.ncr.iqc.pass_rate', null);
        foreach (['from=2024-01-01&to=2025-01-01', 'from=2025-03-02&to=2025-03-01'] as $range) {
            $this->getJson(self::OVERVIEW.'?'.$range)->assertUnprocessable()->assertJsonValidationErrors('to');
        }
        $this->getJson(self::OVERVIEW.'?from=2025-02-29&line_id=999999')->assertUnprocessable()
            ->assertJsonValidationErrors(['from', 'line_id']);
        $this->getJson(self::OVERVIEW.'?from[]=2025-02-01')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson(self::REASONS.'?category=invalid&per_page=101&is_active=x')->assertUnprocessable()
            ->assertJsonValidationErrors(['category', 'per_page', 'is_active']);
    }

    public function test_limits_rankings_to_five_and_excludes_deleted_or_out_of_window_cases(): void
    {
        $actor = $this->actor();
        $order = WorkOrder::factory()->create();
        $units = SerialUnit::factory()->count(8)->create(['work_order_id' => $order->id]);
        foreach ($units as $i => $unit) {
            $this->badPart($unit, $actor, ExecutionBadPartCase::CLOSED, '故障'.$i);
        }
        ExecutionBadPartCase::where('serial_unit_id', $units[0]->id)->firstOrFail()->delete();
        ExecutionBadPartCase::where('serial_unit_id', $units[1]->id)->update(['reported_at' => today()->subDays(30)]);
        $this->actingAs($actor)->getJson(self::OVERVIEW)->assertOk()->assertJsonPath('data.ncr.bad_parts.total', 6)
            ->assertJsonCount(5, 'data.ncr.bad_parts.top_reasons')->assertJsonCount(5, 'data.ncr.bad_parts.top_materials')
            ->assertJsonPath('data.ncr.bad_parts.top_reasons.0.name', '故障2');
    }

    public function test_standalone_dictionary_crud_filters_reference_guard_and_repeated_delete(): void
    {
        $admin = $this->actor();
        $this->actingAs($admin);
        $id = $this->postJson(self::REASONS, self::REASON)->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
        $path = self::REASONS.'/'.$id;
        $this->postJson(self::REASONS, self::REASON)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson(self::REASONS, ['category' => 'other', 'is_active' => 'yes', 'sort_order' => -1, 'tenant_id' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors(['code', 'name', 'category', 'sort_order', 'is_active', 'tenant_id']);
        $other = ScrapReason::factory()->create();
        $this->patchJson($path, ['code' => $other->code])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->putJson($path, [...self::REASON, 'description' => '表面可见裂纹', 'sort_order' => 2])->assertOk()
            ->assertJsonPath('data.sort_order', 2)->assertJsonPath('data.description', '表面可见裂纹');
        $this->patchJson($path, ['name' => '原料裂纹'])->assertOk()->assertJsonPath('data.name', '原料裂纹');
        $this->postJson($path.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson(self::REASONS.'?q=m01&category=material&is_active=0&per_page=1')->assertOk()
            ->assertJsonPath('meta.read_only', false)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        $this->postJson($path.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', true);
        $this->deleteJson($path)->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSoftDeleted('scrap_reasons', ['id' => $id, 'deleted_by_id' => $admin->id]);
        $this->deleteJson($path)->assertNotFound();
        $this->postJson($path.'/toggle-active')->assertNotFound();
        $newId = $this->postJson(self::REASONS, self::REASON)->assertCreated()->json('data.id');
        ScrapEntry::factory()->create(['scrap_reason_id' => $newId]);
        $this->deleteJson(self::REASONS.'/'.$newId)->assertUnprocessable()
            ->assertJsonPath('message', '该报废原因已被报废记录引用，无法删除，请改为停用。');
        $this->assertNotSoftDeleted('scrap_reasons', ['id' => $newId]);
    }

    public function test_authorizes_reads_and_writes_separately_and_rejects_restricted_accounts(): void
    {
        $this->getJson(self::OVERVIEW)->assertUnauthorized();
        $this->getJson(self::REASONS)->assertUnauthorized();
        $this->postJson(self::REASONS, self::REASON)->assertUnauthorized();
        $manager = Permission::findOrCreate('manage system settings', 'web');
        $afterSales = $this->actor(ShippedUnitTrace::ROLE)->givePermissionTo($manager, Permission::findOrCreate(Execution::QUALITY, 'web'));
        foreach ([$this->actor('Operator'), $this->actor(type: 'workstation'), $afterSales] as $actor) {
            $this->actingAs($actor)->getJson(self::OVERVIEW)->assertForbidden();
            $this->getJson(self::REASONS)->assertForbidden();
            $this->postJson(self::REASONS, self::REASON)->assertForbidden();
        }
        foreach ([Execution::QUALITY, Execution::SUPERVISE, Execution::FINAL, ...InspectionPermissions::ALL] as $grant) {
            $reader = $this->actor('质检员')->givePermissionTo(Permission::findOrCreate($grant, 'web'));
            $this->actingAs($reader)->getJson(self::OVERVIEW)->assertOk()->assertJsonPath('data.can_manage_reasons', false);
            $this->getJson(self::REASONS)->assertOk()->assertJsonPath('meta.read_only', true);
            $this->postJson(self::REASONS, [])->assertForbidden();
        }
        $supervisor = $this->actor('Supervisor');
        $this->actingAs($supervisor)->getJson(self::REASONS)->assertOk();
        $this->postJson(self::REASONS, self::REASON)->assertForbidden();
        $this->actingAs($supervisor->givePermissionTo($manager))->postJson(self::REASONS, self::REASON)->assertCreated();
    }

    public function test_isolates_every_metric_and_denies_every_shared_write_for_tenant_admins(): void
    {
        $reason = ScrapReason::create(self::REASON);
        $actors = $lines = [];
        foreach ([null, Tenant::factory()->create()->id, Tenant::factory()->create()->id] as $i => $tenantId) {
            $actor = $actors[$i] = $this->actor('Admin', $tenantId);
            $line = $lines[$i] = Line::factory()->create(['tenant_id' => $tenantId]);
            $order = WorkOrder::factory()->create(['tenant_id' => $tenantId, 'line_id' => $line->id]);
            $unit = SerialUnit::factory()->create(['tenant_id' => $tenantId, 'work_order_id' => $order->id,
                'status' => SerialUnit::STATUS_COMPLETED, 'produced_at' => now()]);
            $this->badPart($unit, $actor, ExecutionBadPartCase::REGISTERED, '原因'.$i);
            Inspection::factory()->passed()->create(['tenant_id' => $tenantId]);
            $type = IssueType::factory()->create(['tenant_id' => $tenantId, 'name' => '异常'.$i]);
            $issue = Issue::factory()->create(['work_order_id' => $order->id, 'issue_type_id' => $type->id, 'reported_by_id' => $actor->id]);
            IssueAction::factory()->overdue()->create(['issue_id' => $issue->id]);
            ScrapEntry::factory()->create(['work_order_id' => $order->id, 'scrap_reason_id' => $reason->id, 'quantity' => $i + 1]);
        }

        foreach ($actors as $i => $actor) {
            $this->actingAs($actor)->getJson(self::OVERVIEW)->assertOk()
                ->assertJsonCount(1, 'data.lines')->assertJsonPath('data.lines.0.id', $lines[$i]->id)
                ->assertJsonPath('data.can_manage_reasons', $i === 0)
                ->assertJsonPath('data.fpy.total_units', 1)->assertJsonPath('data.fpy.first_pass_units', 0)
                ->assertJsonPath('data.ncr.iqc.total', 1)->assertJsonPath('data.ncr.bad_parts.total', 1)
                ->assertJsonPath('data.ncr.bad_parts.top_reasons.0.name', '原因'.$i)
                ->assertJsonCount(1, 'data.ncr.issues_pareto')->assertJsonPath('data.ncr.issues_pareto.0.name', '异常'.$i)
                ->assertJsonPath('data.ncr.overdue_actions_count', 1)->assertJsonPath('data.scrap.total_qty', $i + 1);
            $this->getJson(self::OVERVIEW.'?line_id='.$lines[($i + 1) % 3]->id)->assertUnprocessable()->assertJsonValidationErrors('line_id');
            if ($i === 0) {
                continue;
            }
            $path = self::REASONS.'/'.$reason->id;
            $this->getJson(self::REASONS)->assertOk()->assertJsonPath('data.0.id', $reason->id)->assertJsonPath('meta.read_only', true);
            $this->postJson(self::REASONS, self::REASON)->assertForbidden()
                ->assertJsonPath('message', '多租户模式下共享报废原因字典为只读，仅单工厂或平台全局管理员可维护。');
            $this->patchJson($path, ['name' => '篡改'])->assertForbidden();
            $this->putJson($path, self::REASON)->assertForbidden();
            $this->postJson($path.'/toggle-active')->assertForbidden();
            $this->deleteJson($path)->assertForbidden();
        }
        $this->assertDatabaseHas('scrap_reasons', [...self::REASON, 'is_active' => true, 'deleted_at' => null]);
    }
}
