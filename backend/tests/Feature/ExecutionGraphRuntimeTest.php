<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\StationActionSequence;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class ExecutionGraphRuntimeTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'graph-runtime-synthetic-password';

    private array $fixture;

    private array $tokens = [];

    private Workstation $left;

    private Workstation $right;

    private Workstation $join;

    private Workstation $pack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(self::PASSWORD);
        [$this->left, $this->right] = $this->fixture['stations'];
        [$this->join, $this->pack] = Workstation::factory()->count(2)->create(['line_id' => $this->left->line_id, 'is_active' => true])->all();
        $users = $this->fixture['users'];
        $users['tester']->givePermissionTo(Execution::OPERATE);
        $this->permit($users['operator'], $this->left);
        $this->permit($users['operator'], $this->join);
        $this->permit($users['operator'], $this->pack);
        $this->permit($users['tester'], $this->right);
        $this->permit($users['tester'], $this->join);
        $this->permit($users['fqc'], $this->join);
    }

    public function test_siblings_are_independent_and_only_both_completed_can_unlock_the_join_and_sign_release(): void
    {
        $this->travelTo(now()->startOfSecond());
        $other = $this->fixture['users']['tester'];
        $supervisor = $this->fixture['users']['supervisor'];
        $craftId = DB::table('execution_crafts')->insertGetId([
            'tenant_key' => $other->tenant_id ?? 0, 'name' => '右侧装配', 'created_by' => $supervisor->id, 'created_at' => now(),
        ]);
        DB::table('execution_user_crafts')->insert([
            'tenant_key' => $other->tenant_id ?? 0, 'user_id' => $other->id, 'craft_id' => $craftId, 'assigned_by' => $supervisor->id,
        ]);
        $unit = $this->unit('GRAPH-AND', [
            $this->step('left', 80, $this->left),
            $this->step('right', 40, $this->right, extra: ['craft_id' => $craftId]),
            $this->step('join', 10, $this->join, ['left', 'right'], ['stations' => null]),
            $this->step('pack', 7, $this->pack, ['join'], ['traveler' => ['pack_to_stock' => true]]),
        ]);
        $production = app(UnitProductionService::class);
        $operator = $this->fixture['users']['operator'];
        $plan = Execution::plan(Execution::card($unit)->release_id);
        $this->assertSame([80, 40], $this->ready($unit));
        $this->assertSame([], app(StationAssignments::class)->eligibleSteps($unit, Execution::card($unit), $plan, $operator, $this->right->id));
        $this->rejected(fn () => $production->startTerminal($unit, 40, $this->left->id, $operator), '锁定的工序');
        $production->startTerminal($unit, 80, $this->left->id, $operator);
        $production->startTerminal($unit, 40, $this->right->id, $other);
        $production->startTerminal($unit, 80, $this->left->id, $operator);
        $this->assertDatabaseCount('execution_station_claims', 2);
        $this->assertDatabaseCount('execution_time_runs', 2);
        $this->assertDatabaseCount('execution_time_segments', 4);

        $this->finish($unit, 40, $this->right, $other);
        $this->assertSame([80], $this->ready($unit));
        $this->rejected(fn () => $production->startTerminal($unit, 10, $this->join->id, $operator), '前序未完成');
        // A prior FQC challenge cannot create a signature for an unfinished route.
        $this->sign($unit, false);
        $this->assertDatabaseCount('execution_signatures', 0);
        $this->assertNull(Execution::card($unit)->fqc_at);
        $this->rejected(fn () => app(FinishedGoodsService::class)->assertPackable($unit), '质量签放行');

        $this->finish($unit, 80, $this->left, $operator);
        $this->assertSame([10], $this->ready($unit));
        $production->startTerminal($unit, 10, $this->join->id, $operator);
        $this->finish($unit, 10, $this->join, $operator);
        $this->assertSame([7], $this->ready($unit));
        $this->sign($unit, true);
        $this->assertDatabaseCount('execution_signatures', 1);
        $this->assertSame(7, app(FinishedGoodsService::class)->assertPackable($unit)['number']);
        $this->assertDatabaseHas('execution_cards', ['serial_unit_id' => $unit->id, 'completed_at' => null]);
    }

    public function test_selected_projection_ignores_skipped_operations_and_rework_keeps_the_other_branch_attempt(): void
    {
        $this->travelTo(now()->startOfSecond());
        $production = app(UnitProductionService::class);
        $quality = app(UnitQualityService::class);
        $operator = $this->fixture['users']['operator'];
        $other = $this->fixture['users']['tester'];
        $unit = $this->unit('GRAPH-REPAIR', [
            $this->step('left', 80, $this->left),
            $this->step('right', 40, $this->right, extra: ['test' => true]),
            $this->step('join', 10, $this->join, ['left', 'right'], ['test' => true]),
        ]);
        $production->startTerminal($unit, 80, $this->left->id, $operator);
        $production->startTerminal($unit, 40, $this->right->id, $other);
        $this->report($unit, $other, $this->right, 'GRAPH-RIGHT-1', 40);
        $this->finish($unit, 40, $this->right, $other);
        $this->finish($unit, 80, $this->left, $operator);
        $this->rejected(fn () => $quality->openRework($unit, 80, 40, 'wrong branch', $this->fixture['users']['quality']), '复测工序无效');

        $quality->openRework($unit, 80, 10, '合成返工', $this->fixture['users']['quality']);
        $card = Execution::card($unit);
        $this->assertSame(2, (int) $card->cycle);
        $this->assertSame(2, Execution::stepCycle($card, 80));
        $this->assertSame(1, Execution::stepCycle($card, 40));
        $this->assertSame(2, Execution::stepCycle($card, 10));
        $this->assertSame([80], $this->ready($unit));
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'step_no' => 40, 'cycle' => 1, 'invalidated_at' => null]);
        $this->assertDatabaseHas('execution_tests', ['card_id' => $card->id, 'step_no' => 40, 'cycle' => 1, 'verdict' => 'pass']);
        $quality->repair($unit, 'claim', '', $operator, $this->left->id, $unit->serial_no);
        $quality->repair($unit, 'repair', '核对装配', $operator, $this->left->id);
        $production->startTerminal($unit, 80, $this->left->id, $operator);
        $this->finish($unit, 80, $this->left, $operator);
        $this->assertSame([10], $this->ready($unit));
        $production->startTerminal($unit, 10, $this->join->id, $other);
        $this->report($unit, $other, $this->join, 'GRAPH-JOIN-2', 10);
        $this->finish($unit, 10, $this->join, $other);
        $this->assertDatabaseHas('execution_reworks', ['card_id' => $card->id, 'status' => 'closed']);
        $this->assertNotNull(Execution::card($unit)->completed_at);
        $this->assertDatabaseHas('execution_tests', ['card_id' => $card->id, 'step_no' => 10, 'cycle' => 2, 'verdict' => 'pass']);

        // The next frozen order selected only the left condition.
        $selected = $this->unit('GRAPH-SELECTED', [
            $this->step('left', 80, $this->left),
            $this->step('join', 10, $this->join, ['left']),
        ]);
        $this->assertSame([80], $this->ready($selected));
        $this->rejected(fn () => $production->startTerminal($selected, 40, $this->right->id, $other), '前序未完成');
        $production->startTerminal($selected, 80, $this->left->id, $operator);
        $this->finish($selected, 80, $this->left, $operator);
        $production->startTerminal($selected, 10, $this->join->id, $operator);
        $this->finish($selected, 10, $this->join, $operator);
        $this->assertNotNull(Execution::card($selected)->completed_at);
        $this->assertSame([], $this->ready($selected));
    }

    #[TestWith(['general', false])]
    #[TestWith(['general', true])]
    #[TestWith(['special', false])]
    public function test_scan_displays_ordinary_instructions_but_preserves_required_acknowledgement(string $class, bool $requireAck): void
    {
        $unit = $this->unit('GRAPH-LABOR', [$this->step('timed', 9, $this->left, extra: ['timed' => true, 'class' => $class, 'actions' => [
            ['id' => 'read', 'kind' => 'instruction', 'name' => '检查接头', 'parameters' => ['require_ack' => $requireAck]],
            ['id' => 'time', 'kind' => 'timed_operation', 'name' => '操作计时', 'parameters' => []],
            ['id' => 'finish', 'kind' => 'finish_step', 'name' => '完工', 'parameters' => []],
        ]])]);
        $actor = $this->fixture['users']['operator'];
        $production = app(UnitProductionService::class);
        $production->startTerminal($unit, 9, $this->left->id, $actor);
        $card = Execution::card($unit);
        $step = Execution::readyStep($card, Execution::plan($card->release_id), 9);
        $this->assertSame('active', app(ProductionTimeService::class)->status($card, 9, $actor)['state']);
        $record = app(StationActionSequence::class)->record($card, $step);
        if ($class === 'special' || $requireAck) {
            $this->assertNull($record['timed_action_at']);
            $this->assertArrayNotHasKey('read', $record['action_records'] ?? []);
            $this->rejected(fn () => $production->finish($unit, 9, $this->left->id, [], $actor), '检查接头');
            $production->recordStationActions($unit, 9, $this->left->id, ['read'], [], $actor);
        } else {
            $this->assertTrue($record['action_records']['read']['auto_displayed']);
            $this->assertSame($actor->id, $record['action_records']['read']['performed_by']);
        }
        $this->assertNotNull(app(StationActionSequence::class)->record($card, $step)['timed_action_at']);
        $this->finish($unit, 9, $this->left, $actor);
        $this->assertDatabaseCount('execution_time_runs', 1);
        $this->assertDatabaseCount('execution_time_segments', 2);
    }

    private function ready(SerialUnit $unit): array
    {
        $card = Execution::card($unit);

        return array_column(Execution::readySteps($card, Execution::plan($card->release_id)), 'number');
    }

    private function report(SerialUnit $unit, User $actor, Workstation $station, string $run, int $number): void
    {
        $entry = $unit->history()->create(['operator_id' => $actor->id, 'workstation_id' => $station->id, 'result' => 'pass',
            'processed_at' => now(), 'parameters' => ['event' => 'test', 'run_id' => $run, 'ended_at' => now()->toIso8601String()]]);
        app(UnitQualityService::class)->capture($unit, $entry, $actor, number: $number);
    }

    private function finish(SerialUnit $unit, int $number, Workstation $station, User $actor): void
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'web')->post('/operator/execution/finish', [
            'serial' => $unit->serial_no, 'number' => $number, 'station_id' => $station->id, 'checks' => [],
        ])->assertRedirect('/operator/execution?serial='.$unit->serial_no.'&area=production')->assertSessionHasNoErrors();
    }

    private function sign(SerialUnit $unit, bool $ok): void
    {
        $actor = $this->fixture['users']['fqc'];
        $data = ['serial' => $unit->serial_no, 'station_id' => $this->join->id, 'checks' => ['外观']];
        $challenge = $this->postAs($actor, '/api/v1/execution/fqc/signature', $data)->assertOk()->json('challenge');
        $result = $this->postAs($actor, '/api/v1/execution/fqc', [...$data, 'quality_method' => 'password',
            'quality_credential' => self::PASSWORD, 'quality_challenge' => $challenge]);
        if ($ok) {
            $result->assertOk();
        } else {
            $result->assertUnprocessable()->assertJsonValidationErrors('execution');
        }
    }

    private function postAs(User $actor, string $path, array $data)
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $token = $this->tokens[$actor->id] ??= $actor->createToken('graph-runtime')->plainTextToken;

        return $this->postJson($path, $data, ['Authorization' => 'Bearer '.$token]);
    }

    private function permit(User $actor, Workstation $station): void
    {
        DB::table('execution_qualifications')->insert(['user_id' => $actor->id, 'workstation_id' => $station->id,
            'assigned_by' => $this->fixture['users']['supervisor']->id, 'approved_by' => $this->fixture['users']['engineer']->id,
            'valid_until' => today()->addDay()]);
    }

    private function step(string $id, int $number, Workstation $station, array $depends = [], array $extra = []): array
    {
        return ['id' => $id, 'number' => $number, 'name' => $id, 'depends_on' => $depends, 'station' => $station->id,
            'stations' => [$station->id], 'critical' => true, 'timed' => false, 'test' => false, 'sop' => false, 'ipqc_every' => 0, 'checks' => [], ...$extra];
    }

    private function unit(string $sn, array $steps): SerialUnit
    {
        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->inProgress()->create(['line_id' => $this->left->line_id,
            'product_type_id' => $revision->product_type_id, 'product_revision_id' => $revision->id, 'planned_qty' => 1]);
        $plan = ['graph' => ['version' => 1], 'version' => 1, 'steps' => $steps, 'bom' => [], 'fqc' => ['外观']];
        $release = DB::table('execution_releases')->insertGetId(['work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => 1, 'created_at' => now(), 'plan' => Execution::json($plan)]);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
        foreach ($steps as $step) {
            BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => $step['number'], 'workstation_id' => $step['station']]);
        }
        $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => $sn,
            'serial_no' => $sn, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        DB::table('execution_cards')->insert(['work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => 1, 'created_at' => now()]);

        return $unit;
    }

    private function rejected(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Expected an execution validation error.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString($message, implode(' ', $error->errors()['execution']));
        }
    }
}
