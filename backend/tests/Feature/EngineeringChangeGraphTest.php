<?php

namespace Tests\Feature;

use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\EngineeringChangeService;
use App\Services\Execution\Execution;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StandardActions;
use App\Services\Execution\UnitQualityService;
use Database\Seeders\IssueTypesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class EngineeringChangeGraphTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_approved_graph_change_uses_unit_evidence_and_respects_a_fixed_preassembly_release(bool $fixedBranch): void
    {
        $this->withoutVite();
        $this->seed([RolesAndPermissionsSeeder::class, IssueTypesSeeder::class]);
        $this->travelTo(now()->startOfSecond());
        $fixture = SerialExecutionFixture::install('synthetic-graph-change');
        [$left, $right] = array_column($fixture['stations'], 'id');
        ['operator' => $operator, 'engineer' => $engineer, 'pmc' => $planner, 'supervisor' => $supervisor,
            'tester' => $tester, 'quality' => $quality] = $fixture['users'];
        $supervisor->givePermissionTo('approve work order changes');
        $tester->givePermissionTo(Execution::OPERATE);
        foreach ([[$operator, $left], [$tester, $left], [$tester, $right]] as [$person, $station]) {
            DB::table('execution_qualifications')->insert(['user_id' => $person->id, 'workstation_id' => $station,
                'assigned_by' => $supervisor->id, 'approved_by' => $engineer->id, 'valid_until' => today()->addDay()]);
        }

        ['A' => $source, 'B' => $target] = $fixture['revisions'];
        $actions = app(StandardActions::class);
        $label = $actions->add($engineer, ['code' => 'CHANGE-LABEL', 'name' => '贴标', 'kind' => 'unit_label_confirm']);
        $timed = $actions->add($engineer, ['code' => 'CHANGE-TIME', 'name' => '计时', 'kind' => 'timed_operation']);
        $finish = $actions->add($engineer, ['code' => 'CHANGE-FINISH', 'name' => '完工', 'kind' => 'finish_step']);
        $bind = $actions->add($engineer, ['code' => 'CHANGE-BIND', 'name' => '安装', 'kind' => 'material_bind']);
        $test = $actions->add($engineer, ['code' => 'CHANGE-TEST', 'name' => '测试', 'kind' => 'device_test']);
        $instruction = $actions->add($engineer, ['code' => 'CHANGE-SOP', 'name' => '指引', 'kind' => 'instruction', 'parameters' => ['text' => '初版操作指引']]);

        foreach ([$source, $target] as $revision) {
            $choice = $revision->is($target) ? 'reinforced' : 'standard';
            $path = '/operator/product-routes/'.$revision->id;
            $this->asActor($engineer)->post($path.'/draft')->assertSessionHasNoErrors();
            $draft = RouteDesignService::versions($revision->id)->where('version', 0);
            $operation = static fn ($id, $number, $station, $actions) => compact('id', 'number', 'actions')
                + ['name' => $id, 'station_id' => $station, 'responsible' => '生产岗'];
            $this->put($path.'/draft', ['token' => $draft->value('edit_token'), 'design' => [
                'title' => '在制件变更演练', 'source' => 'trial', 'trial_ref' => 'GRAPH-WIP-CHANGE',
                'line_id' => $fixture['line']->id, 'bom' => [
                    ['id' => $fixture['material']->id, 'qty' => 1, 'supply_mode' => 'factory_bind', 'step_id' => 'left'],
                    ['id' => $fixture['material']->id, 'qty' => $revision->is($target) ? 2 : 1, 'supply_mode' => 'factory_bind', 'step_id' => 'right'],
                ], 'fqc' => [],
                'steps' => [
                    $operation('label', 70, $left, [['id' => 'label_scan', 'action_version_id' => $label]]),
                    $operation('left', 90, $left, [
                        ['id' => 'time_left', 'action_version_id' => $timed], ['id' => 'left_bind', 'action_version_id' => $bind],
                        ['id' => 'left_test', 'action_version_id' => $test], ['id' => 'left_finish', 'action_version_id' => $finish],
                    ]),
                    $operation('right', 30, $right, [
                        ['id' => 'time_right', 'action_version_id' => $timed],
                        ['id' => 'right_bind', 'action_version_id' => $bind],
                        ['id' => 'right_instruction', 'action_version_id' => $instruction,
                            'parameters' => ['text' => $revision->is($target) ? '新版操作指引' : '初版操作指引']],
                        ['id' => 'right_finish', 'action_version_id' => $finish],
                    ]),
                    $operation('join', 10, $left, [['id' => 'join_finish', 'action_version_id' => $finish]]),
                ],
                'graph' => [
                    'version' => 1,
                    'options' => [['id' => 'bracket', 'selected' => $choice, 'values' => [['id' => 'standard'], ['id' => 'reinforced']]]],
                    'conditions' => [['step_id' => 'right', 'option' => 'bracket', 'equals' => $choice]],
                    'edges' => [
                        ['from' => 'label', 'to' => 'left'], ['from' => 'label', 'to' => 'right'],
                        ['from' => 'left', 'to' => 'join'], ['from' => 'right', 'to' => 'join'],
                    ],
                ],
            ]])->assertRedirect()->assertSessionHasNoErrors();
            $stored = $draft->sole();
            $inspection = app(RouteDesignService::class)->inspection($revision, $stored, $engineer);
            $this->assertArrayHasKey('fingerprint', $inspection, implode(' ', $inspection['errors'] ?? []));
            $this->asActor($quality)->post($path.'/approve', ['token' => $stored->edit_token, 'fingerprint' => $inspection['fingerprint']])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->asActor($engineer)->post($path.'/publish', ['token' => $stored->edit_token])->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->asActor($planner)->post('/operator/execution/create-order', [
            'order_no' => 'GRAPH-WIP-CHANGE', 'revision_id' => $source->id, 'line_id' => $fixture['line']->id, 'quantity' => 2,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $order = WorkOrder::where('order_no', 'GRAPH-WIP-CHANGE')->sole();
        $priorRelease = $order->execution_release_id;
        $priorPlan = Execution::plan($priorRelease);
        $this->assertSame('standard', $priorPlan['graph']['conditions'][0]['equals']);
        $warehouse = $fixture['line']->warehouse_id;
        $lot = MaterialLot::factory()->create(['material_id' => $fixture['material']->id, 'warehouse_id' => $warehouse]);
        $document = StockDocument::create(['document_no' => 'GRAPH-WIP-ISSUE', 'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'status' => StockDocument::STATUS_POSTED, 'warehouse_id' => $warehouse, 'work_order_id' => $order->id, 'created_by_id' => $operator->id]);
        DB::table('execution_transfers')->insert(['work_order_id' => $order->id, 'release_id' => $priorRelease,
            'material_lot_id' => $lot->id, 'stock_document_id' => $document->id, 'quantity' => 4, 'reference' => $document->document_no,
            'issued_by' => $operator->id, 'signed_by' => $operator->id, 'signed_at' => now(), 'created_at' => now()]);

        $units = [];
        foreach (['GRAPH-WIP-LEFT', 'GRAPH-WIP-RIGHT'] as $sn) {
            $this->asActor($operator)->post('/operator/execution/launch', ['order_id' => $order->id, 'station_id' => $left,
                'sn' => $sn, 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
            $unit = SerialUnit::where('serial_no', $sn)->sole();
            $this->post('/operator/execution/unit-label/'.$unit->id.'/confirm', ['station_id' => $left, 'scan' => $sn])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->step('finish', $unit, $left, 70);
            $units[] = $unit;
        }
        [$movable, $affected] = $units;
        $this->step('start', $movable, $left, 90);
        $this->asActor($tester);
        $this->step('start', $affected, $right, 30);
        $beforeBinding = now()->copy();
        $this->travel(5)->seconds();
        foreach ([[$operator, $movable, $left, 90], [$tester, $affected, $right, 30]] as [$actor, $unit, $station, $number]) {
            $this->asActor($actor)->post('/operator/execution/bind', ['serial' => $unit->serial_no, 'station_id' => $station, 'number' => $number,
                'lot' => $lot->lot_number, 'quantity' => 1])->assertRedirect()->assertSessionHasNoErrors();
        }
        $component = $movable->components()->sole();
        $movableCard = Execution::card($movable);
        $affectedCard = Execution::card($affected);
        $labelHistory = $movable->history()->where('parameters->event', 'unit_step_completed')->sole();
        $labelRecord = DB::table('execution_unit_labels')->where('card_id', $movableCard->id)->sole();
        $activePass = DB::table('execution_passes')->where('card_id', $movableCard->id)->where('step_no', 90)->sole();

        $data = ['order_id' => $order->id];
        $proposal = [...$data, 'revision_id' => $target->id, 'reason' => '更新右支线安装要求'];
        if ($fixedBranch) {
            $location = ReceivingLocation::create(['warehouse_id' => $warehouse, 'code' => 'GRAPH-WIP-PA', 'name' => '预装入库', 'is_active' => true]);
            $branch = ['tenant_key' => 0, 'request_id' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
                'code' => 'GRAPH-WIP-PA', 'work_order_id' => $order->id, 'release_id' => $priorRelease, 'product_revision_id' => $source->id,
                'workstation_id' => $left, 'location_id' => $location->id, 'planned_qty' => 2, 'requires_quality' => false, 'created_by' => $planner->id];
            DB::table(PreassemblyInventory::BATCHES)->insert($branch);
            $this->asActor($engineer)->post('/operator/execution/engineering-change/propose', $proposal)->assertRedirect()
                ->assertSessionHasErrors(['execution' => '预装批次已锁定支线版本，请另行下达新版本的预装批次。']);
            $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $order->fresh()->status);
            $this->assertDatabaseCount('execution_engineering_changes', 0);
            DB::table(PreassemblyInventory::BATCHES)->where('work_order_id', $order->id)->delete();
        }
        $this->asActor($engineer)->post('/operator/execution/engineering-change/propose', $proposal)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($priorRelease, Execution::card($movable)->release_id);
        $change = app(EngineeringChangeService::class)->workbench($order->fresh());
        $this->assertFalse($change['quality_required']);
        $this->assertSame([true, false], array_column($change['units'], 'can_migrate'));
        $this->assertSame(['arrived', 'affected'], array_column($change['units'], 'state'));
        $this->assertSame(['right'], $change['units'][0]['changed_steps']);
        $this->assertSame(['label', 'left'], $change['units'][0]['evidence_steps']);

        $data['change_id'] = $change['id'];
        $apply = [...$data, 'confirm_units' => true, 'impact_token' => $change['impact_token']];
        $this->asActor($supervisor)->post('/operator/execution/engineering-change/approve', $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($priorRelease, Execution::card($movable)->release_id);
        if ($fixedBranch) {
            // A request created before the branch release was pinned must still respect that fixed release.
            DB::table(PreassemblyInventory::BATCHES)->insert($branch);
            $this->post('/operator/execution/engineering-change/apply', [...$apply, 'migrate_cards' => [$movableCard->id]])->assertRedirect()
                ->assertSessionHasErrors(['execution' => '预装批次已锁定支线版本，请另行下达新版本的预装批次。']);
            $this->assertEquals($priorRelease, $order->fresh()->execution_release_id);
            $this->assertEquals($priorRelease, Execution::card($movable)->release_id);
            $this->assertDatabaseCount('execution_engineering_unit_dispositions', 0);

            return;
        }
        $this->post('/operator/execution/engineering-change/apply', [...$apply, 'migrate_cards' => [$affectedCard->id]])
            ->assertRedirect()->assertSessionHasErrors('execution');
        $this->asActor($supervisor)->post('/operator/execution/engineering-change/apply', [...$apply, 'migrate_cards' => [$movableCard->id]])
            ->assertRedirect()->assertSessionHasNoErrors();

        $newRelease = $order->fresh()->execution_release_id;
        $this->assertSame('reinforced', Execution::plan($newRelease)['graph']['conditions'][0]['equals']);
        $this->assertEquals($newRelease, Execution::card($movable)->release_id);
        $this->assertEquals($priorRelease, Execution::card($affected)->release_id);
        $this->assertEquals($priorPlan, Execution::plan($priorRelease));
        $this->assertSame($movable->serial_no, $movable->fresh()->serial_no);
        $this->assertSame($movable->psn, $movable->fresh()->psn);
        $this->assertEquals($labelHistory->batch_step_id, $labelHistory->fresh()->batch_step_id);
        $this->assertEquals($component->batch_step_id, $component->fresh()->batch_step_id);
        $this->assertNotSame($movable->batch_id, $movable->fresh()->batch_id);
        $this->assertDatabaseHas('batch_steps', ['batch_id' => $affectedCard->batch_id, 'step_number' => 70, 'passed_qty' => 1]);
        $this->assertEquals($labelRecord, DB::table('execution_unit_labels')->where('card_id', $movableCard->id)->sole());
        $this->assertDatabaseHas('execution_engineering_unit_dispositions', ['card_id' => $movableCard->id, 'disposition' => 'migrated',
            'prior_release_id' => $priorRelease, 'prior_batch_id' => $movableCard->batch_id]);
        $this->assertDatabaseHas('execution_holds', ['card_id' => $affectedCard->id, 'kind' => 'engineering_change', 'step_no' => 30]);

        $this->travel(5)->seconds();
        $capture = function ($started) use ($movable, $tester, $left): void {
            DB::transaction(function () use ($started, $movable, $tester, $left) {
                $report = $movable->history()->create(['operator_id' => $tester->id, 'workstation_id' => $left, 'result' => 'pass', 'processed_at' => now(),
                    'parameters' => ['event' => 'test', 'run_id' => 'GRAPH-WIP-DEVICE', 'started_at' => $started->toIso8601String(), 'ended_at' => now()->toIso8601String()]]);
                app(UnitQualityService::class)->capture($movable->fresh(), $report, $tester, number: 90);
            });
        };
        try {
            $capture($beforeBinding);
            $this->fail('A report started before the original material binding must be rejected.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('测试实际时间早于前序动作', implode(' ', $error->errors()['execution']));
        }
        $capture(now());
        $this->asActor($operator);
        $this->step('finish', $movable->fresh(), $left, 90);
        $this->assertDatabaseHas('execution_passes', ['id' => $activePass->id, 'card_id' => $movableCard->id,
            'step_no' => 90, 'cycle' => $activePass->cycle, 'started_at' => $activePass->started_at, 'invalidated_at' => null]);
        $this->assertNotNull(DB::table('execution_passes')->where('id', $activePass->id)->value('finished_at'));
        $this->assertSame([30], array_column(Execution::readySteps(Execution::card($movable), Execution::plan($newRelease)), 'number'));
    }

    private function step(string $action, SerialUnit $unit, int $station, int $number): void
    {
        $this->post('/operator/execution/'.$action, ['serial' => $unit->serial_no, 'station_id' => $station, 'number' => $number, 'checks' => [],
            'unit_id' => $unit->id, 'time_mode' => 'scan'])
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
