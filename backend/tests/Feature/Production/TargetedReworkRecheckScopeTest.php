<?php

namespace Tests\Feature\Production;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\QualityDispositionService;
use App\Services\Execution\StationTerminalWork;
use App\Services\Execution\Testing\TestReportPolicy;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class TargetedReworkRecheckScopeTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/quality';

    private array $fixture;

    private array $users;

    private Workstation $station;

    private SerialUnit $unit;

    private UnitProductionService $production;

    private UnitQualityService $quality;

    private ProcessInspectionService $inspection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->users = $this->fixture['users'];
        $this->station = $this->fixture['stations'][0];
        $this->station->update(['execution_capacity' => 6]);
        ProcessInspectionFixture::qualify($this->fixture);
        DB::table('execution_qualifications')->insert(['user_id' => $this->users['tester']->id, 'workstation_id' => $this->station->id,
            'assigned_by' => $this->users['supervisor']->id, 'approved_by' => $this->users['engineer']->id, 'valid_until' => today()->addMonth()]);
        $this->production = app(UnitProductionService::class);
        $this->quality = app(UnitQualityService::class);
        $this->inspection = app(ProcessInspectionService::class);
    }

    private function actor(string $role): self
    {
        $this->withCredentials = false;
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->users[$role], 'web');
    }

    /** Freeze only the route. Passes, inspection records, holds and repairs go through the production services. */
    private function route(array $numbers = [10, 20, 30, 40, 50], array $overrides = [], bool $graph = false): array
    {
        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->inProgress()->create([
            'line_id' => $this->station->line_id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => 1, 'planned_start_at' => null,
        ]);
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
        $steps = [];
        foreach ($numbers as $i => $n) {
            $steps[] = [
                'id' => 'op_'.$n, 'number' => $n, 'name' => '装配'.$n, 'station' => $this->station->id, 'stations' => [$this->station->id],
                'critical' => false, 'timed' => true, 'test' => false, 'sop' => false, 'checks' => [], 'ipqc_every' => 0, 'actions' => [],
                ...($graph ? ['depends_on' => $i ? ['op_'.$numbers[$i - 1]] : []] : []), ...($overrides[$n] ?? []),
            ];
            BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => $n, 'workstation_id' => $this->station->id]);
        }
        $plan = ['version' => 1, 'steps' => $steps, 'bom' => [], 'fqc' => ['外观'], ...($graph ? ['graph' => ['version' => 1]] : [])];
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1,
            'plan' => Execution::json($plan), 'created_at' => now(),
        ]);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $serial = 'RECHECK-'.$order->id;
        $this->unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => $serial,
            'serial_no' => $serial, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        DB::table('execution_cards')->insert(['work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
            'serial_unit_id' => $this->unit->id, 'ordinal' => 1, 'created_at' => now()]);

        return $plan;
    }

    private function sheet(): array
    {
        $sheet = InspectionDefinition::freeze(['title' => '外观检查', 'sign_policy' => 'none',
            'items' => [['id' => 'visual', 'label' => '外观', 'type' => 'boolean', 'required' => true]]]);

        return ['actions' => array_map(fn ($kind) => [
            'id' => $kind, 'kind' => $kind, 'name' => $kind, 'parameters' => $kind === 'inspection_sheet' ? $sheet : [],
        ], ['timed_operation', 'inspection_sheet', 'finish_step'])];
    }

    private function start(int $step, string $role = 'operator'): void
    {
        $this->production->start($this->unit->refresh(), $step, $this->station->id, $this->users[$role], 'scan');
    }

    private function finish(int $step): void
    {
        $this->production->finish($this->unit->refresh(), $step, $this->station->id, [], $this->users['operator']);
    }

    private function inspect(int $step, bool $pass, string $role = 'operator'): void
    {
        $this->inspection->recordItems($this->unit, $step, Execution::stepCycle(Execution::card($this->unit), $step), 'inspection_sheet',
            [['item_id' => 'visual', 'value' => $pass]], $this->station->id, $this->users[$role]);
    }

    private function capture(int $step, string $verdict): void
    {
        $tester = $this->users['tester'];
        $entry = $this->unit->history()->create(['operator_id' => $tester->id, 'workstation_id' => $this->station->id, 'result' => $verdict,
            'processed_at' => now(), 'parameters' => ['event' => 'test', 'run_id' => (string) Str::uuid(), 'ended_at' => now()->toIso8601String()]]);
        $this->quality->capture($this->unit, $entry, $tester, number: $step);
    }

    private function ipqc(int $step, bool $pass): void
    {
        $this->quality->ipqc($this->unit, $step, $pass, false, '巡检记录', $this->users['quality'], $this->station->id);
    }

    private function complete(array $numbers): void
    {
        $plan = Execution::plan(Execution::card($this->unit)->release_id);
        foreach ($numbers as $n) {
            $step = Execution::step($plan, $n);
            $this->start($n);
            if ($step['actions']) {
                $this->inspect($n, true);
            }
            if ($step['test']) {
                $this->capture($n, 'pass');
            }
            if ($step['ipqc_every']) {
                $this->ipqc($n, true);
            }
            $this->finish($n);
        }
    }

    private function repair(): void
    {
        $this->quality->repair($this->unit->refresh(), 'claim', '', $this->users['operator'], $this->station->id, $this->unit->serial_no);
        $this->quality->repair($this->unit->refresh(), 'repair', '调整密封件', $this->users['operator'], $this->station->id);
    }

    private function credentials(string $url, array $body): array
    {
        $challenge = $this->postJson($url.'/signature', $body)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

        return ['quality_challenge' => $challenge, 'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD];
    }

    private function clearance(): array
    {
        $card = Execution::card($this->unit);
        $hold = Execution::openRework($card)?->inspection_hold_id ?? Execution::holds($card)->sole()->id;

        return ['unit_id' => $this->unit->id, 'hold_id' => $hold, 'reason' => '复检通过'];
    }

    private function clear(): void
    {
        $this->actor('quality');
        $url = self::API.'/holds/clear';
        $body = $this->clearance();
        $this->postJson($url, $body + $this->credentials($url, $body))->assertOk();
        $this->assertNull(Execution::openRework(Execution::card($this->unit)));
    }

    private function fqc(): void
    {
        $this->actor('fqc')->getJson(self::API.'/fqc-queue')->assertOk()->assertJsonPath('data.0.unit_id', $this->unit->id);
        $url = self::API.'/fqc';
        $body = ['unit_id' => $this->unit->id, 'checks' => ['外观']];
        $this->postJson($url, $body + $this->credentials($url, $body))->assertOk()->assertJsonPath('data.receipt.verified', true);
        $this->assertNotNull(Execution::card($this->unit)->fqc_at);
    }

    private function invalidated(): array
    {
        return DB::table('execution_passes')->where('card_id', Execution::card($this->unit)->id)
            ->whereNotNull('invalidated_at')->orderBy('step_no')->pluck('step_no')->all();
    }

    private function failedInspection(bool $any = false): array
    {
        $sheet = $this->sheet();
        $plan = $this->route(range(60, 120, 10), [
            70 => $sheet, 80 => ['test' => true], 90 => $sheet, 100 => $sheet, 110 => $sheet,
            120 => $sheet + ['failure_routing' => ['mode' => 'route_back', 'target_step' => 60, 'cascade_recheck_steps' => [80, 120]],
                ...($any ? ['depends_on' => ['op_60', 'op_110'], 'join_mode' => 'any'] : [])],
        ], true);
        $this->complete(range(60, 110, 10));
        $this->start(120);
        $this->inspect(120, false);
        $this->inspection->triggerNgHold($this->unit, 120, 1, $this->station->id, $this->users['operator']);
        $this->actor('quality');

        return [$plan, ['unit_id' => $this->unit->id, 'step' => 60, 'test_step' => 120, 'reason' => '返修后复检']];
    }

    public function test_dag_default_retains_intermediate_passes_and_inspections_without_bypassing_pending_ancestors(): void
    {
        [$plan, $request] = $this->failedInspection();
        $this->postJson(self::API.'/rework', $request)->assertCreated()->assertJsonPath('data.recheck_scope', 'targeted')
            ->assertJsonPath('data.recheck_steps', [60, 80, 120]);
        $this->getJson(self::API.'/holds?active=1')->assertOk()->assertJsonPath('data.0.rework.recheck_steps', [60, 80, 120])
            ->assertJsonPath('data.0.route_steps.1.completed', true)->assertJsonPath('data.0.failure_routing.target_step', 60)
            ->assertJsonCount(6, 'data.0.route_edges')->assertJsonPath('data.0.route_steps.0.completed', false);
        $this->assertSame([60, 80, 120], $this->invalidated());
        $card = Execution::card($this->unit);
        foreach ([70, 90, 100, 110] as $step) {
            $this->assertSame(1, Execution::stepCycle($card, $step));
            $key = ['card_id' => $card->id, 'step_no' => $step, 'cycle' => 1, 'invalidated_at' => null];
            $this->assertDatabaseHas('execution_passes', $key);
            $this->assertDatabaseHas(ProcessInspectionService::RESULTS, $key);
        }
        $job = app(StationTerminalWork::class)->forUnit($this->unit->refresh(), $this->station, $this->users['operator']);
        $this->assertSame([60, 80, 120], $job['rework']['recheck_steps']);
        $this->repair();
        $this->assertSame([60], array_column(Execution::readySteps($card, $plan), 'number'));
        foreach ([80, 120] as $step) {
            $this->assertThrows(fn () => $this->start($step), ValidationException::class);
            $this->assertThrows(fn () => $this->finish($step), ValidationException::class);
        }
        $this->complete([60]);
        $this->assertSame([80], array_column(Execution::readySteps($card, $plan), 'number'));
        $this->complete([80]);
        $this->assertSame([120], array_column(Execution::readySteps($card, $plan), 'number'));
        $this->start(120);
        $this->inspect(120, true);
        $this->clear();
        $this->finish(120);
        $this->fqc();
    }

    public function test_repeated_process_failure_allows_intermediate_testing_with_both_holds_open(): void
    {
        [, $request] = $this->failedInspection();
        $this->postJson(self::API.'/rework', $request)->assertCreated();
        $this->repair();
        $this->complete([60, 80]);
        $this->start(120);
        $this->inspect(120, false);
        $second = $this->inspection->triggerNgHold($this->unit, 120, 2, $this->station->id, $this->users['operator']);
        $card = Execution::card($this->unit);
        $this->assertSame(2, Execution::holds($card)->count());
        $this->postJson(self::API.'/rework', $request)->assertCreated()->assertJsonPath('data.inspection_hold_id', $second);
        $this->repair();
        $this->complete([60, 80]);
        $this->assertSame(2, Execution::holds($card)->count());
        $this->start(120);
        $this->inspect(120, true);
        $this->clear();
        $this->assertFalse(Execution::holds($card)->exists());
        $this->finish(120);
        $this->fqc();
    }

    public function test_superseded_ipqc_rework_clears_old_selection_on_the_reused_hold(): void
    {
        $this->route(overrides: [50 => ['ipqc_every' => 1, 'depends_on' => ['op_10', 'op_40'], 'join_mode' => 'any']], graph: true);
        $this->complete([10, 20, 30, 40]);
        $this->start(50);
        $this->ipqc(50, false);
        $body = ['unit_id' => $this->unit->id, 'step' => 20, 'test_step' => 50, 'reason' => '巡检不合格', 'recheck_scope' => 'targeted'];
        $first = $this->actor('quality')->postJson(self::API.'/rework', $body + ['recheck_steps' => [40]])->assertCreated()->json('data.id');
        $card = Execution::card($this->unit);
        $hold = Execution::holds($card)->sole();
        $this->assertSame([40, 50], json_decode($hold->cascade_recheck_steps, true));
        $this->repair();
        $this->complete([20]);
        $this->start(50);
        $this->ipqc(50, false);
        $this->assertDatabaseHas('execution_reworks', ['id' => $first, 'status' => 'superseded']);
        $this->postJson(self::API.'/rework', [...$body, 'step' => 50, 'recheck_steps' => []])->assertCreated()
            ->assertJsonPath('data.inspection_hold_id', $hold->id)->assertJsonPath('data.recheck_steps', [50]);
        $this->assertNull(Execution::holds($card)->sole()->cascade_recheck_steps);
        $this->repair();
        $this->start(50);
        $this->ipqc(50, true);
        $this->getJson(self::API.'/holds?active=1')->assertOk()->assertJsonPath('data.0.guidance_stage', 'ready_to_clear')
            ->assertJsonPath('data.0.guidance_text', '请由质量人员核对记录并签字解除冻结。');
        $this->clear();
        $this->finish(50);
        $this->assertFalse(Execution::holds($card)->exists());
        $this->complete([40]);
        $this->fqc();
    }

    public function test_linear_ipqc_rework_preserves_inspections_and_ipqc_on_unselected_steps(): void
    {
        $this->route(overrides: [30 => $this->sheet() + ['ipqc_every' => 1], 50 => ['ipqc_every' => 1]]);
        $this->complete([10, 20, 30, 40]);
        $this->start(50);
        $this->ipqc(50, false);
        $request = ['unit_id' => $this->unit->id, 'step' => 20, 'test_step' => 50, 'reason' => '巡检不合格',
            'recheck_scope' => 'targeted', 'recheck_steps' => [40]];
        $this->actor('quality')->postJson(self::API.'/rework', $request)->assertCreated()->assertJsonPath('data.recheck_steps', [20, 40, 50]);
        $card = Execution::card($this->unit);
        $this->assertSame([20, 40, 50], $this->invalidated());
        $this->assertSame(['initial' => 1, 20 => 2, 40 => 2, 50 => 2], Execution::operationCycles($card));
        $this->assertSame(1, Execution::stepCycle($card, 30));
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['step_no' => 30, 'cycle' => 1, 'invalidated_at' => null]);
        $this->assertDatabaseHas('execution_ipqc', ['step_no' => 30, 'cycle' => 1, 'passed' => true]);
        $this->repair();
        $this->complete([20, 40]);
        $this->start(50);
        $this->ipqc(50, true);
        $this->clear();
        $this->finish(50);
        $this->fqc();
    }

    public function test_craft_floor_and_optional_additions_block_release_even_when_any_join_allows_early_inspection(): void
    {
        [, $body] = $this->failedInspection(any: true);
        $url = self::API.'/rework';
        $this->postJson($url, $body + ['recheck_steps' => [90]])->assertUnprocessable();
        $this->postJson($url, $body + ['recheck_steps' => [80], 'recheck_scope' => 'full_downstream'])->assertUnprocessable();
        $this->assertSame([], $this->invalidated());
        $this->postJson($url, $body + ['recheck_steps' => [90, 80]])->assertCreated()->assertJsonPath('data.recheck_steps', [60, 80, 90, 120]);
        $this->assertSame([60, 80, 90, 120], $this->invalidated());
        $this->repair();
        $this->complete([60]);
        $this->users['tester']->givePermissionTo(Execution::OPERATE);
        $this->start(120, 'tester');
        $this->inspect(120, true, 'tester');
        $this->postJson(self::API.'/holds/clear/signature', $this->clearance())->assertUnprocessable();
        $this->complete([80]);
        $this->postJson(self::API.'/holds/clear/signature', $this->clearance())->assertUnprocessable();
        $this->complete([90]);
        $this->clear();
    }

    public function test_any_join_cannot_start_an_early_retest_until_the_target_has_an_active_pass(): void
    {
        $plan = $this->route(overrides: [50 => ['test' => true, 'depends_on' => ['op_10', 'op_40'], 'join_mode' => 'any']], graph: true);
        $this->complete([10, 20, 30, 40]);
        $this->start(50);
        $this->capture(50, 'fail');
        $this->actor('quality')->postJson(self::API.'/rework', [
            'unit_id' => $this->unit->id, 'step' => 20, 'test_step' => 50, 'reason' => '检查装配', 'recheck_steps' => [],
        ])->assertCreated()->assertJsonPath('data.recheck_steps', [20, 50]);
        $this->repair();
        $card = Execution::card($this->unit);
        $this->assertSame([20, 50], array_column(Execution::readySteps($card, $plan), 'number'));
        $this->assertThrows(fn () => $this->start(50), ValidationException::class);
        $job = app(StationTerminalWork::class)->forUnit($this->unit->refresh(), $this->station, $this->users['operator']);
        $this->assertSame(['工序 20 · 装配20', '工序 50 · 装配50'], $job['rework']['recheck_step_labels']);
        $this->complete([20, 50]);
        $this->fqc();
    }

    #[TestWith(['targeted'])]
    #[TestWith(['full_downstream'])]
    public function test_any_join_blocks_untimed_device_and_ipqc_intake_and_clearance_before_target_pass(string $scope): void
    {
        $bench = $this->fixture['stations'][1];
        $plan = $this->route(overrides: [50 => [
            'station' => $bench->id, 'stations' => null, 'timed' => false, 'test' => true, 'ipqc_every' => 1,
            'depends_on' => ['op_10', 'op_40'], 'join_mode' => 'any',
        ]], graph: true);
        $this->complete([10, 20, 30, 40]);
        $this->quality->ipqc($this->unit, 50, false, false, '巡检不合格', $this->users['quality'], $bench->id);
        $this->actor('quality')->postJson(self::API.'/rework', [
            'unit_id' => $this->unit->id, 'step' => 20, 'test_step' => 50, 'reason' => '返工复核', 'recheck_scope' => $scope,
        ])->assertCreated();
        $this->repair();
        $card = Execution::card($this->unit);
        $this->assertNotNull(Execution::readyStep($card, $plan, 50));
        $this->station = $bench;
        $message = '请先完成返工目标工序，再执行后续重检或复测工序。';
        $this->assertThrows(fn () => $this->capture(50, 'pass'), ValidationException::class, $message);
        $this->assertThrows(fn () => $this->capture(50, 'fail'), ValidationException::class, $message);
        $this->assertThrows(fn () => $this->ipqc(50, true), ValidationException::class, $message);
        $this->assertThrows(fn () => $this->ipqc(50, false), ValidationException::class, $message);
        $this->assertDatabaseCount('execution_tests', 0);
        $this->assertDatabaseCount('execution_ipqc', 1);
        $this->postJson(self::API.'/holds/clear/signature', $this->clearance())->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '请先完成本次返工的全部连带复检工序。');
        $this->assertSame('awaiting_retest', Execution::openRework($card)->status);
        if ($scope === 'targeted') {
            $message = app(StationTerminalWork::class)->diagnoseUnitUnavailable($this->unit->refresh(), $bench, $this->users['operator']);
            $this->assertStringContainsString('正在定向返工', $message);
            $this->assertStringContainsString('工序 20 · 装配20 → 工序 50 · 装配50', $message);
        }
    }

    public function test_full_downstream_overrides_the_preset(): void
    {
        [, $body] = $this->failedInspection();
        $this->postJson(self::API.'/rework', $body + ['recheck_scope' => 'full_downstream'])->assertCreated()
            ->assertJsonPath('data.recheck_scope', 'full_downstream')->assertJsonPath('data.recheck_steps', null);
        $this->assertSame(range(60, 120, 10), $this->invalidated());
    }

    private function controlledFailure(bool $direct = false): void
    {
        $this->route(overrides: [50 => [
            'test' => true, 'test_report' => TestReportPolicy::freeze(['mode' => 'device',
                'measurements' => [['id' => '压力', 'unit' => 'MPa', 'min' => 1]]]),
            'quality_disposition' => $direct
                ? ['mode' => 'direct_retest', 'target_step' => 50, 'target_step_id' => 'op_50']
                : ['mode' => 'rework_retest', 'target_step' => 20, 'target_step_id' => 'op_20'],
            'failure_routing' => $direct ? null : ['mode' => 'route_back', 'target_step' => 20, 'cascade_recheck_steps' => [40, 50]],
        ]]);
        $this->complete([10, 20, 30, 40]);
        $this->start(50);
        $task = app(TestReportService::class)->open($this->unit->serial_no, $this->unit->id, 50, $this->station->id, $this->users['tester']);
        $this->actor('tester')->postJson('/api/v1/test-reports', [
            'task_id' => $task->id, 'run_id' => 'RECHECK-FAIL', 'station' => $this->station->code, 'verdict' => 'fail',
            'ended_at' => now()->toIso8601String(),
            'steps' => [['id' => 'pressure', 'measurements' => [['name' => '压力', 'unit' => 'MPa', 'value' => 0.4]]]],
        ])->assertCreated();
    }

    public function test_direct_retest_rejects_full_scope_on_both_signature_requests(): void
    {
        $this->controlledFailure(direct: true);
        $url = self::API.'/rework/authorize-retest';
        $body = ['unit_id' => $this->unit->id, 'step' => 50, 'report_id' => DB::table('execution_test_reports')->sole()->id, 'reason' => '原地复测'];
        $this->actor('quality')->postJson($url.'/signature', $body + ['recheck_scope' => 'full_downstream'])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '直接复测仅可重做本工序。');
        $this->postJson($url.'/signature', $body + ['recheck_steps' => [40]])->assertUnprocessable();
        $signed = $body + $this->credentials($url, $body);
        $this->postJson($url, $signed + ['recheck_scope' => 'full_downstream'])->assertUnprocessable();
        $this->assertDatabaseCount('execution_signatures', 0);
        $this->postJson($url, $signed)->assertOk()->assertJsonPath('data.rework.recheck_steps', [50]);
        $this->assertSame([50], $this->invalidated());
    }

    public function test_signed_retest_binds_the_resolved_selection_and_respects_the_craft_floor(): void
    {
        $this->controlledFailure();
        $card = Execution::card($this->unit);
        $offer = QualityDispositionService::offers($card, Execution::plan($card->release_id), $this->users['quality'])[0];
        $this->assertTrue($offer['can_sign']);
        $this->assertSame([40, 50], $offer['baseline_recheck_steps']);
        $this->assertSame(20, $offer['failure_routing']['target_step']);
        $url = self::API.'/rework/authorize-retest';
        $body = ['unit_id' => $this->unit->id, 'step' => 50, 'report_id' => DB::table('execution_test_reports')->sole()->id,
            'reason' => '重新装配后复测', 'recheck_scope' => 'targeted', 'recheck_steps' => [40]];
        $this->actor('quality')->postJson($url.'/signature', [...$body, 'recheck_steps' => []])->assertUnprocessable();
        $signed = $body + $this->credentials($url, $body);
        $this->postJson($url, [...$signed, 'recheck_steps' => [30, 40]])->assertConflict()->assertJsonPath('code', 'STALE_SIGNATURE');
        $this->postJson($url, [...$signed, 'recheck_scope' => 'full_downstream', 'recheck_steps' => []])->assertConflict()
            ->assertJsonPath('code', 'STALE_SIGNATURE');
        $this->assertDatabaseCount('execution_reworks', 0);
        $this->postJson($url, $signed)->assertOk()->assertJsonPath('data.rework.recheck_scope', 'targeted')
            ->assertJsonPath('data.rework.recheck_steps', [20, 40, 50]);
        $this->assertSame([20, 40, 50], $this->invalidated());
        $this->assertSame(1, Execution::stepCycle(Execution::card($this->unit), 30));
        $this->assertDatabaseCount('execution_signatures', 1);
    }

    #[TestWith([[40], [20, 40]])]
    #[TestWith([[], [20]])]
    #[TestWith([null, [20, 30, 40, 50]])]
    public function test_fqc_rejection_reopens_only_the_chosen_operations_and_returns_to_the_queue(?array $selected, array $redo): void
    {
        $this->route(overrides: [30 => ['test' => true]]);
        $this->complete([10, 20, 30, 40, 50]);
        $url = self::API.'/fqc/reject';
        $body = ['unit_id' => $this->unit->id, 'target_step' => 20, 'reason' => '外观不合格', 'operation' => (string) Str::uuid(),
            ...($selected !== null ? ['recheck_scope' => 'targeted', 'recheck_steps' => $selected] : [])];
        $this->actor('fqc')->postJson($url, [...$body, 'recheck_scope' => 'targeted', 'recheck_steps' => [10]])->assertUnprocessable();
        $this->postJson($url, [...$body, 'recheck_scope' => 'full_downstream', 'recheck_steps' => [40]])->assertUnprocessable();
        $id = $this->postJson($url, $body)->assertCreated()->assertJsonPath('data.test_step', $selected ? 40 : 20)
            ->assertJsonPath('data.recheck_scope', $selected === null ? 'full_downstream' : 'targeted')
            ->assertJsonPath('data.recheck_steps', $selected === null ? null : $redo)->json('data.id');
        $this->postJson($url, $body)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson($url, [...$body, 'recheck_steps' => [30]])->assertConflict();
        $this->assertSame($redo, $this->invalidated());
        $this->assertDatabaseCount('execution_reworks', 1);
        if ($selected !== null) {
            $this->assertSame(1, Execution::stepCycle(Execution::card($this->unit), 30));
            $this->assertDatabaseHas('execution_tests', ['step_no' => 30, 'cycle' => 1, 'verdict' => 'pass']);
        }
        $this->repair();
        $this->complete($redo);
        $this->assertDatabaseHas('execution_reworks', ['id' => $id, 'status' => 'closed']);
        $this->assertFalse(Execution::holds(Execution::card($this->unit))->exists());
        $this->fqc();
    }

    #[TestWith(['full_downstream'])]
    #[TestWith(['targeted'])]
    public function test_fqc_retest_and_terminal_labels_follow_decreasing_graph_order(string $scope): void
    {
        $this->route([40, 30], graph: true);
        $this->complete([40, 30]);
        $this->actor('fqc')->postJson(self::API.'/fqc/reject', [
            'unit_id' => $this->unit->id, 'target_step' => 40, 'retest_step' => 30, 'reason' => '装配偏差', 'recheck_scope' => $scope,
        ])->assertCreated()->assertJsonPath('data.test_step', 30)->assertJsonPath('data.recheck_steps', $scope === 'targeted' ? [40, 30] : null);
        if ($scope === 'targeted') {
            $job = app(StationTerminalWork::class)->forUnit($this->unit->refresh(), $this->station, $this->users['operator']);
            $this->assertSame([40, 30], $job['recheck_steps']);
            $this->assertSame(['工序 40 · 装配40', '工序 30 · 装配30'], $job['recheck_step_labels']);
        }
        $this->repair();
        $this->complete([40, 30]);
        $this->fqc();
    }

    public function test_linear_full_rework_after_targeted_refreshes_every_invalidated_operation_cycle(): void
    {
        $this->route();
        $this->complete([10, 20, 30, 40, 50]);
        $body = ['unit_id' => $this->unit->id, 'target_step' => 20, 'reason' => '成品检查不合格'];
        $this->actor('fqc')->postJson(self::API.'/fqc/reject', $body + ['recheck_scope' => 'targeted', 'recheck_steps' => [40]])->assertCreated();
        $this->repair();
        $this->complete([20, 40]);
        $this->assertSame(1, Execution::stepCycle(Execution::card($this->unit), 30));
        $this->postJson(self::API.'/fqc/reject', $body + ['recheck_scope' => 'full_downstream'])->assertCreated();
        $card = Execution::card($this->unit);
        $this->assertSame(1, Execution::stepCycle($card, 10));
        foreach ([20, 30, 40, 50] as $number) {
            $this->assertSame(3, Execution::operationCycles($card)[$number]);
        }
        $this->actor('quality')->getJson(self::API.'/holds?active=0')->assertOk()->assertJsonPath('data.0.guidance_text', '此冻结已解除。');
        $this->repair();
        $this->complete([20, 30, 40, 50]);
        $this->fqc();
    }

    public function test_fqc_parallel_branches_wait_for_every_pass_even_if_the_derived_endpoint_finishes_first(): void
    {
        $this->route([20, 40, 30, 50], [30 => ['depends_on' => ['op_20'], 'test' => true], 50 => ['depends_on' => ['op_30', 'op_40']]], true);
        $this->complete([20, 40, 30, 50]);
        $body = ['unit_id' => $this->unit->id, 'target_step' => 20, 'reason' => '两支线复查', 'recheck_steps' => [30, 40]];
        $this->actor('fqc')->postJson(self::API.'/fqc/reject', [...$body, 'retest_step' => 30])->assertUnprocessable();
        $this->postJson(self::API.'/fqc/reject', $body)->assertCreated()->assertJsonPath('data.test_step', 30);
        $this->repair();
        $this->complete([20, 30]);
        $card = Execution::card($this->unit);
        $this->assertSame('awaiting_retest', Execution::openRework($card)->status);
        $this->assertTrue(Execution::holds($card)->where('kind', 'fqc')->exists());
        $this->complete([40]);
        $this->assertNull(Execution::openRework($card));
        $this->fqc();
    }

    public function test_failed_ordinary_retest_reopens_the_same_targeted_steps(): void
    {
        $this->route(overrides: [50 => ['test' => true]]);
        $this->complete([10, 20, 30, 40]);
        $this->start(50);
        $this->capture(50, 'fail');
        $this->actor('quality')->postJson(self::API.'/rework', ['unit_id' => $this->unit->id, 'step' => 20, 'test_step' => 50,
            'recheck_scope' => 'targeted', 'recheck_steps' => [40], 'reason' => '复测不合格'])->assertCreated();
        $this->repair();
        $this->complete([20, 40]);
        $this->start(50);
        $this->capture(50, 'fail');
        $card = Execution::card($this->unit);
        $work = Execution::openRework($card);
        $this->assertSame('open', $work->status);
        $this->assertSame([20, 40, 50], Execution::reworkSteps($work));
        $this->assertSame([20, 20, 40, 40, 50, 50], $this->invalidated());
        $this->assertSame(1, Execution::stepCycle($card, 30));
        $this->assertSame(3, Execution::stepCycle($card, 40));
        $this->repair();
        $this->complete([20, 40, 50]);
        $this->fqc();
    }

    public function test_scope_validation_auth_and_tenant_isolation_precede_any_invalidation(): void
    {
        $this->route(overrides: [50 => ['test' => true]]);
        $this->complete([10, 20, 30, 40]);
        $url = self::API.'/rework';
        $body = ['unit_id' => $this->unit->id, 'step' => 20, 'test_step' => 50, 'reason' => '指定复测', 'recheck_scope' => 'targeted'];
        $this->postJson($url, $body)->assertUnauthorized();
        $this->actor('operator')->postJson($url, $body)->assertForbidden();
        $foreign = User::factory()->for(Tenant::factory())->create(['account_type' => 'user']);
        $foreign->givePermissionTo(Execution::QUALITY);
        $this->users['foreign'] = $foreign;
        $this->actor('foreign')->postJson($url, $body)->assertNotFound();
        $this->actor('quality');
        foreach ([[true], ['30']] as $steps) {
            $this->postJson($url, $body + ['recheck_steps' => $steps])->assertUnprocessable()->assertJsonValidationErrors('recheck_steps.0');
        }
        foreach ([[10], [999], [0], [1000000], [30, 30], [null], range(1, 51), ['bad' => 30]] as $steps) {
            $this->postJson($url, $body + ['recheck_steps' => $steps])->assertUnprocessable();
        }
        $this->postJson($url, [...$body, 'recheck_scope' => 'invalid'])->assertUnprocessable();
        $this->assertDatabaseCount('execution_reworks', 0);
        $this->assertSame([], $this->invalidated());
        $this->postJson($url, $body + ['recheck_steps' => []])->assertCreated()->assertJsonPath('data.recheck_steps', [20, 50]);
        $this->postJson($url, $body)->assertUnprocessable();
        $this->assertDatabaseCount('execution_reworks', 1);
        if (DB::getDriverName() === 'pgsql') {
            $this->assertThrows(fn () => DB::transaction(fn () => DB::table('execution_reworks')->update(['recheck_scope' => 'invalid'])),
                \Illuminate\Database\QueryException::class, 'execution_reworks_recheck_scope_check');
        }
    }
}
