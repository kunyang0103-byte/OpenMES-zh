<?php

namespace Tests\Feature;

use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\NativeProcessRouting;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StandardActions;
use Database\Seeders\IssueTypesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class GraphWorkOrderTravelerTest extends TestCase
{
    use RefreshDatabase;

    public function test_native_station_queue_and_traveler_show_both_branches_and_gate_the_join(): void
    {
        $this->withoutVite();
        $this->seed([RolesAndPermissionsSeeder::class, IssueTypesSeeder::class]);
        $fixture = SerialExecutionFixture::install('synthetic-graph-views');
        $line = $fixture['line'];
        [$stationA, $stationB] = $fixture['stations'];
        $joinStation = Workstation::factory()->create(['line_id' => $line->id, 'is_active' => true]);
        $users = $fixture['users'];
        $material = $fixture['material'];
        $operatorA = $users['operator'];
        $operatorB = $users['tester'];
        $operatorB->givePermissionTo(Execution::OPERATE);
        $this->qualify($operatorA, $stationA, $operatorA);
        $this->qualify($operatorB, $stationB, $operatorA);
        $this->qualify($operatorA, $joinStation, $operatorA);
        $this->qualify($users['quality'], $stationB, $operatorA);

        $revision = $fixture['revisions']['A'];
        $routeUrl = '/operator/product-routes/'.$revision->id;
        $this->asActor($users['engineer'])->post($routeUrl.'/draft')->assertSessionHasNoErrors();
        $draft = RouteDesignService::versions($revision->id)->where('version', 0);
        $actions = app(StandardActions::class);
        $label = $actions->add($users['engineer'], ['code' => 'GRAPH-VIEWS-LABEL', 'name' => '贴标', 'kind' => 'unit_label_confirm']);
        $timed = $actions->add($users['engineer'], ['code' => 'GRAPH-VIEWS-TIME', 'name' => '计时作业', 'kind' => 'timed_operation']);
        $bind = $actions->add($users['engineer'], ['code' => 'GRAPH-VIEWS-BIND', 'name' => '绑定物料', 'kind' => 'material_bind']);
        $field = $actions->add($users['engineer'], ['code' => 'GRAPH-VIEWS-FIELD', 'name' => '确认记录', 'kind' => 'record_field',
            'parameters' => ['label' => '分支记录']]);
        $finish = $actions->add($users['engineer'], ['code' => 'GRAPH-VIEWS-FINISH', 'name' => '汇合作业', 'kind' => 'finish_step']);
        $operation = fn ($id, $number, $name, $station, $actions) => compact('id', 'number', 'name', 'actions')
            + ['station_id' => $station->id, 'responsible' => '演练岗位'];
        $this->put($routeUrl.'/draft', ['token' => $draft->value('edit_token'), 'design' => [
            'title' => '独立工位并行演练', 'source' => 'trial', 'trial_ref' => 'GRAPH-VIEWS',
            'line_id' => $line->id, 'fqc' => [],
            'bom' => [['key' => 'branch_material', 'id' => $material->id, 'supply_mode' => 'factory_bind', 'step_id' => 'branch_a', 'qty' => 1, 'revision' => 'A']],
            'steps' => [
                $operation('label', 50, '整机贴标', $stationA, [['id' => 'label_scan', 'action_version_id' => $label]]),
                $operation('branch_a', 23, '并行工序 A', $stationA, [
                    ['id' => 'time_a', 'action_version_id' => $timed],
                    ['id' => 'bind_a', 'action_version_id' => $bind, 'depends_on' => ['time_a']],
                    ['id' => 'field_a', 'action_version_id' => $field, 'depends_on' => ['bind_a']],
                ]),
                $operation('branch_b', 15, '并行工序 B', $stationB, [['id' => 'time_b', 'action_version_id' => $timed]]) + ['ipqc_every' => 1],
                $operation('join', 1, '合流工序', $joinStation, [['id' => 'join_finish', 'action_version_id' => $finish]]),
            ],
            'graph' => ['version' => 1, 'edges' => [
                ['from' => 'label', 'to' => 'branch_a'], ['from' => 'label', 'to' => 'branch_b'],
                ['from' => 'branch_a', 'to' => 'join'], ['from' => 'branch_b', 'to' => 'join'],
            ]],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        $nativeDraft = NativeProcessRouting::url($revision->processTemplate, $revision->id, 0);
        $this->get($routeUrl.'?version=0')->assertRedirect($nativeDraft);
        $approval = $this->get($nativeDraft)->assertOk()->viewData('page')['props']['routeDesign']['inspection'];
        $this->asActor($users['quality'])->post($routeUrl.'/approve', [
            'token' => $draft->value('edit_token'), 'fingerprint' => $approval['fingerprint'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->asActor($users['engineer'])->post($routeUrl.'/publish', ['token' => $draft->value('edit_token')])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->asActor($users['pmc'])->post('/operator/execution/create-order', [
            'order_no' => 'GRAPH-VIEWS-01', 'revision_id' => $revision->id, 'line_id' => $line->id, 'quantity' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $order = WorkOrder::where('order_no', 'GRAPH-VIEWS-01')->sole();
        $material->update(['stock_quantity' => 1]);
        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id, 'warehouse_id' => $line->warehouse_id,
            'quantity_received' => 1, 'unit_of_measure' => $material->unit_of_measure, 'extra_data' => ['revision' => 'A'],
        ]);
        WarehouseStock::factory()->create([
            'warehouse_id' => $line->warehouse_id, 'material_id' => $material->id, 'material_lot_id' => $lot->id,
            'quantity' => 1, 'unit_of_measure' => $material->unit_of_measure,
        ]);
        $handoff = ['order_id' => $order->id, 'lot' => $lot->lot_number, 'quantity' => 1];
        $this->asActor($users['receiving'])->post('/operator/execution/dispatch-material', [
            ...$handoff, 'reference' => 'GRAPH-VIEWS-ISSUE',
        ])->assertSessionHasNoErrors();
        $this->asActor($operatorA)->post('/operator/execution/sign-material', [
            ...$handoff, 'transfer_id' => DB::table('execution_transfers')->where('work_order_id', $order->id)->value('id'),
        ])->assertSessionHasNoErrors();
        $frozen = Execution::plan($order->execution_release_id);
        $sn = 'GRAPH-VIEWS-SN';
        $this->asActor($operatorA)->post('/operator/execution/launch', ['order_id' => $order->id, 'station_id' => $stationA->id,
            'sn' => $sn, 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $unit = SerialUnit::where('work_order_id', $order->id)->sole();
        $this->post('/operator/execution/unit-label/'.$unit->id.'/confirm', ['station_id' => $stationA->id, 'scan' => $sn])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->submit('finish', $unit, $stationA, 50);

        $path = '/operator/work-order/'.$order->id;
        $traveler = $path.'/traveler?unit='.$unit->id;
        $this->get($traveler.'&workstation='.$stationA->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('current.number', 23)->where('readyOperations', fn ($ready) => collect($ready)->sort()->values()->all() === [15, 23])
            ->where('desk.tasks.0.node', 'm-23')->has('desk.tasks', 1));
        $this->get('/operator/queue?line='.$line->id.'&workstation='.$stationA->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('dispatchQueue.ready.0.id', $order->id)
            ->where('dispatchQueue.ready.0.href', fn ($url) => str_contains($url, 'node=m-23')));
        $this->getJson($path.'/panel')->assertJsonPath('serial_work.tasks.0.node', 'm-23');
        $this->submit('start', $unit, $stationA, 23);
        $this->asActor($operatorB)->get($traveler.'&workstation='.$stationB->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('current.number', 15)->where('desk.tasks.0.node', 'm-15')->has('desk.tasks', 1));
        $this->submit('start', $unit, $stationB, 15);
        $runs = DB::table('execution_time_runs as r')->join('execution_passes as p', 'p.id', '=', 'r.pass_id')
            ->where('p.card_id', Execution::card($unit)->id)->where('r.state', 'active')->pluck('r.coordinator_id', 'p.step_no')->all();
        $this->assertSame($operatorA->id, $runs[23]);
        $this->assertSame($operatorB->id, $runs[15]);

        $this->travel(10)->seconds();
        $this->asActor($operatorA)->withSession(['selected_line_id' => $line->id]);
        $this->submit('bind', $unit, $stationA, 23, ['lot' => $lot->lot_number, 'quantity' => 1]);
        $this->postJson('/operator/execution/finish', ['serial' => $sn, 'number' => 1, 'station_id' => $joinStation->id, 'checks' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->postJson('/operator/execution/finish', ['serial' => $sn, 'number' => 23, 'station_id' => $stationA->id,
            'operation_release' => $order->execution_release_id, 'operation_cycle' => 2, 'checks' => [], 'records' => ['field_a' => '结果 A']])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->submit('finish', $unit, $stationA, 23, ['records' => ['field_a' => '结果 A']]);
        $this->get($traveler.'&node=m-1&workstation='.$joinStation->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readyOperations', [15])->where('current', null)->has('desk.tasks', 0));
        $this->postJson('/operator/execution/finish', ['serial' => $sn, 'number' => 1, 'station_id' => $joinStation->id, 'checks' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');

        $this->asActor($users['quality'])->get($traveler.'&workstation='.$stationB->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('desk.tasks.0.node', 'm-15')->where('desk.tasks.0.action', '登记必检 IPQC')->has('desk.tasks', 1));
        $this->submit('ipqc', $unit, $stationB, 15, ['scope' => 'unit', 'passed' => true, 'reason' => '合成巡检通过']);
        $this->asActor($operatorB);
        $this->submit('finish', $unit, $stationB, 15);
        $this->asActor($operatorA)->get($traveler.'&workstation='.$joinStation->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readyOperations', [1])->where('current.number', 1)->where('desk.tasks.0.node', 'm-1'));
        $this->submit('finish', $unit, $joinStation, 1);
        $this->assertSame($frozen, Execution::plan($order->execution_release_id));
        $this->assertNotNull(Execution::card($unit)->completed_at);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->asActor($admin)->get('/admin/work-orders/'.$order->id.'/traveler?unit='.$unit->id)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('readyOperations', [])->has('passes', 4));
        $trace = $this->get('/admin/traceability?q='.$sn)->assertOk()->viewData('page')['props']['result']['data'];
        $this->assertStringContainsString('/admin/work-orders/'.$order->id.'/traveler?', $trace['traveler']);
        $names = collect($trace['history'])->pluck('step');
        $this->assertTrue($names->contains('并行工序 A'));
        $this->assertTrue($names->contains('并行工序 B'));
    }

    private function qualify(User $actor, Workstation $station, User $approver): void
    {
        DB::table('execution_qualifications')->insert(['user_id' => $actor->id, 'workstation_id' => $station->id,
            'assigned_by' => $approver->id, 'approved_by' => $approver->id, 'valid_until' => today()->addYear(),
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function submit(string $action, SerialUnit $unit, Workstation $station, int $number, array $data = []): void
    {
        $this->post('/operator/execution/'.$action, [...$data, 'serial' => $unit->serial_no, 'station_id' => $station->id,
            'number' => $number, 'unit_id' => $unit->id, 'checks' => [], 'time_mode' => 'scan'])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function asActor(User $actor): self
    {
        unset($this->defaultCookies[config('session.cookie')]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'web');

        return $this;
    }
}
