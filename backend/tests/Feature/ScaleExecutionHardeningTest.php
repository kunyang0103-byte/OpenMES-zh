<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Line;
use App\Models\LotSequence;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Models\Workstation;
use App\Services\Execution\EngineeringChangeService;
use App\Services\Execution\Execution;
use App\Services\Execution\UnitWorklist;
use App\Services\Lot\LotPatternFormatter;
use App\Services\Production\OeeCalculationService;
use App\Services\Production\OperatorWorkstationSelection;
use App\Services\Schedule\SchedulePlannerService;
use App\Services\WorkOrder\ChangeRequestService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ScaleExecutionHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const QUALITY = '/api/mes/v1/quality';

    private function admin(): User
    {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        return User::factory()->admin()->create(['account_type' => 'user'])
            ->givePermissionTo([Execution::QUALITY, Execution::FINAL, 'view work orders']);
    }

    private function cards(int $quantity, bool $finished = false, array $route = [], int $every = 0): WorkOrder
    {
        $order = WorkOrder::factory()->inProgress()->create(['planned_qty' => $quantity, 'planned_start_at' => null]);
        $station = Workstation::factory()->create(['line_id' => $order->line_id, 'is_active' => true]);
        $revision = ProductRevision::factory()->create(['product_type_id' => $order->product_type_id]);
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => $quantity]);
        $step = [
            'id' => 'assembly', 'number' => 1, 'name' => '装配', 'station' => $station->id, 'critical' => false,
            'timed' => false, 'test' => false, 'sop' => false, 'actions' => [], 'checks' => [], 'ipqc_every' => $every,
        ];
        $plan = ['steps' => [$step], 'version' => 1, 'revision' => 'A', 'fqc' => [], 'bom' => [], ...$route];
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => 1, 'plan' => Execution::json($plan), 'created_at' => now(),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'product_revision_id' => $revision->id])->saveQuietly();

        // Build the large fixture in the database, with no per-serial factory traffic.
        $numbers = DB::getDriverName() === 'pgsql'
            ? 'SELECT generate_series(1, CAST(? AS INTEGER)) AS n'
            : 'WITH RECURSIVE nums(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM nums WHERE n < ?) SELECT n FROM nums';
        DB::table('serial_units')->insertUsing(['work_order_id', 'batch_id', 'serial_no', 'produced_at'],
            DB::query()->fromRaw("($numbers) AS seq", [$quantity])
                ->selectRaw('?, ?, CAST(? AS TEXT) || CAST(seq.n AS TEXT), ?', [$order->id, $batch->id, 'SCALE-'.$order->id.'-', $finished ? now() : null]));
        DB::table('execution_cards')->insertUsing(['work_order_id', 'release_id', 'batch_id', 'serial_unit_id', 'ordinal', 'created_at', 'completed_at'],
            DB::table('serial_units')->where('work_order_id', $order->id)
                ->selectRaw('work_order_id, ?, batch_id, id, ROW_NUMBER() OVER (ORDER BY id), ?, ?', [$release, now(), $finished ? now() : null]));
        if ($finished) {
            DB::table('execution_passes')->insertUsing(['card_id', 'step_no', 'cycle', 'finished_at'],
                DB::table('execution_cards')->where('work_order_id', $order->id)->selectRaw('id, 1, 1, completed_at'));
        }

        return $order;
    }

    public function test_fqc_skips_fifty_thousand_non_fqc_cards_and_keeps_done_orders_awaiting_signature(): void
    {
        $this->actingAs($this->admin());
        $history = $this->cards(45000, true);
        $history->forceFill(['status' => WorkOrder::STATUS_DONE])->saveQuietly();
        SerialUnit::where('work_order_id', $history->id)->update(['status' => SerialUnit::STATUS_COMPLETED]);
        $this->cards(5000, true, ['end_mode' => 'semi_finished']);
        $this->cards(2, true, ['route_type' => 'semi_finished']);
        $main = $this->cards(3, true);
        $main->forceFill(['status' => WorkOrder::STATUS_DONE])->saveQuietly();
        SerialUnit::where('work_order_id', $main->id)->firstOrFail()
            ->forceFill(['packed_at' => now(), 'status' => SerialUnit::STATUS_COMPLETED])->saveQuietly();
        $semi = $this->cards(1, true, ['end_mode' => 'semi_finished', 'fqc' => ['外观']]);
        $this->getJson(self::QUALITY.'/summary')->assertOk()->assertJsonPath('data.pending_fqc', 4);

        $scans = $passReads = $longest = 0;
        DB::listen(function (QueryExecuted $query) use (&$scans, &$passReads, &$longest) {
            $longest = max($longest, strlen($query->sql));
            $scans += (int) str_contains($query->sql, 'from "execution_cards" as "c"');
            $passReads += (int) str_contains($query->sql, 'from "execution_passes" where');
        });
        $start = hrtime(true);
        $response = $this->getJson(self::QUALITY.'/fqc-queue?status=all&page=2&per_page=3');
        $queueMs = (hrtime(true) - $start) / 1e6;
        $response->assertOk()->assertJsonPath('meta.total', 4)->assertJsonPath('meta.counts.ready', 4)
            ->assertJsonPath('meta.counts.shortage_blocked', 0)->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.work_order_id', $semi->id);
        $this->assertSame(1, $scans);
        $this->assertSame(1, $passReads);
        $this->assertLessThan(12000, $longest);
        $start = hrtime(true);
        $response = $this->getJson(self::QUALITY.'/summary');
        $summaryMs = (hrtime(true) - $start) / 1e6;
        $response->assertOk()->assertJsonPath('data.pending_fqc', 4)->assertJsonPath('data.pending_ipqc', 0);
        $this->assertSame(2, $passReads);
        fwrite(STDERR, sprintf("50k %s FQC %.1f ms, summary %.1f ms, longest SQL %d bytes\n", DB::getDriverName(), $queueMs, $summaryMs, $longest));
        $this->getJson(self::QUALITY.'/fqc-queue?q='.$main->order_no)->assertOk()->assertJsonPath('meta.counts.all', 3);
    }

    public function test_ipqc_preserves_global_ranking_across_chunks_and_excludes_completed_or_unrelated_releases(): void
    {
        $this->actingAs($this->admin());
        $order = $this->cards(503, every: 1);
        // The old queue would bind every card here, over PostgreSQL's limit.
        $this->cards(65536);
        $this->cards(3, true, every: 1);
        $this->cards(2, every: 1)->forceFill(['status' => WorkOrder::STATUS_DONE])->saveQuietly();
        $ids = DB::table('execution_cards')->where('work_order_id', $order->id)->orderBy('ordinal')->pluck('id');
        DB::table('execution_cards')->where('id', $ids->first())->update(['updated_at' => now()->addHour()]);
        $largest = $passReads = 0;
        DB::listen(function (QueryExecuted $query) use (&$largest, &$passReads) {
            $largest = max($largest, count($query->bindings));
            $passReads += (int) str_contains($query->sql, 'from "execution_passes" where');
        });

        $this->getJson(self::QUALITY.'/ipqc-queue?per_page=2')->assertOk()->assertJsonPath('counts.actionable', 503)
            ->assertJsonPath('data.0.card_id', $ids->first())->assertJsonPath('data.1.card_id', $ids->last());
        $this->assertSame(3, $passReads);
        $this->getJson(self::QUALITY.'/ipqc-queue?per_page=100&page=6')->assertOk()->assertJsonPath('meta.total', 503)
            ->assertJsonCount(3, 'data')->assertJsonPath('data.2.card_id', $ids[1]);
        $this->getJson(self::QUALITY.'/summary')->assertOk()->assertJsonPath('data.pending_ipqc', 503);
        $this->assertLessThanOrEqual(500, $largest);
    }

    public function test_analytics_scans_the_candidate_union_once_across_multiple_evidence_blocks(): void
    {
        $this->actingAs($this->admin());
        $order = $this->cards(1001, true);
        $unit = SerialUnit::where('work_order_id', $order->id)->latest('id')->firstOrFail();
        $unit->history()->create(['result' => 'fail', 'processed_at' => now()]);
        $unions = 0;
        DB::listen(function (QueryExecuted $query) use (&$unions) {
            $unions += (int) (str_contains(strtolower($query->sql), 'union all') && str_contains($query->sql, 'serial_units'));
        });
        $date = today()->toDateString();
        $this->getJson(self::QUALITY."/analytics/overview?from=$date&to=$date")->assertOk()
            ->assertJsonPath('data.fpy.total_units', 1001)->assertJsonPath('data.fpy.first_pass_units', 1000)
            ->assertJsonPath('data.fpy.defective_units', 1)->assertJsonCount(1, 'data.fpy.daily_trend');
        $this->assertSame(1, $unions);
    }

    public function test_traveler_pages_are_optional_and_preserve_off_page_focus_and_order_isolation(): void
    {
        $admin = $this->admin();
        $order = $this->cards(503, route: ['graph' => ['version' => 1, 'edges' => []]]);
        $other = $this->cards(1);
        $url = '/api/mes/v1/orders/'.$order->id.'/traveler';
        $ids = SerialUnit::where('work_order_id', $order->id)->orderBy('id')->pluck('id');
        $foreign = SerialUnit::where('work_order_id', $other->id)->value('id');
        $this->actingAs($admin)->getJson($url.'?page=1&unit_id='.$foreign)->assertNotFound();
        $this->getJson($url.'?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson($url.'?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
        $this->getJson($url.'?page=6&per_page=100&unit_id='.$ids->first())->assertOk()
            ->assertJsonPath('meta.total', 503)->assertJsonPath('meta.last_page', 6)
            ->assertJsonCount(3, 'data.units')->assertJsonPath('data.units.0.id', $ids[500])
            ->assertJsonPath('data.unit.id', $ids->first());
        $maxIds = 0;
        DB::listen(function (QueryExecuted $query) use (&$maxIds) {
            preg_match_all('/\bin\s*\((?:\?,\s*)*\?\)/i', $query->sql, $matches);
            foreach ($matches[0] as $list) {
                $maxIds = max($maxIds, substr_count($list, '?'));
            }
        });
        $this->getJson($url)->assertOk()->assertJsonMissingPath('meta')
            ->assertJsonCount(503, 'data.units')->assertJsonPath('data.units.502.id', $ids->last());
        $worklist = app(UnitWorklist::class)->forOrder($order, $admin, qualityOnly: true);
        $this->assertSame(503, $worklist['launched']);
        $this->assertSame($ids->last(), $worklist['units'][502]['id']);
        $station = Workstation::findOrFail(Execution::plan($order->execution_release_id)['steps'][0]['station']);
        $matches = app(OperatorWorkstationSelection::class)->workOrdersAt(WorkOrder::whereKey($order->id)->get(), $station);
        $this->assertSame([$order->id], $matches->modelKeys());
        $request = WorkOrderChangeRequest::factory()->submitted()->create(['work_order_id' => $order->id]);
        $target = Execution::plan($order->execution_release_id);
        $target['version'] = 2;
        $target['steps'][0]['name'] = '变更后的装配';
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $order->product_revision_id,
            'version' => 2, 'plan' => Execution::json($target), 'created_at' => now(),
        ]);
        DB::table('execution_engineering_changes')->insert([
            'change_request_id' => $request->id, 'previous_release_id' => $order->execution_release_id,
            'target_release_id' => $release, 'target_snapshot' => '{}', 'prior_order_status' => $order->status,
            'quality_required' => false, 'impact' => '[]',
        ]);
        $impact = app(EngineeringChangeService::class)->workbench($order);
        $this->assertSame($ids->all(), array_column($impact['units'], 'unit'));
        $this->assertSame(500, $maxIds);
    }

    public function test_queues_and_focused_evidence_enforce_permissions_and_tenant_scope(): void
    {
        $admin = $this->admin();
        $finished = $this->cards(1, true);
        $this->cards(1, every: 1);
        $unit = SerialUnit::where('work_order_id', $finished->id)->value('id');
        $this->actingAs(User::factory()->create())->getJson(self::QUALITY.'/ipqc-queue')->assertForbidden();
        $this->getJson(self::QUALITY.'/fqc-queue')->assertForbidden();
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $admin->forceFill(['tenant_id' => Tenant::factory()->create()->id])->saveQuietly();
        $this->actingAs($admin)->getJson(self::QUALITY.'/ipqc-queue')->assertOk()->assertJsonPath('counts.all', 0);
        $this->getJson(self::QUALITY.'/fqc-queue')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::QUALITY.'/fqc-queue?unit_id='.$unit)->assertNotFound();
        $this->getJson('/api/mes/v1/orders/'.$finished->id.'/traveler?page=1')->assertNotFound();
    }

    #[TestWith([0, '100.00', '1.00'])]
    #[TestWith([13, '0.00', '0.00'])]
    public function test_ten_day_cycle_and_excess_scrap_fit_oee_storage(int $scrap, string $quality, string $good): void
    {
        $order = WorkOrder::factory()->create(['process_snapshot' => null]);
        $date = Carbon::parse('2026-12-28 10:00:00');
        Batch::factory()->done()->create([
            'work_order_id' => $order->id, 'started_at' => $date->copy()->subDays(10), 'completed_at' => $date,
            'target_qty' => 14, 'produced_qty' => 1, 'scrap_qty' => $scrap,
        ]);
        $record = app(OeeCalculationService::class)->calculateForDate($order->line, $date)->fresh();
        $this->assertSame('9999.9999', $record->ideal_cycle_minutes);
        $this->assertSame('100.00', $record->availability_pct);
        $this->assertSame('100.00', $record->performance_pct);
        $this->assertSame($good, $record->good_produced);
        $this->assertSame($quality, $record->quality_pct);
        $this->assertSame($quality, $record->oee_pct);
        $this->assertSame($scrap, (int) $record->scrap_qty);
    }

    public function test_historical_batch_report_and_pdf_load_a_soft_deleted_order(): void
    {
        $admin = $this->admin();
        $order = WorkOrder::factory()->create();
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        DB::table('work_orders')->where('id', $order->id)->update(['deleted_at' => now()]);
        $this->assertSoftDeleted($order);
        $this->actingAs($admin)->get(route('admin.batch-report', $batch))->assertOk()
            ->assertInertia(fn ($page) => $page->where('workOrder.order_no', $order->order_no));
        $pdf = $this->get(route('admin.batch-report.pdf', $batch))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringEndsWith('%%EOF', rtrim($pdf->getContent()));
    }

    #[TestWith(['2027-01-01', '2026-26-6-W53', '2027'])]
    #[TestWith(['2029-12-31', '2030-30-0-W01', '2029'])]
    public function test_week_codes_use_the_iso_year_and_plain_year_keeps_calendar_semantics(string $day, string $iso, string $calendar): void
    {
        $formatter = new LotPatternFormatter;
        $date = Carbon::parse($day);
        $this->assertSame($iso.'-01', $formatter->format('[isoyear]-[isoyear2]-[isoyear1]-W[week]-[seq]', 1, 2, null, $date));
        $this->assertSame($iso.'-01', $formatter->format('[year]-[year2]-[year1]-W[week]-[seq]', 1, 2, null, $date));
        $this->assertSame($calendar.'-01', $formatter->format('[year]-[seq]', 1, 2, null, $date));
        $this->assertSame('ISO 周所属年份（四位）', collect($formatter->describe($date, 4, 'zh-CN'))->firstWhere('token', 'isoyear')['label']);
    }

    public function test_yearly_week_counter_resets_once_at_the_iso_boundary_and_preserves_the_configured_start(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31'));
        $sequence = LotSequence::factory()->create([
            'purpose' => LotSequence::PURPOSE_WORK_ORDER, 'pattern' => '[isoyear]-W[week]-[seq]',
            'reset_period' => 'yearly', 'next_number' => 17,
        ]);
        $this->assertSame('2026', $sequence->last_reset_key);
        $this->assertSame('2026-W53-0017', $sequence->generateNext());
        $this->travelTo(Carbon::parse('2027-01-01'));
        $this->assertSame('2026-W53-0018', $sequence->fresh()->previewNext());
        $this->assertSame('2026-W53-0018', $sequence->generateNext());
        $this->travelTo(Carbon::parse('2027-01-04'));
        $this->assertSame('2027-W01-0001', $sequence->generateNext());
        $this->travelTo(Carbon::parse('2029-12-31'));
        $this->assertSame('2030-W01-0001', $sequence->generateNext());
        $this->travelTo(Carbon::parse('2030-01-01'));
        $this->assertSame('2030-W01-0002', $sequence->generateNext());
    }

    public function test_both_editors_initialize_missing_keys_and_reject_unsafe_resets(): void
    {
        $admin = $this->admin();
        $this->travelTo(Carbon::parse('2027-01-01'));
        $web = '/admin/lot-sequences';
        $data = ['name' => '日序列', 'pattern' => 'D-[date]-[seq]', 'reset_period' => 'daily'];
        $this->actingAs($admin)->post($web, $data)->assertSessionHasNoErrors();
        $sequence = LotSequence::where('name', $data['name'])->sole();
        $this->assertSame('2027-01-01', $sequence->last_reset_key);
        DB::table('lot_sequences')->where('id', $sequence->id)->update(['last_reset_key' => null, 'next_number' => 42]);
        $this->put($web.'/'.$sequence->id, $data)->assertSessionHasNoErrors();
        $this->assertSame('2027-01-01', $sequence->fresh()->last_reset_key);
        $this->assertSame('D-20270101-0042', $sequence->generateNext());
        $this->post($web, ['name' => '无日期规则', 'pattern' => 'BAD-[seq]', 'reset_period' => 'yearly'])
            ->assertSessionHasErrors('reset_period');
        $sequence->delete();
        $api = '/api/v1/lot-sequences';
        $id = $this->actingAs($admin, 'sanctum')->postJson($api, ['name' => '年序列', 'prefix' => 'Y', 'reset_period' => 'yearly'])
            ->assertCreated()->assertJsonPath('data.last_reset_key', '2027')->json('data.id');
        $this->patchJson($api.'/'.$id, ['reset_period' => 'monthly'])->assertUnprocessable()->assertJsonValidationErrors('reset_period');
        $this->patchJson($api.'/'.$id, ['pattern' => '[date:Ym]-[seq]', 'reset_period' => 'monthly'])
            ->assertOk()->assertJsonPath('data.last_reset_key', '2027-01');
        $this->patchJson($api.'/'.$id, ['reset_period' => 'none'])->assertOk()->assertJsonPath('data.last_reset_key', null);
    }

    public function test_legacy_undated_work_order_rule_fails_before_retrying_occupied_numbers(): void
    {
        $admin = $this->admin();
        $rule = LotSequence::factory()->create(['purpose' => 'work_order', 'pattern' => 'WO-[seq]', 'next_number' => 101]);
        DB::table('lot_sequences')->where('id', $rule->id)->update(['reset_period' => 'yearly', 'last_reset_key' => '2020']);
        $this->actingAs($admin)->getJson('/api/mes/v1/planning/order-no-preview')
            ->assertUnprocessable()->assertJsonValidationErrors('order_no');
        $this->assertSame(101, $rule->fresh()->next_number);
        $this->expectException(ValidationException::class);
        $rule->fresh()->update(['pattern' => 'ABC-[seq]']);
    }

    public function test_board_matches_year_and_week_pairs_including_the_last_partial_week(): void
    {
        $line = Line::factory()->create();
        $make = fn ($year, $week) => WorkOrder::factory()->create([
            'line_id' => $line->id, 'production_year' => $year, 'week_number' => $week, 'due_date' => null,
            'planned_start_at' => null, 'planned_end_at' => null,
        ]);
        $first = $make(2026, 53);
        $last = $make(2027, 1);
        $make(2026, 1);
        $make(2027, 53);
        $make(null, 1);
        $orders = app(SchedulePlannerService::class)->boardOrders([$line->id], Carbon::parse('2027-01-01'), Carbon::parse('2027-01-04'));
        $this->assertEqualsCanonicalizing([$first->id, $last->id], $orders->modelKeys());
    }

    public function test_change_request_uses_one_numeric_maximum_for_the_current_year(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01'));
        $order = WorkOrder::factory()->create();
        foreach (['CR/2026/54321', 'CR/2027/9999', 'CR/2027/10002', 'CR/2027/LEGACY'] as $code) {
            WorkOrderChangeRequest::factory()->create(['work_order_id' => $order->id, 'code' => $code]);
        }
        $aggregated = false;
        DB::listen(function (QueryExecuted $query) use (&$aggregated) {
            $aggregated = $aggregated || (str_contains($query->sql, 'work_order_change_requests') && str_contains(strtolower($query->sql), 'max('));
        });
        $request = app(ChangeRequestService::class)->create($order,
            ['title' => '修订', 'reason' => '调整描述', 'proposed' => ['description' => '修订内容']], User::factory()->create());
        $this->assertSame('CR/2027/10003', $request->code);
        $this->assertTrue($aggregated);
    }
}
