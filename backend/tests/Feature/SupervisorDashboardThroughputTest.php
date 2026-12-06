<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\ProductionShiftReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class SupervisorDashboardThroughputTest extends TestCase
{
    use RefreshDatabase;

    public function test_throughput_counts_serial_and_batch_output_on_their_business_dates(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $fixture = SerialExecutionFixture::install('synthetic-throughput-test');
        $line = $fixture['line'];
        $revision = $fixture['revisions']['A'];
        $supervisor = User::factory()->supervisor()->create(['tenant_id' => $line->tenant_id]);
        $order = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $line->tenant_id]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => 1, 'plan' => '{}', 'created_at' => now(),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'produced_qty' => 100])->saveQuietly();
        $batch = Batch::factory()->done()->create(['work_order_id' => $order->id, 'target_qty' => 2]);
        foreach (['2026-12-04 02:00:00', '2026-12-05 10:00:00', '2026-10-01 10:00:00', '2026-12-05 10:30:00'] as $index => $completedAt) {
            $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id,
                'status' => $index === 3 ? SerialUnit::STATUS_SCRAPPED : SerialUnit::STATUS_IN_PRODUCTION]);
            $card = DB::table('execution_cards')->insertGetId([
                'work_order_id' => $order->id, 'batch_id' => $batch->id, 'release_id' => $release,
                'serial_unit_id' => $unit->id, 'ordinal' => $index + 1, 'completed_at' => $completedAt,
            ]);
            if ($index === 0) {
                DB::table('execution_passes')->insert([
                    'card_id' => $card, 'step_no' => 1, 'cycle' => 1, 'finished_at' => $completedAt,
                    'completion_shift' => json_encode(['business_date' => '2026-12-03']),
                ]);
            }
        }

        // The current schedule differs from the one saved on the overnight serial completion.
        Shift::create(['line_id' => $line->id, 'name' => 'Early shift', 'code' => 'EARLY',
            'start_time' => '01:00', 'end_time' => '12:00', 'is_active' => true]);
        $batchOrder = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $line->tenant_id]);
        Batch::factory()->done()->create(['work_order_id' => $batchOrder->id, 'produced_qty' => 7.5, 'completed_at' => '2026-12-05 10:30:00']);
        Batch::factory()->inProgress()->create(['work_order_id' => $batchOrder->id, 'produced_qty' => 9]);
        $transferOrder = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $line->tenant_id, 'produced_qty' => 0]);
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(10, 0));
        $transferOrder->update(['produced_qty' => 5]);
        $this->travelTo(now()->setDate(2026, 12, 5)->setTime(10, 0));
        $transferOrder->update(['produced_qty' => 8]);
        Batch::factory()->done()->create(['work_order_id' => $transferOrder->id, 'produced_qty' => 8]);
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $transferOrder->update(['description' => 'Customer called about delivery.']);
        $otherLine = Line::factory()->create(['tenant_id' => $line->tenant_id]);
        $otherTenant = Tenant::factory()->create();
        $foreignLine = Line::factory()->create(['tenant_id' => $otherTenant->id]);
        foreach ([$otherLine, $foreignLine] as $excludedLine) {
            $otherOrder = WorkOrder::factory()->create(['line_id' => $excludedLine->id, 'tenant_id' => $excludedLine->tenant_id]);
            Batch::factory()->done()->create(['work_order_id' => $otherOrder->id, 'produced_qty' => 42]);
        }

        $this->actingAs($supervisor)->get(route('supervisor.dashboard', ['line_id' => $line->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('supervisor/Dashboard')
                ->where('throughput.labels', ['Dec 03', 'Dec 04', 'Dec 05'])
                ->where('throughput.values', [1, 5, 11.5])
                ->where('throughput.average', 5.83));
        $this->get(route('supervisor.dashboard', ['line_id' => $foreignLine->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('throughput.labels', [])->where('throughput.values', []));
    }

    public function test_daily_output_queries_the_active_shift_schedule_once_for_many_completions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $line = Line::factory()->create();
        $supervisor = User::factory()->supervisor()->create(['tenant_id' => $line->tenant_id]);
        $order = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $line->tenant_id]);
        Batch::factory()->count(24)->done()->create(['work_order_id' => $order->id, 'produced_qty' => 1]);
        Shift::create(['line_id' => $line->id, 'name' => 'Day shift', 'code' => 'REPORT-DAY',
            'start_time' => '08:00', 'end_time' => '18:00', 'is_active' => true]);
        $report = app(ProductionShiftReport::class);

        DB::enableQueryLog();
        try {
            $output = $report->dailyOutput($supervisor, $line->id, now()->startOfDay(), now());
            $queries = collect(DB::getQueryLog())->pluck('query');
        } finally {
            DB::disableQueryLog();
        }

        $this->assertEquals(['2026-12-06' => 24], $output->all());
        $this->assertCount(1, $queries->filter(fn (string $sql) => str_contains($sql, 'from "shifts"')));
        $this->assertLessThanOrEqual(6, $queries->count());
    }
}
