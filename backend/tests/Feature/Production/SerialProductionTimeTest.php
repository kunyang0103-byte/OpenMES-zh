<?php

namespace Tests\Feature\Production;

use App\Models\Batch;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\ProductionShiftReport;
use App\Services\Execution\ProductionTimeService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class SerialProductionTimeTest extends TestCase
{
    use RefreshDatabase;

    private Line $line;

    private Workstation $station;

    private User $operator;

    private User $partner;

    private User $supervisor;

    private WorkOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-03 22:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $fixture = SerialExecutionFixture::install('synthetic-test-password');
        $this->line = $fixture['line'];
        $this->station = $fixture['stations'][0];
        $this->operator = $fixture['users']['operator'];
        $this->supervisor = $fixture['users']['supervisor'];
        $this->partner = User::factory()->operator()->create();
        $this->partner->givePermissionTo(Execution::OPERATE);
        $this->partner->lines()->attach($this->line);
        $this->order = WorkOrder::factory()->create(['line_id' => $this->line->id]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $this->order->id, 'product_revision_id' => $fixture['revisions']['A']->id,
            'version' => 1, 'plan' => Execution::json(['steps' => [['number' => 1, 'name' => '装泵', 'station' => $this->station->id]]]),
            'created_at' => now(),
        ]);
        $this->order->forceFill(['execution_release_id' => $release])->save();
    }

    private function unit(): array
    {
        $batch = Batch::factory()->create(['work_order_id' => $this->order->id]);
        $unit = SerialUnit::factory()->create(['work_order_id' => $this->order->id, 'batch_id' => $batch->id]);
        $card = DB::table('execution_cards')->insertGetId(['work_order_id' => $this->order->id, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'release_id' => $this->order->execution_release_id, 'ordinal' => $batch->id]);
        DB::table('execution_cards')->where('id', $card)->update(['created_at' => now(), 'updated_at' => now()]);
        $card = Execution::card($unit);
        $pass = DB::table('execution_passes')->insertGetId(['card_id' => $card->id, 'step_no' => 1, 'cycle' => 1]);

        return [$unit, $card, DB::table('execution_passes')->where('id', $pass)->firstOrFail()];
    }

    private function start(array $job, User $actor, string $mode = 'manual'): void
    {
        [$unit, $card, $pass] = $job;
        DB::transaction(fn () => app(ProductionTimeService::class)->start($unit, $card, $pass, $this->station->id, $actor, $mode));
    }

    private function requestStop(array $job, User $actor, string $action): void
    {
        [$unit, $card] = $job;
        $status = app(ProductionTimeService::class)->status($card, 1, $actor);
        $this->actingAs($actor)->post('/operator/production-time/stop', [
            'serial' => $unit->serial_no, 'run_id' => $status['id'], 'revision' => $status['revision'], 'action' => $action, 'note' => '扭矩复查',
        ])->assertSessionHasNoErrors();
    }

    private function finish(array $job, User $actor): void
    {
        [$unit, $card, $pass] = $job;
        DB::transaction(function () use ($unit, $card, $pass, $actor) {
            app(ProductionTimeService::class)->finish($unit, $card, $pass, $this->station->id, $actor, now());
            DB::table('execution_passes')->where('id', $pass->id)->update(['finished_at' => now(), 'finished_by' => $actor->id]);
            DB::table('execution_cards')->where('id', $card->id)->update(['completed_at' => now()]);
        });
    }

    public function test_pause_collaboration_and_scanned_shift_takeover_use_distinct_intervals_and_completion_shift(): void
    {
        $job = $this->unit();
        $this->travelTo(Carbon::parse('2026-12-03 23:30:00'));
        $this->start($job, $this->operator);
        $this->start($job, $this->operator);
        $this->travelTo(Carbon::parse('2026-12-03 23:40:00'));
        $this->start($job, $this->partner);
        $this->travelTo(Carbon::parse('2026-12-04 00:00:00'));
        $this->requestStop($job, $this->operator, 'paused');
        $this->travelTo(Carbon::parse('2026-12-04 00:10:00'));
        $this->start($job, $this->operator);
        $this->travelTo(Carbon::parse('2026-12-04 00:20:00'));
        $this->requestStop($job, $this->operator, 'handoff');
        $this->travelTo(Carbon::parse('2026-12-04 06:10:00'));
        try {
            $this->start($job, $this->partner);
            $this->fail('Manual takeover must fail');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('execution', $error->errors());
        }
        $this->start($job, $this->partner, 'scan');
        $this->travelTo(Carbon::parse('2026-12-04 06:20:00'));
        $this->finish($job, $this->partner);

        $report = app(ProductionShiftReport::class);
        $night = $report->forDate($this->line, $this->operator, Carbon::parse('2026-12-03'))['shifts'][0];
        $this->assertSame(2400, $night['workers']->firstWhere('id', $this->operator->id)['seconds']);
        $this->assertSame(1200, $night['workers']->firstWhere('id', $this->partner->id)['seconds']);
        $this->assertSame(2400, $night['equipment'][0]['seconds']);
        $this->assertSame(0, $night['completed_units']);
        $this->assertSame(0, $night['pending']);

        $this->actingAs($this->operator)->get('/operator/production-time?line='.$this->line->id.'&date=2026-12-04')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('operator/execution/ProductionTime')
            ->where('report.shifts.0.completed_units', 1)->where('report.shifts.0.completed_steps', 1)
            ->where('report.shifts.0.workers.0.seconds', 600)->where('report.shifts.0.equipment.0.seconds', 600));
    }

    public function test_worker_overlap_is_rejected_and_equipment_totals_union_parallel_observations(): void
    {
        $one = $this->unit();
        $two = $this->unit();
        $this->start($one, $this->operator);
        $this->travel(10)->minutes();
        try {
            $this->start($two, $this->operator);
            $this->fail('Worker clock overlaps');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('execution', $error->errors());
        }
        $this->start($two, $this->partner);
        $this->travel(10)->minutes();
        $this->requestStop($one, $this->operator, 'leave');
        $this->travel(10)->minutes();
        $this->finish($one, $this->operator);
        $this->travel(10)->minutes();
        $this->finish($two, $this->partner);
        $night = app(ProductionShiftReport::class)->forDate($this->line, $this->operator, today())['shifts'][0];
        $this->assertSame(2400, $night['equipment'][0]['seconds']);
        $this->assertSame(1200, $night['workers']->firstWhere('id', $this->operator->id)['seconds']);
        $this->assertSame(1800, $night['workers']->firstWhere('id', $this->partner->id)['seconds']);
        $this->assertDatabaseCount('execution_time_runs', 2);
    }

    public function test_legacy_completion_has_no_duration_until_a_different_supervisor_approves_correction(): void
    {
        $job = $this->unit();
        [$unit,, $pass] = $job;
        $this->travel(1)->hours();
        $this->finish($job, $this->operator);
        $this->assertDatabaseCount('execution_time_segments', 0);
        $input = ['serial' => $unit->serial_no, 'pass_id' => $pass->id, 'kind' => 'person',
            'started_at' => '2026-12-03T22:10', 'ended_at' => '2026-12-03T22:25', 'reason' => '工位记录见交接单'];
        $this->actingAs($this->operator)->post('/operator/production-time/corrections', $input)->assertSessionHasNoErrors();
        $this->actingAs($this->operator)->post('/operator/production-time/corrections', $input)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('execution_time_corrections', 1);
        $this->assertDatabaseCount('execution_time_segments', 0);
        $row = DB::table('execution_time_corrections')->sole();
        $review = ['serial' => $unit->serial_no, 'decision' => 'approve', 'note' => '已核对交接单'];
        $this->actingAs($this->operator)->post('/operator/production-time/corrections/'.$row->id, $review)->assertForbidden();
        $this->actingAs($this->supervisor)->post('/operator/production-time/corrections/'.$row->id, $review)->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post('/operator/production-time/corrections/'.$row->id, $review)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('execution_time_segments', 1);
        $this->assertDatabaseHas('execution_time_corrections', ['id' => $row->id, 'reviewed_by' => $this->supervisor->id, 'state' => 'approved']);
        $night = app(ProductionShiftReport::class)->forDate($this->line, $this->operator, today())['shifts'][0];
        $this->assertSame(900, $night['workers'][0]['seconds']);
        $this->assertSame([], $night['equipment']->all());
        $this->assertSame(1, $night['completed_units']);
    }

    public function test_approved_replacement_preserves_the_original_shift_after_schedule_changes(): void
    {
        $job = $this->unit();
        [$unit,, $pass] = $job;
        $this->start($job, $this->operator);
        $this->travel(30)->minutes();
        $this->finish($job, $this->operator);
        $segment = DB::table('execution_time_segments')->whereNull('user_id')->sole();
        Shift::create(['line_id' => $this->line->id, 'name' => '新夜班定义', 'code' => 'NEW-NIGHT',
            'start_time' => '21:00', 'end_time' => '06:00', 'is_active' => true]);
        $input = ['serial' => $unit->serial_no, 'pass_id' => $pass->id, 'segment_id' => $segment->id, 'kind' => 'equipment',
            'started_at' => '2026-12-03T22:01', 'ended_at' => '2026-12-03T22:30', 'reason' => '核对设备记录'];
        $this->actingAs($this->operator)->post('/operator/production-time/corrections', $input)->assertSessionHasNoErrors();
        $row = DB::table('execution_time_corrections')->sole();
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->supervisor, 'web')->post('/operator/production-time/corrections/'.$row->id, [
            'serial' => $unit->serial_no, 'decision' => 'approve', 'note' => '已核对',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_time_segments', [
            'run_id' => $segment->run_id, 'shift_name' => $segment->shift_name, 'shift_started_at' => $segment->shift_started_at,
            'business_date' => $segment->business_date, 'source' => 'correction', 'started_at' => '2026-12-03 22:01:00',
        ]);
        $this->assertNotNull(DB::table('execution_time_segments')->where('id', $segment->id)->value('superseded_at'));
        $report = app(ProductionShiftReport::class)->forDate($this->line, $this->operator, today());
        $this->assertCount(1, $report['shifts']);
        $this->assertSame('夜班', $report['shifts'][0]['name']);
        $this->assertSame(1, $report['shifts'][0]['completed_steps']);
        $this->assertSame(1, $report['shifts'][0]['completed_units']);
        $this->assertSame(1740, $report['shifts'][0]['equipment'][0]['seconds']);
    }
}
