<?php

namespace Tests\Feature\Api;

use App\Enums\DowntimeKind;
use App\Models\DowntimeReason;
use App\Models\ExecutionShiftStaffing;
use App\Models\Inspection;
use App\Models\LabelTemplate;
use App\Models\Line;
use App\Models\ProductionDowntime;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionSampleTemplates;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Traceability\ShippedUnitTrace;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesStandaloneModeTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1';

    private const DAY = '2026-12-07';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(10, 0));
    }

    public function test_broadcasting_without_credentials_uses_the_null_driver(): void
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->loadEnvironmentFrom('.env.broadcast-test-unused');
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $driver = $app->make(Illuminate\Contracts\Broadcasting\Factory::class)->connection();
            $driver->broadcast(['test'], 'test-event', []);
            echo get_class($driver);
            PHP;
        $ini = php_ini_loaded_file();
        $php = [PHP_BINARY, ...($ini ? ['-c', $ini] : []), '-r', $script];
        foreach ([false, 'reverb', 'pusher'] as $connection) {
            $process = new Process($php, base_path(), [
                'BROADCAST_CONNECTION' => $connection,
                'REVERB_APP_ID' => false, 'REVERB_APP_KEY' => false, 'REVERB_APP_SECRET' => false, 'REVERB_HOST' => false,
                'PUSHER_APP_ID' => false, 'PUSHER_APP_KEY' => false, 'PUSHER_APP_SECRET' => false,
            ]);
            $process->mustRun();
            $this->assertSame(\Illuminate\Broadcasting\Broadcasters\NullBroadcaster::class, $process->getOutput());
            $this->assertSame('', $process->getErrorOutput());
        }
    }

    public function test_wallboard_staffing_and_json_import_keep_each_installation_separate(): void
    {
        $tenant = Tenant::findOrFail(1);
        $standalone = Line::factory()->create(['tenant_id' => null, 'code' => 'STANDALONE']);
        $company = Line::factory()->create(['tenant_id' => $tenant->id, 'code' => 'COMPANY']);
        $admin = User::factory()->admin()->create(['tenant_id' => null]);
        $supervisor = User::factory()->create(['tenant_id' => null])->assignRole('Operator');
        $supervisor->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $supervisor->lines()->attach($standalone);
        $companyAdmin = User::factory()->admin()->create(['tenant_id' => $tenant->id]);
        foreach ([$admin, $companyAdmin] as $actor) {
            $actor->givePermissionTo(Execution::SUPERVISE);
        }
        $path = self::API.'/wallboard';
        $staffing = $path.'/staffing';
        $input = ['business_date' => self::DAY, 'crew_multiplier' => '1.250', 'planned_headcount' => 8,
            'actual_headcount' => 8, 'target_output' => 6];
        $version = $this->signInAs($supervisor)->putJson($staffing, [...$input, 'line_id' => $standalone->id], $this->idempotencyKey())
            ->assertCreated()->assertJsonPath('data.headcount', 8)->json('data.version');

        $this->signInAs($companyAdmin)->putJson($staffing, [...$input, 'line_id' => $company->id], $this->idempotencyKey())->assertCreated();
        $this->putJson($staffing, [...$input, 'line_id' => $standalone->id], $this->idempotencyKey())->assertNotFound();
        $this->getJson($path.'?line_id='.$standalone->id)->assertNotFound();
        $this->getJson($staffing)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.line_id', $company->id);

        $this->signInAs($admin)->getJson(self::API.'/home')->assertOk();
        $this->getJson($path.'?business_date='.self::DAY)->assertOk()->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.lines.0.line.id', $standalone->id)->assertJsonPath('data.lines.0.staffing.headcount', 8);
        $this->getJson($path.'?line_id='.$company->id)->assertNotFound();
        $this->putJson($staffing, [...$input, 'line_id' => $company->id], $this->idempotencyKey())->assertNotFound();

        $template = $this->getJson($staffing.'/export-template?business_date='.self::DAY)
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.shift_name', ExecutionShiftStaffing::DEFAULT_SHIFT)
            ->json();
        $row = [...$template['rows'][0], 'headcount' => 9, 'planned_headcount' => 8, 'target_output' => 6];
        $this->postJson($staffing.'/import-preview', ['模板' => 'execution_shift_staffing', 'version' => 1, '行' => [
            $row, ['产线编码' => $standalone->code, '生产日期' => self::DAY, 'shift_name' => ExecutionShiftStaffing::DEFAULT_SHIFT,
                'headcount' => -1, '班组系数' => 1],
        ]])->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonPath('data.rows.1.errors.actual_headcount.0', '实到人数不能小于 0。');
        $this->postJson($staffing.'/import-preview', [...$template, 'rows' => [[...$row, 'line_code' => $company->code]]])
            ->assertOk()->assertJsonPath('data.can_import', false)->assertJsonPath('data.rows.0.line_id', null);
        $token = $this->postJson($staffing.'/import-preview', [...$template, 'rows' => [$row]])
            ->assertOk()->assertJsonPath('data.can_import', true)->json('data.token');

        $this->signInAs($companyAdmin)->postJson($staffing.'/import', ['token' => $token], $this->idempotencyKey())
            ->assertConflict()->assertJsonPath('code', 'STALE_PREVIEW');
        $updated = $this->signInAs($admin)->postJson($staffing.'/import', ['token' => $token], $this->idempotencyKey())
            ->assertOk()->assertJsonPath('data.updated', 1)->assertJsonPath('data.rows.0.headcount', 9)->json('data.rows.0.version');
        $this->assertGreaterThan($version, $updated);
        $this->putJson($staffing, [...$input, 'line_id' => $standalone->id, 'version' => $version], $this->idempotencyKey())
            ->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
        $this->assertDatabaseHas('execution_shift_staffing', ['tenant_id' => null, 'line_id' => $standalone->id, 'actual_headcount' => 9]);
        $this->assertDatabaseHas('execution_shift_staffing', ['tenant_id' => $tenant->id, 'line_id' => $company->id, 'actual_headcount' => 8]);
    }

    public function test_standalone_engineering_vouchers_and_process_inspections_use_the_existing_workflows(): void
    {
        $fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($fixture);
        $foreignTenant = Tenant::factory()->create();
        $foreignProduct = ProductType::factory()->create(['tenant_id' => $foreignTenant->id]);
        $foreignRevision = ProductRevision::factory()->create(['product_type_id' => $foreignProduct->id]);
        $foreignOrder = WorkOrder::factory()->create(['tenant_id' => $foreignTenant->id]);
        $foreignUnit = SerialUnit::factory()->create(['tenant_id' => $foreignTenant->id, 'work_order_id' => $foreignOrder->id]);
        $foreignOperator = User::factory()->admin()->create(['tenant_id' => $foreignTenant->id]);
        $foreignOperator->givePermissionTo(Execution::OPERATE, Execution::ENGINEER);
        $engineer = $fixture['users']['engineer'];
        $revision = $fixture['revisions']['A'];
        $draftPath = self::API."/engineering/routes/{$fixture['revisions']['B']->id}";
        $this->signInAs($engineer)->postJson($draftPath.'/draft')->assertCreated();
        $this->getJson($draftPath)->assertOk()->assertJsonPath('data.revision.id', $fixture['revisions']['B']->id);
        $this->postJson(self::API."/engineering/routes/{$foreignRevision->id}/draft")->assertNotFound();

        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        ProcessInspectionFixture::publish($fixture, ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['water', 'inspection_sheet', InspectionSampleTemplates::waterRefillUnit()], ['finish', 'finish_step', []]]],
        ]));
        [$order, $lot] = ProcessInspectionFixture::order($fixture, 'STANDALONE-INSPECTION', 2);
        $this->signInAs($engineer)->getJson(self::API."/engineering/routes/{$revision->id}")->assertOk();
        $this->getJson(self::API.'/planning/options')->assertOk()
            ->assertJsonCount(1, 'data.lines')->assertJsonPath('data.lines.0.id', $fixture['line']->id)
            ->assertJsonPath('data.revisions', []);
        $this->postJson(self::API.'/planning/orders')->assertForbidden();
        $this->signInAs($fixture['users']['operator']);

        $vouchers = self::API.'/warehouse/vouchers';
        $request = ['work_order_id' => $order->id, 'lines' => [['material_id' => $lot->material_id, 'quantity' => '1.000']]];
        $voucher = $this->postJson($vouchers, $request)->assertCreated()->assertJsonPath('data.voucher_type', 'production_request')->json('data.id');
        $this->postJson($vouchers, [...$request, 'work_order_id' => $foreignOrder->id])->assertNotFound();
        $line = $fixture['line']->only('id', 'code', 'name');
        $station = $fixture['stations'][0]->only('id', 'code', 'name');
        $this->getJson($vouchers.'/'.$voucher)->assertOk()->assertJsonPath('data.id', $voucher)
            ->assertJsonPath('data.line', $line)->assertJsonPath('data.lines.0.step_name', 'Operation 1')
            ->assertJsonPath('data.lines.0.workstations', [[...$station, 'line' => $line]]);
        $this->assertDatabaseHas('execution_material_vouchers', ['id' => $voucher, 'tenant_id' => null]);
        $this->assertContains($voucher, app(MaterialVoucherService::class)->listQueue(null, [])['vouchers']->modelKeys());

        $first = $fixture['stations'][0]->id;
        $unit = $this->postJson(self::API."/orders/{$order->id}/units/launch", [
            'station_id' => $first, 'sn' => 'STANDALONE-UNIT', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/$unit/label-confirm", ['station_id' => $first, 'scan' => 'STANDALONE-UNIT'])->assertOk();
        $assembly = ['serial' => 'STANDALONE-UNIT', 'station_id' => $first, 'number' => 1];
        $this->postJson(self::API.'/orders/execution/bind', [...$assembly, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', [...$assembly, 'checks' => []])->assertOk();
        $inspection = self::API."/orders/units/$unit/inspection";
        $record = ['step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id, 'station_id' => $fixture['stations'][1]->id,
            'action_id' => 'water', 'items' => [['item_id' => 'screw_1_torque', 'value' => '20.0']]];
        $this->postJson($inspection.'/record', $record)->assertOk();
        $this->getJson($inspection.'?step=2')->assertOk()->assertJsonFragment(['item_id' => 'screw_1_torque']);
        $this->getJson(self::API."/orders/units/{$foreignUnit->id}/inspection?step=2")->assertNotFound();
        $this->postJson(self::API."/orders/units/{$foreignUnit->id}/inspection/record", $record)->assertNotFound();
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['serial_unit_id' => $unit, 'tenant_id' => null]);

        $this->signInAs($foreignOperator)->getJson($inspection.'?step=2')->assertNotFound();
        $this->postJson($inspection.'/record', $record)->assertNotFound();
        $this->getJson($vouchers.'/'.$voucher)->assertNotFound();
        $this->postJson($vouchers, $request)->assertNotFound();
        $this->postJson($draftPath.'/draft')->assertNotFound();
    }

    public function test_shipped_trace_and_downtime_authorization_are_symmetric(): void
    {
        $tenant = Tenant::factory()->create();
        $reason = DowntimeReason::create(['code' => 'STANDALONE-STOP', 'name' => 'Standalone stop',
            'kind' => DowntimeKind::Unplanned, 'is_active' => true]);
        $privateReason = DowntimeReason::create(['code' => 'TENANT-STOP', 'name' => 'Tenant stop',
            'kind' => DowntimeKind::Unplanned, 'is_active' => true, 'tenant_id' => $tenant->id]);
        $installations = [];
        foreach ([null, $tenant->id] as $tenantId) {
            $line = Line::factory()->create(['tenant_id' => $tenantId]);
            $station = Workstation::factory()->create(['line_id' => $line->id]);
            $order = WorkOrder::factory()->create(['tenant_id' => $tenantId, 'line_id' => $line->id]);
            $unit = SerialUnit::factory()->create(['tenant_id' => $tenantId, 'work_order_id' => $order->id,
                'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
            $stop = ProductionDowntime::factory()->create(['tenant_id' => $tenantId, 'line_id' => $line->id,
                'workstation_id' => $station->id, 'downtime_reason_id' => ($tenantId === null ? $reason : $privateReason)->id, 'needs_reason' => true]);
            $admin = User::factory()->admin()->create(['tenant_id' => $tenantId]);
            $afterSales = User::factory()->create(['tenant_id' => $tenantId, 'force_password_change' => false])->assignRole(ShippedUnitTrace::ROLE);
            $installations[] = compact('admin', 'afterSales', 'stop', 'unit');
        }

        foreach ($installations as $index => $current) {
            $other = $installations[1 - $index];
            $trace = self::API.'/after-sales/unit?serial=';
            $this->signInAs($current['afterSales'])->getJson($trace.$current['unit']->serial_no)
                ->assertOk()->assertJsonPath('data.serial', $current['unit']->serial_no);
            $this->getJson($trace.$other['unit']->serial_no)->assertNotFound();
            $this->getJson(self::API.'/home')->assertForbidden();

            $this->signInAs($current['admin']);
            $ownReason = $index === 0 ? $reason : $privateReason;
            $otherReason = $index === 0 ? $privateReason : $reason;
            $this->postJson(route('admin.shift-monitor.classify', $current['stop']), ['downtime_reason_id' => $otherReason->id])
                ->assertUnprocessable();
            foreach (['classify', 'escalate'] as $action) {
                $this->postJson(route('admin.shift-monitor.'.$action, $other['stop']), ['downtime_reason_id' => $reason->id])->assertNotFound();
            }
            $this->postJson(route('admin.shift-monitor.classify', $current['stop']), ['downtime_reason_id' => $ownReason->id])->assertOk();
        }
    }

    public function test_standalone_process_quality_can_work_iqc_only_in_the_installation(): void
    {
        $actor = User::factory()->create(['tenant_id' => null])->assignRole('Operator');
        $actor->givePermissionTo(Execution::QUALITY);
        $inspection = Inspection::factory()->create(['tenant_id' => null]);
        $foreign = Inspection::factory()->create(['tenant_id' => Tenant::findOrFail(1)->id]);
        $path = self::API.'/quality/iqc';

        $this->signInAs($actor)->getJson($path)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $inspection->id);
        $this->getJson($path.'/'.$inspection->id)->assertOk();
        $this->getJson($path.'/'.$foreign->id)->assertNotFound();
        $this->postJson($path.'/'.$inspection->id.'/complete')->assertUnprocessable();
        $this->postJson($path.'/'.$foreign->id.'/complete')->assertNotFound();
    }

    public function test_hydration_sample_can_be_seeded_twice_in_standalone_mode(): void
    {
        User::factory()->admin()->create(['tenant_id' => null])->givePermissionTo(Permission::findOrCreate(Execution::ENGINEER, 'web'));

        $this->artisan('execution:seed-hydration-sample')->assertSuccessful();
        $this->artisan('execution:seed-hydration-sample')->assertSuccessful();

        $this->assertDatabaseCount('process_segments', 1);
        $this->assertDatabaseCount('execution_action_versions', 1);
        $this->assertDatabaseCount('receiving_locations', 1);
        $this->assertSame(count(LabelTemplate::TYPES), LabelTemplate::forScope(null)->count());
        $this->assertDatabaseHas('process_segments', ['tenant_id' => null, 'code' => 'HYD-INSP-01']);
        $this->assertDatabaseHas('receiving_locations', ['tenant_id' => null, 'code' => 'QUAR-01', 'is_quarantine' => true]);
    }

    public function test_standalone_station_badges_provision_workers_and_keep_checker_activation_separate(): void
    {
        $admin = User::factory()->admin()->create(['tenant_id' => null]);
        $operator = User::factory()->create(['tenant_id' => null, 'worker_id' => null])->givePermissionTo(Execution::OPERATE);
        $checker = User::factory()->create(['tenant_id' => null, 'worker_id' => null])->givePermissionTo(Execution::QUALITY);
        $supervisor = User::factory()->create(['tenant_id' => null, 'worker_id' => null])->assignRole('Supervisor')->givePermissionTo(Execution::OPERATE);
        $foreign = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])->givePermissionTo(Execution::FINAL);
        $line = Line::factory()->create(['tenant_id' => null]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $operator->lines()->attach($line);
        $checker->lines()->attach($line);

        $roster = $this->signInAs($admin)->getJson(self::API.'/settings/user-badges')->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->assertEqualsCanonicalizing([$operator->id, $checker->id], array_column($roster, 'user_id'));
        foreach ($roster as $entry) {
            $this->assertTrue($entry['eligible']);
            $this->assertNull($entry['personnel_code']);
        }

        $path = self::API.'/settings/badges/';
        $badge = $this->postJson($path.$operator->id, ['generate' => true])->assertOk()
            ->assertJsonPath('data.assignment.can_operate_station', true)->json('data.generated_code');
        $this->postJson($path.$checker->id, ['badge_code' => $badge])->assertUnprocessable();
        $this->assertNull($checker->fresh()->worker_id);
        $this->postJson($path.$checker->id, ['badge_code' => 'CHECKER-BADGE'])->assertOk()
            ->assertJsonPath('data.assignment.can_operate_station', false)->assertJsonPath('data.assignment.can_countersign', true);
        $this->postJson($path.$supervisor->id, ['generate' => true])->assertUnprocessable();
        $this->postJson($path.$foreign->id, ['generate' => true])->assertNotFound();
        foreach ([$operator, $checker] as $user) {
            $worker = Worker::findOrFail($user->fresh()->worker_id);
            $this->assertNull($worker->tenant_id);
            $this->assertTrue($worker->is_active);
            $this->assertSame($user->name, $worker->name);
        }
        $this->assertDatabaseCount('workers', 2);
        $this->assertTrue(app(UnitQualitySignature::class)->verifyBadge($operator, 'CHECKER-BADGE')->is($checker));

        $bind = $this->postJson(self::API."/settings/terminals/{$station->id}/bind")->assertOk();
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $bind->getCookie(StationBadgeAccess::COOKIE)->getValue());
        $session = $this->getJson('/station-terminal/session')->assertOk()->assertJsonPath('station.id', $station->id);
        $scan = ['revision' => $session->json('revision'), 'intent' => 'enter'];
        $this->postJson('/station-terminal/badge', [...$scan, 'code' => 'CHECKER-BADGE'])->assertForbidden();
        $this->postJson('/station-terminal/badge', [...$scan, 'code' => $badge])->assertOk()->assertJsonPath('worker.user_id', $operator->id);
    }

    public function test_label_templates_and_carton_pdf_use_only_the_installations_own_defaults(): void
    {
        $standalone = User::factory()->admin()->create(['tenant_id' => null]);
        $tenantA = User::factory()->admin()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $tenantB = User::factory()->admin()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $private = LabelTemplate::create([
            'tenant_id' => $tenantA->tenant_id, 'type' => LabelTemplate::TYPE_CARTON, 'name' => 'Tenant A private carton label',
            'is_default' => true, 'fields_config' => LabelTemplate::defaultFieldsFor(LabelTemplate::TYPE_CARTON),
        ]);
        $carton = UnitCarton::factory()->closed()->create(['tenant_id' => null]);
        $path = self::API.'/settings/label-templates';

        $this->signInAs($tenantB)->getJson($path)->assertOk()->assertJsonPath('data', []);
        $this->assertNull(LabelTemplate::defaultFor(LabelTemplate::TYPE_CARTON, $tenantB->tenant_id));
        $this->signInAs($standalone)->get(route('packaging.labels.carton.pdf', ['carton' => $carton, 'template' => $private->id]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(7, LabelTemplate::forScope(null)->count());
        DB::table('label_templates')->whereNull('tenant_id')->delete();

        $this->getJson($path)->assertOk()->assertJsonCount(7, 'data')->assertDontSee($private->name);
        $this->getJson($path.'?type=carton')->assertOk()->assertJsonPath('data.0.name', 'Standard Carton');
        $this->assertSame(7, LabelTemplate::forScope(null)->count());
        $this->signInAs($tenantA)->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $private->id);
    }

    private function signInAs(User $user): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    private function idempotencyKey(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }
}
