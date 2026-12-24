<?php

namespace Tests\Feature\Api;

use App\Enums\PalletStatus;
use App\Models\ExecutionMaterialVoucher;
use App\Models\InspectionPlan;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\Pallet;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Worker;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionSampleTemplates;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitQualityService;
use App\Services\Quality\InboundInspectionService;
use App\Services\Quality\ReceivingSamplingService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\UnitSerialisation;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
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
        $this->withSession(['_token' => $token])->post(self::INLINE.'/test/upload', headers: ['Accept' => 'text/html'])
            ->assertStatus(419)->assertJsonPath('code', 'CSRF_MISMATCH')->assertHeaderMissing('Location');
        $this->get(self::INLINE.'/bins', ['Accept' => 'text/html'])
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN')->assertHeaderMissing('Location');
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
        $sheet['mutual_reauth'] = false;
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

        $checker = $this->fixture['users']['quality'];
        $checker->givePermissionTo(Execution::OPERATE);
        $certification = [
            'tenant_key' => 0, 'user_id' => $this->fixture['users']['operator']->id, 'cert_code' => 'INLINE-REPLAY',
        ];
        DB::table('execution_user_certifications')->insert($certification + [
            'cert_name' => '电气作业证', 'valid_until' => today()->addDay()->toDateString(),
        ]);
        $otherSession = $this->badge('quality', 1, '70000534')['X-Station-Session'];
        $headers = $this->badge('operator', 1);
        $this->assertDatabaseHas('station_terminals', ['session_id' => $otherSession, 'active_user_id' => $checker->id]);
        $focus = ['unit' => $unit, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id];
        $record = ['focus' => $focus, 'action_id' => 'water', 'operation' => (string) Str::uuid(),
            'values' => ['screw_1_torque' => '20.000001', 'screw_2_torque' => '20.0', 'screw_3_torque' => '20.0', 'screw_4_torque' => '20.0',
                'sensor_seated' => true, 'sensor_orientation' => $sheet['items'][5]['ok_values'][0], 'visual_check' => true]];
        $recordUrl = self::INLINE.'/inspection/record';
        $this->postJson($recordUrl, $record, ['X-Station-Session' => 'stale'])->assertConflict()->assertJsonPath('code', 'STALE_STATION');
        $this->postJson($recordUrl, $record, $headers)->assertForbidden();
        $this->assertDatabaseCount(ProcessInspectionService::RESULTS, 0);
        $this->postJson('/station-terminal/scan', ['code' => $serial, 'operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('status', 'started');
        $firstResponse = $this->postJson($recordUrl, $record, $headers)->assertOk();
        $this->postJson($recordUrl, $record, $headers)->assertExactJson($firstResponse->json());
        $this->postJson($recordUrl, [...$record, 'values' => ['sensor_seated' => false]], $headers)
            ->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['item_id' => 'screw_1_torque', 'numeric_value_scaled' => 20000001]);
        $certification = DB::table('execution_user_certifications')->where($certification);
        $certification->update(['valid_until' => today()->subDay()->toDateString()]);
        $this->postJson($recordUrl, $record, $headers)->assertForbidden();
        $certification->update(['valid_until' => today()->addDay()->toDateString()]);
        $otherLine = Line::factory()->create();
        DB::table('work_orders')->where('id', $order->id)->update(['line_id' => $otherLine->id]);
        $this->postJson($recordUrl, $record, $headers)->assertNotFound();
        DB::table('work_orders')->where('id', $order->id)->update(['line_id' => $this->fixture['line']->id]);

        $grant = $this->postJson(self::INLINE.'/inspection/mobile-token', ['focus' => $focus, 'action_id' => 'water', 'item_id' => 'sensor_seated'], $headers)
            ->assertCreated()->json('data.url');
        $this->assertStringStartsWith('/mes/mobile-upload#token=', $grant);
        $token = Str::after($grant, '#token=');
        $mobile = self::API.'/mobile-upload';
        $this->get($mobile.'/info?token='.$token)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->post($mobile.'/upload', ['token' => $token, 'photo' => UploadedFile::fake()->image('wrong.png')])->assertUnauthorized();
        $this->get($mobile.'/info', ['X-Inspection-Token' => $token])->assertOk()->assertJsonPath('data.masked_ref', '••••I-SN')
            ->assertJsonMissingPath('data.sn')->assertJsonMissingPath('data.psn')->assertJsonPath('data.thumbnails_count', 0);
        $photo = $this->post($mobile.'/upload', ['photo' => UploadedFile::fake()->image('mobile.png')], ['X-Inspection-Token' => $token])
            ->assertCreated()->json('data.evidence.id');
        $this->get($mobile.'/info', ['X-Inspection-Token' => $token])->assertOk()->assertJsonPath('data.remaining_uploads', 4)
            ->assertJsonPath('data.thumbnails_count', 1);
        $this->get(self::INLINE."/inspection/evidence/$photo", $headers)->assertOk()->assertHeader('Content-Type', 'image/png');
        $evidence = DB::table(ProcessInspectionService::EVIDENCE)->find($photo);
        $visual = $this->post(self::INLINE.'/inspection/evidence', ['focus' => json_encode($focus), 'action_id' => 'water',
            'item_id' => 'visual_check', 'photo' => UploadedFile::fake()->image('visual.png')], $headers)->assertCreated()->json('data.evidence.id');
        $signature = self::INLINE.'/inspection/sign';
        $mutual = ['focus' => $focus, 'action_id' => 'water', 'role' => 'mutual', 'badge_code' => '70000534'];
        $this->postJson($signature.'/challenge', [...$mutual, 'badge_code' => '70000533'], $headers)->assertForbidden();
        $this->postJson($signature, $mutual, $headers)->assertUnprocessable()->assertJsonValidationErrors(['quality_method', 'quality_challenge']);
        $this->postJson('/station-terminal/action', [...$focus, 'kind' => 'inspection_sign', 'action_id' => 'water',
            'role' => 'mutual', 'badge_code' => '70000534', 'quality_method' => 'badge', 'operation' => (string) Str::uuid()], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['quality_method', 'quality_challenge']);
        $challenge = $this->postJson($signature.'/challenge', $mutual, $headers)->assertOk()->json('data.challenge');
        $credentials = [...$mutual, 'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD];
        unset($credentials['badge_code']);
        $this->postJson($signature, [...$credentials, 'signer_id' => $checker->id, 'quality_challenge' => $challenge], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('badge_code');
        $credentials['badge_code'] = '70000534';
        $this->postJson($recordUrl, ['focus' => $focus, 'action_id' => 'water', 'values' => ['screw_1_torque' => '20.000002']], $headers)->assertOk();
        $this->postJson($signature, [...$credentials, 'quality_challenge' => $challenge], $headers)->assertConflict();
        $challenge = $this->postJson($signature.'/challenge', $mutual, $headers)->assertOk()->json('data.challenge');
        $this->postJson($signature, [...$credentials, 'quality_challenge' => $challenge, 'quality_credential' => 'wrong'], $headers)->assertUnauthorized();
        $this->postJson($signature, [...$credentials, 'quality_challenge' => $challenge], $headers)->assertOk();
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['signer_id' => $checker->id, 'role_type' => 'mutual', 'method' => 'password']);
        $this->assertDatabaseHas('station_terminals', ['session_id' => $headers['X-Station-Session'], 'active_user_id' => $this->fixture['users']['operator']->id]);
        $this->deleteJson(self::INLINE."/inspection/evidence/$photo", ['focus' => $focus, 'reason' => 'Replace the blurred photo.'], $headers)->assertOk();
        $this->assertNotNull(DB::table(ProcessInspectionService::EVIDENCE)->find($photo)->invalidated_at);
        Storage::disk('local')->assertExists($evidence->path);

        $this->travel(2)->seconds();
        $terminal = StationTerminal::where('session_id', $headers['X-Station-Session'])->sole();
        $this->postJson('/station-terminal/badge', ['code' => '70000533', 'revision' => $terminal->revision, 'intent' => 'leave'])
            ->assertOk()->assertJsonPath('status', 'left');
        $this->get($mobile.'/info', ['X-Inspection-Token' => $token])->assertGone();
        $this->post($mobile.'/upload', ['photo' => UploadedFile::fake()->image('late.png')], ['X-Inspection-Token' => $token])->assertGone();
        $this->assertDatabaseCount(ProcessInspectionService::EVIDENCE, 2);
        $this->assertDatabaseHas('station_terminals', ['session_id' => $otherSession, 'active_user_id' => $checker->id]);

        $otherBench = $this->badge('quality', 0, '70000534', assign: false);
        $this->get(self::INLINE."/inspection/evidence/$visual", $otherBench)->assertNotFound();
    }

    public function test_iqc_plan_result_and_disposition_stay_in_json(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->fixture['users']['quality']->syncPermissions([Execution::QUALITY]);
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

    public function test_preassembly_catalog_only_offers_active_non_quarantine_locations_to_planners(): void
    {
        $this->prepareVoucherFixture();
        $catalog = self::API.'/preassembly/catalog';
        $this->getJson($catalog)->assertUnauthorized();
        $this->useFixtureRole('operator')->getJson($catalog)->assertForbidden();
        $this->assertTrue(ReceivingLocation::where('code', 'QUAR-01')->sole()->is_quarantine);
        $locations = $this->useFixtureRole('pmc')->getJson($catalog)->assertOk()->json('data.locations');
        $this->assertSame(['CDU-F01', 'CDU-R01'], array_column($locations, 'code'));

        ReceivingLocation::where('code', 'CDU-F01')->update(['is_quarantine' => true]);
        $this->getJson($catalog)->assertOk()->assertJsonCount(1, 'data.locations')->assertJsonPath('data.locations.0.code', 'CDU-R01');
        ReceivingLocation::where('code', 'CDU-R01')->update(['is_active' => false]);
        $this->getJson($catalog)->assertOk()->assertJsonPath('data.locations', []);
    }

    public function test_iqc_quality_only_actor_records_sampling_photo_and_quarantines_failed_material(): void
    {
        $this->prepareVoucherFixture();
        Storage::fake('local');
        $quality = $this->fixture['users']['quality'];
        $quality->syncPermissions([Execution::QUALITY]);
        IssueType::factory()->create(['tenant_id' => $quality->tenant_id, 'code' => 'INBOUND_QC_FAIL']);
        $material = $this->fixture['material'];
        $plan = InspectionPlan::where('material_id', $material->id)->sole();
        $sampling = app(ReceivingSamplingService::class);
        $sampling->publish($material, $plan, 'A', 'SIP-CDU', '1.0', [
            ['min' => 1, 'max' => 2, 'size' => 1, 'accept' => 0, 'reject' => 1],
            ['min' => 3, 'max' => 10, 'size' => 2, 'accept' => 0, 'reject' => 1],
        ], true, $quality);
        $purchase = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        foreach ([0 => 'pass', 1 => 'fail'] as $defects => $verdict) {
            $delivery = 'API-SIP-'.$defects;
            $this->useFixtureRole('receiving')->post('/operator/receiving', [
                'purchase_line_id' => $purchase->id, 'order_no' => 'CDU-PO', 'material_code' => $material->code,
                'supplier_code' => 'CDU-SUP', 'delivery_no' => $delivery, 'delivery_line_no' => '1', 'received_qty' => 4,
                'material_revision' => 'A',
            ])->assertSessionHasNoErrors();
            $inspection = PurchaseReceipt::where('delivery_no', $delivery)->sole()->inspection;
            $url = self::API."/quality/iqc/$inspection->id";
            $result = $inspection->results()->sole();
            $this->useFixtureRole('quality')->patchJson("$url/results/$result->id", ['value_numeric' => '10'])->assertOk();
            $this->post("$url/sampling", ['sampled_qty' => 2, 'defective_qty' => $defects, 'defect_category' => $defects ? '外观' : null,
                'photo' => UploadedFile::fake()->image('sampling.png')], ['Accept' => 'application/json'])->assertCreated();
            $this->get("$url/sampling/photo")->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->postJson("$url/complete")->assertOk()->assertJsonPath('data.status', $verdict);
            $disposition = $defects ? 'quarantine' : 'accept';
            $this->postJson("$url/disposition", ['disposition' => $disposition, 'notes' => 'SIP evidence verified'])
                ->assertOk()->assertJsonPath('data.disposition', $disposition);
        }
    }

    public function test_bad_part_options_batch_serial_deficits_for_signed_lots_and_refresh_after_registration(): void
    {
        $path = '/bad-parts/options';
        $this->getJson(self::API.'/quality'.$path)->assertUnauthorized();
        $this->prepareVoucherFixture();
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $order = $this->releaseOrder(3);
        $full = $this->stockLot('OPTIONS-A', stockQuantity: 1);
        $partial = $this->stockLot('OPTIONS-B', stockQuantity: 2);
        $registry = app(LotSerialRegistry::class);
        foreach ([[$full, 1], [$partial, 2]] as [$lot, $quantity]) {
            $registry->supplementLotSerials($lot, [$lot->lot_number.'-SN1']);
            $input = ['order_id' => $order->id, 'lot' => $lot->lot_number, 'quantity' => $quantity];
            $this->executionAction('receiving', 'dispatch-material', $input + ['reference' => $lot->lot_number]);
            $transfer = DB::table('execution_transfers')->where('material_lot_id', $lot->id)->sole();
            $this->executionAction('operator', 'sign-material', $input + ['transfer_id' => $transfer->id]);
        }

        $options = "$path?work_order_id={$order->id}";
        $this->useFixtureRole('engineer')->getJson(self::API.'/quality'.$options)->assertForbidden();
        $this->useFixtureRole('quality')->getJson(self::API.'/quality'.$path.'?work_order_id=0')
            ->assertUnprocessable()->assertJsonValidationErrors('work_order_id');
        $holdQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$holdQueries) {
            if (str_contains($query->sql, 'execution_lot_stop_units')) {
                $holdQueries++;
            }
        });
        $this->getJson(self::API.'/quality'.$options)->assertOk()->assertJsonCount(2, 'data.signed_lots')
            ->assertJsonPath('data.signed_lots.0.material_lot_id', $full->id)->assertJsonPath('data.signed_lots.0.serial_deficit', 0)
            ->assertJsonPath('data.signed_lots.1.material_lot_id', $partial->id)->assertJsonPath('data.signed_lots.1.serial_deficit', 1);
        $this->assertSame(1, $holdQueries);
        $this->fixture['users']['quality']->lines()->detach();
        $this->getJson(self::API.'/quality'.$options)->assertNotFound();

        $registry->supplementLotSerials($partial, ['OPTIONS-B-SN2']);
        ProcessInspectionFixture::qualify($this->fixture);
        $this->getJson(self::INLINE.$options, $this->badge('operator', 0))->assertOk()
            ->assertJsonPath('data.signed_lots.1.material_lot_id', $partial->id)->assertJsonPath('data.signed_lots.1.serial_deficit', 0);
    }

    public function test_bad_part_quality_actor_registers_an_installed_component_without_supplying_the_station(): void
    {
        $this->prepareVoucherFixture();
        $order = $this->releaseOrder(1);
        $lot = $this->stockLot('QUALITY-BAD-PART');
        $operator = $this->fixture['users']['operator'];
        $quality = $this->fixture['users']['quality'];
        $quality->syncPermissions([Execution::QUALITY]);
        $voucher = ExecutionMaterialVoucher::where('work_order_id', $order->id)->sole();
        $vouchers = app(MaterialVoucherService::class);
        $movement = ['lot' => $lot->lot_number, 'quantity' => 1];
        $line = $vouchers->issueLine($voucher, $voucher->lines()->sole(), $movement, $this->fixture['users']['receiving']);
        $vouchers->receiveLine($voucher, $line, $movement, $operator);
        ProcessInspectionFixture::qualify($this->fixture);
        DB::table('execution_qualifications')->where('user_id', $quality->id)->delete();
        $station = $this->fixture['stations'][0]->id;
        $id = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", [
            'psn' => 'QUALITY-BAD-PART-UNIT', 'station_id' => $station,
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API.'/orders/execution/bind', ['unit_id' => $id, 'step' => 1, 'station_id' => $station, ...$movement])->assertOk();
        $binding = SerialUnit::findOrFail($id)->components()->installed()->sole();
        $this->useFixtureRole('quality')->postJson(self::API.'/orders/execution/remove', [
            'unit_id' => $id, 'component_id' => $binding->id, 'station_id' => $station, 'reason' => 'Quality registration only',
        ])->assertForbidden();
        $this->postJson(self::API.'/quality/bad-parts', [
            'unit_id' => $id, 'component_id' => $binding->id, 'defect_reason' => 'Incoming part damaged',
        ])->assertCreated()->assertJsonPath('data.removed_component_id', $binding->id)->assertJsonPath('data.step_no', 1);
        $this->assertNotNull($binding->refresh()->unbound_at);
    }

    public function test_bad_part_case_runs_from_registration_through_passing_retest_over_json(): void
    {
        $this->prepareVoucherFixture();
        $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
        $bomLines = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR);
        $bomLines[0]['qty'] = 2;
        $bom->update(['materials' => Execution::json($bomLines)]);
        $order = $this->releaseOrder(1);
        $actor = $this->fixture['users']['operator'];
        $warehouse = $this->fixture['users']['receiving'];
        $quality = $this->fixture['users']['quality'];
        $original = $this->stockLot('API-ORIGINAL');
        $replacements = [$this->stockLot('API-REPLACEMENT-A'), $this->stockLot('API-REPLACEMENT-B')];
        $materials = app(MaterialVoucherService::class);
        $releaseVoucher = ExecutionMaterialVoucher::where('work_order_id', $order->id)->sole();
        $line = $materials->issueLine($releaseVoucher, $releaseVoucher->lines()->sole(), ['lot' => $original->lot_number, 'quantity' => 2], $warehouse);
        $materials->receiveLine($releaseVoucher, $line, ['lot' => $original->lot_number, 'quantity' => 2], $actor);
        ProcessInspectionFixture::qualify($this->fixture);
        app(UnitQualityService::class)->assign($this->fixture['users']['tester'], $this->fixture['stations'][1], today()->addMonth()->toDateString(), $this->fixture['users']['supervisor']);
        app(UnitQualityService::class)->certify(DB::table('execution_qualifications')->latest('id')->value('id'), $this->fixture['users']['engineer']);

        $station = $this->fixture['stations'][0]->id;
        $serial = str_pad('API-BAD-PART-', UnitSerialisation::IDENTIFIER_MAX_LENGTH, 'R');
        $this->assertSame(128, strlen($serial));
        $id = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", ['psn' => $serial, 'station_id' => $station])
            ->assertCreated()->assertJsonPath('data.psn', $serial)->json('data.id');
        $unit = SerialUnit::findOrFail($id);
        $assembly = ['serial' => $serial, 'number' => 1, 'station_id' => $station];
        $this->postJson(self::API.'/orders/execution/bind', [...$assembly, 'lot' => $original->lot_number, 'quantity' => '2'])->assertOk();
        $component = $unit->components()->installed()->sole();
        $traveler = self::API."/orders/$order->id/traveler?unit=$id&step=1";
        $this->getJson($traveler)->assertOk()->assertJsonPath('data.materials.0.removal_station_id', $station);
        $this->completeTest($unit, 'API-FAIL', 'fail');
        $this->useFixtureRole('operator')->getJson($traveler)->assertOk()->assertJsonPath('data.materials.0.removal_station_id', null);
        $base = self::API.'/quality';
        $this->useFixtureRole('quality')->postJson($base.'/rework', [...$assembly, 'test_step' => 2, 'reason' => 'Failed leak test.'])->assertCreated();
        $this->useFixtureRole('operator')->postJson($base.'/rework/claim', [...$assembly, 'scanned_unit' => $serial])->assertOk()
            ->assertJsonPath('data.status', 'claimed');
        $url = $base.'/bad-parts';
        $badge = $this->badge('operator', 0);
        $case = $this->postJson(self::INLINE.'/bad-part', ['unit_id' => $id, 'step' => 1,
            'defective_identifier' => $original->lot_number, 'defect_reason' => 'Housing leaked under pressure.'], $badge)
            ->assertCreated()->assertJsonPath('data.status', 'registered')
            ->assertJsonPath('data.removed_component_id', $component->id)->json('data.id');
        $this->assertNotNull($component->refresh()->unbound_at);
        $this->useFixtureRole('quality');
        $this->get("$url?status=registered")->assertOk()->assertJsonPath('meta.counts.registered', 1);
        $this->postJson("$url/$case/quarantine-scan", ['bin_code' => 'QUAR-01', 'code' => $original->lot_number])->assertOk()
            ->assertJsonPath('data.status', 'quarantined')->assertJsonPath('data.quarantine_scanned_by', $quality->id);
        $voucherId = $this->useFixtureRole('operator')->postJson("$url/$case/emergency-reissue", ['notes' => 'Replace the failed pump.'])->assertCreated()
            ->assertJsonPath('data.case.status', 'reissue_requested')->json('data.voucher.id');
        $voucher = ExecutionMaterialVoucher::findOrFail($voucherId);
        $lineId = $voucher->lines()->sole()->id;
        $movement = self::API."/warehouse/vouchers/$voucherId/lines/$lineId";
        $this->useFixtureRole('receiving')->postJson("$movement/issue", ['lot' => $replacements[0]->lot_number, 'quantity' => 3])
            ->assertUnprocessable();
        foreach ($replacements as $lot) {
            $payload = ['lot' => $lot->lot_number, 'quantity' => 1];
            $this->useFixtureRole('receiving')->postJson("$movement/issue", $payload)->assertOk();
            $transfer = DB::table('execution_transfers')->where('material_lot_id', $lot->id)->sole();
            $this->assertSame($case, $transfer->replacement_case_id);
            $this->useFixtureRole('operator')->postJson("$movement/receive", [...$payload, 'transfer_id' => $transfer->id])->assertOk();
        }
        $this->assertDatabaseCount('execution_extra_requests', 0);
        $this->postJson("$url/$case/reinstall", [
            'replacements' => array_map(fn ($lot) => ['replacement_identifier' => $lot->lot_number, 'quantity' => 1], $replacements),
            'repair_notes' => 'Installed replacement pump.',
        ])->assertOk()->assertJsonPath('data.status', 'reinstalled')->assertJsonCount(2, 'data.replacement_binding_ids');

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
        $this->travelTo(now()->startOfSecond());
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
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []],
                ['orientation', 'check_item', ['label' => 'Check orientation']]]],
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
        $serial = str_pad('PACK-SN-', UnitSerialisation::IDENTIFIER_MAX_LENGTH, 'S');
        $id = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", [
            'station_id' => $stations[0]->id, 'sn' => $serial, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/$id/label-confirm", ['station_id' => $stations[0]->id, 'scan' => $serial])->assertOk();
        $assembly = ['serial' => $serial, 'station_id' => $stations[0]->id, 'step' => 1];
        $this->postJson(self::API.'/orders/execution/bind', [...$assembly, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $actionsUrl = self::API.'/orders/execution/station-actions';
        $checks = [...$assembly, 'checks' => ['orientation']];
        $this->postJson($actionsUrl, $checks)->assertUnprocessable()->assertJsonValidationErrors(['cycle', 'release']);
        $checks += ['cycle' => 1, 'release' => $order->execution_release_id];
        $this->postJson($actionsUrl, [...$checks, 'cycle' => 2])->assertConflict()->assertHeaderMissing('Location');
        $operation = ['Idempotency-Key' => (string) Str::uuid()];
        $receipt = $this->postJson($actionsUrl, $checks, $operation)->assertOk()->assertHeaderMissing('Location')
            ->assertJsonPath('data.unit.sn', $serial);
        $this->postJson($actionsUrl, $checks, $operation)->assertOk()->assertExactJson($receipt->json());
        $this->postJson(self::API.'/orders/execution/finish', [...$assembly, 'checks' => []])->assertOk();
        $task = $this->postJson(self::API.'/orders/testing/tasks', ['unit_id' => $id, 'sn' => $serial, 'step' => 2,
            'station_id' => $stations[1]->id])->assertCreated()->json('data.id');
        $traveler = self::API."/orders/$order->id/traveler?unit_id=$id&step=2";
        $this->getJson($traveler)->assertOk()->assertJsonPath('data.current.test_report.measurements.0.id', 'pressure');
        $operator->revokePermissionTo(Execution::DEVICE);
        $this->getJson($traveler)->assertOk()->assertJsonMissingPath('data.current.test_report.measurements')
            ->assertJsonMissingPath('data.route.steps.1.test_report.measurements')->assertJsonMissingPath('data.graph.nodes.1.test_report.measurements');
        $operator->givePermissionTo(Execution::DEVICE);
        $badge = $this->badge('operator', 1);
        $focus = ['unit' => $id, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id];
        $this->postJson('/station-terminal/scan', ['code' => $serial, 'operation' => (string) Str::uuid()], $badge)
            ->assertOk()->assertJsonPath('status', 'started');
        $this->getJson('/station-terminal/work?'.http_build_query($focus), $badge)->assertOk()
            ->assertJsonPath('job.next.measurement_definitions.0', ['id' => 'pressure', 'unit' => 'MPa', 'min' => 1, 'max' => 1.5]);
        $operator->revokePermissionTo(Execution::DEVICE);
        $this->getJson('/station-terminal/work?'.http_build_query($focus), $badge)->assertOk()
            ->assertJsonPath('job.next.measurement_definitions', []);
        $operator->givePermissionTo(Execution::DEVICE);
        $body = ['focus' => json_encode($focus), 'task' => $task, 'run_key' => 'MANUAL-API', 'verdict' => 'pass',
            'ended_at' => now()->toIso8601String(), 'reason' => 'Manual readings recorded.',
            'measurements' => json_encode([['id' => 'pressure', 'value' => '1.2', 'unit' => 'MPa']])];
        $this->post(self::INLINE.'/test/manual', $body, $badge)->assertUnprocessable()->assertJsonValidationErrors('original');
        $report = $this->post(self::INLINE.'/test/manual', [...$body, 'original' => UploadedFile::fake()->createWithContent('observations.txt', 'Pressure 1.2 MPa')],
            $badge)->assertCreated()->assertJsonPath('data.status', 'recorded')->json('data.id');
        $original = self::API."/orders/testing/reports/$report/original";
        $this->useFixtureRole('operator')->getJson($traveler)->assertOk()->assertJsonPath('data.test_reports.0.reports.0.can_download_original', true);
        $this->get($original)->assertOk()->assertContent('Pressure 1.2 MPa');
        $operator->revokePermissionTo(Execution::DEVICE);
        $this->getJson($traveler)->assertOk()->assertJsonPath('data.test_reports.0.reports.0.can_download_original', false);
        $this->get($original)->assertForbidden();
        $operator->givePermissionTo(Execution::DEVICE);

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
        $this->postJson('/station-terminal/scan', ['code' => $serial, 'operation' => (string) Str::uuid()], $badge)
            ->assertOk()->assertJsonPath('status', 'started');
        $this->get("$packing?unit=$id", $badge)->assertOk()->assertJsonPath('data.package.state', 'unassigned');
        $pallet = $this->postJson("$packing/pallets", $focus, $badge)->assertCreated()->json('data.container.id');
        $carton = $this->postJson("$packing/cartons", $focus, $badge)->assertCreated()->json('data.container.id');
        $otherPallet = Pallet::factory()->create(['work_order_id' => $order->id, 'batch_id' => SerialUnit::findOrFail($id)->batch_id,
            'active_workstation_id' => $stations[0]->id, 'status' => 'open']);
        $otherCarton = UnitCarton::factory()->create(['work_order_id' => $order->id, 'active_workstation_id' => $stations[1]->id]);
        $this->postJson("$packing/cartons/$otherCarton->id/close", $focus, $badge)->assertConflict();
        $this->postJson("$packing/scan-unit", [...$focus, 'serial' => $serial, 'carton_id' => $carton], $badge)->assertOk()
            ->assertJsonPath('data.package.carton_id', $carton);
        $this->postJson("$packing/cartons/$carton/pallet", [...$focus, 'pallet_id' => $otherPallet->id], $badge)->assertNotFound();
        $cartonRow = UnitCarton::findOrFail($carton);
        $cartonRow->update(['active_workstation_id' => $stations[0]->id]);
        $this->postJson("$packing/cartons/$carton/close", $focus, $badge)->assertNotFound();
        $cartonRow->update(['active_workstation_id' => $stations[1]->id]);
        $this->postJson("$packing/cartons/$carton/pallet", [...$focus, 'pallet_id' => $pallet], $badge)->assertOk();
        $this->postJson("$packing/cartons/$carton/close", $focus, $badge)->assertOk()->assertJsonPath('data.container.status', 'closed');
        $this->postJson("$packing/pallets/$pallet/close", $focus, $badge)->assertOk()->assertJsonPath('data.container.status', 'closed')
            ->assertJsonPath('data.print_jobs.0.status', 'queued')->assertJsonStructure(['data' => ['container' => ['label_url', 'label_zpl_url']]]);
        $this->get("$packing?unit=$id", $badge)->assertOk()->assertJsonCount(2, 'data.print_jobs');
        $this->get("$packing/labels/carton/$carton/zpl", $badge)->assertOk()->assertHeader('Content-Type', 'application/zpl');
        $this->get("/station-terminal/label/packing/carton/$carton", $badge)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson("$packing/labels/carton/$carton/result", ['status' => 'printed'], $badge)->assertOk()->assertJsonPath('data.status', 'printed');
        $this->travel(2)->seconds();
        $this->postJson('/station-terminal/scan', ['code' => $serial, 'operation' => (string) Str::uuid()], $badge)
            ->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson("$packing/put-away", [...$focus, 'bin' => $bin->code, 'pallet_id' => $pallet], $badge)->assertOk()
            ->assertJsonPath('data.stock_document.status', 'posted');
        $this->assertDatabaseCount('execution_stock_units', 1);

        $this->useFixtureRole('operator')->withCookie(config('session.cookie'), Str::random(40));
        $store = self::API.'/orders/execution/store-product';
        $storeInput = ['unit_id' => $id, 'bin' => $bin->code, 'station_id' => $stations[1]->id];
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $result = $this->postJson($store, $storeInput, $key)->assertOk()->json();
        $this->postJson($store, $storeInput, $key)->assertOk()->assertExactJson($result);
        $bin->update(['is_active' => false]);
        $this->postJson($store, $storeInput, $key)->assertNotFound();
        $this->postJson($store, $storeInput)->assertNotFound();
        $bin->update(['is_active' => true]);
        $this->assertDatabaseCount('execution_stock_units', 1);

        DB::table('execution_sales_lines')->insert(['tenant_key' => $operator->tenant_id ?? 0, 'order_no' => 'API-SO', 'line_no' => '10',
            'customer_code' => 'API-CUSTOMER', 'product_type_id' => $order->product_type_id, 'revision' => 'A', 'quantity' => 1,
            'active' => true, 'snapshot_at' => now()]);
        $shipping = self::API.'/shipping';
        $this->withCookie(config('session.cookie'), Str::random(40));
        $dispatch = $this->useFixtureRole('shipping')->get("$shipping/dispatch-scan?barcode=$serial")
            ->assertOk()->assertJsonPath('data.rows.0.serial', $serial)->json('data.identifier');
        $this->fixture['users']['supervisor']->assignRole('Supervisor')->givePermissionTo(Execution::SHIP);
        $shipment = $this->useFixtureRole('supervisor')->withCookie(config('session.cookie'), Str::random(40))
            ->postJson("$shipping/shipments", ['sales_order' => 'API-SO', 'rows' => [['line' => '10', 'serial' => $serial]]])
            ->assertCreated()->assertJsonPath('data.totals.expected', 1)->json('data.id');
        $url = "$shipping/shipments/$shipment";
        $item = $this->useFixtureRole('shipping')->withCookie(config('session.cookie'), Str::random(40))
            ->postJson("$url/scan", ['code' => $dispatch])->assertOk()
            ->assertJsonPath('data.scan.result', 'loaded')->json('data.item.id');
        $this->postJson("$url/items/$item/unload")->assertOk()->assertJsonPath('data.scan.result', 'removed');
        $this->postJson("$url/scan", ['code' => $dispatch])->assertOk()->assertJsonPath('data.scan.result', 'loaded');
        $issueDocuments = $this->postJson("$url/confirm")->assertOk()->assertJsonPath('data.shipment.status', 'confirmed')
            ->assertJsonPath('data.packing_list.items.0.serial', $serial)->assertJsonCount(1, 'data.issue_documents')
            ->assertJsonStructure(['data' => ['issue_documents' => [['document_no', 'posted_at']]]])->json('data.issue_documents');
        $this->getJson($url)->assertOk()->assertJsonPath('data.issue_documents', $issueDocuments);
        foreach ([$serial, $dispatch] as $code) {
            $this->get("$shipping/dispatch-scan?barcode=$code")->assertUnprocessable()
                ->assertJsonPath('errors.execution.0', '该整机已完成发运，不可重复装车。');
        }
        $this->useFixtureRole('operator')->withCookie(config('session.cookie'), Str::random(40))
            ->get($url)->assertOk()->assertJsonMissingPath('data.issue_documents');
        $this->assertDatabaseHas('serial_units', ['id' => $id, 'status' => SerialUnit::STATUS_SHIPPED]);

        $afterSales = User::factory()->create(['tenant_id' => $operator->tenant_id, 'force_password_change' => false]);
        $afterSales->assignRole(ShippedUnitTrace::ROLE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($afterSales, 'web')->withCookie(config('session.cookie'), Str::random(40));
        $trace = $this->get(self::API."/after-sales/unit?serial=$serial")->assertOk()
            ->assertJsonPath('data.shipment.packing_list_available', true)->assertJsonPath('data.product_revision', 'A')->json('data');
        $this->get($trace['tests'][0]['evidence'])->assertOk()->assertContent('Pressure 1.2 MPa')
            ->assertHeader('Content-Disposition', 'attachment; filename=observations.txt');
        $this->postJson(self::API.'/auth/logout')->assertOk();
        $evidence = $trace['tests'][0]['evidence'];
        $this->withSession(['url.intended' => $evidence])->postJson(self::API.'/auth/login', [
            'username' => $afterSales->username, 'password' => 'password',
        ])->assertOk()->assertJsonPath('data.session.resume_path', str_replace(url('/'), '', $evidence));
        $pdf = $this->get($trace['packing_list_url'])->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="packing-list-'.$serial.'.pdf"');
        $digest = hash('sha256', $pdf->getContent());
        $pdf->assertHeader('X-Content-SHA256', $digest);
        $this->assertDatabaseHas('execution_dispatch_units', ['shipment_id' => $shipment, 'packing_list_pdf_sha256' => $digest]);
        $this->travel(2)->seconds();
        $this->get($trace['packing_list_url'])->assertOk()->assertHeader('X-Content-SHA256', $digest);
        DB::table('execution_dispatch_units')->where('shipment_id', $shipment)->update(['packing_list_pdf_sha256' => str_repeat('0', 64)]);
        $this->get($trace['packing_list_url'])->assertConflict();
        DB::table('execution_dispatch_units')->where('shipment_id', $shipment)->update(['packing_list_snapshot' => '{}']);
        $this->get($trace['packing_list_url'])->assertConflict();
    }

    public function test_legacy_packing_list_digest_uses_confirmed_item_and_one_shipped_unit(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        $actor = User::factory()->create(['tenant_id' => $tenant->id, 'force_password_change' => false]);
        $actor->assignRole(ShippedUnitTrace::ROLE);
        $pallet = Pallet::factory()->closed()->create([
            'tenant_id' => $tenant->id,
            'pallet_no' => 'LEGACY-PALLET',
            'quality_status' => Pallet::QUALITY_PASS,
        ]);
        $pallet->update(['status' => PalletStatus::Shipped->value]);
        $shipment = Shipment::factory()->confirmed()->create(['tenant_id' => $tenant->id]);
        ShipmentItem::create(['tenant_id' => $tenant->id, 'shipment_id' => $shipment->id, 'unit_type' => ShipmentItem::TYPE_PALLET,
            'identifier' => $pallet->pallet_no, 'pallet_id' => $pallet->id, 'loaded_at' => $shipment->confirmed_at->copy()->subMinute()]);
        $unit = SerialUnit::factory()->create(['tenant_id' => $tenant->id, 'serial_no' => 'SIM125-REF-U0001',
            'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => $shipment->confirmed_at, 'pallet_id' => $pallet->id]);
        $other = SerialUnit::factory()->create(['tenant_id' => $tenant->id, 'status' => SerialUnit::STATUS_SHIPPED,
            'shipped_at' => $shipment->confirmed_at, 'pallet_id' => $pallet->id]);
        $url = self::API.'/after-sales/packing-list?serial='.$unit->serial_no;
        $pdf = $this->actingAs($actor)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $digest = hash('sha256', $pdf->getContent());
        $pdf->assertHeader('X-Content-SHA256', $digest);
        $other->update(['serial_no' => 'OTHER-SHIPPED-UNIT']);
        $pallet->update(['pallet_no' => 'RENAMED-PALLET']);
        $this->travel(2)->seconds();
        $this->get($url)->assertOk()->assertHeader('X-Content-SHA256', $digest);
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/mes/v1/after-sales/inspection-evidence/'));
        $this->assertCount(1, $routes);
        $this->assertSame('after-sales.inspection-evidence', $routes->first()->getName());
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

    public function test_fqc_decouples_from_last_station_qualification_and_craft(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $operator = $this->fixture['users']['operator'];
        $station1 = $this->fixture['stations'][0];
        $station2 = $this->fixture['stations'][1];

        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['finish', 'finish_step', []]]],
        ]);
        $design['fqc'] = ['Verify enclosure'];
        ProcessInspectionFixture::publish($this->fixture, $design);
        ProcessInspectionFixture::qualify($this->fixture);

        // Give operator Assembly craft cert, keep FQC user without Assembly cert or station qualification
        DB::table('execution_user_certifications')->insert([
            'tenant_key' => $operator->tenant_id ?? 0,
            'user_id' => $operator->id,
            'cert_code' => 'Assembly',
            'cert_name' => 'Assembly',
            'valid_until' => today()->addMonth(),
            'verified_by' => $operator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'FQC-DECOUPLED');
        $serial = 'FQC-DEC-01';
        $unitId = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", [
            'station_id' => $station1->id, 'sn' => $serial, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/$unitId/label-confirm", ['station_id' => $station1->id, 'scan' => $serial])->assertOk();
        $this->postJson(self::API.'/orders/execution/bind', ['serial' => $serial, 'station_id' => $station1->id, 'step' => 1, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', ['serial' => $serial, 'station_id' => $station1->id, 'step' => 1, 'checks' => []])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', ['serial' => $serial, 'station_id' => $station2->id, 'step' => 2, 'checks' => []])->assertOk();

        // FQC user has NO station qualification and NO Assembly certification
        $fqcUser = $this->fixture['users']['fqc'];
        DB::table('execution_qualifications')->where('user_id', $fqcUser->id)->delete();
        DB::table('execution_user_certifications')->where('user_id', $fqcUser->id)->delete();

        $sign = ['serial' => $serial, 'station_id' => null, 'checks' => ['Verify enclosure']];
        $this->withCredentials()->useFixtureRole('fqc')->get(self::API.'/quality/fqc-queue')->assertOk();
        $challenge = $this->useFixtureRole('fqc')
            ->postJson(self::API.'/quality/fqc/signature', $sign)
            ->assertOk()->json('data.challenge');
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson(self::API.'/quality/fqc', [
            ...$sign, 'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD, 'quality_challenge' => $challenge,
        ])->assertOk()->assertJsonPath('data.receipt.verified', true);

        $fqcHistory = DB::table('unit_step_history')
            ->where('serial_unit_id', $unitId)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($fqcHistory);
        $this->assertNull($fqcHistory->workstation_id);
    }

    public function test_traveler_inline_packaging_api_four_dimensions_and_auto_claim(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $station1 = $this->fixture['stations'][0];
        $station2 = $this->fixture['stations'][1];
        $packCap = \App\Models\WorkstationType::create([
            'tenant_id' => $station2->line->tenant_id,
            'code' => 'PACK-CAP',
            'name' => 'Packing',
            'is_active' => true,
        ]);
        $station2->update(['workstation_type_id' => $packCap->id]);
        $catalog = app(\App\Services\Execution\StandardActions::class);
        $eng = $this->fixture['users']['engineer'];
        $design = [
            'title' => 'Traveler Packing Route', 'source' => 'trial', 'line_id' => $this->fixture['line']->id,
            'bom' => [['id' => $this->fixture['material']->id, 'supply_mode' => 'factory_bind', 'step_id' => 'op1', 'qty' => 1, 'revision' => 'A']],
            'fqc' => ['Verify enclosure'],
            'steps' => [
                ['id' => 'op1', 'number' => 1, 'name' => 'Op 1', 'responsible' => 'Assembly', 'station_id' => $station1->id, 'actions' => [
                    ['id' => 'lbl', 'action_version_id' => $catalog->add($eng, ['code' => 'lbl_pk', 'name' => 'lbl', 'kind' => 'unit_label_confirm', 'parameters' => []])],
                    ['id' => 'mat', 'action_version_id' => $catalog->add($eng, ['code' => 'mat_pk', 'name' => 'mat', 'kind' => 'material_bind', 'parameters' => []])],
                    ['id' => 'fin1', 'action_version_id' => $catalog->add($eng, ['code' => 'fin1_pk', 'name' => 'fin1', 'kind' => 'finish_step', 'parameters' => []])],
                ]],
                ['id' => 'pack', 'number' => 2, 'name' => 'Pack', 'responsible' => 'Pack', 'capability_id' => $packCap->id, 'actions' => [
                    ['id' => 'pk', 'action_version_id' => $catalog->add($eng, ['code' => 'pk_act', 'name' => 'pk', 'kind' => 'pack_to_stock', 'parameters' => []])],
                ]],
            ],
            'graph' => ['version' => 1, 'edges' => [['from' => 'op1', 'to' => 'pack']]],
        ];
        ProcessInspectionFixture::publish($this->fixture, $design);
        ProcessInspectionFixture::qualify($this->fixture);
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'TRV-PACK-01');
        $serial = 'TRV-PK-01';
        $unitId = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", [
            'station_id' => $station1->id, 'sn' => $serial, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/$unitId/label-confirm", ['station_id' => $station1->id, 'scan' => $serial])->assertOk();
        $this->postJson(self::API.'/orders/execution/bind', ['serial' => $serial, 'station_id' => $station1->id, 'step' => 1, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', ['serial' => $serial, 'station_id' => $station1->id, 'step' => 1, 'checks' => []])->assertOk();

        $sign = ['serial' => $serial, 'checks' => ['Verify enclosure']];
        $this->withCredentials()->useFixtureRole('fqc')->get(self::API.'/quality/fqc-queue')->assertOk();
        $challenge = $this->useFixtureRole('fqc')
            ->postJson(self::API.'/quality/fqc/signature', $sign)
            ->assertOk()->json('data.challenge');
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson(self::API.'/quality/fqc', [
            ...$sign, 'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD, 'quality_challenge' => $challenge,
        ])->assertOk();

        $base = self::API."/orders/units/$unitId/packaging";
        unset($this->defaultCookies[config('session.cookie')]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        // 401 Unauthenticated
        $this->getJson($base)->assertUnauthorized();
        $this->postJson("$base/cartons", [])->assertUnauthorized();

        // 403 Unauthorized role / workstation / forced password
        $this->useFixtureRole('fqc')->getJson($base)->assertForbidden();
        $ws = User::factory()->create(['tenant_id' => $this->fixture['users']['operator']->tenant_id, 'account_type' => 'workstation', 'force_password_change' => false]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($ws)->getJson($base)->assertForbidden();
        $forced = User::factory()->create(['tenant_id' => $this->fixture['users']['operator']->tenant_id, 'force_password_change' => true]);
        $forced->givePermissionTo(Execution::OPERATE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($forced)->getJson($base)->assertForbidden();

        // 404 Cross-tenant
        $otherOp = $this->userInOtherTenant(Execution::OPERATE)->refresh();
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($otherOp)->getJson($base)->assertNotFound();
        $this->postJson("$base/cartons", ['station_id' => $station2->id])->assertNotFound();

        // 200 / 201 Happy path + auto-claim on Step 2 (packing step)
        $this->useFixtureRole('operator')->getJson($base)->assertOk()->assertJsonPath('data.package.state', 'unassigned');
        $pallet = $this->postJson("$base/pallets", ['station_id' => $station2->id, 'code' => 'TRV-PAL-01'])
            ->assertCreated()->json('data.container.id');
        $this->assertDatabaseHas('execution_station_claims', [
            'card_id' => Execution::card(SerialUnit::findOrFail($unitId))->id, 'step_no' => 2, 'workstation_id' => $station2->id,
        ]);
        $carton = $this->postJson("$base/cartons", ['station_id' => $station2->id, 'code' => 'TRV-CTN-01'])
            ->assertCreated()->json('data.container.id');
        $this->postJson("$base/pack", ['station_id' => $station2->id, 'carton_id' => $carton])->assertOk()
            ->assertJsonPath('data.package.carton_id', $carton);
        $this->postJson("$base/cartons/$carton/pallet", ['station_id' => $station2->id, 'pallet_id' => $pallet])->assertOk();
        $this->postJson("$base/cartons/$carton/close", ['station_id' => $station2->id])->assertOk();
        $this->postJson("$base/pallets/$pallet/close", ['station_id' => $station2->id])->assertOk()
            ->assertJsonPath('data.package.state', 'sealed');
    }

    public function test_orders_search_matches_product_code_and_unit_serial(): void
    {
        $this->prepareVoucherFixture();
        $order = $this->releaseOrder(1);
        $unit = SerialUnit::factory()->create([
            'tenant_id' => $order->tenant_id,
            'work_order_id' => $order->id,
            'batch_id' => \App\Models\Batch::factory()->create(['work_order_id' => $order->id])->id,
            'serial_no' => 'SRCH-UNIT-777',
            'psn' => 'SRCH-PSN-777',
        ]);

        $this->useFixtureRole('operator')->getJson(self::API.'/orders?search=CDU-SERIAL')
            ->assertOk()->assertJsonPath('data.0.id', $order->id);
        $this->getJson(self::API.'/orders?search='.$unit->serial_no)
            ->assertOk()->assertJsonPath('data.0.id', $order->id);
        $this->getJson(self::API.'/orders?search=NO-SUCH-CODE')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_internal_trace_returns_process_inspections_and_streams_evidence_four_dimensions(): void
    {
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($this->fixture);
        $sheet = InspectionSampleTemplates::waterRefillUnit();
        ProcessInspectionFixture::publish($this->fixture, ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['water', 'inspection_sheet', $sheet], ['finish', 'finish_step', []]]],
        ]));
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'TRC-EVID-01');
        $serial = 'TRC-EV-01';
        $s1 = $this->fixture['stations'][0]->id;
        $s2 = $this->fixture['stations'][1]->id;
        $unitId = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", [
            'station_id' => $s1, 'sn' => $serial, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/$unitId/label-confirm", ['station_id' => $s1, 'scan' => $serial])->assertOk();
        $this->postJson(self::API.'/orders/execution/bind', ['serial' => $serial, 'station_id' => $s1, 'step' => 1, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', ['serial' => $serial, 'station_id' => $s1, 'step' => 1, 'checks' => []])->assertOk();
        $evId = $this->post(self::API."/orders/units/$unitId/inspection/evidence", [
            'focus' => json_encode(['unit' => $unitId, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id]),
            'station_id' => $s2, 'action_id' => 'water', 'item_id' => 'visual_check', 'photo' => UploadedFile::fake()->image('trace.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.evidence.id');

        $supervisor = $this->fixture['users']['supervisor'];
        $supervisor->givePermissionTo('view work orders');
        $this->useFixtureRole('supervisor')->getJson(self::API."/trace/search?type=serial&q=$serial")
            ->assertOk()
            ->assertJsonPath('data.process_inspections.inspection_evidences.0.id', $evId);

        $evUrl = self::API."/trace/inspection-evidence/$evId";
        // 401 unauth
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest()->get($evUrl)->assertUnauthorized();

        // 403 After Sales + user without view work orders
        $afterSales = User::factory()->create(['tenant_id' => $supervisor->tenant_id, 'force_password_change' => false]);
        $afterSales->assignRole(ShippedUnitTrace::ROLE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($afterSales)->get($evUrl)->assertForbidden();
        $noPerm = User::factory()->create(['tenant_id' => $supervisor->tenant_id, 'force_password_change' => false]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($noPerm)->get($evUrl)->assertForbidden();

        // 404 cross-tenant and inaccessible line
        $otherTenant = $this->userInOtherTenant('view work orders');
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($otherTenant)->get($evUrl)->assertNotFound();
        $otherLineUser = User::factory()->create(['tenant_id' => $supervisor->tenant_id, 'force_password_change' => false]);
        $otherLineUser->givePermissionTo('view work orders');
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($otherLineUser)->get($evUrl)->assertNotFound();

        // 200 authorized internal user
        $this->useFixtureRole('supervisor')->get($evUrl)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    }

    private function assignBadge(string $role, string $code): void
    {
        $operator = $this->fixture['users'][$role];
        $admin = User::factory()->admin()->create(['tenant_id' => $operator->tenant_id]);
        $operator->update(['worker_id' => Worker::factory()->create(['tenant_id' => $operator->tenant_id])->id]);
        app(StationBadgeAccess::class)->assign($admin, $operator->id, $code);
    }

    private function badge(string $role, int $station, string $code = '70000533', bool $assign = true): array
    {
        if ($assign) {
            $this->assignBadge($role, $code);
        }
        $operator = $this->fixture['users'][$role];
        $pairing = bin2hex(random_bytes(32));
        StationTerminal::create(['tenant_id' => $operator->tenant_id, 'workstation_id' => $this->fixture['stations'][$station]->id,
            'token_hash' => hash('sha256', $pairing), 'bound_at' => now()]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest('web')->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $pairing);

        return ['X-Station-Session' => $this->postJson('/station-terminal/badge', ['code' => $code, 'revision' => 0, 'intent' => 'auto'])
            ->assertOk()->json('worker.session_id')];
    }
}
