<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\ExecutionShiftStaffing;
use App\Models\Issue;
use App\Models\Line;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\ProductionShiftReport;
use App\Services\Execution\WallboardService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WallboardStaffingTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Line $line;

    private WallboardService $wallboard;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = Tenant::factory()->create();
        $this->actor = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->line = Line::factory()->create(['tenant_id' => $tenant->id]);
        $this->wallboard = app(WallboardService::class);
    }

    public function test_wallboard_scopes_active_lines_and_stations_and_keeps_factory_totals_when_filtering(): void
    {
        $tenantId = $this->actor->tenant_id;
        $second = Line::factory()->create(['tenant_id' => $tenantId]);
        $inactive = Line::factory()->inactive()->create(['tenant_id' => $tenantId]);
        $foreign = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        foreach ([$this->line, $second, $inactive, $foreign] as $line) {
            Workstation::factory()->create(['line_id' => $line->id]);
        }
        Workstation::factory()->create(['line_id' => $this->line->id, 'is_active' => false]);
        $this->actingAs($this->actor);

        $snapshot = $this->wallboard->snapshot($tenantId);
        $this->assertEqualsCanonicalizing([$this->line->id, $second->id], array_column($snapshot['lines'], 'line_id'));
        $this->assertEquals(2, $snapshot['summary']['total_stations_count']);
        $filtered = $this->wallboard->snapshot($tenantId, lineId: $this->line->id);
        $this->assertCount(1, $filtered['lines']);
        $this->assertSame(1, $filtered['lines'][0]['total_stations_count']);
        $this->assertEquals(2, $filtered['summary']['total_stations_count']);
        $this->assertSame([], $this->wallboard->snapshot($tenantId, lineId: $foreign->id)['lines']);

        $this->expectException(ValidationException::class);
        $this->wallboard->upsertStaffing($tenantId, ['line_id' => $foreign->id, 'business_date' => '2026-12-06'], $this->actor);
    }

    public function test_manual_upsert_and_soft_delete_allow_reusing_the_same_shift(): void
    {
        $this->actingAs($this->actor);
        $identity = ['line_id' => $this->line->id, 'business_date' => '2026-12-06'];
        $first = $this->wallboard->upsertStaffing($this->actor->tenant_id, [...$identity, 'actual_headcount' => 2], $this->actor);
        $second = $this->wallboard->upsertStaffing($this->actor->tenant_id, [
            ...$identity, 'planned_headcount' => 7, 'actual_headcount' => 5, 'crew_multiplier' => 3, 'target_output' => 60,
        ], $this->actor);
        $this->assertSame($first->id, $second->id);
        $this->assertSame('manual', $second->source);
        $this->assertSame($this->actor->id, $second->updated_by);
        $line = $this->wallboard->snapshot($this->actor->tenant_id, '2026-12-06')['lines'][0];
        $this->assertSame(60, $line['planned_output']);
        $this->assertSame(7, $line['planned_headcount']);
        $this->assertSame(5, $line['actual_headcount']);
        foreach ([['crew_multiplier' => 0.09], ['crew_multiplier' => 51], ['planned_headcount' => -1]] as $invalid) {
            try {
                $this->wallboard->upsertStaffing($this->actor->tenant_id, [...$identity, ...$invalid], $this->actor);
                $this->fail('Invalid staffing must fail validation.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(array_key_first($invalid), $exception->errors());
            }
        }

        $second->delete();
        $this->assertSoftDeleted($second);
        $this->assertSame($this->actor->id, $second->fresh()->deleted_by_id);
        $replacement = $this->wallboard->upsertStaffing($this->actor->tenant_id, $identity, $this->actor);
        $this->assertNotSame($second->id, $replacement->id);
        $this->assertSame(1, ExecutionShiftStaffing::count());
    }

    public function test_import_preview_resolves_bilingual_keys_and_invalid_commit_is_atomic(): void
    {
        $tenant = $this->actor->tenant_id;
        $second = Line::factory()->create(['tenant_id' => $tenant]);
        Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $payload = [
            'template_name' => 'Morning plan', "\u{65E5}\u{671F}" => '2026-12-06', "\u{73ED}\u{6B21}" => ExecutionShiftStaffing::DEFAULT_SHIFT,
            'lines' => [
                ["\u{4EA7}\u{7EBF}\u{7F16}\u{7801}" => $this->line->code, "\u{5E94}\u{5230}\u{4EBA}\u{6570}" => 8,
                    "\u{5B9E}\u{5230}\u{4EBA}\u{6570}" => 6, "\u{5B9A}\u{5C97}\u{4EBA}\u{6570}" => 3, "\u{76EE}\u{6807}\u{4EA7}\u{91CF}" => 44,
                    "\u{5907}\u{6CE8}" => 'Review after lunch'],
                ['line' => 'UNKNOWN', 'headcount' => 2],
            ],
        ];
        $preview = $this->wallboard->previewJsonImport($tenant, $payload);
        $this->assertSame(1, $preview['valid_count']);
        $this->assertSame(1, $preview['error_count']);
        $this->assertSame($this->line->id, $preview['rows'][0]['line']['id']);
        $this->assertArrayHasKey('line_code', $preview['rows'][1]['errors']);
        $this->assertDatabaseCount('execution_shift_staffing', 0);
        try {
            $this->wallboard->commitJsonImport($tenant, $payload, $this->actor);
            $this->fail('An unresolved line must reject the entire import.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.1.line_code', $exception->errors());
        }
        $this->assertDatabaseCount('execution_shift_staffing', 0);

        $payload['lines'][1]['line'] = $second->name;
        $result = $this->wallboard->commitJsonImport($tenant, $payload, $this->actor);
        $this->assertSame(2, $result['imported_count']);
        $this->assertNotEmpty($result['rows'][1]['warnings']);
        $first = $result['staffing'][0]->fresh();
        $this->assertSame('json_import', $first->source);
        $this->assertSame(8, $first->planned_headcount);
        $this->assertSame(6, $first->actual_headcount);
        $this->assertSame('3.00', $first->crew_multiplier);
        $this->assertSame(44, $first->target_output);
        $this->assertSame($payload['lines'][0], $first->raw_payload['line']);
        $template = $this->wallboard->exportTemplate($tenant, '2026-12-07');
        $this->assertSame('Morning plan', $template['template_name']);
        $this->assertSame('2026-12-07', $template['business_date']);
        $this->assertSame(ExecutionShiftStaffing::DEFAULT_SHIFT, $template['shift']);
        $this->assertEqualsCanonicalizing([$this->line->code, $second->code], array_column($template['lines'], 'line_code'));
        $this->assertSame(44, collect($template['lines'])->firstWhere('line_code', $this->line->code)['target_output']);
        $this->assertSame(2, $this->wallboard->previewJsonImport($tenant, $template)['valid_count']);
    }

    public function test_business_date_output_and_two_recorded_hours_use_the_fixed_multiplier(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00'));
        $tenant = $this->actor->tenant_id;
        $this->actor->lines()->attach($this->line);
        $order = WorkOrder::factory()->create(['line_id' => $this->line->id, 'tenant_id' => $tenant]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $station = Workstation::factory()->create(['line_id' => $this->line->id]);
        $revision = ProductRevision::factory()->create();
        $unit = SerialUnit::factory()->create([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $tenant, 'status' => SerialUnit::STATUS_COMPLETED,
        ]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1,
            'plan' => Execution::json(['steps' => [['number' => 1, 'name' => 'Assembly']]]), 'created_at' => now(),
        ]);
        DB::table('work_orders')->where('id', $order->id)->update([
            'execution_release_id' => $release, 'updated_at' => '2026-12-04 10:00:00', 'status' => WorkOrder::STATUS_IN_PROGRESS,
        ]);
        $completed = '2026-12-07 02:00:00';
        $card = DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $unit->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id,
            'release_id' => $release, 'ordinal' => 1, 'completed_at' => $completed,
        ]);
        $shift = "\u{591C}\u{73ED}";
        $window = ['name' => $shift, 'start' => '2026-12-06 18:00:00', 'end' => '2026-12-07 06:00:00', 'business_date' => '2026-12-06'];
        $pass = DB::table('execution_passes')->insertGetId([
            'card_id' => $card, 'step_no' => 1, 'cycle' => 1, 'finished_at' => $completed, 'completion_shift' => Execution::json($window),
        ]);
        $shiftBounds = ['shift_started_at' => $window['start'], 'shift_ends_at' => $window['end']];
        $run = DB::table('execution_time_runs')->insertGetId([
            ...$shiftBounds, 'pass_id' => $pass, 'workstation_id' => $station->id, 'coordinator_id' => $this->actor->id, 'state' => 'completed',
        ]);
        DB::table('execution_time_segments')->insert([
            ...$shiftBounds, 'run_id' => $run, 'user_id' => $this->actor->id, 'shift_name' => $shift,
            'business_date' => $window['business_date'], 'started_at' => '2026-12-07 00:00:00', 'ended_at' => $completed, 'source' => 'manual',
        ]);
        $this->wallboard->upsertStaffing($tenant, [
            'business_date' => $window['business_date'], 'shift_name' => $shift, 'line_id' => $this->line->id, 'crew_multiplier' => 3,
        ], $this->actor);

        $snapshot = $this->wallboard->snapshot($tenant, $window['business_date']);
        $line = $snapshot['lines'][0];
        $this->assertSame(1, $line['good_output_today']);
        $this->assertSame(100.0, $line['first_pass_yield_pct']);
        $this->assertSame(2.0, $line['recorded_man_hours']);
        $this->assertSame(3.0, $line['crew_multiplier']);
        $this->assertSame(6.0, $line['crew_adjusted_man_hours']);
        $this->assertSame(6.0, $snapshot['summary']['crew_adjusted_man_hours']);
        $this->assertEquals(0, $this->wallboard->snapshot($tenant, '2026-12-07')['lines'][0]['good_output_today']);
        $this->assertEquals(0, $this->wallboard->snapshot($tenant, '2026-12-06', ExecutionShiftStaffing::DEFAULT_SHIFT)['lines'][0]['good_output_today']);

        $report = app(ProductionShiftReport::class)->forDate($this->line, $this->actor, Carbon::parse($window['business_date']));
        $this->assertSame(7200, $report['shifts'][0]['workers'][0]['seconds']);
        $this->assertSame(6.0, $report['shifts'][0]['crew_adjusted_man_hours']);

        $pending = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $tenant]);
        $pendingCard = DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $pending->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id,
            'release_id' => $release, 'ordinal' => 2, 'created_at' => now()->subMinutes(10),
        ]);
        DB::table('execution_holds')->insert([
            'batch_id' => $batch->id, 'card_id' => $pendingCard, 'kind' => 'quality', 'step_no' => 1,
            'reason' => 'Assembly inspection', 'raised_by' => $this->actor->id, 'created_at' => now(),
        ]);
        DB::table('execution_ipqc')->insert([
            'card_id' => $pendingCard, 'step_no' => 1, 'cycle' => 1, 'passed' => false,
            'observations' => 'Out of tolerance', 'inspector_id' => $this->actor->id, 'created_at' => '2026-12-07 01:00:00',
        ]);
        $alert = Issue::factory()->create(['work_order_id' => $order->id, 'blocks_line' => false, 'blocks_work_order' => false]);

        $snapshot = $this->wallboard->snapshot($tenant, $window['business_date']);
        $line = $snapshot['lines'][0];
        $this->assertSame('attention', $line['status']);
        $this->assertSame(1, $line['ng_or_held_count']);
        $this->assertSame(1, $line['wip_units_count']);
        $this->assertSame(50.0, $line['first_pass_yield_pct']);
        $this->assertSame(1, $line['bottlenecks'][0]['held_units']);
        $this->assertSame(1, $line['bottlenecks'][0]['waiting_units']);
        $this->assertSame(600, $line['bottlenecks'][0]['longest_elapsed_seconds']);
        $this->assertSame($alert->id, $snapshot['alerts'][0]['id']);
        $this->assertSame($pendingCard, $snapshot['holds'][0]['card_id']);
    }
}
