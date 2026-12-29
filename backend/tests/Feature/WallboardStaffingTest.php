<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\ExecutionShiftStaffing;
use App\Models\Issue;
use App\Models\Line;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\Shift;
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
use Spatie\Permission\Models\Role;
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
        $this->assertGreaterThan($first->version, $second->version);
        $this->assertSame('manual', $second->source);
        $this->assertSame($this->actor->id, $second->updated_by);
        $line = $this->wallboard->snapshot($this->actor->tenant_id, '2026-12-06')['lines'][0];
        $this->assertSame(60, $line['planned_output']);
        $this->assertSame(7, $line['planned_headcount']);
        $this->assertSame(5, $line['actual_headcount']);
        foreach ([['crew_multiplier' => 0.0009], ['crew_multiplier' => 100.001], ['crew_multiplier' => 3.0001], ['planned_headcount' => -1]] as $invalid) {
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
        $this->assertGreaterThan($second->version, $replacement->version);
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
        $this->assertSame('3.000', $first->crew_multiplier);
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

    public function test_row_aliases_resolve_each_calendar_occurrence_and_preserve_thousandths(): void
    {
        $tenant = $this->actor->tenant_id;
        $day = Shift::create(['line_id' => $this->line->id, 'name' => 'Day shift', 'code' => 'DAY',
            'start_time' => '06:00:00', 'end_time' => '18:00:00', 'days_of_week' => [1, 7], 'is_active' => true]);
        $night = Shift::create(['line_id' => $this->line->id, 'name' => 'Night shift', 'code' => 'NIGHT',
            'start_time' => '18:00:00', 'end_time' => '06:00:00', 'days_of_week' => [7], 'is_active' => true]);
        $payload = [
            ' Template ' => 'execution_shift_staffing', 'VERSION' => 1, 'Business Date' => '2026-12-06', 'Shift Code' => 'DAY',
            "\u{884C}" => [
                [' LINE CODE ' => $this->line->code, 'Crew Multiplier' => 0.001, 'Headcount' => 10],
                ["\u{4EA7}\u{7EBF}\u{7F16}\u{7801}" => $this->line->code, "\u{73ED}\u{6B21}\u{7F16}\u{7801}" => 'NIGHT',
                    "\u{73ED}\u{7EC4}\u{7CFB}\u{6570}" => 100.000, "\u{73ED}\u{7EC4}\u{4EBA}\u{6570}" => 8],
                ['line_code' => $this->line->code, "\u{751F}\u{4EA7}\u{65E5}\u{671F}" => '2026-12-07', 'crew_multiplier' => 1.234],
            ],
        ];
        $import = $this->wallboard->commitJsonImport($tenant, $payload, $this->actor);
        $this->assertSame(3, $import['imported_count']);
        $this->assertSame([$day->id, $night->id, $day->id], collect($import['staffing'])->pluck('shift_id')->all());
        $this->assertSame(['0.001', '100.000', '1.234'], collect($import['staffing'])->pluck('crew_multiplier')->all());
        $this->assertDatabaseHas('execution_shift_staffing', ['line_id' => $this->line->id, 'business_date' => '2026-12-07', 'shift_id' => $day->id]);
        $rowOnly = $this->wallboard->previewJsonImport($tenant, ['template' => 'execution_shift_staffing', 'version' => 1, 'rows' => [
            ['line_code' => $this->line->code, 'business_date' => '2026-12-07', 'shift_code' => 'DAY', 'crew_multiplier' => 2.005],
        ]]);
        $this->assertSame(1, $rowOnly['valid_count']);
        $this->assertSame($day->id, $rowOnly['rows'][0]['data']['shift_id']);

        $payload["\u{884C}"][] = ['line_code' => $this->line->code, 'shift_code' => 'NIGHT', 'business_date' => '2026-12-07'];
        $payload["\u{884C}"][] = ['line_code' => $this->line->code, 'shift_name' => $day->name, 'business_date' => '2026-12-06'];
        $payload["\u{884C}"][] = ['line_code' => $this->line->code, 'Line Code' => $this->line->code, 'crew_multiplier' => 3.1234];
        try {
            $this->wallboard->commitJsonImport($tenant, $payload, $this->actor);
            $this->fail('Invalid or repeated occurrences must prevent the import.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rows.0.line_code', $exception->errors());
            $this->assertArrayHasKey('rows.3.shift_code', $exception->errors());
            $this->assertArrayHasKey('rows.4.line_code', $exception->errors());
            $this->assertArrayHasKey('rows.5.line_code', $exception->errors());
            $this->assertArrayHasKey('rows.5.crew_multiplier', $exception->errors());
        }
        $this->assertDatabaseCount('execution_shift_staffing', 3);
    }

    public function test_line_codes_use_exact_string_matching_and_ambiguous_names_are_rejected(): void
    {
        $tenant = $this->actor->tenant_id;
        $padded = Line::factory()->create(['tenant_id' => $tenant, 'code' => '001', 'name' => 'Shared line name']);
        $unpadded = Line::factory()->create(['tenant_id' => $tenant, 'code' => '1', 'name' => 'Shared line name']);

        $preview = $this->wallboard->previewJsonImport($tenant, ['business_date' => '2026-12-06', 'lines' => [
            ['line_code' => '1'], ['line_code' => '001'], ['line_code' => '01'], ['line' => 'Shared line name'],
        ]]);
        $this->assertSame($unpadded->id, $preview['rows'][0]['line']['id']);
        $this->assertSame($padded->id, $preview['rows'][1]['line']['id']);
        $this->assertNull($preview['rows'][2]['line']);
        $this->assertNull($preview['rows'][3]['line']);
        $this->assertSame('该编码对应多个产线。', $preview['rows'][3]['errors']['line_code'][0]);
        $this->assertSame(2, $preview['valid_count']);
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
        $validHold = DB::table('execution_holds')->insertGetId([
            'batch_id' => $batch->id, 'card_id' => $pendingCard, 'kind' => 'quality', 'step_no' => 1,
            'reason' => 'Assembly inspection', 'raised_by' => $this->actor->id, 'created_at' => '2026-12-07 01:30:00',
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

        $wrongBatch = Batch::factory()->create(['work_order_id' => $order->id]);
        $foreign = SerialUnit::factory()->create([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => Tenant::factory()->create()->id,
        ]);
        $foreignCard = DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $foreign->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id, 'release_id' => $release, 'ordinal' => 3,
        ]);
        DB::table('execution_holds')->insert(array_map(fn (array $keys) => [
            ...$keys, 'kind' => 'quality', 'step_no' => 1, 'reason' => 'Invalid hold', 'raised_by' => $this->actor->id, 'created_at' => '2026-12-07 01:45:00',
        ], [
            ['batch_id' => $wrongBatch->id, 'card_id' => $pendingCard],
            ['batch_id' => $batch->id, 'card_id' => $foreignCard],
        ]));

        $unit->update(['status' => SerialUnit::STATUS_SCRAPPED]);
        $legacyScrap = SerialUnit::factory()->create([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $tenant, 'status' => SerialUnit::STATUS_SCRAPPED,
        ]);
        DB::table('execution_cards')->insert([
            'serial_unit_id' => $legacyScrap->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id,
            'release_id' => $release, 'ordinal' => 4, 'completed_at' => $completed,
        ]);
        $snapshot = $this->wallboard->snapshot($tenant, $window['business_date']);
        $legacyReport = app(ProductionShiftReport::class)->forDate($this->line, $this->actor, Carbon::parse($window['business_date']));
        $this->assertSame([$validHold], array_column($snapshot['holds'], 'id'));
        $this->assertSame([$validHold], $legacyReport['holds']->pluck('id')->all());
        $this->assertSame(0, $snapshot['lines'][0]['good_output_today']);
        $this->assertSame(0, $snapshot['summary']['good_output_today']);
        $this->assertSame(2, $legacyReport['shifts'][0]['completed_units']);
    }

    public function test_fifteen_second_segments_are_multiplied_and_aggregated_before_rounding(): void
    {
        $tenant = $this->actor->tenant_id;
        $day = '2026-12-06';
        $shift = ExecutionShiftStaffing::DEFAULT_SHIFT;
        $lines = [$this->line, Line::factory()->create(['tenant_id' => $tenant])];
        foreach ($lines as $line) {
            $this->actor->lines()->attach($line);
            $order = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $tenant]);
            $batch = Batch::factory()->create(['work_order_id' => $order->id]);
            $station = Workstation::factory()->create(['line_id' => $line->id]);
            $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $tenant]);
            $release = DB::table('execution_releases')->insertGetId([
                'work_order_id' => $order->id, 'product_revision_id' => ProductRevision::factory()->create()->id,
                'version' => 1, 'plan' => Execution::json(['steps' => []]), 'created_at' => now(),
            ]);
            DB::table('work_orders')->where('id', $order->id)->update(['execution_release_id' => $release]);
            $card = DB::table('execution_cards')->insertGetId([
                'serial_unit_id' => $unit->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id, 'release_id' => $release, 'ordinal' => 1,
            ]);
            $pass = DB::table('execution_passes')->insertGetId(['card_id' => $card, 'step_no' => 1, 'cycle' => 1]);
            $bounds = ['shift_started_at' => $day.' 06:00:00', 'shift_ends_at' => $day.' 18:00:00'];
            $run = DB::table('execution_time_runs')->insertGetId([
                ...$bounds, 'pass_id' => $pass, 'workstation_id' => $station->id, 'coordinator_id' => $this->actor->id, 'state' => 'completed',
            ]);
            DB::table('execution_time_segments')->insert([
                ...$bounds, 'run_id' => $run, 'user_id' => $this->actor->id, 'business_date' => $day, 'shift_name' => $shift,
                'started_at' => $day.' 07:00:00', 'ended_at' => $day.' 07:00:15', 'source' => 'manual',
            ]);
            $this->wallboard->upsertStaffing($tenant, ['line_id' => $line->id, 'business_date' => $day, 'crew_multiplier' => 3], $this->actor);
            $report = app(ProductionShiftReport::class)->forDate($line, $this->actor, Carbon::parse($day))['shifts'][0];
            $this->assertSame(15, $report['recorded_man_seconds']);
            $this->assertSame(45.0, $report['crew_adjusted_man_seconds']);
            $this->assertSame(0.01, $report['crew_adjusted_man_hours']);
        }

        $snapshot = $this->wallboard->snapshot($tenant, $day);
        $this->assertSame([0.0, 0.0], array_column($snapshot['lines'], 'recorded_man_hours'));
        $this->assertSame([0.01, 0.01], array_column($snapshot['lines'], 'crew_adjusted_man_hours'));
        $this->assertSame(0.01, $snapshot['summary']['recorded_man_hours']);
        $this->assertSame(0.03, $snapshot['summary']['crew_adjusted_man_hours']);
    }

    public function test_wallboard_includes_completed_today_orders_in_planned_output_and_exposes_available_shifts(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00'));
        $tenant = $this->actor->tenant_id;
        $this->actor->lines()->attach($this->line);
        Shift::create([
            'line_id' => $this->line->id, 'name' => 'Day shift', 'code' => 'DAY',
            'start_time' => '06:00:00', 'end_time' => '18:00:00', 'days_of_week' => range(1, 7), 'is_active' => true,
        ]);

        $order = WorkOrder::factory()->create([
            'line_id' => $this->line->id, 'tenant_id' => $tenant, 'status' => WorkOrder::STATUS_DONE, 'planned_qty' => 2,
        ]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id, 'target_qty' => 2]);
        $revision = ProductRevision::factory()->create();
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1,
            'plan' => Execution::json(['steps' => [['number' => 1, 'name' => 'Assembly']]]), 'created_at' => now(),
        ]);
        DB::table('work_orders')->where('id', $order->id)->update(['execution_release_id' => $release]);

        foreach ([1, 2] as $ordinal) {
            $unit = SerialUnit::factory()->create([
                'work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $tenant, 'status' => SerialUnit::STATUS_COMPLETED,
            ]);
            $card = DB::table('execution_cards')->insertGetId([
                'serial_unit_id' => $unit->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id,
                'release_id' => $release, 'ordinal' => $ordinal, 'completed_at' => '2026-12-07 09:30:00',
            ]);
            DB::table('execution_passes')->insert([
                'card_id' => $card, 'step_no' => 1, 'cycle' => 1, 'finished_at' => '2026-12-07 09:30:00',
                'completion_shift' => Execution::json([
                    'name' => 'Day shift', 'start' => '2026-12-07 06:00:00', 'end' => '2026-12-07 18:00:00', 'business_date' => '2026-12-07',
                ]),
            ]);
        }

        $snapshot = $this->wallboard->snapshot($tenant, '2026-12-07', 'Day shift');
        $line = $snapshot['lines'][0];
        $this->assertSame(2, $line['good_output_today']);
        $this->assertEquals(2, $line['planned_output']);

        $this->actor->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($this->actor)->getJson('/api/mes/v1/wallboard')
            ->assertOk()
            ->assertJsonFragment(['available_shifts' => [ExecutionShiftStaffing::DEFAULT_SHIFT, '夜班', 'Day shift']]);
    }

    public function test_history_keeps_unresolved_alerts_without_a_bound_order_id_list_or_schema_probe(): void
    {
        $this->actingAs($this->actor);
        $orders = WorkOrder::factory()->count(40)->create(['tenant_id' => $this->actor->tenant_id,
            'line_id' => $this->line->id, 'status' => WorkOrder::STATUS_DONE]);
        Issue::factory()->create(['work_order_id' => $orders->first()->id, 'reported_by_id' => $this->actor->id]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $snapshot = $this->wallboard->snapshot($this->actor->tenant_id);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $snapshot['lines'][0]['active_work_orders']);
        $this->assertSame(1, $snapshot['summary']['active_alerts_count']);
        foreach ($queries as $query) {
            $this->assertLessThan(40, count($query['bindings']), $query['query']);
            $this->assertStringNotContainsString('information_schema', strtolower($query['query']));
        }
    }
}
