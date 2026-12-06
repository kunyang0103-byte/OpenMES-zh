<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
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
        foreach (['2026-12-04 02:00:00', '2026-12-05 10:00:00', '2026-10-01 10:00:00'] as $index => $completedAt) {
            $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id]);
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
        $otherLine = Line::factory()->create(['tenant_id' => $line->tenant_id]);
        $otherTenant = Tenant::factory()->create();
        $foreignLine = Line::factory()->create(['tenant_id' => $otherTenant->id]);
        foreach ([$otherLine, $foreignLine] as $excludedLine) {
            $otherOrder = WorkOrder::factory()->create(['line_id' => $excludedLine->id, 'tenant_id' => $excludedLine->tenant_id]);
            Batch::factory()->done()->create(['work_order_id' => $otherOrder->id, 'produced_qty' => 42]);
        }

        $this->actingAs($supervisor)->get(route('supervisor.dashboard', ['line_id' => $line->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('supervisor/Dashboard')
                ->where('throughput.labels', ['Dec 03', 'Dec 05'])
                ->where('throughput.values', [1, 8.5])
                ->where('throughput.average', 4.75));
        $this->get(route('supervisor.dashboard', ['line_id' => $foreignLine->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('throughput.labels', [])->where('throughput.values', []));
    }
}
