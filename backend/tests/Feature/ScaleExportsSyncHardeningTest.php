<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepLotConsumption;
use App\Models\ExecutionShiftStaffing;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\OeeRecord;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Services\Execution\WallboardService;
use App\Services\Material\MaterialAllocationService;
use App\Services\Material\NetRequirementsService;
use App\Services\Production\OeeCalculationService;
use App\Services\Traceability\TraceabilityService;
use App\Sync\ShapeRegistry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ScaleExportsSyncHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->admin()->create();
    }

    private function lots(int $count, ?int $tenantId = null, bool $deleted = false): void
    {
        $material = Material::factory()->create(['tenant_id' => $tenantId]);
        $time = now()->startOfSecond();
        foreach (array_chunk(range(1, $count), 50) as $numbers) {
            DB::table('material_lots')->insert(array_map(fn ($i) => [
                'lot_number' => "SCALE-{$material->id}-{$i}", 'material_id' => $material->id,
                'quantity_received' => 1, 'quantity_available' => 1, 'unit_of_measure' => '件',
                'received_at' => $time, 'status' => MaterialLot::STATUS_RELEASED,
                'tenant_id' => $tenantId, 'deleted_at' => $deleted ? $time : null,
            ], $numbers));
        }
    }

    public function test_snapshot_limit_is_applied_after_scope_and_soft_delete_filters(): void
    {
        $this->actingAs($this->admin);
        $limits = [
            'material_lots' => 2000, 'warehouse_stocks' => 3000, 'pallets' => 2000,
            'shipments' => 2000, 'maintenance_events' => 2000, 'work_order_stops' => 2000,
            'work_order_change_requests' => 2000, 'issue_actions' => 2000,
            'planning_insight_acknowledgements' => 1000,
        ];
        foreach ($limits as $name => $limit) {
            $this->assertSame($limit, ShapeRegistry::SNAPSHOT_LIMITS[$name]);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/collections/'.$name)->assertOk()
                ->assertJsonStructure(['rows', 'channel', 'at', 'watermarkSeq'])->assertJsonPath('truncated', false);
            DB::disableQueryLog();
            $sql = strtolower(implode(' ', array_column(DB::getQueryLog(), 'query')));
            $this->assertStringContainsString('order by "'.$name.'"."id" desc limit '.$limit, $sql);
        }

        $this->lots(2000);
        $last = MaterialLot::max('id');
        $second = MaterialLot::orderBy('id')->skip(1)->value('id');
        $this->lots(1, deleted: true);
        $this->lots(1, Tenant::factory()->create()->id);
        $this->getJson('/api/collections/material_lots')->assertOk()
            ->assertJsonCount(2000, 'rows')->assertJsonPath('rows.0.id', $last)->assertJsonPath('truncated', true);
        $this->lots(1);
        $this->getJson('/api/collections/material_lots')->assertOk()
            ->assertJsonCount(2000, 'rows')->assertJsonPath('rows.1999.id', $second)->assertJsonPath('truncated', true);
    }

    public function test_trash_pages_count_only_visible_matches_even_for_equal_deletion_times(): void
    {
        $tenant = Tenant::factory()->create();
        $this->lots(105, $tenant->id, true);
        $this->lots(4, Tenant::factory()->create()->id, true);
        $admin = User::factory()->admin()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($admin);
        $base = '/api/mes/v1/settings/trash';
        $page = '?type=material_lots&page=2&per_page=100';
        $expected = MaterialLot::onlyTrashed()->where('tenant_id', $tenant->id)->orderBy('id')->limit(5)->pluck('id')->reverse()->values()->all();

        foreach ([$base.$page, $base.'?page=2', '/api/v1/trash'.$page] as $url) {
            $result = $this->getJson($url)->assertOk()->assertJsonPath('data.counts.material_lots', 105)
                ->assertJsonPath('meta.total', 105)->assertJsonPath(str_starts_with($url, $base) ? 'meta.page' : 'meta.current_page', 2)
                ->assertJsonPath('meta.last_page', 2)->assertJsonCount(5, 'data.items');
            $this->assertSame($expected, array_column($result->json('data.items'), 'id'));
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $searched = $this->getJson($base.$page.'&q=scale-')->assertOk()->assertJsonCount(5, 'data.items');
        DB::disableQueryLog();
        $this->assertSame($expected, array_column($searched->json('data.items'), 'id'));
        foreach (DB::getQueryLog() as $query) {
            if (str_contains($query['query'], 'from "material_lots"')) {
                $this->assertStringNotContainsString(' offset ', strtolower($query['query']));
            }
        }
        $this->actingAs($admin, 'web')->get('/admin/trash'.$page)->assertOk()->assertInertia(fn (Assert $view) => $view
            ->where('counts.material_lots', 105)->where('meta.total', 105)->has('items', 5)->where('items.0.id', $expected[0]));
        $this->getJson($base.'?page=0')->assertUnprocessable();
        $this->getJson('/api/v1/trash?per_page=101')->assertUnprocessable();
        $this->getJson($base.'?type=material_lots&page=3')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_cost_export_preserves_the_frozen_bom_fallback_and_bom_bytes(): void
    {
        $material = Material::factory()->create(['unit_price' => 3]);
        $order = WorkOrder::factory()->done()->create([
            'order_no' => 'COST-ONE', 'planned_qty' => 2, 'produced_qty' => 2,
            'process_snapshot' => ['bom' => [['material_id' => $material->id, 'quantity_per_unit' => 4]]],
        ]);
        $this->actingAs($this->admin)->get('/admin/cost-reports?preset=all')->assertOk()
            ->assertInertia(fn (Assert $view) => $view->where('summary.material_cost', 24)
                ->where('summary.total_cost', 24)->where('orders.data.0.id', $order->id));
        $response = $this->get(route('admin.cost-reports.export', ['preset' => 'all']))
            ->assertOk()->assertStreamed()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFOrder,Product,Line,Produced qty,Material cost,Labor cost,Additional costs,Total cost,Cost per unit,Currency\r\n", $csv);
        $this->assertStringContainsString('COST-ONE,', $csv);
        $this->assertStringContainsString(',2,24,0,0,24,12,', $csv);
    }

    public function test_batch_csv_streams_past_the_detail_limit_and_totals_cover_the_whole_window(): void
    {
        $order = WorkOrder::factory()->create(['order_no' => 'BATCH-SCALE']);
        foreach (array_chunk(range(1, 2001), 100) as $numbers) {
            DB::table('batches')->insert(array_map(fn ($i) => [
                'work_order_id' => $order->id, 'batch_number' => $i, 'target_qty' => 2, 'produced_qty' => 2,
                'status' => Batch::STATUS_DONE, 'started_at' => '2026-01-01 08:00:00', 'completed_at' => '2026-01-01 09:00:00',
            ], $numbers));
        }
        $range = 'start_date=2026-01-01&end_date=2026-01-01';
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/reports/batch-completion?'.$range)
            ->assertOk()->assertJsonCount(2000, 'data.batches')->assertJsonPath('data.truncated', true)
            ->assertJsonPath('data.summary.total_batches', 2001)->assertJsonPath('data.summary.total_produced', 4002);
        $url = '/api/v1/reports/export-csv?report_type=batch_completion';
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors(['start_date', 'end_date']);
        $result = $this->get($url.'&'.$range)->assertOk()->assertStreamed()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $result->streamedContent();
        $this->assertSame(2002, substr_count($csv, "\r\n"));
        $this->assertSame(2001, substr_count($csv, ',BATCH-SCALE,'));
        $this->assertStringContainsString(',2001,BATCH-SCALE,', $csv);
    }

    public function test_recall_crosses_a_500_id_boundary_and_keeps_only_affected_or_legacy_units(): void
    {
        $this->lots(501);
        $lots = MaterialLot::orderBy('id')->get();
        $order = WorkOrder::factory()->create();
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $step = BatchStep::factory()->create(['batch_id' => $batch->id]);
        foreach ([$lots->first(), $lots->last()] as $lot) {
            BatchStepLotConsumption::create([
                'batch_step_id' => $step->id, 'material_lot_id' => $lot->id, 'quantity_consumed' => 1,
                'consumed_at' => now(), 'recorded_by_id' => $this->admin->id,
            ]);
        }
        $other = Batch::factory()->create(['work_order_id' => $order->id]);
        foreach (['MATCH' => $batch->id, 'LEGACY' => null, 'OTHER' => $other->id] as $serial => $batchId) {
            SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batchId, 'serial_no' => $serial]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = app(TraceabilityService::class)->recallImpact($lots);
        DB::disableQueryLog();
        $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "batch_step_lot_consumption"'));
        $this->assertCount(2, $queries);
        foreach ($queries as $query) {
            $this->assertLessThanOrEqual(500, count($query['bindings']));
        }
        $this->assertFalse($result['truncated']);
        $this->assertSame(2.0, $result['totals']['quantity_consumed']);
        $this->assertEqualsCanonicalizing(['MATCH', 'LEGACY'], array_column($result['work_orders'][0]['finished_serials'], 'serial_no'));
    }

    public function test_trace_merges_both_binding_paths_once_and_reports_truncation_for_a_large_order(): void
    {
        $order = WorkOrder::factory()->create(['order_no' => 'SCALE-TRACE']);
        $unit = SerialUnit::factory()->create(['work_order_id' => $order->id]);
        $part = SerialUnit::factory()->create(['serial_no' => 'PART-SCALE', 'psn' => 'PART-ALIAS']);
        $common = ['serial_unit_id' => $unit->id, 'bound_at' => now()];
        $direct = SerialUnitComponent::create($common + ['identifier' => 'PART-SCALE', 'unbound_at' => now()]);
        $linked = SerialUnitComponent::create($common + [
            'identifier' => 'OLD-ALIAS', 'component_serial_unit_id' => $part->id, 'unbound_at' => now(),
        ]);
        $both = SerialUnitComponent::create($common + [
            'identifier' => 'PART-SCALE', 'component_serial_unit_id' => $part->id,
        ]);
        $url = '/api/mes/v1/trace/search?type=component_sn&q=PART-SCALE';
        $this->getJson($url)->assertUnauthorized();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->actingAs($this->admin)->getJson($url)->assertOk()
            ->assertJsonPath('data.truncated', false)->assertJsonPath('data.component.status', 'bound');
        DB::disableQueryLog();
        $this->assertSame([$direct->id, $linked->id, $both->id], array_column($result->json('data.bindings'), 'binding_id'));
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'from "serial_unit_components"'));
        $this->assertTrue($queries->contains(fn ($sql) => str_contains($sql, '"identifier" in')));
        $this->assertTrue($queries->contains(fn ($sql) => str_contains($sql, '"component_serial_unit_id" in')));
        $this->assertStringNotContainsString('or exists', strtolower($queries->implode(' ')));

        foreach (array_chunk(range(1, 1000), 100) as $numbers) {
            DB::table('serial_units')->insert(array_map(fn ($i) => [
                'work_order_id' => $order->id, 'serial_no' => "UNIT-{$i}", 'status' => SerialUnit::STATUS_IN_PRODUCTION,
            ], $numbers));
        }
        $this->getJson('/api/mes/v1/trace/search?type=work_order&q=SCALE-TRACE')->assertOk()
            ->assertJsonCount(1000, 'data.units')->assertJsonPath('data.truncated', true);
        $impact = app(TraceabilityService::class)->componentTrace('PART-SCALE');
        $this->assertFalse($impact['truncated']);
        $this->assertCount(2, $impact['units']);

        $removed = $common + ['identifier' => 'COMMON-PART', 'unbound_at' => now()];
        foreach (array_chunk(range(1, 1001), 100) as $numbers) {
            DB::table('serial_unit_components')->insert(array_fill(0, count($numbers), $removed));
        }
        $impact = app(TraceabilityService::class)->componentTrace('COMMON-PART');
        $this->assertTrue($impact['truncated']);
        $this->assertCount(1000, $impact['units']);
        $this->getJson('/api/mes/v1/trace/search?type=component_sn&q=COMMON-PART')
            ->assertOk()->assertJsonCount(1000, 'data.bindings')->assertJsonPath('data.truncated', true);
    }

    public function test_mrp_and_netted_allocation_keep_order_and_totals_across_chunks(): void
    {
        $material = Material::factory()->create(['stock_quantity' => 500, 'reserved_quantity' => 0]);
        $common = [
            'line_id' => Line::factory()->create()->id, 'product_type_id' => ProductType::factory()->create()->id,
            'planned_qty' => 1, 'status' => WorkOrder::STATUS_PENDING, 'due_date' => today()->addHour(),
            'process_snapshot' => json_encode(['bom' => [['material_id' => $material->id, 'quantity_per_unit' => 1]]]),
        ];
        foreach (array_chunk(range(1, 501), 100) as $numbers) {
            DB::table('work_orders')->insert(array_map(fn ($i) => ['order_no' => "MRP-{$i}"] + $common, $numbers));
        }
        $orders = WorkOrder::orderBy('id')->get();
        $short = app(MaterialAllocationService::class)->shortagesForWorkOrders($orders, netted: true);
        $this->assertSame([$orders->last()->id], array_keys($short));
        $result = app(NetRequirementsService::class)->report(today(), today()->endOfDay());
        $this->assertSame(501, $result['totals']['work_orders']);
        $this->assertSame(1.0, $result['totals']['total_shortfall']);
        $this->assertCount(501, $result['requirements'][0]['related_work_orders']);

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/work-orders')
            ->assertOk()->assertJsonCount(100, 'data')->assertJsonMissingPath('meta')
            ->assertJsonStructure(['data' => [['process_snapshot', 'batches']]]);
        $this->getJson('/api/v1/work-orders?fields=summary&include=line')
            ->assertOk()->assertJsonCount(501, 'data')->assertJsonMissingPath('data.0.process_snapshot');
        $this->getJson('/api/v1/work-orders?page=6&per_page=100')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 501);
    }

    public function test_overview_aggregates_batches_and_issues_within_the_parent_tenant(): void
    {
        foreach ([null, Tenant::factory()->create()->id] as $tenantId) {
            $order = WorkOrder::factory()->create(['tenant_id' => $tenantId, 'status' => WorkOrder::STATUS_PENDING]);
            $type = IssueType::factory()->blocking()->create(['tenant_id' => $tenantId, 'severity' => 'CRITICAL']);
            Batch::factory()->inProgress()->create(['work_order_id' => $order->id]);
            Issue::factory()->create(['work_order_id' => $order->id, 'issue_type_id' => $type->id]);
        }

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/analytics/overview')->assertOk()
            ->assertJsonPath('data.total_work_orders', 1)->assertJsonPath('data.pending_work_orders', 1)
            ->assertJsonPath('data.total_batches', 1)->assertJsonPath('data.active_batches', 1)
            ->assertJsonPath('data.open_issues', 1)->assertJsonPath('data.blocking_issues', 1)
            ->assertJsonPath('data.critical_issues', 1);
    }

    public function test_team_day_loads_all_worker_activities_in_one_query(): void
    {
        Worker::factory()->count(8)->create();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/employee-activities/team-day')
            ->assertOk()->assertJsonCount(8, 'data.rows')->assertJsonPath('data.rows.0.segments.0.type', 'off');
        DB::disableQueryLog();
        $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "employee_activities"'));
        $this->assertCount(1, $queries);
    }

    public function test_pdf_rejects_too_many_rows_before_rendering(): void
    {
        $line = Line::factory()->create();
        Cache::put(OeeCalculationService::dailyCacheKey(), true, 900);
        $record = OeeRecord::factory()->make(['line_id' => $line->id])->getAttributes();
        foreach (array_chunk(range(0, 200), 50) as $numbers) {
            DB::table('oee_records')->insert(array_map(fn ($i) => [
                'record_date' => today()->subDays($i)->toDateString(),
            ] + $record, $numbers));
        }
        $this->actingAs($this->admin)->getJson('/admin/oee/print/pdf?'.http_build_query([
            'line_id' => $line->id, 'date_from' => today()->subDays(200)->toDateString(), 'date_to' => today()->toDateString(),
        ]))->assertUnprocessable()->assertJsonPath('message', '打印最多支持 200 条记录，请缩小日期范围或选择单条产线。');
    }

    public function test_template_uses_the_latest_entry_for_each_line_in_the_selected_shift(): void
    {
        $tenant = Tenant::factory()->create();
        [$a, $b] = Line::factory()->count(2)->create(['tenant_id' => $tenant->id]);
        foreach ([[$a, 1, '白班', 2], [$a, 3, '白班', 4], [$b, 1, '白班', 7], [$b, 2, '夜班', 9], [$b, 4, '白班', 12]] as [$line, $day, $shift, $count]) {
            ExecutionShiftStaffing::create([
                'tenant_id' => $tenant->id, 'line_id' => $line->id, 'business_date' => "2026-01-0{$day}",
                'shift_name' => $shift, 'planned_headcount' => $count,
            ]);
        }
        $template = app(WallboardService::class)->exportTemplate($tenant->id, '2026-01-03');
        $this->assertSame('白班', $template['shift']);
        $lines = collect($template['lines'])->keyBy('line_code');
        $this->assertSame(4, $lines[$a->code]['planned_headcount']);
        $this->assertSame(7, $lines[$b->code]['planned_headcount']);
    }
}
