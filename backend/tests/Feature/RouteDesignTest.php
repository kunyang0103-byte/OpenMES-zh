<?php

namespace Tests\Feature;

use App\Enums\RevisionLifecycle;
use App\Models\Line;
use App\Models\MaterialLot;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\NativeProcessRouting;
use App\Services\Execution\QualityDispositionService;
use App\Services\Execution\RouteDesignService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class RouteDesignTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_PASSWORD = 'synthetic-test-password';

    private array $fixture;

    private ProductRevision $revision;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(self::TEST_PASSWORD);

        $product = ProductType::factory()->create(['is_active' => true]);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id]);
        $this->revision = ProductRevision::factory()->create([
            'product_type_id' => $product->id, 'process_template_id' => $template->id,
            'lifecycle_status' => RevisionLifecycle::Released,
        ]);
        $this->url = '/operator/product-routes/'.$this->revision->id;
    }

    public static function controlledRetestModes(): array
    {
        return [
            ['direct_retest', 20],
            ['rework_retest', 80],
        ];
    }

    #[DataProvider('controlledRetestModes')]
    public function test_configured_ng_requires_signed_frozen_disposition_before_retesting(string $mode, int $target): void
    {
        [$unit, $plan] = $this->launchConfiguredInspection($mode);
        $role = $this->fixture['users'];
        $station = $this->fixture['stations'][1]->id;
        $root = '/operator/execution/';
        $open = ['sn' => $unit->serial_no, 'unit_id' => $unit->id, 'number' => 20, 'station_id' => $station];
        $task = $this->openConfiguredTest($open);
        $failed = $this->configuredTestReport($task, 'SYNTHETIC-NG', 'fail', 0.4);
        $this->postJson('/api/v1/test-reports', $failed)->assertCreated();
        $original = DB::table('execution_test_reports')->where('run_key', $failed['run_id'])->sole();
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
        $this->assertDatabaseHas('execution_tests', ['run_key' => $failed['run_id'], 'verdict' => 'fail', 'evidence_sha256' => $original->sha256]);
        $this->assertSame(['mode' => $mode, 'target_step_id' => $target === 80 ? 'assembly' : 'inspection', 'target_step' => $target],
            Execution::step($plan, 20)['quality_disposition']);

        $this->asActor($role['tester'])->postJson($root.'test-reports/tasks', $open)->assertUnprocessable();
        $this->postJson('/api/v1/test-reports', $this->configuredTestReport($task, 'UNAUTHORIZED-RETEST', 'pass', 1.1))
            ->assertAccepted()->assertJsonPath('status', 'pending');
        $action = ['serial' => $unit->serial_no, 'number' => 20, 'report_id' => $original->id, 'reason' => '确认本轮测试未通过'];
        $url = $root.'authorize-retest';
        $this->asActor($role['tester'])->postJson($url.'/signature', $action)->assertForbidden();
        $this->asActor($role['quality'])->postJson($root.'rework', ['serial' => $unit->serial_no, 'number' => 20,
            'test_step' => 20, 'reason' => '绕过锁定处置'])->assertUnprocessable();
        $this->postJson($url, $action)->assertUnprocessable()->assertJsonValidationErrors('quality_challenge');
        $this->signConfiguredRetest($action, verifyChangedReason: true);
        $rework = DB::table('execution_reworks')->sole();
        $this->assertSame($target, (int) $rework->target_step);
        $this->assertSame($target === 80 ? 'open' : 'awaiting_retest', $rework->status);
        $this->assertSame($original->id, $rework->failed_report_id);
        $this->assertDatabaseHas('execution_signatures', ['id' => $rework->signature_id, 'subject_id' => $original->id,
            'subject_type' => 'test_report', 'user_id' => $role['quality']->id, 'action' => 'authorize-retest']);
        $this->assertDatabaseCount('execution_tests', 1);

        $step = ['serial' => $unit->serial_no, 'station_id' => $station, 'checks' => []];
        if ($mode === 'rework_retest') {
            $this->asActor($role['tester'])->postJson($root.'test-reports/tasks', $open)->assertUnprocessable();
            $this->asActor($role['operator'])->post($root.'claim', ['serial' => $unit->serial_no])->assertSessionHasNoErrors();
            $this->post($root.'repair', ['serial' => $unit->serial_no, 'reason' => '定位并重新固定接头'])->assertSessionHasNoErrors();
            $this->post($root.'finish', [...$step, 'number' => 80])->assertSessionHasNoErrors();
        }

        $this->travel(2)->seconds();
        $retry = $this->openConfiguredTest($open);
        $this->assertNotSame($task, $retry);
        $this->postJson('/api/v1/test-reports', $this->configuredTestReport($retry, 'SYNTHETIC-RETEST-1', 'pass', 1.1))->assertCreated();
        $this->assertSame('awaiting_retest', DB::table('execution_reworks')->sole()->status);
        $this->asActor($role['operator'])->postJson($root.'finish', [...$step, 'number' => 5])->assertUnprocessable();
        $this->asActor($role['tester'])->postJson('/api/v1/test-reports', $this->configuredTestReport($retry, 'SYNTHETIC-RETEST-2', 'pass', 1.2))->assertCreated();
        $this->assertSame(SerialUnit::STATUS_IN_PRODUCTION, $unit->fresh()->status);
        $this->assertSame('closed', DB::table('execution_reworks')->sole()->status);
        $this->assertDatabaseCount('execution_tests', 3);
        $this->assertDatabaseHas('execution_test_reports', ['id' => $original->id, 'sha256' => $original->sha256,
            'original_base64' => $original->original_base64, 'status' => 'recorded']);
        $this->asActor($role['operator'])->post($root.'finish', [...$step, 'number' => 20])->assertSessionHasNoErrors();
        $this->post($root.'finish', [...$step, 'number' => 5])->assertSessionHasNoErrors();
        $this->assertNull(Execution::nextStep(Execution::card($unit), $plan));
    }

    public function test_parallel_failure_keeps_original_report_after_ancestor_rework_changes_its_cycle(): void
    {
        [$unit, $plan] = $this->launchConfiguredInspection('rework_retest', parallel: true);
        $role = $this->fixture['users'];
        $station = $this->fixture['stations'][1]->id;
        $root = '/operator/execution/';
        $task = ['sn' => $unit->serial_no, 'unit_id' => $unit->id, 'station_id' => $station];
        $primary = $this->openConfiguredTest([...$task, 'number' => 20]);
        $parallel = $this->openConfiguredTest([...$task, 'number' => 21]);
        $this->postJson('/api/v1/test-reports', $this->configuredTestReport($primary, 'PRIMARY-NG', 'fail', 0.4))->assertCreated();
        $this->asActor($role['tester'])->postJson('/api/v1/test-reports', $this->configuredTestReport($parallel, 'PARALLEL-NG', 'fail', 0.5))->assertCreated();
        $reports = DB::table('execution_test_reports')->pluck('id', 'run_key');
        $action = ['serial' => $unit->serial_no, 'reason' => '核对独立工位的实测失败'];
        $this->signConfiguredRetest([...$action, 'number' => 20, 'report_id' => $reports['PRIMARY-NG']]);

        $card = Execution::card($unit);
        $this->assertSame(2, Execution::stepCycle($card, 21));
        $offers = QualityDispositionService::offers($card, $plan, $role['quality']);
        $this->assertSame([$reports['PARALLEL-NG']], array_column($offers, 'report_id'));
        $this->assertFalse($offers[0]['can_sign']);

        $this->asActor($role['operator'])->post($root.'claim', ['serial' => $unit->serial_no])->assertSessionHasNoErrors();
        $this->post($root.'repair', ['serial' => $unit->serial_no, 'reason' => '重新固定接头'])->assertSessionHasNoErrors();
        $this->post($root.'finish', ['serial' => $unit->serial_no, 'station_id' => $station, 'checks' => [], 'number' => 80])->assertSessionHasNoErrors();
        $this->travel(2)->seconds();
        $retry = $this->openConfiguredTest([...$task, 'number' => 20]);
        $this->postJson('/api/v1/test-reports', $this->configuredTestReport($retry, 'PRIMARY-PASS-1', 'pass', 1.1))->assertCreated();
        $this->postJson('/api/v1/test-reports', $this->configuredTestReport($retry, 'PRIMARY-PASS-2', 'pass', 1.1))->assertCreated();
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
        $this->signConfiguredRetest([...$action, 'number' => 21, 'report_id' => $reports['PARALLEL-NG']]);
        $this->assertDatabaseHas('execution_signatures', ['subject_id' => $reports['PARALLEL-NG'], 'cycle' => 1]);
        $this->assertDatabaseHas('execution_reworks', ['failed_report_id' => $reports['PRIMARY-NG'], 'status' => 'closed']);
        $this->assertDatabaseHas('execution_reworks', ['failed_report_id' => $reports['PARALLEL-NG'], 'status' => 'open']);
    }

    public function test_repeated_ng_keeps_first_signed_disposition_and_requires_a_new_one(): void
    {
        [$unit] = $this->launchConfiguredInspection('direct_retest');
        $open = ['sn' => $unit->serial_no, 'unit_id' => $unit->id, 'number' => 20, 'station_id' => $this->fixture['stations'][1]->id];
        $task = $this->openConfiguredTest($open);
        $this->postJson('/api/v1/test-reports', $this->configuredTestReport($task, 'FIRST-NG', 'fail', 0.4))->assertCreated();
        $firstReport = DB::table('execution_test_reports')->sole();
        $action = ['serial' => $unit->serial_no, 'number' => 20, 'reason' => '核对初测结果'];
        $this->signConfiguredRetest([...$action, 'report_id' => $firstReport->id]);
        $first = DB::table('execution_reworks')->sole();

        $this->travel(2)->seconds();
        $retry = $this->openConfiguredTest($open);
        $this->postJson('/api/v1/test-reports', $this->configuredTestReport($retry, 'REPEATED-NG', 'fail', 0.5))->assertCreated();
        $secondReport = DB::table('execution_test_reports')->where('run_key', 'REPEATED-NG')->sole();
        $this->assertDatabaseHas('execution_reworks', ['id' => $first->id, 'signature_id' => $first->signature_id,
            'failed_report_id' => $firstReport->id, 'reason' => $first->reason, 'status' => 'retest_failed']);
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
        $this->asActor($this->fixture['users']['tester'])->postJson('/operator/execution/test-reports/tasks', $open)->assertUnprocessable();
        $this->signConfiguredRetest([...$action, 'reason' => '核对复测结果', 'report_id' => $secondReport->id]);
        $this->assertDatabaseCount('execution_signatures', 2);
        $this->assertDatabaseHas('execution_reworks', ['failed_report_id' => $secondReport->id, 'status' => 'awaiting_retest']);
        $this->assertDatabaseHas('execution_test_reports', ['id' => $firstReport->id, 'sha256' => $firstReport->sha256,
            'original_base64' => $firstReport->original_base64]);
    }

    public function test_report_conflict_uses_independent_quality_review_instead_of_frozen_retest_rule(): void
    {
        [$unit] = $this->launchConfiguredInspection('direct_retest');
        $root = '/operator/execution/';
        $task = $this->openConfiguredTest(['sn' => $unit->serial_no, 'unit_id' => $unit->id, 'number' => 20,
            'station_id' => $this->fixture['stations'][1]->id]);
        $this->postJson('/api/v1/test-reports', $this->configuredTestReport($task, 'SYNTHETIC-CONFLICT', 'pass', 0.4))
            ->assertAccepted()->assertJsonPath('status', 'review');
        $report = DB::table('execution_test_reports')->sole();
        $action = ['serial' => $unit->serial_no, 'number' => 20, 'report_id' => $report->id, 'reason' => '核查压力测点'];
        $this->asActor($this->fixture['users']['quality']);
        $this->postJson($root.'authorize-retest/signature', $action)->assertUnprocessable();
        $manual = ['serial' => $unit->serial_no, 'number' => 20, 'test_step' => 20, 'reason' => '质量复核后安排复测'];
        $this->postJson($root.'rework', $manual)->assertUnprocessable();
        $this->post($root.'test-reports/'.$report->id.'/review', ['reason' => '已核对原件，压力低于下限'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_tests', ['run_key' => $report->run_key, 'verdict' => 'fail']);
        $this->postJson($root.'authorize-retest/signature', $action)->assertUnprocessable();
        $this->post($root.'rework', $manual)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_reworks', ['status' => 'open', 'disposition_mode' => null]);
        $this->assertDatabaseCount('execution_signatures', 0);
    }

    private function signConfiguredRetest(array $action, bool $verifyChangedReason = false): void
    {
        $url = '/operator/execution/authorize-retest';
        $challenge = $this->asActor($this->fixture['users']['quality'])->postJson($url.'/signature', $action)->assertOk()->json('challenge');
        $this->withCookie(config('session.cookie'), session()->getId());
        $signed = [...$action, 'quality_challenge' => $challenge, 'quality_method' => 'password', 'quality_credential' => self::TEST_PASSWORD];
        if ($verifyChangedReason) {
            $this->postJson($url, [...$signed, 'reason' => '不同的签字理由'])->assertUnprocessable()->assertJsonValidationErrors('quality_challenge');
        }
        $this->post($url, $signed)->assertRedirect()->assertSessionHasNoErrors();
        unset($this->defaultCookies[config('session.cookie')]);
    }

    private function launchConfiguredInspection(string $mode, bool $parallel = false): array
    {
        $this->travelTo(now()->startOfSecond());
        $role = $this->fixture['users'];
        [$label, $production] = $this->fixture['stations'];
        $this->asActor($role['engineer']);
        $design = $this->design();
        $this->post('/operator/standard-actions', ['code' => 'SYNTHETIC-TEST', 'name' => '压力检验', 'kind' => 'device_test'])->assertSessionHasNoErrors();
        $test = DB::table('execution_action_versions')->latest('id')->value('id');
        $this->post('/operator/standard-actions', ['code' => 'SYNTHETIC-EXIT', 'name' => '完工', 'kind' => 'finish_step'])->assertSessionHasNoErrors();
        $finish = DB::table('execution_action_versions')->latest('id')->value('id');
        $design['steps'][1]['number'] = 80;
        $design['steps'][] = ['id' => 'inspection', 'name' => '压力检验', 'number' => 20, 'responsible' => '检验岗',
            'station_id' => $production->id, 'actions' => [['id' => 'pressure_test', 'action_version_id' => $test,
                'test_report' => ['mode' => 'device', 'min_reports' => 2, 'measurements' => [['id' => '压力', 'unit' => 'MPa', 'min' => 1]]]]],
            'quality_disposition' => ['mode' => $mode, ...($mode === 'rework_retest' ? ['target_step_id' => 'assembly'] : [])]];
        $design['steps'][] = ['id' => 'downstream', 'name' => '后续工序', 'number' => 5, 'responsible' => '成品岗', 'station_id' => $production->id,
            'actions' => [['id' => 'downstream_finish', 'action_version_id' => $finish]]];
        $design['graph'] = ['version' => 1, 'edges' => [
            ['from' => 'label', 'to' => 'assembly'], ['from' => 'assembly', 'to' => 'inspection'], ['from' => 'inspection', 'to' => 'downstream'],
        ]];
        if ($parallel) {
            $extraTest = [...$design['steps'][2], 'id' => 'inspection_parallel', 'name' => '并行压力检验', 'number' => 21];
            $extraTest['actions'][0]['id'] = 'pressure_parallel';
            $design['steps'][] = $extraTest;
            $design['graph']['edges'][] = ['from' => 'assembly', 'to' => 'inspection_parallel'];
            $design['graph']['edges'][] = ['from' => 'inspection_parallel', 'to' => 'downstream'];
        }
        $this->save($design);
        $approval = ['token' => $this->draft()->edit_token, 'fingerprint' => $this->inspection()['fingerprint']];
        $this->asActor($role['quality'])->post($this->url.'/approve', $approval)->assertSessionHasNoErrors();
        $this->asActor($role['engineer'])->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasNoErrors();
        $this->openOrder('CONFIGURED-INSPECTION');
        $order = WorkOrder::where('order_no', 'CONFIGURED-INSPECTION')->sole();
        $plan = Execution::plan($order->execution_release_id);

        foreach ([$label, $production] as $station) {
            foreach ([$role['operator'], $role['tester'], $role['quality']] as $person) {
                DB::table('execution_qualifications')->insert(['user_id' => $person->id, 'workstation_id' => $station->id,
                    'assigned_by' => $role['supervisor']->id, 'approved_by' => $role['engineer']->id, 'valid_until' => today()->addMonth()]);
            }
        }
        $material = $this->fixture['material'];
        $material->update(['stock_quantity' => 2]);
        $lot = MaterialLot::factory()->create(['material_id' => $material->id, 'warehouse_id' => $this->fixture['line']->warehouse_id,
            'quantity_received' => 2, 'unit_of_measure' => $material->unit_of_measure, 'extra_data' => ['revision' => 'A']]);
        WarehouseStock::factory()->create(['warehouse_id' => $lot->warehouse_id, 'material_id' => $material->id, 'material_lot_id' => $lot->id,
            'quantity' => 2, 'unit_of_measure' => $lot->unit_of_measure]);
        $root = '/operator/execution/';
        $transfer = ['order_id' => $order->id, 'lot' => $lot->lot_number, 'quantity' => 2];
        $this->asActor($role['receiving'])->post($root.'dispatch-material', [...$transfer, 'reference' => 'SYNTHETIC-INSPECTION-ISSUE'])
            ->assertSessionHasNoErrors();
        $this->asActor($role['operator'])->post($root.'sign-material', [...$transfer, 'transfer_id' => DB::table('execution_transfers')->value('id')])
            ->assertSessionHasNoErrors();
        $sn = 'CONFIGURED-TEST-SN';
        $this->post($root.'launch', ['order_id' => $order->id, 'station_id' => $label->id, 'sn' => $sn, 'request_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $unit = SerialUnit::findByIdentifier($sn);
        $this->post($root.'unit-label/'.$unit->id.'/confirm', ['scan' => $sn, 'station_id' => $label->id])->assertSessionHasNoErrors();
        $this->post($root.'finish', ['serial' => $sn, 'station_id' => $label->id, 'number' => 1, 'checks' => []])->assertSessionHasNoErrors();
        $assembly = ['serial' => $sn, 'station_id' => $production->id, 'number' => 80];
        $this->post($root.'bind', [...$assembly, 'lot' => $lot->lot_number, 'quantity' => 2])->assertSessionHasNoErrors();
        $this->post($root.'finish', [...$assembly, 'checks' => []])->assertSessionHasNoErrors();

        return [$unit, $plan];
    }

    private function openConfiguredTest(array $data): string
    {
        $this->asActor($this->fixture['users']['tester'])->post('/operator/execution/test-reports/tasks', $data)
            ->assertRedirect()->assertSessionHasNoErrors();

        return DB::table('execution_test_tasks')->where('step_no', $data['number'])->orderByDesc('cycle')->value('id');
    }

    private function configuredTestReport(string $task, string $run, string $verdict, float $value): array
    {
        return ['task_id' => $task, 'run_id' => $run, 'station' => $this->fixture['stations'][1]->code,
            'verdict' => $verdict, 'ended_at' => now()->toIso8601String(),
            'steps' => [['id' => 'pressure', 'measurements' => [['name' => '压力', 'unit' => 'MPa', 'value' => $value]]]]];
    }

    public function test_engineer_can_publish_a_second_products_trial_route_without_erp_and_reuse_approved_content(): void
    {
        $engineer = $this->fixture['users']['engineer'];
        $quality = $this->fixture['users']['quality'];
        $this->asActor($engineer);
        $this->get('/operator/standard-actions')->assertInertia(fn (AssertableInertia $page) => $page->component('operator/routing/Actions'));
        $this->get('/operator/product-routes')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('operator/routing/Routes')->has('revisions', 3));
        $design = $this->design();
        $this->save($design);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasErrors('execution');

        // Quality users review the same draft. Engineering users cannot sign it.
        $inspection = $this->inspection();
        $approval = ['token' => $this->draft()->edit_token, 'fingerprint' => $inspection['fingerprint']];
        $this->post($this->url.'/approve', $approval)->assertForbidden();
        $this->asActor($quality)->post($this->url.'/approve', $approval)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($quality->id, $this->draft()->quality_by);
        $this->assertSame($engineer->id, $this->draft()->edited_by);
        $this->assertTrue($this->inspection()['reviewed']);
        $this->asActor($engineer)->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect($this->url.'?version=1')->assertSessionHasNoErrors();

        $this->openOrder('ROUTE-V1');
        $first = WorkOrder::where('order_no', 'ROUTE-V1')->sole();
        $plan = Execution::plan($first->execution_release_id);
        $this->assertSame('trial', $plan['bom_source']);
        $this->assertNull($plan['erp_ref']);
        $this->assertSame('TRIAL-ALPHA', $plan['bom_ref']);
        $this->assertSame('unit_label_confirm', $plan['steps'][0]['actions'][0]['kind']);
        $this->assertSame($design['steps'][1]['actions'][0]['action_version_id'], $plan['steps'][1]['actions'][0]['action_version_id']);
        $this->assertSame('PRESS-01', $plan['steps'][1]['actions'][0]['code']);
        $this->assertSame(2, $plan['steps'][1]['bom_lines'][0]['qty']);
        $this->assertDatabaseMissing('execution_boms', ['product_revision_id' => $this->revision->id]);

        $this->asActor($engineer);
        $this->post($this->url.'/draft', ['version' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $copy = RouteDesignService::definition($this->draft());
        $copy['title'] = '版面调整';
        $copy['steps'][1]['name'] = '装配（编辑版）';
        $installed = DB::table('execution_action_versions')->where('id', $copy['steps'][1]['actions'][0]['action_version_id'])->first();
        $this->post('/operator/standard-actions/'.$installed->process_segment_id, [
            'code' => 'PRESS-01', 'name' => '扫码安装（用词调整）', 'kind' => 'material_bind',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $copy['steps'][1]['actions'][0]['action_version_id'] = DB::table('execution_action_versions')->latest('id')->value('id');
        $this->save($copy);
        $this->assertTrue($this->inspection()['from_previous']);

        // A queued order still uses the currently published route while the draft is open.
        $this->openOrder('ROUTE-BEFORE-V2');
        $before = WorkOrder::where('order_no', 'ROUTE-BEFORE-V2')->sole();
        $this->assertSame(1, Execution::plan($before->execution_release_id)['route_version']);
        $this->asActor($engineer)->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect($this->url.'?version=2')->assertSessionHasNoErrors();
        $this->openOrder('ROUTE-V2');
        $second = WorkOrder::where('order_no', 'ROUTE-V2')->sole();
        $newPlan = Execution::plan($second->execution_release_id);
        $this->assertSame(2, $newPlan['route_version']);
        $this->assertSame($copy['steps'][1]['actions'][0]['action_version_id'], $newPlan['steps'][1]['actions'][0]['action_version_id']);
        $this->assertSame($plan, Execution::plan($first->execution_release_id));
        $this->assertSame('装配（编辑版）', $second->process_snapshot['steps'][1]['name']);

        $this->asActor($engineer)->post($this->url.'/draft', ['version' => 2])->assertRedirect();
        $copy['fqc'] = ['放行限值变更'];
        $this->save($copy);
        $this->assertFalse($this->inspection()['reviewed']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasErrors('execution');
    }

    public function test_drafts_can_be_incomplete_but_reject_late_label_cycles_and_stale_reviews_at_publication(): void
    {
        $this->asActor($this->fixture['users']['engineer']);
        $valid = $this->design();
        $this->save(['source' => 'trial', 'steps' => []]);
        $this->assertNotEmpty($this->inspection()['errors']);

        $reversed = $valid;
        $reversed['steps'][0]['actions'] = [$valid['steps'][1]['actions'][0], $valid['steps'][0]['actions'][0]];
        $reversed['steps'][0]['actions'][0]['depends_on'] = [];
        $this->save($reversed);
        $this->assertStringContainsString('首次贴码回扫', $this->inspection()['errors'][0]);

        $cycle = $valid;
        $cycle['steps'][0]['depends_on'] = ['assembly'];
        $cycle['steps'][1]['depends_on'] = ['label'];
        $this->save($cycle);
        $this->assertStringContainsString('工序依赖', $this->inspection()['errors'][0]);

        $sameStepCycle = $valid;
        $sameStepCycle['steps'][0]['actions'][0]['depends_on'] = ['scan_install'];
        $sameStepCycle['steps'][0]['actions'][] = ['id' => 'scan_install', 'action_version_id' => $valid['steps'][1]['actions'][0]['action_version_id']];
        $this->save($sameStepCycle);
        $this->assertStringContainsString('动作依赖', $this->inspection()['errors'][0]);

        $this->save($valid);
        $old = $this->draft()->edit_token;
        $fingerprint = $this->inspection()['fingerprint'];
        $valid['fqc'][] = '新增放行检查';
        $this->save($valid);
        $this->asActor($this->fixture['users']['quality'])
            ->post($this->url.'/approve', ['token' => $old, 'fingerprint' => $fingerprint])->assertSessionHasErrors('execution');
        $this->post($this->url.'/approve', ['token' => $this->draft()->edit_token, 'fingerprint' => $fingerprint])->assertSessionHasErrors('execution');
    }

    public function test_capability_route_uses_selected_lines_workstations(): void
    {
        $capability = WorkstationType::factory()->create(['is_active' => true]);
        foreach ($this->fixture['stations'] as $station) {
            $station->update(['workstation_type_id' => $capability->id]);
        }
        $line = Line::factory()->create(['is_active' => true]);
        $target = Workstation::factory()->create(['line_id' => $line->id, 'workstation_type_id' => $capability->id, 'is_active' => true]);
        $this->fixture['users']['pmc']->lines()->attach($line);
        $this->asActor($this->fixture['users']['engineer']);
        $design = $this->design();
        foreach ($design['steps'] as &$step) {
            $step['capability_id'] = $capability->id;
        }
        unset($step);
        $this->save($design);
        $approval = ['token' => $this->draft()->edit_token, 'fingerprint' => $this->inspection()['fingerprint']];
        $this->asActor($this->fixture['users']['quality'])->post($this->url.'/approve', $approval)->assertRedirect()->assertSessionHasNoErrors();
        $this->asActor($this->fixture['users']['engineer'])->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->openOrder('ROUTE-CROSS-LINE', $line->id);
        $order = WorkOrder::where('order_no', 'ROUTE-CROSS-LINE')->sole();
        $plan = Execution::plan($order->execution_release_id);
        $this->assertSame([$target->id], $plan['steps'][0]['stations']);
        $this->assertSame($target->id, $order->process_snapshot['steps'][1]['workstation_id']);

        $split = ['order_no' => 'ROUTE-TWO-LINES', 'revision_id' => $this->revision->id, 'splits' => [
            ['line_id' => $this->fixture['line']->id, 'quantity' => 2], ['line_id' => $line->id, 'quantity' => 4],
        ]];
        $this->post('/operator/execution/create-order', $split)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/operator/execution/create-order', $split)->assertRedirect()->assertSessionHasNoErrors();
        $group = DB::table('execution_order_groups')->where('reference', 'ROUTE-TWO-LINES')->sole();
        $orders = WorkOrder::where('execution_order_group_id', $group->id)->get()->keyBy('line_id');
        $this->assertCount(2, $orders);
        $original = $orders->get($this->fixture['line']->id);
        $secondary = $orders->get($line->id);
        $this->assertSame(2, (int) $original->planned_qty);
        $this->assertSame(4, (int) $secondary->planned_qty);
        $this->assertEqualsCanonicalizing(array_map(fn ($station) => $station->id, $this->fixture['stations']),
            Execution::plan($original->execution_release_id)['steps'][0]['stations']);
        $this->assertSame([$target->id], Execution::plan($secondary->execution_release_id)['steps'][0]['stations']);
    }

    public function test_published_second_station_label_waits_for_order_preparation_and_gates_material_binding(): void
    {
        $this->seed(\Database\Seeders\LabelTemplatesSeeder::class);
        $roles = $this->fixture['users'];
        [$first, $defaultLabelStation] = $this->fixture['stations'];
        $capability = WorkstationType::factory()->create(['is_active' => true]);
        $defaultLabelStation->update(['workstation_type_id' => $capability->id]);
        $labelStation = Workstation::factory()->create([
            'line_id' => $first->line_id, 'workstation_type_id' => $capability->id, 'is_active' => true,
        ]);
        foreach ([$first, $defaultLabelStation, $labelStation] as $station) {
            foreach ([$roles['operator'], $roles['fqc']] as $person) {
                DB::table('execution_qualifications')->insert([
                    'user_id' => $person->id, 'workstation_id' => $station->id, 'assigned_by' => $roles['supervisor']->id,
                    'approved_by' => $roles['engineer']->id, 'valid_until' => today()->addMonth(),
                ]);
            }
        }

        $this->asActor($roles['engineer']);
        $design = $this->design();
        $this->post('/operator/standard-actions', [
            'code' => 'PREP-01', 'name' => '核对工单准备', 'kind' => 'order_preparation', 'parameters' => ['text' => '核对工装和文件'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $preparationVersion = DB::table('execution_action_versions')->latest('id')->value('id');
        $label = $design['steps'][0]['actions'][0] + ['depends_on' => ['prepare_label_bench']];
        $install = $design['steps'][1]['actions'][0];
        $design['steps'][0]['name'] = '工装与文件准备';
        $design['steps'][0]['actions'] = [['id' => 'prepare_tools', 'action_version_id' => $preparationVersion]];
        $design['steps'][1]['capability_id'] = $capability->id;
        $design['steps'][1]['actions'] = [
            ['id' => 'prepare_label_bench', 'action_version_id' => $preparationVersion, 'depends_on' => ['prepare_tools']],
            $label, $install,
        ];
        $this->post('/operator/standard-actions', [
            'code' => 'EXIT-01', 'name' => '成品确认', 'kind' => 'finish_step',
        ])->assertSessionHasNoErrors();
        $design['steps'][] = [
            'id' => 'final_station', 'number' => 3, 'name' => '成品确认', 'responsible' => '成品岗',
            'capability_id' => $capability->id, 'depends_on' => ['assembly'],
            'actions' => [['id' => 'finish_unit', 'action_version_id' => DB::table('execution_action_versions')->latest('id')->value('id')]],
        ];
        $earlyInspection = $design;
        $earlyInspection['steps'][0]['ipqc_every'] = 1;
        $this->save($earlyInspection);
        $this->assertStringContainsString('逐台巡检', $this->inspection()['errors'][0]);
        $this->save($design);
        $approval = ['token' => $this->draft()->edit_token, 'fingerprint' => $this->inspection()['fingerprint']];
        $this->asActor($roles['quality'])->post($this->url.'/approve', $approval)->assertSessionHasNoErrors();
        $this->asActor($roles['engineer'])->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasNoErrors();

        $this->openOrder('ROUTE-SECOND-LABEL');
        $order = WorkOrder::where('order_no', 'ROUTE-SECOND-LABEL')->sole();
        $plan = Execution::plan($order->execution_release_id);
        $this->assertSame([1, 2, 3], array_column($plan['steps'], 'number'));
        $this->assertSame([2, 3], array_column(Execution::unitSteps($plan), 'number'));
        $this->assertSame(['order_preparation', 'unit_label_confirm', 'material_bind'], array_column($plan['steps'][1]['actions'], 'kind'));
        $material = $this->fixture['material'];
        $material->update(['stock_quantity' => 2]);
        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id, 'warehouse_id' => $this->fixture['line']->warehouse_id,
            'quantity_received' => 2, 'unit_of_measure' => $material->unit_of_measure, 'extra_data' => ['revision' => 'A'],
        ]);
        WarehouseStock::factory()->create([
            'warehouse_id' => $lot->warehouse_id, 'material_id' => $material->id, 'material_lot_id' => $lot->id,
            'quantity' => 2, 'unit_of_measure' => $lot->unit_of_measure,
        ]);
        $this->asActor($roles['receiving'])->post('/operator/execution/dispatch-material', [
            'order_id' => $order->id, 'lot' => $lot->lot_number, 'quantity' => 2, 'reference' => 'SECOND-STATION-ISSUE',
        ])->assertSessionHasNoErrors();
        $this->asActor($roles['operator'])->post('/operator/execution/sign-material', [
            'order_id' => $order->id, 'lot' => $lot->lot_number, 'quantity' => 2,
            'transfer_id' => DB::table('execution_transfers')->where('work_order_id', $order->id)->value('id'),
        ])->assertSessionHasNoErrors();

        $traveler = '/operator/work-order/'.$order->id.'/traveler';
        $prepareUrl = '/operator/execution/work-orders/'.$order->id.'/preparation';
        $operation = ['release_id' => $order->execution_release_id];
        $launch = ['order_id' => $order->id, 'station_id' => $labelStation->id, 'sn' => 'SECOND-STATION-SN',
            'request_key' => (string) Str::uuid()];
        $this->get($traveler)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('desk.can_launch', false)->where('desk.first.number', 2)
            ->where('desk.pending_preparation.id', 'prepare_tools')->where('desk.preparation_stations', [$first->id]));
        $this->postJson('/operator/execution/launch', $launch)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $secondPrep = [...$operation, 'action_id' => 'prepare_label_bench', 'station_id' => $labelStation->id];
        $this->postJson($prepareUrl, $secondPrep)->assertUnprocessable();
        $firstPrep = [...$operation, 'action_id' => 'prepare_tools', 'station_id' => $first->id];
        $this->postJson($prepareUrl, [...$firstPrep, 'station_id' => $labelStation->id])->assertUnprocessable();
        $this->postJson($prepareUrl, [...$firstPrep, 'release_id' => $order->execution_release_id + 100])->assertUnprocessable();
        $this->from($traveler)->post($prepareUrl, $firstPrep)->assertRedirect($traveler)->assertSessionHasNoErrors();
        $this->from($traveler)->post($prepareUrl, $firstPrep)->assertSessionHasNoErrors();
        $this->postJson('/operator/execution/launch', $launch)->assertUnprocessable();
        $this->from($traveler)->post($prepareUrl, $secondPrep)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('execution_order_preparations', 2);
        $this->assertDatabaseCount('serial_units', 0);
        $this->assertDatabaseCount('execution_cards', 0);
        $this->assertDatabaseCount('execution_station_claims', 0);
        $this->get($traveler)->assertInertia(fn (AssertableInertia $page) => $page->where('desk.can_launch', true)
            ->where('desk.first_stations', [$defaultLabelStation->id, $labelStation->id])->where('desk.pending_preparation', null));
        $this->postJson('/operator/execution/launch', [...$launch, 'station_id' => $first->id])->assertUnprocessable();
        $this->post('/operator/execution/launch', $launch)->assertSessionHasNoErrors();
        $this->post('/operator/execution/launch', $launch)->assertSessionHasNoErrors();
        $unit = SerialUnit::where('work_order_id', $order->id)->sole();
        $card = Execution::card($unit);
        $this->assertSame(2, Execution::nextStep($card, $plan)['number']);
        $this->assertDatabaseCount('execution_station_claims', 0);
        $this->assertDatabaseCount('execution_passes', 0);
        $labelUrl = '/operator/execution/unit-label/'.$unit->id;
        $bind = ['serial' => $launch['sn'], 'station_id' => $labelStation->id, 'lot' => $lot->lot_number, 'quantity' => 2];
        $this->get('/packaging/labels/serial-unit/'.$unit->id.'/pdf')->assertOk();
        $this->postJson('/operator/execution/bind', $bind)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->postJson($labelUrl.'/confirm', ['station_id' => $defaultLabelStation->id, 'scan' => $launch['sn']])->assertUnprocessable();
        $this->postJson($labelUrl.'/confirm', ['station_id' => $labelStation->id, 'scan' => 'ANOTHER-SN'])->assertUnprocessable();
        $this->from($traveler)->post($labelUrl.'/confirm', ['station_id' => $labelStation->id, 'scan' => $launch['sn']])->assertSessionHasNoErrors();
        $this->from($traveler)->post($labelUrl.'/confirm', ['station_id' => $labelStation->id, 'scan' => $launch['sn']])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_station_claims', ['card_id' => $card->id, 'step_no' => 2, 'workstation_id' => $labelStation->id]);
        $this->assertSame(1, $unit->history()->where('parameters->event', 'unit_label_confirmed')->count());
        $this->post('/operator/execution/bind', $bind)->assertSessionHasNoErrors();
        $this->post('/operator/execution/finish', ['serial' => $launch['sn'], 'station_id' => $labelStation->id, 'number' => 2, 'checks' => []])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('execution_passes', ['card_id' => $card->id, 'step_no' => 1]);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'step_no' => 2, 'finished_by' => $roles['operator']->id]);
        $this->assertDatabaseHas('batch_steps', ['batch_id' => $card->batch_id, 'step_number' => 1, 'status' => 'DONE', 'passed_qty' => 0]);
        $this->assertSame(3, Execution::nextStep($card, $plan)['number']);
        $unreadable = ['mode' => 'unreadable', 'station_id' => $defaultLabelStation->id, 'evidence' => '核对产线移交卡与框架号',
            'reason' => '标签磨损无法扫入后序', 'request_key' => (string) Str::uuid()];
        $this->postJson($labelUrl.'/reprint', $unreadable)->assertForbidden();
        $this->asActor($roles['supervisor'])->get($traveler.'?unit='.$unit->id)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('unitLabel.can_verify', true)
                ->where('unitLabel.reprint_stations.unreadable.0.id', $defaultLabelStation->id));
        $this->postJson($labelUrl.'/reprint', [...$unreadable, 'station_id' => $first->id])->assertUnprocessable();
        $reprinted = $this->postJson($labelUrl.'/reprint', $unreadable)->assertOk()->json();
        $this->assertSame($reprinted, $this->postJson($labelUrl.'/reprint', $unreadable)->assertOk()->json());
        $this->assertStringContainsString($launch['sn'], $this->get($reprinted['zpl'])->assertOk()->getContent());
        $this->assertDatabaseMissing('execution_station_claims', ['card_id' => $card->id, 'step_no' => 3]);
        $this->assertSame($launch['sn'], $unit->fresh()->serial_no);
        $this->asActor($roles['operator'])->post('/operator/execution/start', [
            'serial' => $launch['sn'], 'number' => 3, 'station_id' => $defaultLabelStation->id, 'unit_id' => $unit->id, 'time_mode' => 'scan',
        ])->assertSessionHasNoErrors();
        $this->post('/operator/execution/finish', [
            'serial' => $launch['sn'], 'number' => 3, 'station_id' => $defaultLabelStation->id, 'checks' => [],
        ])->assertSessionHasNoErrors();
        $this->assertNull(Execution::nextStep($card, $plan));
    }

    public function test_formal_route_uses_all_erp_bom_rows_and_can_reuse_an_operation_template(): void
    {
        $this->asActor($this->fixture['users']['engineer']);
        $design = $this->design();
        $material = $this->fixture['material'];
        DB::table('execution_boms')->insert([
            'product_revision_id' => $this->revision->id, 'source_ref' => 'ERP-FROZEN-TEST',
            'snapshot_at' => now(), 'materials' => Execution::json([
                ['id' => $material->id, 'code' => $material->code, 'revision' => 'A', 'qty' => 3, 'step' => 1],
            ]),
        ]);
        $design['source'] = 'erp';
        $design['bom'] = [];
        $this->save($design);
        $this->assertStringContainsString('ERP BOM', $this->inspection()['errors'][0]);
        $design['bom'] = [['key' => 'm'.$material->id.'_s1', 'supply_mode' => 'factory_bind', 'step_id' => 'assembly']];

        $this->post($this->url.'/operation-templates', [
            'name' => '通用扫码安装', 'step' => $design['steps'][1],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $view = $this->get($this->nativeUrl().'&version=0')->assertOk()->viewData('page')['props']['routeDesign']['operationTemplates'];
        $this->assertSame('通用扫码安装', $view[0]['name']);
        $this->assertNull($view[0]['step']['station_id']);
        $this->assertSame([], $view[0]['step']['actions'][0]['depends_on']);
        $this->assertSame($design['steps'][1]['actions'][0]['action_version_id'], $view[0]['step']['actions'][0]['action_version_id']);

        $this->save($design);
        $approval = ['token' => $this->draft()->edit_token, 'fingerprint' => $this->inspection()['fingerprint']];
        $this->asActor($this->fixture['users']['quality'])->post($this->url.'/approve', $approval)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->asActor($this->fixture['users']['engineer'])->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->openOrder('ROUTE-ERP');
        $plan = Execution::plan(WorkOrder::where('order_no', 'ROUTE-ERP')->sole()->execution_release_id);
        $this->assertSame('ERP-FROZEN-TEST', $plan['erp_ref']);
        $this->assertSame([['id' => $material->id, 'code' => $material->code, 'revision' => 'A', 'qty' => 3, 'step' => 2, 'supply_mode' => 'factory_bind']], $plan['bom']);
    }

    public function test_basic_trial_can_start_without_quality_signoff_but_added_or_removed_test_controls_require_it(): void
    {
        $engineer = $this->fixture['users']['engineer'];
        $quality = $this->fixture['users']['quality'];
        $this->asActor($engineer);
        $design = $this->design();
        unset($design['fqc']);
        $this->save($design);
        $inspection = $this->inspection();
        $this->assertFalse($inspection['requires_quality']);
        $this->assertTrue($inspection['may_publish']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertRedirect($this->url.'?version=1');
        $this->assertNull(RouteDesignService::latest($this->revision->id)->quality_by);
        $this->openOrder('TRIAL-WITHOUT-REVIEW');
        $order = WorkOrder::where('order_no', 'TRIAL-WITHOUT-REVIEW')->sole();
        $this->assertSame(WorkOrder::STATUS_ACCEPTED, $order->status);
        $this->assertSame([], Execution::plan($order->execution_release_id)['fqc']);

        $this->asActor($engineer);
        $this->post('/operator/standard-actions', [
            'code' => 'TRIAL-TEST', 'name' => '试制台检验', 'kind' => 'device_test',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $testId = DB::table('execution_action_versions')->latest('id')->value('id');
        $this->post($this->url.'/draft', ['version' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $design['steps'][1]['actions'][] = ['id' => 'trial_test', 'action_version_id' => $testId, 'depends_on' => ['scan_install']];
        $this->save($design);
        $inspection = $this->inspection();
        $this->assertTrue($inspection['requires_quality']);
        $this->assertFalse($inspection['may_publish']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasErrors('execution');
        $approval = ['token' => $this->draft()->edit_token, 'fingerprint' => $inspection['fingerprint']];
        $this->asActor($quality)->post($this->url.'/approve', $approval)->assertRedirect()->assertSessionHasNoErrors();
        $this->asActor($engineer)->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertRedirect($this->url.'?version=2');
        $this->assertSame($quality->id, RouteDesignService::latest($this->revision->id)->quality_by);

        $this->post($this->url.'/draft', ['version' => 2])->assertRedirect()->assertSessionHasNoErrors();
        $design['steps'][1]['name'] = '装配（重新排版）';
        $design['notes'] = '更新版面备注。';
        $this->save($design);
        $this->assertTrue($this->inspection()['from_previous']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertRedirect($this->url.'?version=3');
        $this->assertSame($quality->id, RouteDesignService::latest($this->revision->id)->quality_by);

        $this->post($this->url.'/draft', ['version' => 3])->assertRedirect()->assertSessionHasNoErrors();
        array_pop($design['steps'][1]['actions']);
        $this->save($design);
        $this->assertTrue($this->inspection()['requires_quality']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasErrors('execution');
    }

    public function test_route_freezes_tenant_craft_by_id_and_keeps_unrestricted_steps_compatible(): void
    {
        $engineer = $this->fixture['users']['engineer'];
        $supervisor = $this->fixture['users']['supervisor'];
        $this->asActor($supervisor)->post('/operator/execution/create-craft', ['name' => '电气装配'])->assertSessionHasNoErrors();
        $craft = DB::table('execution_crafts')->value('id');
        $foreignCraft = DB::table('execution_crafts')->insertGetId(['tenant_key' => 123456, 'name' => '跨组织工种',
            'created_by' => $supervisor->id, 'created_at' => now()]);

        $this->asActor($engineer);
        $design = $this->design();
        unset($design['fqc']);
        $design['steps'][1]['craft_id'] = $foreignCraft;
        $this->save($design);
        $this->assertSame(['请选择本组织内的作业工种。'], $this->inspection()['errors']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasErrors('execution');

        $design['steps'][1]['craft_id'] = $craft;
        $this->save($design);
        $this->get($this->nativeUrl().'&version=0')->assertInertia(fn (AssertableInertia $page) => $page->has('routeDesign.crafts', 1)
            ->where('routeDesign.crafts.0.name', '电气装配')->where('routeDesign.draft.design.steps.1.craft_id', $craft)->etc());
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect($this->url.'?version=1')->assertSessionHasNoErrors();
        $this->openOrder('ROUTE-CRAFT');
        $order = WorkOrder::where('order_no', 'ROUTE-CRAFT')->sole();
        $steps = Execution::plan($order->execution_release_id)['steps'];
        $this->assertArrayNotHasKey('craft_id', $steps[0]);
        $this->assertSame($craft, $steps[1]['craft_id']);
        $this->assertSame('电气装配', $steps[1]['craft_name']);
        $this->assertSame('装配岗位', $steps[1]['traveler']['responsible']);
    }

    private function asActor(User $user): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    public function test_engineer_can_create_a_native_template_and_explicitly_associate_a_draft_revision(): void
    {
        $product = ProductType::factory()->create();
        $otherProduct = ProductType::factory()->create();
        $revision = ProductRevision::factory()->create(['product_type_id' => $product->id]);
        $otherRevision = ProductRevision::factory()->create(['product_type_id' => $otherProduct->id]);
        $legacy = ProcessTemplate::factory()->withSteps(1)->create(['product_type_id' => $product->id, 'version' => 3]);
        $base = '/admin/product-types/'.$product->id;
        $templates = $base.'/process-templates';
        $engineer = $this->fixture['users']['engineer'];
        $this->assertFalse($engineer->hasRole('Admin'));
        $this->asActor($engineer)->get($base)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canCreateTemplate', true)->where('canManageProducts', false)
            ->where('unassignedRevisions.0.id', $revision->id));
        $this->get($templates.'/create')->assertOk();
        $this->post($templates, ['name' => '原生新模板', 'is_active' => false])->assertRedirect()->assertSessionHasNoErrors();
        $template = $product->processTemplates()->where('name', '原生新模板')->sole();
        $this->assertSame(4, $template->version);
        $this->assertFalse($template->is_active);
        $this->assertNull($revision->fresh()->process_template_id);
        $link = $templates.'/'.$template->id;
        $selected = NativeProcessRouting::url($template, $revision->id);
        $associate = '/revisions/'.$revision->id.'/associate';
        $this->post($link.'/revisions/'.$otherRevision->id.'/associate')->assertNotFound();
        $this->post($link.$associate)->assertRedirect($selected)->assertSessionHasNoErrors();
        $this->postJson($templates.'/'.$legacy->id.$associate)->assertUnprocessable();
        $this->post($link.'/revisions/'.$revision->id.'/release')->assertRedirect($selected)->assertSessionHasNoErrors();
        $this->post($link.'/routing/'.$revision->id.'/draft', ['section' => 'workstations'])
            ->assertRedirect($selected.'&version=0&section=workstations')->assertSessionHasNoErrors();
        $this->get($selected)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('routeDesign.engineer', true)->where('routeDesign.draft.design.steps', []));
        $this->get($base)->assertInertia(fn (AssertableInertia $page) => $page->where('routing.0.is_effective', true));
        $this->assertSame($template->id, $revision->fresh()->process_template_id);
        $this->assertTrue($revision->fresh()->isReleased());
        $this->assertSame(1, $legacy->steps()->count());
        $this->assertSame(2, $product->processTemplates()->count());

        $this->asActor($this->fixture['users']['operator'])->get($selected)->assertForbidden();
        $this->post($link.'/routing/'.$revision->id.'/draft')->assertForbidden();
    }

    public function test_engineer_can_amend_own_legacy_steps_until_controlled_design_starts(): void
    {
        $product = ProductType::factory()->create();
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id]);
        $step = TemplateStep::factory()->create(['process_template_id' => $template->id, 'name' => '旧工序']);
        $snapshot = $template->toSnapshot();
        $existingOrder = WorkOrder::factory()->create([
            'product_type_id' => $product->id,
            'status' => WorkOrder::STATUS_IN_PROGRESS,
            'process_snapshot' => $snapshot,
        ]);
        $foreignTenant = Tenant::factory()->create();
        $foreignProduct = ProductType::factory()->create(['tenant_id' => $foreignTenant->id]);
        $foreignTemplate = ProcessTemplate::factory()->create([
            'product_type_id' => $foreignProduct->id,
            'tenant_id' => $foreignTenant->id,
        ]);
        $foreignLine = Line::factory()->create(['tenant_id' => $foreignTenant->id]);
        $foreignStation = Workstation::factory()->create(['line_id' => $foreignLine->id]);
        $station = $this->fixture['stations'][0];
        $url = NativeProcessRouting::url($template);
        $steps = $url.'/steps';
        $this->asActor($this->fixture['users']['engineer'])->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canEditLegacySteps', true)->where('canDeleteLegacySteps', false)
            ->where('processTemplate.steps.0.name', '旧工序')->where('processTemplate.active_work_order_count', 1));
        $this->postJson(NativeProcessRouting::url($foreignTemplate).'/steps', ['name' => '异组织'])->assertNotFound();
        $this->putJson($steps.'/'.$step->id, ['name' => '异组织工位', 'workstation_id' => $foreignStation->id])
            ->assertUnprocessable()->assertJsonValidationErrors('workstation_id');
        $this->post($steps, ['name' => '新增工序', 'workstation_id' => $station->id])
            ->assertRedirect($url)->assertSessionHasNoErrors();
        $newStep = $template->steps()->where('name', '新增工序')->sole();
        $this->put($steps.'/'.$step->id, ['name' => '更新旧工序', 'workstation_id' => $station->id])
            ->assertRedirect($url)->assertSessionHasNoErrors();
        $this->postJson($steps.'/reorder', ['order' => [$newStep->id]])->assertUnprocessable();
        $this->postJson($steps.'/reorder', ['order' => [$newStep->id, $step->id]])->assertOk();
        $this->assertSame(1, $newStep->fresh()->step_number);
        $this->post($steps.'/'.$newStep->id.'/move-down')->assertRedirect($url)->assertSessionHasNoErrors();
        $this->assertSame(2, $newStep->fresh()->step_number);
        $this->delete($steps.'/'.$step->id)->assertForbidden();
        $this->assertSame($station->id, $step->fresh()->workstation_id);
        $this->assertSame($snapshot, $existingOrder->fresh()->process_snapshot);
        $revision = ProductRevision::factory()->released()->create([
            'product_type_id' => $product->id, 'process_template_id' => $template->id,
        ]);
        $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('canEditLegacySteps', true));
        $this->post($steps, ['name' => '关联后仍可维护'])->assertRedirect($url)->assertSessionHasNoErrors();
        $this->post($url.'/routing/'.$revision->id.'/draft')->assertSessionHasNoErrors();
        $this->postJson($steps, ['name' => '第二份并行工序'])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('canEditLegacySteps', false));
        $this->assertSame($snapshot, $existingOrder->fresh()->process_snapshot);
    }

    public function test_graph_publication_projects_variant_bom_and_preserves_signed_and_frozen_releases(): void
    {
        $engineer = $this->fixture['users']['engineer'];
        $quality = $this->fixture['users']['quality'];
        $this->asActor($engineer);
        $template = $this->revision->processTemplate;
        $native = NativeProcessRouting::url($template);
        $draftUrl = $this->nativeUrl().'&version=0';
        $mutations = $native.'/routing/'.$this->revision->id;
        $legacy = TemplateStep::factory()->create(['process_template_id' => $template->id, 'name' => '旧版工序']);
        $other = ProductRevision::factory()->released()->create([
            'product_type_id' => $this->revision->product_type_id, 'process_template_id' => $template->id, 'revision_code' => 'ZZ-OTHER',
        ]);
        $this->get($native)->assertInertia(fn (AssertableInertia $page) => $page->where('selectedRevision', null)
            ->has('routeRevisions', 2)->where('processTemplate.steps.0.name', '旧版工序'));
        $this->post($mutations.'/draft')->assertRedirect($draftUrl)->assertSessionHasNoErrors();
        $design = $this->graphDesign(start: false);
        $this->put($mutations.'/draft', ['token' => $this->draft()->edit_token, 'design' => $design])
            ->assertRedirect($draftUrl)->assertSessionHasNoErrors();
        $this->get('/admin/product-types/'.$template->product_type_id)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('routing.0.step_count', 1)
                ->where('routing.0.view_step_count', 5)->where('routing.0.view_assigned_station_count', 5)
                ->where('routing.0.draft_step_count', 5)->where('routing.0.draft_assigned_station_count', 5)
                ->where('productType.process_templates.0.steps_count', null));
        $inspection = $this->inspection();
        $this->assertTrue($inspection['requires_quality']);
        $this->assertFalse($inspection['may_publish']);
        $this->asActor($quality)->post($mutations.'/approve', [
            'token' => $this->draft()->edit_token, 'fingerprint' => $inspection['fingerprint'],
        ])->assertRedirect($draftUrl)->assertSessionHasNoErrors();
        $this->asActor($engineer)->post($mutations.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect($this->nativeUrl().'&version=1')->assertSessionHasNoErrors();
        $this->get($this->url.'?version=1')->assertRedirect($this->nativeUrl().'&version=1');
        $this->get($this->nativeUrl().'&version=1')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/process-templates/Show')->where('processTemplate.route_version', 1)
            ->where('processTemplate.version', $template->version)->has('processTemplate.steps', 4)
            ->where('processTemplate.steps.0.workstation_id', $this->fixture['stations'][0]->id)
            ->where('processTemplate.legacy_steps.0.id', $legacy->id)->where('canEditLegacySteps', false));
        $this->get($native.'?revision='.$other->id.'&version=1')->assertNotFound();
        $this->get($native.'?revision='.$other->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('processTemplate.route_version', null)->where('processTemplate.steps.0.id', $legacy->id));
        $this->asActor(User::factory()->create()->assignRole('Admin'))
            ->postJson($native.'/steps', ['name' => '第二套编辑入口'])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->openOrder('GRAPH-V1');
        $first = WorkOrder::where('order_no', 'GRAPH-V1')->sole();
        $baseline = Execution::plan($first->execution_release_id);
        $steps = array_column($baseline['steps'], null, 'id');
        $this->assertSame(1, $baseline['graph']['version']);
        $this->assertSame('basic', $baseline['graph']['selection']['package']);
        $this->assertSame(30, $baseline['steps'][0]['number']);
        $this->assertSame(['assembly', 'side'], $steps['join']['depends_on']);
        $this->assertArrayNotHasKey('heat', $steps);
        $this->assertSame([20], array_column($baseline['bom'], 'step'));
        $this->assertSame($baseline['graph'], $first->process_snapshot['graph']);
        $this->assertSame([20], array_column($first->process_snapshot['bom'], 'step_number'));

        $this->asActor($engineer)->post($this->url.'/draft', ['version' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $design['graph']['positions']['join'] = ['x' => 700, 'y' => -120];
        $design['graph']['edges'] = array_reverse($design['graph']['edges']);
        $design['steps'] = array_reverse($design['steps']);
        $this->save($design);
        $this->assertTrue($this->inspection()['from_previous']);
        $this->assertSame($inspection['fingerprint'], $this->inspection()['fingerprint']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect($this->url.'?version=2')->assertSessionHasNoErrors();

        $this->post($this->url.'/draft', ['version' => 2])->assertRedirect()->assertSessionHasNoErrors();
        $design['graph']['options'][0]['selected'] = 'heated';
        $this->save($design);
        $inspection = $this->inspection();
        $this->assertFalse($inspection['reviewed']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasErrors('execution');
        $this->asActor($quality)->post($this->url.'/approve', [
            'token' => $this->draft()->edit_token, 'fingerprint' => $inspection['fingerprint'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->asActor($engineer)->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect($this->url.'?version=3')->assertSessionHasNoErrors();
        $this->openOrder('GRAPH-V3');
        $third = WorkOrder::where('order_no', 'GRAPH-V3')->sole();
        $current = Execution::plan($third->execution_release_id);
        $this->assertSame('heated', $current['graph']['selection']['package']);
        $this->asActor($engineer)->get($this->nativeUrl())->assertInertia(fn (AssertableInertia $page) => $page
            ->where('processTemplate.route_version', 3)->has('processTemplate.steps', 5));
        $this->get($this->nativeUrl().'&version=1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('processTemplate.route_version', 1)->has('processTemplate.steps', 4));
        $this->assertSame(['assembly', 'heat'], array_column($current['steps'], null, 'id')['join']['depends_on']);
        $this->assertSame([8, 20], array_column($current['bom'], 'step'));
        $this->assertSame($baseline, Execution::plan($first->execution_release_id));
    }

    public function test_graph_rejects_cycles_dangling_edges_identity_bypasses_and_missing_choices(): void
    {
        $this->asActor($this->fixture['users']['engineer']);
        $design = $this->graphDesign();

        $invalid = $design;
        $invalid['graph']['edges'][] = ['from' => 'join', 'to' => 'label'];
        $this->save($invalid);
        $this->assertStringContainsString('循环连线', $this->inspection()['errors'][0]);

        $invalid = $design;
        $invalid['graph']['edges'][] = ['from' => 'removed', 'to' => 'join'];
        $this->save($invalid);
        $this->assertStringContainsString('removed → join', $this->inspection()['errors'][0]);

        $invalid = $design;
        $invalid['graph']['edges'] = array_values(array_filter($invalid['graph']['edges'], fn ($edge) => $edge['to'] !== 'side'));
        $this->save($invalid);
        $this->assertStringContainsString('每条进入路径都须先完成首次贴码回扫', $this->inspection()['errors'][0]);

        $invalid = $design;
        $invalid['graph']['conditions'][] = ['step_id' => 'label', 'option' => 'package', 'equals' => 'basic'];
        $this->save($invalid);
        $this->assertStringContainsString('首次贴码回扫必须对全部产品选配生效', $this->inspection()['errors'][0]);

        $invalid = $design;
        $invalid['graph']['options'][0]['selected'] = 'missing';
        $this->save($invalid);
        $this->assertStringContainsString('选择本版本使用的有效值', $this->inspection()['errors'][0]);

        $invalid = $design;
        $invalid['steps'][0]['actions'][0]['depends_on'] = ['side_check'];
        $this->save($invalid);
        $this->assertStringContainsString('沿连线可达的前置工序', $this->inspection()['errors'][0]);
    }

    public function test_erp_graph_cannot_omit_a_published_material_from_an_inactive_step(): void
    {
        $this->asActor($this->fixture['users']['engineer']);
        $design = $this->graphDesign();
        $material = $this->fixture['material'];
        DB::table('execution_boms')->insert([
            'product_revision_id' => $this->revision->id, 'source_ref' => 'SYNTHETIC-ERP-1',
            'snapshot_at' => now(),
            'materials' => Execution::json([
                ['id' => $material->id, 'code' => $material->code, 'qty' => 2, 'revision' => 'A', 'step' => 20],
                ['id' => $material->id, 'code' => $material->code, 'qty' => 1, 'revision' => 'A', 'step' => 8],
            ]),
        ]);
        $design['source'] = 'erp';
        $design['bom'] = [
            ['key' => 'm'.$material->id.'_s20', 'supply_mode' => 'factory_bind', 'step_id' => 'assembly'],
            ['key' => 'm'.$material->id.'_s8', 'supply_mode' => 'factory_bind', 'step_id' => 'heat'],
        ];
        $this->save($design);
        $this->assertStringContainsString('工序 8 的必用 ERP 物料 '.$material->code, $this->inspection()['errors'][0]);

        $design['graph']['options'][0]['selected'] = 'heated';
        $this->save($design);
        $this->assertCount(2, $this->inspection()['frozen']['bom']);
    }

    public function test_packaging_must_follow_all_graph_branches_and_apply_to_every_configuration(): void
    {
        $engineer = $this->fixture['users']['engineer'];
        $this->asActor($engineer);
        $design = $this->graphDesign();
        $pack = app(\App\Services\Execution\StandardActions::class)->add($engineer, [
            'code' => 'GRAPH-PACK', 'name' => '包装', 'kind' => 'pack_to_stock',
        ]);
        $design['steps'][] = [...$design['steps'][2], 'id' => 'pack', 'number' => 5, 'name' => '包装', 'actions' => [
            ['id' => 'pack_finished', 'action_version_id' => $pack],
        ]];
        $design['graph']['edges'][] = ['from' => 'join', 'to' => 'pack'];
        $this->save($design);
        $publishedSteps = $this->inspection()['frozen']['steps'];
        $this->assertSame('pack', array_column($publishedSteps, 'id')[count($publishedSteps) - 1]);

        $parallel = $design;
        $parallel['graph']['edges'] = array_values(array_filter($parallel['graph']['edges'], fn ($edge) => $edge['from'] !== 'assembly'));
        $this->save($parallel);
        $this->assertStringContainsString('全部路线汇合后的独立必作末站', $this->inspection()['errors'][0]);

        $design['graph']['conditions'][] = ['step_id' => 'pack', 'option' => 'package', 'equals' => 'basic'];
        $this->save($design);
        $this->assertStringContainsString('全部路线汇合后的独立必作末站', $this->inspection()['errors'][0]);
    }

    public function test_graph_quality_review_tracks_effective_gates_and_their_upstream_steps(): void
    {
        $engineer = $this->fixture['users']['engineer'];
        $quality = $this->fixture['users']['quality'];
        $this->asActor($engineer);
        $design = $this->graphDesign();
        $actions = app(\App\Services\Execution\StandardActions::class);
        $finish = $actions->add($engineer, ['code' => 'GRAPH-FINISH', 'name' => '工序完工', 'kind' => 'finish_step']);
        $test = $actions->add($engineer, ['code' => 'GRAPH-TEST', 'name' => '设备测试', 'kind' => 'device_test']);
        $design['fqc'] = [];
        $design['steps'][2]['actions'] = [['id' => 'join_finish', 'action_version_id' => $finish]];
        $design['steps'][3]['actions'] = [['id' => 'side_finish', 'action_version_id' => $finish]];
        $design['steps'][] = [...$design['steps'][2], 'id' => 'tail', 'number' => 7, 'name' => '并行收尾', 'actions' => [
            ['id' => 'tail_finish', 'action_version_id' => $finish],
        ]];
        $design['graph']['edges'][] = ['from' => 'label', 'to' => 'tail'];
        $this->save($design);
        $this->assertFalse($this->inspection()['requires_quality']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect($this->url.'?version=1')->assertSessionHasNoErrors();
        $this->assertNull(RouteDesignService::latest($this->revision->id)->quality_by);
        $this->openOrder('GRAPH-WITHOUT-CONTROLS');
        $order = WorkOrder::where('order_no', 'GRAPH-WITHOUT-CONTROLS')->sole();
        $this->assertSame([], Execution::plan($order->execution_release_id)['fqc']);

        $this->asActor($engineer)->post($this->url.'/draft', ['version' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $design['steps'][0]['actions'][] = ['id' => 'assembly_test', 'action_version_id' => $test];
        $this->save($design);
        $inspection = $this->inspection();
        $this->assertTrue($inspection['requires_quality']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasErrors('execution');
        $this->asActor($quality)->post($this->url.'/approve', [
            'token' => $this->draft()->edit_token, 'fingerprint' => $inspection['fingerprint'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->asActor($engineer)->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect($this->url.'?version=2')->assertSessionHasNoErrors();

        $this->post($this->url.'/draft', ['version' => 2])->assertRedirect()->assertSessionHasNoErrors();
        $design['graph']['edges'][5]['from'] = 'assembly';
        $design['graph']['positions']['tail'] = ['x' => 900, 'y' => 300];
        $this->save($design);
        $this->assertTrue($this->inspection()['from_previous']);
        $this->assertSame($inspection['fingerprint'], $this->inspection()['fingerprint']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])
            ->assertRedirect($this->url.'?version=3')->assertSessionHasNoErrors();

        $this->post($this->url.'/draft', ['version' => 3])->assertRedirect()->assertSessionHasNoErrors();
        $changed = $design;
        $changed['graph']['edges'][] = ['from' => 'side', 'to' => 'assembly'];
        $this->save($changed);
        $this->assertFalse($this->inspection()['reviewed']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasErrors('execution');

        array_pop($design['steps'][0]['actions']);
        $this->save($design);
        $this->assertTrue($this->inspection()['requires_quality']);
        $this->post($this->url.'/publish', ['token' => $this->draft()->edit_token])->assertSessionHasErrors('execution');
    }

    private function graphDesign(bool $start = true): array
    {
        $design = $this->design($start);
        $actions = app(\App\Services\Execution\StandardActions::class);
        $engineer = $this->fixture['users']['engineer'];
        $check = $actions->add($engineer, [
            'code' => 'GRAPH-CHECK', 'name' => '工序检查', 'kind' => 'check_item', 'parameters' => ['label' => '完成检查'],
        ]);
        [$label, $assembly] = $design['steps'];
        $label['number'] = 30;
        $assembly['number'] = 20;
        $side = [...$assembly, 'id' => 'side', 'number' => 10, 'name' => '独立检查', 'actions' => [
            ['id' => 'side_check', 'action_version_id' => $check],
        ]];
        $heat = [...$assembly, 'id' => 'heat', 'number' => 8, 'name' => '加热选配', 'actions' => [
            ['id' => 'heat_install', 'action_version_id' => $assembly['actions'][0]['action_version_id']],
        ]];
        $join = [...$side, 'id' => 'join', 'number' => 1, 'name' => '汇合检查', 'actions' => [
            ['id' => 'join_check', 'action_version_id' => $check],
        ]];
        $design['steps'] = [$assembly, $heat, $join, $side, $label];
        $design['bom'][] = [...$design['bom'][0], 'key' => 'bom_heat', 'step_id' => 'heat', 'qty' => 1];
        $design['graph'] = [
            'version' => 1,
            'edges' => [
                ['from' => 'label', 'to' => 'assembly'], ['from' => 'label', 'to' => 'side'],
                ['from' => 'assembly', 'to' => 'join'], ['from' => 'side', 'to' => 'heat'], ['from' => 'heat', 'to' => 'join'],
            ],
            'positions' => ['join' => ['x' => 500, 'y' => 20]],
            'options' => [['id' => 'package', 'label' => '选配包', 'selected' => 'basic', 'values' => [
                ['id' => 'basic', 'label' => '基础版'], ['id' => 'heated', 'label' => '加热版'],
            ]]],
            'conditions' => [['step_id' => 'heat', 'option' => 'package', 'equals' => 'heated']],
        ];

        return $design;
    }

    private function design(bool $start = true): array
    {
        foreach (['LABEL-01' => 'unit_label_confirm', 'PRESS-01' => 'material_bind'] as $code => $kind) {
            $this->post('/operator/standard-actions', ['code' => $code, 'name' => $code, 'kind' => $kind])->assertRedirect()->assertSessionHasNoErrors();
        }
        $actionIds = DB::table('execution_action_versions as v')->join('process_segments as s', 's.id', '=', 'v.process_segment_id')
            ->pluck('v.id', 's.code');
        if ($start) {
            $this->post($this->url.'/draft')->assertRedirect()->assertSessionHasNoErrors();
        }

        return [
            'title' => '台式线束试制', 'source' => 'trial', 'line_id' => $this->fixture['line']->id, 'trial_ref' => 'TRIAL-ALPHA',
            'fqc' => ['外观放行'],
            'steps' => [
                ['id' => 'label', 'number' => 1, 'name' => '贴码', 'responsible' => '上线岗位',
                    'station_id' => $this->fixture['stations'][0]->id, 'actions' => [
                        ['id' => 'confirm_label', 'action_version_id' => $actionIds['LABEL-01']],
                    ]],
                ['id' => 'assembly', 'number' => 2, 'name' => '装配', 'responsible' => '装配岗位',
                    'station_id' => $this->fixture['stations'][1]->id, 'depends_on' => ['label'], 'actions' => [
                        ['id' => 'scan_install', 'action_version_id' => $actionIds['PRESS-01'], 'depends_on' => ['confirm_label']],
                    ]],
            ],
            'bom' => [['key' => 'bom_part', 'id' => $this->fixture['material']->id, 'supply_mode' => 'factory_bind', 'step_id' => 'assembly', 'qty' => 2, 'revision' => 'A']],
        ];
    }

    private function save(array $design): void
    {
        $this->put($this->url.'/draft', ['token' => $this->draft()->edit_token, 'design' => $design])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function draft(): object
    {
        return RouteDesignService::versions($this->revision->id)->where('version', 0)->firstOrFail();
    }

    private function inspection(): array
    {
        return $this->get($this->nativeUrl().'&version=0')->assertOk()->viewData('page')['props']['routeDesign']['inspection'];
    }

    private function nativeUrl(): string
    {
        return NativeProcessRouting::url($this->revision->processTemplate, $this->revision->id);
    }

    private function openOrder(string $order, ?int $line = null): void
    {
        $this->asActor($this->fixture['users']['pmc'])->post('/operator/execution/create-order', [
            'order_no' => $order, 'revision_id' => $this->revision->id,
            'line_id' => $line ?? $this->fixture['line']->id, 'quantity' => 3,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }
}
