<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\RouteRequirements;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationCrafts;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitWorklist;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class ExecutionStationAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private WorkstationType $capability;

    private Workstation $left;

    private Workstation $right;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install('synthetic-test-password');
        $this->capability = WorkstationType::factory()->create(['is_active' => true]);
        $this->left = $this->fixture['stations'][0];
        $this->left->update(['workstation_type_id' => $this->capability->id]);
        $this->right = $this->fixture['stations'][1];
        $this->right->executionCapabilities()->attach($this->capability->id);
    }

    public function test_capabilities_resolve_on_the_order_line_and_report_missing_mapping(): void
    {
        $assignments = app(StationAssignments::class);
        $other = Line::factory()->create(['is_active' => true]);
        $onOtherLine = Workstation::factory()->create(['line_id' => $other->id, 'is_active' => true]);
        $additionalCapability = WorkstationType::factory()->create(['is_active' => true]);
        $onOtherLine->executionCapabilities()->attach([$additionalCapability->id, $this->capability->id]);
        $order = new WorkOrder(['line_id' => $this->left->line_id]);
        $rule = ['number' => 1, 'name' => '装配', 'capability_id' => $this->capability->id];
        $this->assertSame([$this->left->id, $this->right->id], $assignments->freeze($order, $rule)['stations']);
        $order->line_id = $other->id;
        $this->assertSame([$onOtherLine->id], $assignments->freeze($order, $rule)['stations']);
        $this->assertSame([$onOtherLine->id], $assignments->freeze($order, [...$rule, 'capability_id' => $additionalCapability->id])['stations']);
        $onOtherLine->update(['is_active' => false]);
        $this->rejected(fn () => $assignments->freeze($order, $rule), '未映射');
        $this->assertSame(['station' => $this->left->id], $assignments->freeze(new WorkOrder(['line_id' => $this->left->line_id]),
            ['number' => 1, 'name' => '旧工序', 'station' => $this->left->id]));
    }

    public function test_shared_work_has_one_claim_and_capacity_is_shared_across_orders(): void
    {
        $actor = $this->fixture['users']['operator'];
        $otherActor = $this->fixture['users']['tester'];
        $otherActor->givePermissionTo(Execution::OPERATE);
        $this->permit($actor, $this->left);
        $this->permit($otherActor, $this->left);
        $this->permit($otherActor, $this->right);
        $first = $this->unit('first');
        $second = $this->unit('second');
        $production = app(UnitProductionService::class);
        $worklist = app(UnitWorklist::class);

        $this->assertSame([$this->left->id], $worklist->forOrder($first->workOrder, $actor)['tasks'][0]['stations']);
        $this->assertSame([$this->left->id, $this->right->id], $worklist->forOrder($first->workOrder, $otherActor)['tasks'][0]['stations']);
        $data = ['number' => 1, 'station_id' => $this->left->id, 'serial' => $first->psn, 'time_mode' => 'scan'];
        $this->actingAs($actor, 'web')->postJson('/operator/execution/start', [...$data, 'unit_id' => $second->id])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->actingAs($actor, 'web')->post('/operator/execution/start', [...$data, 'unit_id' => $first->id])->assertRedirect()->assertSessionHasNoErrors();
        $production->start($first, 1, $this->left->id, $otherActor, 'scan');
        $this->assertDatabaseCount('execution_station_claims', 1);
        $this->assertDatabaseCount('execution_passes', 1);
        $this->rejected(fn () => $production->start($first, 1, $this->right->id, $otherActor, 'scan'), '已由其他工位');
        $this->rejected(fn () => $production->start($second, 1, $this->left->id, $actor, 'scan'), '并行容量');
        $this->rejected(fn () => $production->finish($first, 1, $this->right->id, [], $otherActor), '实际认领');
        $this->rejected(fn () => $production->returnStation($first, 1, $this->left->id, $otherActor, '换工位'), '原认领人');
        $this->rejected(fn () => $production->returnStation($first, 1, $this->left->id, $actor, ' '), '填写原因');
        $this->left->update(['is_active' => false]);
        $production->returnStation($first, 1, $this->left->id, $actor, '设备校准');
        $this->assertSame('设备校准', $first->history()->where('parameters->event', 'station_returned')->sole()->parameters['reason']);
        $this->left->update(['is_active' => true]);
        $this->assertSame([$this->left->id, $this->right->id], $worklist->forOrder($first->workOrder, $otherActor)['tasks'][0]['stations']);
        $production->start($first, 1, $this->right->id, $otherActor, 'scan');
        $production->start($second, 1, $this->left->id, $actor, 'scan');
        $production->finish($first, 1, $this->right->id, [], $otherActor);
        $this->assertSame(1, app(StationAssignments::class)->occupied($this->left->id));
        $this->assertSame(0, app(StationAssignments::class)->occupied($this->right->id));
        $this->assertDatabaseHas('execution_station_claims', ['card_id' => Execution::card($first)->id, 'workstation_id' => $this->right->id]);
    }

    public function test_craft_grant_is_managed_through_workbench_and_required_by_station_posts(): void
    {
        $supervisor = $this->fixture['users']['supervisor'];
        $operator = $this->fixture['users']['operator'];
        $tester = $this->fixture['users']['tester'];
        $this->permit($operator, $this->left);
        $this->permit($tester, $this->left);
        $qualification = DB::table('execution_qualifications')->where('user_id', $operator->id)->value('id');
        $catalog = '/operator/execution/create-craft';
        $grants = '/operator/execution/qualification-crafts';
        $as = function (User $user): self {
            $this->app['session']->flush();
            $this->app['auth']->forgetGuards();

            return $this->actingAs($user, 'web');
        };
        $as($operator)->postJson($catalog, ['name' => '管路装配'])->assertForbidden();
        $as($supervisor)->post($catalog, ['name' => '管路装配'])->assertRedirect('/operator/execution?area=setup')->assertSessionHasNoErrors();
        $this->postJson($catalog, ['name' => '管路装配'])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $craft = DB::table('execution_crafts')->value('id');
        $foreignCraft = DB::table('execution_crafts')->insertGetId(['tenant_key' => 123456, 'name' => '外组织工种',
            'created_by' => $supervisor->id, 'created_at' => now()]);
        $this->postJson($grants, ['qualification_id' => $qualification, 'craft_ids' => [$foreignCraft]])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');

        $unit = $this->unit('craft-grant', ['craft_id' => $craft, 'craft_name' => '管路装配']);
        $data = ['number' => 1, 'station_id' => $this->left->id, 'serial' => $unit->psn, 'time_mode' => 'scan', 'unit_id' => $unit->id];
        $as($operator)->postJson('/operator/execution/start', $data)
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_station_claims', 0);

        $this->postJson($grants, ['qualification_id' => $qualification, 'craft_ids' => [$craft]])->assertForbidden();
        $as($supervisor)->post($grants, ['qualification_id' => $qualification, 'craft_ids' => [$craft]])
            ->assertSessionHasNoErrors();
        $this->get('/operator/execution?area=setup')->assertInertia(fn (Assert $page) => $page
            ->has('crafts', 1)->where('qualifications.1.crafts.0.name', '管路装配')->etc());

        DB::table('execution_qualifications')->where('id', $qualification)->update(['approved_by' => null]);
        $as($operator)->postJson('/operator/execution/start', $data)
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        DB::table('execution_qualifications')->where('id', $qualification)->update(['approved_by' => $this->fixture['users']['engineer']->id]);
        $this->post('/operator/execution/start', $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_station_claims', ['card_id' => Execution::card($unit)->id, 'claimed_by' => $operator->id]);
        $card = Execution::card($unit);
        $step = Execution::plan($card->release_id)['steps'][0];
        $this->assertFalse(StationCrafts::permitted($tester, $step, $this->left->id));
        $this->assertSame($this->left->id, app(StationAssignments::class)->at($unit, $card, $step, $tester,
            critical: true, requireCraft: false));
        $as($supervisor)->post($grants, ['qualification_id' => $qualification, 'craft_ids' => []])
            ->assertSessionHasNoErrors();
        $as($operator)->postJson('/operator/execution/finish', [...$data, 'checks' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_qualification_crafts', 0);
        $this->assertFalse(StationCrafts::permitted($operator, $step, $this->left->id));
    }

    public function test_same_station_craft_worklist_matches_parallel_claim_and_join_guards(): void
    {
        $workerA = $this->fixture['users']['operator'];
        $workerB = $this->fixture['users']['tester'];
        $workerB->givePermissionTo(Execution::OPERATE);
        $this->right->update(['execution_capacity' => 2]);
        $station = $this->right->id;
        $unit = $this->unit('GRAPH-CRAFT-SN');
        $unit->forceFill(['serial_no' => $unit->psn])->save();
        $order = $unit->workOrder;

        $crafts = [];
        $grantor = $this->fixture['users']['engineer']->id;
        foreach (['Fixture craft A' => $workerA, 'Fixture craft B' => $workerB] as $name => $worker) {
            $this->permit($worker, $this->right);
            $craft = DB::table('execution_crafts')->insertGetId([
                'tenant_key' => 0, 'name' => $name, 'created_by' => $grantor, 'created_at' => now(),
            ]);
            $qualification = DB::table('execution_qualifications')->where('user_id', $worker->id)->where('workstation_id', $station)->value('id');
            DB::table('execution_qualification_crafts')->insert([
                'qualification_id' => $qualification, 'craft_id' => $craft, 'assigned_by' => $grantor, 'created_at' => now(),
            ]);
            $crafts[] = $craft;
        }

        $common = ['station' => $station, 'stations' => [$station], 'critical' => true,
            'timed' => true, 'test' => false, 'sop' => false, 'ipqc_every' => 0, 'checks' => []];
        $steps = [
            [...$common, 'id' => 'branch_a', 'number' => 10, 'name' => 'Branch A', 'depends_on' => [], 'craft_id' => $crafts[0]],
            [...$common, 'id' => 'branch_b', 'number' => 20, 'name' => 'Branch B', 'depends_on' => [], 'craft_id' => $crafts[1]],
            [...$common, 'id' => 'merge', 'number' => 30, 'name' => 'Merge', 'depends_on' => ['branch_a', 'branch_b'], 'craft_id' => $crafts[0]],
        ];
        DB::table('execution_releases')->where('id', $order->execution_release_id)->update(['plan' => Execution::json([
            'version' => 1, 'bom' => [], 'fqc' => [], 'steps' => $steps,
            'graph' => ['version' => 1, 'edges' => [['from' => 'branch_a', 'to' => 'merge'], ['from' => 'branch_b', 'to' => 'merge']]],
        ])]);

        $panel = route('operator.work-order.panel', $order);
        $act = function (User $user) use ($order, $station): self {
            unset($this->defaultCookies[config('session.cookie')]);
            $this->app['session']->flush();
            $this->app['auth']->forgetGuards();

            return $this->actingAs($user, 'web')->withSession([
                'password_hash_web' => $user->getAuthPassword(),
                'selected_line_id' => $order->line_id, 'selected_workstation_id' => $station,
            ]);
        };
        $listed = function (User $user) use ($act, $panel): array {
            $tasks = $act($user)->getJson($panel)->assertOk()->json('serial_work.tasks');

            return array_values(array_unique(array_column($tasks, 'node')));
        };
        $start = fn (User $user, int $step) => $act($user)->postJson('/operator/execution/start', [
            'number' => $step, 'unit_id' => $unit->id, 'serial' => $unit->serial_no, 'station_id' => $station, 'time_mode' => 'scan',
        ]);
        $finish = fn (User $user, int $step) => $act($user)->postJson('/operator/execution/finish', [
            'number' => $step, 'unit_id' => $unit->id, 'serial' => $unit->serial_no, 'station_id' => $station, 'checks' => [],
        ]);

        $this->assertSame(['m-10'], $listed($workerA));
        $this->assertSame(['m-20'], $listed($workerB));
        $start($workerA, 20)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $start($workerB, 10)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $start($workerA, 10)->assertRedirect();
        $start($workerB, 20)->assertRedirect();
        $this->assertSame(2, DB::table('execution_time_runs')->where('state', 'active')->count());
        $this->assertSame(2, app(StationAssignments::class)->occupied($station));

        $finish($workerB, 10)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $finish($workerA, 10)->assertRedirect();
        $this->assertSame([], $listed($workerA));
        $this->assertSame(['m-20'], $listed($workerB));
        $start($workerA, 30)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertSame(1, DB::table('execution_time_runs')->where('state', 'active')->count());
        $this->assertNull($unit->fresh()->produced_at);

        $finish($workerB, 20)->assertRedirect();
        $this->assertSame(['m-30'], $listed($workerA));
        $this->assertSame([], $listed($workerB));
        $start($workerA, 30)->assertRedirect();
    }

    public function test_testing_and_distinct_signatures_require_the_actual_claim_and_block_return(): void
    {
        $this->travelTo(now()->startOfSecond());
        $actor = $this->fixture['users']['operator'];
        $other = $this->fixture['users']['tester'];
        $other->givePermissionTo(Execution::OPERATE);
        foreach ([$actor, $other] as $person) {
            $this->permit($person, $this->left);
            $this->permit($person, $this->right);
        }
        $unit = $this->unit('test', ['test' => true, 'traveler' => ['signers' => [
            ['key' => 'primary', 'station' => $this->left->id, 'label' => '操作', 'responsible' => '工位'],
            ['key' => 'review', 'station' => $this->left->id, 'label' => '复核', 'responsible' => '复核岗'],
        ]]]);
        $production = app(UnitProductionService::class);
        $requirements = app(RouteRequirements::class);
        $this->rejected(fn () => $requirements->record($unit, 1, 'signer', 'primary', $this->left->id, null, null, $actor), '扫描整机开工');
        $production->start($unit, 1, $this->right->id, $actor, 'scan');
        $this->rejected(fn () => $requirements->record($unit, 1, 'signer', 'primary', $this->left->id, null, null, $actor), '实际认领');
        $requirements->record($unit, 1, 'signer', 'primary', $this->right->id, null, null, $actor);
        $this->rejected(fn () => $requirements->record($unit, 1, 'signer', 'review', $this->right->id, null, null, $actor), '不同人员');
        $requirements->record($unit, 1, 'signer', 'review', $this->right->id, null, null, $other);
        $quality = app(UnitQualityService::class);
        $this->rejected(fn () => $quality->capture($unit, $this->testEntry($unit, $other, $this->left, now()->toIso8601String()), $other), '待测工序');
        $this->rejected(fn () => $quality->capture($unit, $this->testEntry($unit, $other, $this->right, now()->subSecond()->toIso8601String()), $other), '早于');
        $quality->capture($unit, $this->testEntry($unit, $other, $this->right, now()->toIso8601String()), $other);
        $this->rejected(fn () => $production->returnStation($unit, 1, $this->right->id, $actor, '换工位'), '已有测试');
        $production->finish($unit, 1, $this->right->id, [], $actor);
        $this->assertDatabaseCount('execution_tests', 1);
        $this->assertDatabaseCount('execution_route_tasks', 2);
    }

    public function test_rework_sign_in_requires_this_unit_to_be_scanned_at_the_selected_bench(): void
    {
        $actor = $this->fixture['users']['operator'];
        $this->permit($actor, $this->right);
        $unit = $this->unit('repair', ['test' => true]);
        app(UnitQualityService::class)->openRework($unit, 1, 1, '重新装配并复测', $this->fixture['users']['quality']);
        $data = ['serial' => $unit->psn, 'station_id' => $this->right->id];
        $this->actingAs($actor, 'web')->postJson('/operator/execution/claim', [...$data, 'scanned_unit' => 'OTHER'])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_station_claims', 0);
        $this->actingAs($actor, 'web')->post('/operator/execution/claim', [...$data, 'scanned_unit' => $unit->psn])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_station_claims', ['card_id' => Execution::card($unit)->id, 'cycle' => 2,
            'workstation_id' => $this->right->id]);
    }

    public function test_scanned_claim_and_handoff_write_clock_events_through_the_live_routes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 23:30:00'));
        $actor = $this->fixture['users']['operator'];
        $nextOperator = $this->fixture['users']['tester'];
        $nextOperator->givePermissionTo(Execution::OPERATE);
        $this->permit($actor, $this->left);
        $this->permit($nextOperator, $this->left);
        $unit = $this->unit('p1-time-live');
        $card = Execution::card($unit);
        $payload = ['number' => 1, 'station_id' => $this->left->id, 'serial' => $unit->psn, 'unit_id' => $unit->id];
        $href = '/operator/work-order/'.$unit->work_order_id.'/traveler?unit='.$unit->id;
        $this->actingAs($actor)->post('/operator/execution/start', [...$payload, 'time_mode' => 'scan'])->assertSessionHasNoErrors();
        $this->actingAs($actor)->get($href)->assertInertia(fn (Assert $page) => $page->component('production/WorkOrderTraveler')
            ->where('productionTime.state', 'active')->where('productionTime.participant_count', 1));

        $this->travel(10)->minutes();
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($nextOperator, 'web')->post('/operator/execution/start', [...$payload, 'time_mode' => 'scan'])
            ->assertRedirect('/operator/execution?serial='.$unit->psn.'&area=production')->assertSessionHasNoErrors();
        $this->travel(10)->minutes();
        $clock = app(ProductionTimeService::class)->status($card, 1, $actor);
        $this->assertSame(2, $clock['participant_count']);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'web')->post('/operator/production-time/stop', [
            'run_id' => $clock['id'], 'revision' => $clock['revision'], 'serial' => $unit->psn, 'action' => 'paused',
        ])->assertSessionHasNoErrors();
        $this->actingAs($actor)->get($href)->assertInertia(fn (Assert $page) => $page->where('productionTime.state', 'paused')->etc());

        $this->travelTo(Carbon::parse('2026-12-04 00:10:00'));
        $this->actingAs($actor)->post('/operator/execution/start', [...$payload, 'time_mode' => 'manual'])->assertSessionHasNoErrors();
        $this->travel(10)->minutes();
        $clock = app(ProductionTimeService::class)->status($card, 1, $actor);
        $this->actingAs($actor)->post('/operator/production-time/stop', [
            'run_id' => $clock['id'], 'revision' => $clock['revision'], 'serial' => $unit->psn, 'action' => 'handoff', 'note' => '等待下一班确认。',
        ])->assertSessionHasNoErrors();

        $this->travelTo(Carbon::parse('2026-12-04 06:10:00'));
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($nextOperator, 'web')->get($href)->assertInertia(fn (Assert $page) => $page
            ->where('productionTime.state', 'awaiting_scan')->where('productionTime.handoff_note', '等待下一班确认。')->etc());
        $this->postJson('/operator/execution/start', [...$payload, 'time_mode' => 'manual'])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->post('/operator/execution/start', [...$payload, 'time_mode' => 'scan'])->assertSessionHasNoErrors();
        $this->travel(10)->minutes();
        $this->post('/operator/execution/finish', [...$payload, 'checks' => []])->assertSessionHasNoErrors();
        $this->post('/operator/execution/finish', [...$payload, 'checks' => []])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('execution_station_claims', 1);
        $this->assertDatabaseCount('execution_time_runs', 1);
        $this->assertDatabaseCount('execution_time_segments', 7);
        $this->get('/operator/production-time?line='.$this->left->line_id.'&date=2026-12-04')->assertInertia(fn (Assert $page) => $page
            ->where('report.shifts.0.completed_units', 1)->where('report.shifts.0.equipment.0.seconds', 600)->etc());
    }

    private function permit(User $user, Workstation $station): void
    {
        DB::table('execution_qualifications')->insert(['user_id' => $user->id, 'workstation_id' => $station->id,
            'assigned_by' => $this->fixture['users']['supervisor']->id, 'approved_by' => $this->fixture['users']['engineer']->id,
            'valid_until' => today()->addDay()]);
    }

    private function unit(string $psn, array $overrides = []): SerialUnit
    {
        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->inProgress()->create(['line_id' => $this->left->line_id,
            'product_type_id' => $revision->product_type_id, 'product_revision_id' => $revision->id, 'planned_qty' => 1]);
        $step = ['number' => 1, 'name' => '并行工序', 'station' => $this->left->id, 'stations' => [$this->left->id, $this->right->id],
            'critical' => true, 'timed' => false, 'test' => false, 'sop' => false, 'ipqc_every' => 0, 'checks' => [], ...$overrides];
        $release = DB::table('execution_releases')->insertGetId(['work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => 1, 'created_at' => now(), 'plan' => Execution::json(['steps' => [$step], 'bom' => [], 'fqc' => []])]);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
        $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => strtoupper($psn), 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        DB::table('execution_cards')->insert(['work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => 1, 'created_at' => now()]);

        return $unit;
    }

    private function testEntry(SerialUnit $unit, User $tester, Workstation $station, string $endedAt): \App\Models\UnitStepHistory
    {
        return $unit->history()->create(['operator_id' => $tester->id, 'workstation_id' => $station->id, 'result' => 'pass',
            'processed_at' => now(), 'parameters' => ['run_id' => 'run-1', 'ended_at' => $endedAt]]);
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
