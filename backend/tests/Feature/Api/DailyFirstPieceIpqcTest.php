<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\IpqcRequirement;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationTerminalWork;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitWorklist;
use App\Support\TimezoneRegistry;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class DailyFirstPieceIpqcTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/quality';

    private array $fixture;

    private int $station;

    private string $timezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->timezone = date_default_timezone_get();
        TimezoneRegistry::save('Asia/Shanghai');
        TimezoneRegistry::apply();
        Carbon::setTestNow(Carbon::parse('2026-12-20 23:59:59', 'Asia/Shanghai'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->station = $this->fixture['stations'][0]->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TimezoneRegistry::flush();
        date_default_timezone_set($this->timezone);
        config(['app.timezone' => $this->timezone]);
        parent::tearDown();
    }

    private function units(int $every = 0, bool $daily = true, string $prefix = 'FIRST'): array
    {
        $revision = $this->fixture['revisions']['A'];
        $step = ['id' => 'assembly', 'number' => 2, 'name' => '装配', 'station' => $this->station,
            'critical' => false, 'timed' => false, 'test' => false, 'sop' => false, 'checks' => [], 'actions' => [],
            'ipqc_every' => $every, 'ipqc_daily_first' => $daily];
        $order = WorkOrder::factory()->inProgress()->create([
            'order_no' => 'WO-'.$prefix, 'line_id' => $this->fixture['line']->id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => 4, 'planned_start_at' => null,
            'process_snapshot' => ['steps' => [['step_number' => 2, 'name' => '装配', 'workstation_id' => $this->station]]],
        ]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now()->subDays(5),
            'plan' => Execution::json(['version' => 1, 'steps' => [$step], 'bom' => [], 'fqc' => ['外观']]),
        ]);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 4]);
        BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 2, 'workstation_id' => $this->station]);
        $units = [];
        foreach (range(1, 4) as $ordinal) {
            $serial = $prefix.'-'.$ordinal;
            $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => 'PSN-'.$serial,
                'serial_no' => 'SN-'.$serial, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
            DB::table('execution_cards')->insert([
                'work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
                'serial_unit_id' => $unit->id, 'ordinal' => $ordinal, 'created_at' => now()->subDays(5),
            ]);
            $units[] = $unit;
        }

        return $units;
    }

    private function finish(SerialUnit $unit): void
    {
        app(UnitProductionService::class)->finish($unit, 2, $this->station, [], $this->fixture['users']['operator']);
    }

    private function blocked(SerialUnit $unit, string $reason = IpqcRequirement::DAILY): void
    {
        try {
            $this->finish($unit);
            $this->fail('未完成必检不可过站');
        } catch (ValidationException $error) {
            $this->assertStringContainsString($reason, $error->getMessage());
        }
        $this->assertDatabaseMissing('execution_passes', ['card_id' => Execution::card($unit)->id, 'step_no' => 2]);
    }

    private function inspect(SerialUnit $unit, bool $passed = true): void
    {
        app(UnitQualityService::class)->ipqc($unit, 2, $passed, false, '检查装配外观', $this->fixture['users']['quality'], $this->station);
    }

    private function sign(SerialUnit $unit)
    {
        $data = ['unit_id' => $unit->id, 'checks' => ['外观']];
        $this->flushSession();
        $this->actingAs($this->fixture['users']['fqc']);
        $challenge = $this->postJson(self::API.'/fqc/signature', $data)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->getId());

        return $this->postJson(self::API.'/fqc', $data + ['quality_challenge' => $challenge, 'quality_method' => 'password',
            'quality_credential' => ProcessInspectionFixture::PASSWORD]);
    }

    public function test_preissued_cards_follow_local_midnight_and_fqc_uses_each_finished_pass(): void
    {
        [$first, $second, $third] = $this->units();
        $this->blocked($first);
        $this->blocked($second);
        $this->actingAs($this->fixture['users']['quality']);
        $this->getJson(self::API.'/ipqc-queue?q=SN-FIRST-1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ipqc_reason', '每日首件必检')->assertJsonPath('data.0.queue_state', 'ready_for_ipqc');
        $this->getJson(self::API.'/ipqc-units/'.$first->id)->assertOk()
            ->assertJsonPath('data.active_step.has_sheets', false)->assertJsonPath('data.active_step.can_spot_check', true);
        $this->postJson(self::API.'/ipqc', ['unit_id' => $first->id, 'step' => 2, 'passed' => true, 'notes' => '合格'])->assertCreated();
        $this->finish($first);
        $this->getJson(self::API.'/ipqc-queue?q=SN-FIRST-2')->assertOk()->assertJsonCount(0, 'data');
        $this->finish($second);
        $this->assertDatabaseCount('execution_ipqc', 1);
        Carbon::setTestNow(Carbon::parse('2026-12-21 00:00:00', 'Asia/Shanghai'));
        $this->blocked($third);
        $this->getJson(self::API.'/ipqc-queue?q=SN-FIRST-3')->assertOk()->assertJsonPath('data.0.ipqc_reason', '每日首件必检');
        $this->sign($second)->assertOk()->assertJsonPath('data.receipt.verified', true);
        $this->inspect($third);
        $this->finish($third);
        $this->assertDatabaseCount('execution_passes', 3);
    }

    public function test_terminal_and_worklist_show_the_same_gate_and_drop_it_when_another_card_passes(): void
    {
        [$first, $second] = $this->units();
        $station = $this->fixture['stations'][0];
        $operator = $this->fixture['users']['operator'];
        $quality = $this->fixture['users']['quality'];
        app(UnitProductionService::class)->startTerminal($second, 2, $this->station, $operator);
        $terminal = app(StationTerminalWork::class);
        $tasks = fn () => array_column(app(UnitWorklist::class)->forOrder($second->workOrder, $quality)['tasks'], 'action');
        $this->assertContains('登记每日首件必检 IPQC', $tasks());
        foreach (['wait' => $operator, 'ipqc' => $quality] as $kind => $actor) {
            $next = $terminal->forUnit($second, $station, $actor)['next'];
            $this->assertSame($kind, $next['kind']);
            $this->assertStringContainsString(IpqcRequirement::DAILY, $next['name']);
        }
        $this->inspect($first);
        $this->assertNotContains('登记每日首件必检 IPQC', $tasks());
        $this->assertSame('finish', $terminal->forUnit($second, $station, $operator)['next']['kind']);
    }

    public function test_fqc_cannot_use_an_inspection_after_the_missed_pass(): void
    {
        [$first, $second] = $this->units();
        $this->inspect($first);
        $this->finish($second);
        DB::table('execution_passes')->where('card_id', Execution::card($second)->id)->update(['finished_at' => now()->subDay()]);
        $this->sign($second)->assertUnprocessable()->assertJsonPath('errors.execution.0', '工序完工当日没有通过每日首件必检。');
    }

    public function test_daily_and_every_n_are_independent_and_ng_does_not_clear_the_order(): void
    {
        [$first, $second, $third, $fourth] = $this->units(2);
        $this->inspect($first, false);
        $this->blocked($second);
        $this->inspect($second);
        $this->finish($second);
        $this->blocked($third, IpqcRequirement::REGULAR);
        $this->actingAs($this->fixture['users']['quality'])->getJson(self::API.'/ipqc-queue')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.unit_id', $third->id)
            ->assertJsonPath('data.0.ipqc_reason', IpqcRequirement::REGULAR);
        $this->inspect($third);
        $this->finish($third);
        Carbon::setTestNow(now()->addSecond());
        $this->blocked($fourth);
    }

    public function test_concession_and_per_order_step_and_line_isolation(): void
    {
        [$first, $second] = $this->units();
        [$other] = $this->units(prefix: 'OTHER');
        $this->inspect($first, false);
        DB::table('execution_holds')->where('card_id', Execution::card($first)->id)->update([
            'disposition_type' => 'concession', 'cleared_at' => now(), 'cleared_by' => $this->fixture['users']['supervisor']->id,
            'concession_approved_by' => $this->fixture['users']['supervisor']->id, 'concession_ref' => 'TEST-01',
        ]);
        $this->finish($second);
        $this->blocked($other);
        $this->assertSame(IpqcRequirement::DAILY, IpqcRequirement::check(Execution::card($second), ['number' => 3, 'ipqc_daily_first' => true], 1));
        $queue = self::API.'/ipqc-queue';
        $this->actingAs($this->fixture['users']['operator'])->getJson($queue)->assertForbidden();
        $actor = $this->fixture['users']['quality'];
        $actor->lines()->detach();
        $this->flushSession();
        $this->actingAs($actor)->getJson($queue)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API.'/ipqc-units/'.$other->id)->assertNotFound();
        $foreign = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])->givePermissionTo(Execution::QUALITY);
        $this->flushSession();
        $this->actingAs($foreign)->getJson($queue)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::API.'/ipqc', ['unit_id' => $other->id, 'step' => 2, 'passed' => true, 'notes' => '合格'])->assertNotFound();
    }

    public function test_disabled_daily_preserves_fingerprint_and_pre_label_daily_is_invalid_in_linear_and_graph_routes(): void
    {
        $engineer = $this->fixture['users']['engineer'];
        $revision = $this->fixture['revisions']['A'];
        $route = '/api/mes/v1/engineering/routes/'.$revision->id;
        $this->actingAs($engineer);
        $token = $this->postJson($route.'/draft')->assertCreated()->json('data.token');
        $step = function (string $kind, int $number, array $params = []) use ($engineer) {
            $id = app(StandardActions::class)->add($engineer, ['code' => $kind, 'kind' => $kind, 'name' => $kind, 'parameters' => $params]);

            return ['id' => $kind, 'number' => $number, 'name' => $kind, 'responsible' => '岗位', 'station_id' => $this->station,
                'actions' => [['id' => 'act_'.$number, 'action_version_id' => $id]]];
        };
        $design = ['title' => '测试路线', 'line_id' => $this->fixture['line']->id, 'source' => 'trial',
            'bom' => [['id' => $this->fixture['material']->id, 'qty' => 1, 'supply_mode' => 'factory_bind', 'step_id' => 'material_bind']],
            'steps' => [$step('order_preparation', 1, ['text' => '工单准备']), $step('unit_label_confirm', 2), $step('material_bind', 3)]];
        $compiler = app(RouteCompiler::class);
        $before = RouteCompiler::qualityFingerprint($compiler->compile($revision, $design, $engineer));
        $design['steps'][2]['ipqc_daily_first'] = false;
        $this->assertSame($before, RouteCompiler::qualityFingerprint($compiler->compile($revision, $design, $engineer)));
        $design['steps'][2]['ipqc_daily_first'] = true;
        $this->assertNotSame($before, RouteCompiler::qualityFingerprint($compiler->compile($revision, $design, $engineer)));
        $design['steps'][0]['ipqc_daily_first'] = true;
        foreach ([false, true] as $graph) {
            if ($graph) {
                $design['graph'] = ['version' => 1, 'edges' => [
                    ['from' => 'order_preparation', 'to' => 'unit_label_confirm'],
                    ['from' => 'unit_label_confirm', 'to' => 'material_bind'],
                ]];
            }
            $token = $this->putJson($route.'/draft', compact('token', 'design'))->assertOk()
                ->assertJsonPath('data.inspection.valid', false)->json('data.save.token');
            $response = $this->postJson($route.'/publish', compact('token'))->assertUnprocessable();
            $this->assertStringContainsString('首次贴码回扫后', $response->json('message'));
        }
    }
}
