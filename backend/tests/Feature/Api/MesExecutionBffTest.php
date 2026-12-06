<?php

namespace Tests\Feature\Api;

use App\Models\ExecutionMaterialVoucher;
use App\Models\InspectionPlan;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Worker;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionSampleTemplates;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitQualityService;
use App\Services\Quality\InboundInspectionService;
use App\Services\Traceability\ShippedUnitTrace;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesExecutionBffTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const API = '/api/mes/v1';

    private const INLINE = '/station-terminal/inline';

    public function test_personal_endpoints_return_json_to_guests_and_enforce_after_sales_scope(): void
    {
        $this->get(self::API.'/orders')->assertUnauthorized()->assertHeaderMissing('Location')->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->post(self::API.'/quality/fqc')->assertUnauthorized()->assertHeaderMissing('Location')->assertJsonPath('ok', false);

        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        $actor = User::factory()->create(['tenant_id' => $tenant->id, 'force_password_change' => false]);
        $actor->assignRole(ShippedUnitTrace::ROLE);
        $unit = SerialUnit::factory()->create(['tenant_id' => $tenant->id, 'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $foreign = SerialUnit::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $this->actingAs($actor)->get(self::API.'/trace/search?q='.$unit->serial_no)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->get(self::API.'/after-sales/unit?serial='.$unit->serial_no)->assertOk()->assertJsonPath('data.serial', $unit->serial_no)
            ->assertJsonStructure(['ok', 'data' => ['material_tree', 'process_inspections', 'tests', 'reworks', 'packing_list_available']]);
        $this->get(self::API.'/after-sales/unit?serial='.$foreign->serial_no)->assertNotFound()->assertJsonPath('ok', false);
        $this->get(self::API.'/after-sales/evidence/1?serial='.$unit->serial_no)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->get(self::API.'/after-sales/packing-list?serial='.$unit->serial_no)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_browser_writes_require_csrf_and_fail_with_json(): void
    {
        $this->app->instance(ValidateCsrfToken::class, new class($this->app, $this->app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $actor = User::factory()->create(['force_password_change' => false]);
        $url = self::API.'/orders/1/units/launch';
        $token = Str::random(40);
        $this->actingAs($actor)->withSession(['_token' => $token])->post($url, ['station_id' => 1])
            ->assertStatus(419)->assertJsonPath('code', 'CSRF_MISMATCH')->assertHeaderMissing('Location');
        $this->post($url, ['station_id' => 1], ['X-CSRF-TOKEN' => $token])->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_terminal_inspection_replays_and_mobile_photo_uses_a_header_only_grant(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($this->fixture);
        $sheet = InspectionSampleTemplates::waterRefillUnit();
        $sheet['items'][0]['precision'] = 6;
        ProcessInspectionFixture::publish($this->fixture, ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['water', 'inspection_sheet', $sheet], ['finish', 'finish_step', []]]],
        ]));
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'API-INSPECTION');
        $first = $this->fixture['stations'][0]->id;
        $serial = 'API-SN';
        $unit = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", [
            'station_id' => $first, 'sn' => $serial, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/$unit/label-confirm", ['station_id' => $first, 'scan' => $serial])->assertOk();
        $assembly = ['serial' => $serial, 'station_id' => $first, 'number' => 1];
        $this->postJson(self::API.'/orders/execution/bind', [...$assembly, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', [...$assembly, 'checks' => []])->assertOk();
        $this->get(self::API."/orders/$order->id/traveler?unit=$unit&step=2")->assertOk()
            ->assertJsonPath('data.unit.sn', $serial)->assertJsonCount(1, 'data.passes')->assertJsonPath('data.inspections.0.step', 2);

        $headers = $this->badge('operator', 1);
        $focus = ['unit' => $unit, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id];
        $record = ['focus' => $focus, 'action_id' => 'water', 'operation' => (string) Str::uuid(),
            'values' => ['screw_1_torque' => '20.000001', 'sensor_seated' => true]];
        $recordUrl = self::INLINE.'/inspection/record';
        $this->postJson($recordUrl, $record, ['X-Station-Session' => 'stale'])->assertConflict()->assertJsonPath('code', 'STALE_STATION');
        $firstResponse = $this->postJson($recordUrl, $record, $headers)->assertOk();
        $this->postJson($recordUrl, $record, $headers)->assertExactJson($firstResponse->json());
        $this->postJson($recordUrl, [...$record, 'values' => ['sensor_seated' => false]], $headers)
            ->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['item_id' => 'screw_1_torque', 'numeric_value_scaled' => 20000001]);

        $grant = $this->postJson(self::INLINE.'/inspection/mobile-token', ['focus' => $focus, 'action_id' => 'water', 'item_id' => 'sensor_seated'], $headers)
            ->assertCreated()->json('data.url');
        $this->assertStringStartsWith('/mes/mobile-upload#token=', $grant);
        $token = Str::after($grant, '#token=');
        $mobile = self::API.'/mobile-upload';
        $this->get($mobile.'/info?token='.$token)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->post($mobile.'/upload', ['token' => $token, 'photo' => UploadedFile::fake()->image('wrong.png')])->assertUnauthorized();
        $this->get($mobile.'/info', ['X-Inspection-Token' => $token])->assertOk()->assertJsonPath('data.sn', $serial)->assertJsonPath('data.thumbnails_count', 0);
        $photo = $this->post($mobile.'/upload', ['photo' => UploadedFile::fake()->image('mobile.png')], ['X-Inspection-Token' => $token])
            ->assertCreated()->json('data.evidence.id');
        $this->get($mobile.'/info', ['X-Inspection-Token' => $token])->assertOk()->assertJsonPath('data.remaining_uploads', 4)
            ->assertJsonPath('data.thumbnails_count', 1);
        $this->get(self::INLINE."/inspection/evidence/$photo", $headers)->assertOk()->assertHeader('Content-Type', 'image/png');
        $evidence = DB::table(ProcessInspectionService::EVIDENCE)->find($photo);
        $this->deleteJson(self::INLINE."/inspection/evidence/$photo", ['focus' => $focus, 'reason' => 'Replace the blurred photo.'], $headers)->assertOk();
        $this->assertNotNull(DB::table(ProcessInspectionService::EVIDENCE)->find($photo)->invalidated_at);
        Storage::disk('local')->assertExists($evidence->path);
    }

    public function test_iqc_plan_result_and_disposition_stay_in_json(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $base = self::API.'/quality/iqc';
        $material = $this->fixture['material'];
        $plan = $this->useFixtureRole('quality')->postJson("$base/plans", [
            'material_id' => $material->id, 'name' => 'Pump intake inspection',
            'criteria' => [['name' => 'Diameter', 'type' => 'measurement', 'required' => true, 'spec_min' => 1, 'spec_max' => 2]],
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/plans/$plan/publish")->assertOk()->assertJsonPath('data.is_active', true);
        $inspection = app(InboundInspectionService::class)->start($material, 'API-IQC', 4, InspectionPlan::findOrFail($plan),
            $this->fixture['users']['quality']);
        $result = $inspection->results()->sole();
        $url = "$base/$inspection->id";
        $this->patchJson("$url/results/$result->id", ['value_boolean' => true])->assertUnprocessable()->assertJsonValidationErrors('value_numeric');
        $this->patchJson("$url/results/$result->id", ['value_numeric' => '1.5'])->assertOk()->assertJsonPath('data.is_passed', true);
        $this->postJson("$url/complete")->assertOk()->assertJsonPath('data.status', 'pass');
        $this->postJson("$url/disposition", ['disposition' => 'accept'])->assertOk()->assertJsonPath('data.disposition', 'accept');
        $this->get(self::API.'/quality/summary')->assertOk()->assertJsonPath('data.pending_iqc', 0);
        $this->get(self::API.'/preassembly')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_bad_part_case_runs_from_registration_through_passing_retest_over_json(): void
    {
        $this->prepareVoucherFixture();
        $order = $this->releaseOrder(1);
        $actor = $this->fixture['users']['operator'];
        $warehouse = $this->fixture['users']['receiving'];
        $quality = $this->fixture['users']['quality'];
        $original = $this->stockLot('API-ORIGINAL');
        $replacement = $this->stockLot('API-REPLACEMENT');
        $materials = app(MaterialVoucherService::class);
        $releaseVoucher = ExecutionMaterialVoucher::where('work_order_id', $order->id)->sole();
        $line = $materials->issueLine($releaseVoucher, $releaseVoucher->lines()->sole(), ['lot' => $original->lot_number, 'quantity' => 1], $warehouse);
        $materials->receiveLine($releaseVoucher, $line, ['lot' => $original->lot_number, 'quantity' => 1], $actor);
        ProcessInspectionFixture::qualify($this->fixture);
        app(UnitQualityService::class)->assign($this->fixture['users']['tester'], $this->fixture['stations'][1], today()->addMonth()->toDateString(), $this->fixture['users']['supervisor']);
        app(UnitQualityService::class)->certify(DB::table('execution_qualifications')->latest('id')->value('id'), $this->fixture['users']['engineer']);

        $station = $this->fixture['stations'][0]->id;
        $serial = 'API-BAD-PART';
        $id = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", ['psn' => $serial, 'station_id' => $station])
            ->assertCreated()->json('data.id');
        $unit = SerialUnit::findOrFail($id);
        $assembly = ['serial' => $serial, 'number' => 1, 'station_id' => $station];
        $this->postJson(self::API.'/orders/execution/bind', [...$assembly, 'lot' => $original->lot_number, 'quantity' => '1'])->assertOk();
        $component = $unit->components()->installed()->sole();
        $this->completeTest($unit, 'API-FAIL', 'fail');
        $base = self::API.'/quality';
        $this->useFixtureRole('quality')->postJson($base.'/rework', [...$assembly, 'test_step' => 2, 'reason' => 'Failed leak test.'])->assertCreated();
        $this->useFixtureRole('operator')->postJson($base.'/rework/claim', [...$assembly, 'scanned_unit' => $serial])->assertOk();
        $url = $base.'/bad-parts';
        $case = $this->postJson($url, ['serial_unit_id' => $id, 'step_no' => 1, 'component_id' => $component->id,
            'station_id' => $station, 'defect_reason' => 'Housing leaked under pressure.'])->assertCreated()
            ->assertJsonPath('data.status', 'registered')->json('data.id');
        $this->get("$url?status=registered")->assertOk()->assertJsonPath('meta.counts.registered', 1);
        $this->postJson("$url/$case/quarantine-scan", ['bin_code' => 'QUAR-01', 'code' => $original->lot_number])->assertOk()->assertJsonPath('data.status', 'quarantined');
        $voucherId = $this->postJson("$url/$case/emergency-reissue", ['notes' => 'Replace the failed pump.'])->assertCreated()
            ->assertJsonPath('data.case.status', 'reissue_requested')->json('data.voucher.id');
        $voucher = ExecutionMaterialVoucher::findOrFail($voucherId);
        $line = $materials->issueLine($voucher, $voucher->lines()->sole(), ['lot' => $replacement->lot_number, 'quantity' => 1], $warehouse);
        $materials->receiveLine($voucher, $line, ['lot' => $replacement->lot_number, 'quantity' => 1], $actor);
        $this->postJson("$url/$case/reinstall", ['station_id' => $station, 'replacement_identifier' => $replacement->lot_number,
            'repair_notes' => 'Installed replacement pump.'])->assertOk()->assertJsonPath('data.status', 'reinstalled');

        $this->completeTest($unit, 'API-PASS', 'pass');
        $test = DB::table('execution_tests')->where('run_key', 'API-PASS')->value('id');
        $this->useFixtureRole('quality')->postJson("$url/$case/close", ['retest_id' => $test])->assertOk()
            ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.closed_by', $quality->id);
        $foreign = $this->userInOtherTenant(Execution::QUALITY);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreign)->get("$url/$case")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_terminal_manual_report_fqc_secondary_auth_pack_and_putaway(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($this->fixture);
        $operator = $this->fixture['users']['operator'];
        $operator->givePermissionTo(Execution::DEVICE);
        $stations = $this->fixture['stations'];
        DB::table('execution_qualifications')->insert(['user_id' => $this->fixture['users']['fqc']->id,
            'workstation_id' => $stations[1]->id, 'assigned_by' => $this->fixture['users']['supervisor']->id,
            'approved_by' => $this->fixture['users']['engineer']->id, 'valid_until' => today()->addMonth()]);
        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['test', 'device_test', []], ['tested', 'finish_step', []]]],
            ['station' => 1, 'actions' => [['pack', 'pack_to_stock', []]]],
        ]);
        $design['steps'][1]['actions'][0]['test_report'] = ['mode' => 'manual', 'min_reports' => 1,
            'measurements' => [['id' => 'pressure', 'unit' => 'MPa', 'min' => 1, 'max' => 1.5]]];
        $design['fqc'] = ['Verify enclosure'];
        ProcessInspectionFixture::publish($this->fixture, $design);
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'API-PACK');
        $bin = ReceivingLocation::create(['warehouse_id' => Warehouse::where('code', 'CDU-FG')->sole()->id,
            'code' => 'API-FG', 'name' => 'Finished goods', 'is_active' => true]);
        $serial = 'PACK-SN';
        $id = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", [
            'station_id' => $stations[0]->id, 'sn' => $serial, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/$id/label-confirm", ['station_id' => $stations[0]->id, 'scan' => $serial])->assertOk();
        $assembly = ['serial' => $serial, 'station_id' => $stations[0]->id, 'step' => 1];
        $this->postJson(self::API.'/orders/execution/bind', [...$assembly, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', [...$assembly, 'checks' => []])->assertOk();
        $task = $this->postJson(self::API.'/orders/testing/tasks', ['unit_id' => $id, 'sn' => $serial, 'step' => 2,
            'station_id' => $stations[1]->id])->assertCreated()->json('data.id');
        $badge = $this->badge('operator', 1);
        $focus = ['unit' => $id, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id];
        $body = ['focus' => json_encode($focus), 'task' => $task, 'run_key' => 'MANUAL-API', 'verdict' => 'pass',
            'ended_at' => now()->toIso8601String(), 'reason' => 'Manual readings recorded.',
            'measurements' => json_encode([['id' => 'pressure', 'value' => '1.2', 'unit' => 'MPa']])];
        $this->post(self::INLINE.'/test/manual', $body, $badge)->assertUnprocessable()->assertJsonValidationErrors('original');
        $this->post(self::INLINE.'/test/manual', [...$body, 'original' => UploadedFile::fake()->createWithContent('observations.txt', 'Pressure 1.2 MPa')],
            $badge)->assertCreated()->assertJsonPath('data.status', 'recorded');

        $this->useFixtureRole('operator')->postJson(self::API.'/orders/execution/finish', ['serial' => $serial,
            'station_id' => $stations[1]->id, 'step' => 2, 'checks' => []])->assertOk();
        $fqc = self::API.'/quality/fqc';
        $sign = ['serial' => $serial, 'station_id' => $stations[1]->id, 'checks' => ['Verify enclosure']];
        $this->useFixtureRole('operator')->postJson($fqc.'/signature', $sign)->assertForbidden();
        $this->useFixtureRole('fqc')->get(self::API.'/quality/fqc-queue')->assertOk()->assertJsonPath('data.0.unit_id', $id);
        $challenge = $this->useFixtureRole('fqc')->postJson($fqc.'/signature', $sign)->assertOk()->json('data.challenge');
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
        $auth = [...$sign, 'quality_method' => 'password', 'quality_challenge' => $challenge];
        $this->postJson($fqc, [...$auth, 'quality_credential' => 'bad-password'])->assertUnauthorized();
        $this->postJson($fqc, [...$auth, 'quality_credential' => ProcessInspectionFixture::PASSWORD])
            ->assertOk()->assertJsonPath('data.receipt.verified', true);
        $this->postJson($fqc, [...$auth, 'quality_credential' => ProcessInspectionFixture::PASSWORD])
            ->assertOk()->assertJsonPath('data.receipt.verified', true);

        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest('web');
        $packing = self::INLINE.'/packaging';
        $focus['step'] = 3;
        $focus = ['focus' => $focus];
        $this->get("$packing?unit=$id", $badge)->assertOk()->assertJsonPath('data.package.state', 'unassigned');
        $pallet = $this->postJson("$packing/pallets", $focus, $badge)->assertCreated()->json('data.container.id');
        $carton = $this->postJson("$packing/cartons", $focus, $badge)->assertCreated()->json('data.container.id');
        $this->postJson("$packing/scan-unit", [...$focus, 'serial' => $serial, 'carton_id' => $carton], $badge)->assertOk()
            ->assertJsonPath('data.package.carton_id', $carton);
        $this->postJson("$packing/cartons/$carton/pallet", [...$focus, 'pallet_id' => $pallet], $badge)->assertOk();
        $this->postJson("$packing/cartons/$carton/close", $focus, $badge)->assertOk()->assertJsonPath('data.container.status', 'closed');
        $this->postJson("$packing/pallets/$pallet/close", $focus, $badge)->assertOk()->assertJsonPath('data.container.status', 'closed')
            ->assertJsonPath('data.print_jobs.0.status', 'queued')->assertJsonStructure(['data' => ['container' => ['label_url', 'label_zpl_url']]]);
        $this->get("$packing?unit=$id", $badge)->assertOk()->assertJsonCount(2, 'data.print_jobs');
        $this->get("$packing/labels/carton/$carton/zpl", $badge)->assertOk()->assertHeader('Content-Type', 'application/zpl');
        $this->postJson("$packing/labels/carton/$carton/result", ['status' => 'printed'], $badge)->assertOk()->assertJsonPath('data.status', 'printed');
        $this->postJson("$packing/put-away", [...$focus, 'bin' => $bin->code, 'pallet_id' => $pallet], $badge)->assertOk()
            ->assertJsonPath('data.stock_document.status', 'posted');
        $this->assertDatabaseCount('execution_stock_units', 1);

        DB::table('execution_sales_lines')->insert(['tenant_key' => $operator->tenant_id ?? 0, 'order_no' => 'API-SO', 'line_no' => '10',
            'customer_code' => 'API-CUSTOMER', 'product_type_id' => $order->product_type_id, 'revision' => 'A', 'quantity' => 1,
            'active' => true, 'snapshot_at' => now()]);
        $shipping = self::API.'/shipping';
        $this->withCookie(config('session.cookie'), Str::random(40));
        $dispatch = $this->useFixtureRole('shipping')->get("$shipping/dispatch-scan?barcode=$serial")
            ->assertOk()->assertJsonPath('data.rows.0.serial', $serial)->json('data.identifier');
        $shipment = $this->postJson("$shipping/shipments", ['sales_order' => 'API-SO', 'rows' => [['line' => '10', 'serial' => $serial]]])
            ->assertCreated()->assertJsonPath('data.totals.expected', 1)->json('data.id');
        $url = "$shipping/shipments/$shipment";
        $item = $this->postJson("$url/scan", ['code' => $dispatch])->assertOk()->assertJsonPath('data.scan.result', 'loaded')->json('data.item.id');
        $this->postJson("$url/items/$item/unload")->assertOk()->assertJsonPath('data.scan.result', 'removed');
        $this->postJson("$url/scan", ['code' => $dispatch])->assertOk()->assertJsonPath('data.scan.result', 'loaded');
        $this->postJson("$url/confirm")->assertOk()->assertJsonPath('data.shipment.status', 'confirmed')->assertJsonPath('data.packing_list.items.0.serial', $serial);
        $this->assertDatabaseHas('serial_units', ['id' => $id, 'status' => SerialUnit::STATUS_SHIPPED]);

        $afterSales = User::factory()->create(['tenant_id' => $operator->tenant_id, 'force_password_change' => false]);
        $afterSales->assignRole(ShippedUnitTrace::ROLE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($afterSales, 'web')->withCookie(config('session.cookie'), Str::random(40));
        $trace = $this->get(self::API."/after-sales/unit?serial=$serial")->assertOk()
            ->assertJsonPath('data.shipment.packing_list_available', true)->json('data');
        $this->get($trace['tests'][0]['evidence'])->assertOk()->assertContent('Pressure 1.2 MPa');
        $this->get($trace['packing_list_url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    private function completeTest(SerialUnit $unit, string $run, string $verdict): void
    {
        $assembly = ['serial' => $unit->psn, 'number' => 1, 'station_id' => $this->fixture['stations'][0]->id];
        $this->executionAction('quality', 'ipqc', [...$assembly, 'scope' => 'unit', 'passed' => true, 'reason' => 'Assembly verified']);
        $this->useFixtureRole('operator')->postJson(self::API.'/orders/execution/finish', [...$assembly, 'checks' => ['Verify installation']])->assertOk();
        $this->postJson(self::API.'/orders/execution/start', ['serial' => $unit->psn, 'number' => 2, 'station_id' => $this->fixture['stations'][1]->id])->assertOk();
        $clock = app(ProductionTimeService::class)->status(Execution::card($unit), 2, $this->fixture['users']['operator']);
        $this->post('/operator/production-time/stop', ['serial' => $unit->psn, 'run_id' => $clock['id'], 'revision' => $clock['revision'],
            'action' => 'leave'])->assertSessionHasNoErrors();
        $this->useFixtureRole('tester')->postJson('/api/v1/test-runs', ['serial_no' => $unit->psn, 'station' => 'CDU-S2', 'run_id' => $run,
            'verdict' => $verdict, 'ended_at' => now()->utc()->toISOString(),
            'steps' => [['id' => 'Pressure', 'verdict' => $verdict, 'measurements' => [['name' => 'Pressure', 'value' => $verdict === 'pass' ? 1.1 : 0.8,
                'unit' => 'MPa', 'low' => 1.0]]]]])->assertCreated();
    }

    private function badge(string $role, int $station): array
    {
        $operator = $this->fixture['users'][$role];
        $admin = User::factory()->admin()->create(['tenant_id' => $operator->tenant_id]);
        $operator->update(['worker_id' => Worker::factory()->create(['tenant_id' => $operator->tenant_id])->id]);
        app(StationBadgeAccess::class)->assign($admin, $operator->id, '70000533');
        $pairing = bin2hex(random_bytes(32));
        StationTerminal::create(['tenant_id' => $operator->tenant_id, 'workstation_id' => $this->fixture['stations'][$station]->id,
            'token_hash' => hash('sha256', $pairing), 'bound_at' => now()]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest('web')->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $pairing);

        return ['X-Station-Session' => $this->postJson('/station-terminal/badge', ['code' => '70000533', 'revision' => 0, 'intent' => 'auto'])
            ->assertOk()->json('worker.session_id')];
    }
}
