<?php

namespace Tests\Feature;

use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Line;
use App\Models\Material;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\UnitQualityService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Support\MaterialVoucherFixture;
use Tests\TestCase;

class BadPartClosedLoopTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->prepareVoucherFixture();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_removed_part_is_quarantined_reissued_reinstalled_and_closed_with_passing_retest(): void
    {
        $order = $this->releaseOrder(1);
        $actor = $this->fixture['users']['operator'];
        $warehouse = $this->fixture['users']['receiving'];
        $quality = $this->fixture['users']['quality'];
        $original = $this->stockLot('ORIGINAL-PART');
        $replacement = $this->stockLot('REPLACEMENT-PART');
        $materials = app(MaterialVoucherService::class);
        $workflow = app(BadPartWorkflowService::class);
        $releaseVoucher = Voucher::where('work_order_id', $order->id)->sole();
        $initial = $materials->issueLine($releaseVoucher, $releaseVoucher->lines()->sole(), [
            'lot' => $original->lot_number, 'quantity' => 1,
        ], $warehouse);
        $materials->receiveLine($releaseVoucher, $initial, ['lot' => $original->lot_number, 'quantity' => 1], $actor);

        $unit = $this->launchUnit($order->id);
        $assembly = ['serial' => $unit->psn, 'number' => 1, 'station_id' => $this->fixture['stations'][0]->id];
        $this->executionAction('operator', 'bind', [...$assembly, 'lot' => $original->lot_number, 'quantity' => 1]);
        $removed = $unit->components()->installed()->sole();
        $this->completeAssemblyAndTest($unit, 'INITIAL-FAIL', 'fail');
        $failedTest = DB::table('execution_tests')->where('run_key', 'INITIAL-FAIL')->firstOrFail();
        $this->executionAction('quality', 'rework', [...$assembly, 'test_step' => 2, 'reason' => 'Failed leak test']);
        $this->executionAction('operator', 'claim', $assembly);

        $case = $workflow->register([
            'serial_unit_id' => $unit->id,
            'step_no' => 1,
            'component_id' => $removed->id,
            'station_id' => $assembly['station_id'],
            'defect_category' => 'leak',
            'defect_reason' => 'Pump housing leaks under pressure.',
        ], $actor);
        $this->assertSame('registered', $case->status);
        $this->assertSame($unit->id, $case->serial_unit_id);
        $this->assertSame($failedTest->card_id, $case->card_id);
        $this->assertSame($removed->id, $case->removed_component_id);
        $this->assertSame($actor->id, $case->reported_by);
        $this->assertNotNull($removed->fresh()->unbound_at);
        $this->assertDatabaseHas('execution_component_recoveries', ['binding_id' => $removed->id, 'removed_by' => $actor->id, 'decided_at' => null]);

        try {
            $workflow->requestEmergencyReissue($case, $actor);
            $this->fail('A part awaiting quarantine received a replacement voucher.');
        } catch (ValidationException) {
            $this->assertNull($case->fresh()->emergency_voucher_id);
        }
        try {
            $workflow->scanToQuarantine($case, 'CDU-R01', $actor);
            $this->fail('An ordinary stock bin accepted a bad part.');
        } catch (ValidationException) {
            $this->assertNull($case->fresh()->quarantine_scanned_at);
        }
        $case = $workflow->scanToQuarantine($case, 'QUAR-01', $actor);
        $this->assertSame('quarantined', $case->status);
        $this->assertSame(ReceivingLocation::where('code', 'QUAR-01')->sole()->id, $case->quarantine_location_id);
        $this->assertSame($actor->id, $case->quarantine_scanned_by);
        $this->assertNotNull($case->quarantine_scanned_at);

        $voucher = $workflow->requestEmergencyReissue($case, $actor, 'Replace before restarting the test.');
        $this->assertTrue($voucher->is($workflow->requestEmergencyReissue($case, $actor)));
        $this->assertSame('reissue_requested', $case->fresh()->status);
        $this->assertSame($voucher->id, $case->fresh()->emergency_voucher_id);
        $this->assertSame('emergency_reissue', $voucher->voucher_type);
        $this->assertSame('urgent', $voucher->priority);
        $this->assertSame($case->id, $voucher->bad_part_case_id);
        $this->assertSame($unit->id, $voucher->serial_unit_id);

        $line = $materials->issueLine($voucher, $voucher->lines()->sole(), ['lot' => $replacement->lot_number, 'quantity' => 1], $warehouse);
        $transfer = DB::table('execution_transfers')->where('id', $line->linked_transfer_ids[0])->firstOrFail();
        $this->assertSame($case->id, $transfer->replacement_case_id);
        $this->assertSame($line->id, $transfer->voucher_line_id);
        $this->assertSame($replacement->id, $transfer->material_lot_id);
        $this->assertSame($transfer->stock_document_id, $line->linked_stock_document_ids[0]);
        $this->assertSame(9.0, (float) $replacement->fresh()->quantity_available);
        $this->assertSame('reissue_requested', $case->fresh()->status);
        $this->assertDatabaseCount('execution_extra_requests', 0);
        $materials->receiveLine($voucher, $line, ['lot' => $replacement->lot_number, 'quantity' => 0], $actor);
        $this->assertSame('discrepancy', $voucher->fresh()->status);
        $this->assertSame('reissue_requested', $case->fresh()->status);
        $this->executionAction('operator', 'supplement-material', [
            'order_id' => $order->id, 'lot' => $replacement->lot_number, 'transfer_id' => $transfer->id,
            'quantity' => 1, 'reference' => 'FOUND-REPLACEMENT', 'reason' => 'Replacement confirmed.',
        ]);
        $this->assertSame('received', $voucher->fresh()->status);
        $this->assertSame('reissued', $case->fresh()->status);

        $case = $workflow->recordReinstall($case, [
            'replacement_identifier' => $replacement->lot_number,
            'station_id' => $assembly['station_id'],
            'repair_notes' => 'Installed replacement pump.',
        ], $actor);
        $this->assertSame('reinstalled', $case->status);
        $this->assertSame($replacement->lot_number, $case->replacement_identifier);
        $installed = $unit->components()->installed()->sole();
        $this->assertSame($installed->id, $case->replacement_binding_id);
        $this->assertSame($installed->id, $line->fresh()->replacement_binding_id);
        $this->assertDatabaseHas('execution_reworks', ['id' => $case->rework_id, 'status' => 'awaiting_retest']);
        try {
            $workflow->recordRetestAndClose($case, ['retest_id' => $failedTest->id], $quality);
            $this->fail('Pre-replacement failed evidence closed the case.');
        } catch (ValidationException) {
            $this->assertNull($case->fresh()->closed_at);
        }

        $this->completeAssemblyAndTest($unit, 'AFTER-REPLACEMENT', 'pass');
        $test = DB::table('execution_tests')->where('run_key', 'AFTER-REPLACEMENT')->firstOrFail();
        $this->useFixtureRole('quality')->getJson("/api/mes/v1/quality/bad-parts/$case->id")->assertOk()
            ->assertJsonStructure(['data' => ['close_ipqc_step_no']])->assertJsonPath('data.close_ipqc_step_no', null)
            ->assertJsonPath('data.eligible_close_evidences.0.type', 'retest_id');
        $case = $workflow->recordRetestAndClose($case, ['retest_id' => $test->id], $quality);
        $this->assertSame('closed', $case->status);
        $this->assertSame($test->id, $case->retest_id);
        $this->assertSame($quality->id, $case->closed_by);
        $this->assertNotNull($case->closed_at);
        $this->assertDatabaseHas('execution_reworks', ['id' => $case->rework_id, 'status' => 'closed']);
        $this->assertFalse(Execution::holds(Execution::card($unit))->exists());
    }

    public function test_bad_part_list_only_offers_active_material_quarantine_bins_in_the_current_tenant(): void
    {
        $url = '/api/mes/v1/quality/bad-parts';
        $rawBin = ReceivingLocation::with('warehouse')->where('code', 'QUAR-01')->sole();
        ReceivingLocation::where('code', str_repeat('Q', 128))->sole()->update(['is_active' => false]);
        ReceivingLocation::where('code', 'CDU-F01')->sole()->update(['is_quarantine' => true]);
        $mixed = Warehouse::factory()->create(['kind' => Warehouse::KIND_MIXED, 'code' => 'MIX', 'name' => '混合仓']);
        $mixedBin = ReceivingLocation::create([
            'warehouse_id' => $mixed->id, 'code' => 'MIX-01', 'name' => '混合仓隔离区', 'is_quarantine' => true,
        ]);
        $foreign = Warehouse::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        ReceivingLocation::create([
            'tenant_id' => $foreign->tenant_id, 'warehouse_id' => $foreign->id,
            'code' => 'FOREIGN-01', 'name' => '其他组织隔离区', 'is_quarantine' => true,
        ]);

        $this->useFixtureRole('tester')->getJson($url)->assertForbidden()->assertJsonMissingPath('meta.quarantine_bins');
        $this->useFixtureRole('receiving')->getJson("$url?per_page=0")->assertUnprocessable();
        $this->getJson("$url?per_page=1")->assertOk()->assertJsonPath('meta.quarantine_bins', [
            [
                'id' => $mixedBin->id, 'code' => $mixedBin->code, 'name' => $mixedBin->name,
                'warehouse_code' => $mixed->code, 'warehouse_name' => $mixed->name,
            ],
            [
                'id' => $rawBin->id, 'code' => $rawBin->code, 'name' => $rawBin->name,
                'warehouse_code' => $rawBin->warehouse->code, 'warehouse_name' => $rawBin->warehouse->name,
            ],
        ]);

        $mixed->update(['is_active' => false]);
        $rawBin->update(['is_active' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.quarantine_bins', []);
    }

    public function test_bad_part_and_quarantine_locations_are_tenant_scoped(): void
    {
        $order = $this->releaseOrder(1);
        $actor = $this->fixture['users']['operator'];
        $lot = $this->stockLot('INITIAL-LOT');
        $materials = app(MaterialVoucherService::class);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $materials->issueLine($voucher, $voucher->lines()->sole(), ['lot' => $lot->lot_number, 'quantity' => 1], $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $line, ['lot' => $lot->lot_number, 'quantity' => 1], $actor);
        $unit = $this->launchUnit($order->id);
        $workflow = app(BadPartWorkflowService::class);
        $case = $workflow->register([
            'serial_unit_id' => $unit->id, 'defect_reason' => 'Visible defect', 'step_no' => 1,
            'raise_hold' => true, 'retest_step_no' => 2,
        ], $this->fixture['users']['quality']);
        $this->assertNotNull($case->rework_id);
        $this->assertTrue(Execution::holds(Execution::card($unit))->exists());

        $other = $this->userInOtherTenant(Execution::OPERATE);
        $warehouse = Warehouse::factory()->create(['tenant_id' => $other->tenant_id]);
        $foreignBin = ReceivingLocation::create([
            'tenant_id' => $other->tenant_id, 'warehouse_id' => $warehouse->id,
            'code' => 'FOREIGN-QUARANTINE', 'name' => 'Foreign quarantine', 'is_active' => true, 'is_quarantine' => true,
        ]);
        try {
            $workflow->scanToQuarantine($case, $foreignBin->code, $actor);
            $this->fail('Another tenant\'s location accepted the bad part.');
        } catch (ValidationException) {
            $this->assertSame('registered', $case->fresh()->status);
        }
        $this->expectException(ModelNotFoundException::class);
        $workflow->scanToQuarantine($case, 'QUAR-01', $other);
    }

    public function test_quality_registration_without_station_rechecks_the_claimed_installation_station(): void
    {
        $order = $this->releaseOrder(1);
        $operator = $this->fixture['users']['operator'];
        $station = $this->fixture['stations'][0];
        $lot = $this->stockLot('OMITTED-STATION-PART');
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $materials = app(MaterialVoucherService::class);
        $issued = $materials->issueLine($voucher, $voucher->lines()->sole(), [
            'lot' => $lot->lot_number, 'quantity' => 1,
        ], $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $issued, ['lot' => $lot->lot_number, 'quantity' => 1], $operator);
        $unit = $this->launchUnit($order->id);
        $this->executionAction('operator', 'bind', [
            'serial' => $unit->psn, 'number' => 1, 'station_id' => $station->id,
            'lot' => $lot->lot_number, 'quantity' => 1,
        ]);
        $binding = $unit->components()->installed()->sole();
        $this->useFixtureRole('quality');
        $input = [
            'serial_unit_id' => $unit->id, 'component_id' => $binding->id,
            'defect_category' => 'leak', 'defect_reason' => 'Housing leaks under pressure.',
        ];
        $url = '/api/mes/v1/quality/bad-parts';
        $otherLine = Line::factory()->create(['tenant_id' => $order->tenant_id]);
        $foreign = Tenant::factory()->create();

        $station->update(['is_active' => false]);
        $this->postJson($url, $input)->assertUnprocessable();
        $station->update(['is_active' => true, 'line_id' => $otherLine->id]);
        $this->postJson($url, $input)->assertUnprocessable();
        $station->update(['line_id' => $order->line_id]);
        $station->forceFill(['tenant_id' => $foreign->id])->save();
        $this->postJson($url, $input)->assertUnprocessable();
        $station->forceFill(['tenant_id' => $order->tenant_id])->save();
        $station->delete();
        $this->postJson($url, $input)->assertUnprocessable();
        $this->assertNull($binding->fresh()->unbound_at);
        $this->assertDatabaseCount('execution_bad_part_cases', 0);

        $station->restore();
        $this->postJson($url, $input)->assertCreated()->assertJsonPath('data.removed_component_id', $binding->id)
            ->assertJsonStructure(['data' => ['close_ipqc_step_no']])->assertJsonPath('data.close_ipqc_step_no', null);
        $this->useFixtureRole('supervisor')->getJson($url)->assertOk()
            ->assertJsonStructure(['data' => [['close_ipqc_step_no']]])->assertJsonPath('data.0.close_ipqc_step_no', null);
        $this->assertNotNull($binding->fresh()->unbound_at);
    }

    public function test_inline_ipqc_uses_the_closed_non_device_rework_step_only_after_repair(): void
    {
        [$case, $voucher, $unit] = $this->emergencyForRemovedPart();
        $url = '/api/mes/v1/quality/bad-parts';
        $movement = ['lot' => $this->stockLot('IPQC-REPLACEMENT')->lot_number, 'quantity' => 1];
        $materials = app(MaterialVoucherService::class);
        $line = $materials->issueLine($voucher, $voucher->lines()->sole(), $movement, $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $line, $movement, $this->fixture['users']['operator']);
        $this->useFixtureRole('operator')->postJson("$url/$case->id/reinstall", [
            'station_id' => $this->fixture['stations'][0]->id, 'replacement_identifier' => $movement['lot'],
        ])->assertOk()->assertJsonPath('data.close_ipqc_step_no', 1);

        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $plan['steps'][] = [...Execution::unitStep($plan, 1), 'id' => 'visual', 'number' => 3, 'name' => '外观复检'];
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => Execution::json($plan)]);
        $rework = DB::table('execution_reworks')->insertGetId([
            'card_id' => $card->id, 'target_step' => $case->step_no, 'test_step' => 3, 'reason' => '更换后复检外观',
            'status' => 'open', 'opened_by' => $this->fixture['users']['quality']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $case->refresh()->update(['rework_id' => $rework]);
        $this->useFixtureRole('quality')->getJson("$url/$case->id")->assertOk()
            ->assertJsonStructure(['data' => ['close_ipqc_step_no']])->assertJsonPath('data.close_ipqc_step_no', null);

        DB::table('execution_reworks')->where('id', $rework)->update(['status' => 'closed', 'repaired_at' => now(), 'closed_at' => now()]);
        $this->getJson("$url?status=reinstalled")->assertOk()->assertJsonPath('data.0.id', $case->id)
            ->assertJsonPath('data.0.step_no', 1)->assertJsonPath('data.0.close_ipqc_step_no', 3)
            ->assertJsonCount(0, 'data.0.eligible_close_evidences');
        $this->getJson("$url/$case->id")->assertOk()->assertJsonPath('data.close_ipqc_step_no', 3);
    }

    public function test_emergency_reinstall_validates_all_bindings_against_each_received_lot(): void
    {
        [$case, $voucher, $unit] = $this->emergencyForRemovedPart(2);
        $materials = app(MaterialVoucherService::class);
        $workflow = app(BadPartWorkflowService::class);
        $operator = $this->fixture['users']['operator'];
        $warehouse = $this->fixture['users']['receiving'];
        $lots = [$this->stockLot('REPLACEMENT-A'), $this->stockLot('REPLACEMENT-B')];
        $line = $voucher->lines()->sole();
        foreach ($lots as $lot) {
            $line = $materials->issueLine($voucher, $line, ['lot' => $lot->lot_number, 'quantity' => 1], $warehouse);
            $materials->receiveLine($voucher, $line, [
                'transfer_id' => last($line->linked_transfer_ids), 'lot' => $lot->lot_number, 'quantity' => 1,
            ], $operator);
        }
        $this->assertSame('reissued', $case->fresh()->status);

        $normal = $materials->createProductionRequest($voucher->workOrder, [['material_id' => $line->material_id, 'quantity' => 1]], $operator);
        $normalLine = $materials->issueLine($normal, $normal->lines()->sole(), ['lot' => $lots[0]->lot_number, 'quantity' => 1], $warehouse);
        $materials->receiveLine($normal, $normalLine, ['lot' => $lots[0]->lot_number, 'quantity' => 1], $operator);
        $station = $this->fixture['stations'][0]->id;
        try {
            $workflow->recordReinstall($case, ['station_id' => $station, 'replacement_identifier' => $lots[0]->lot_number, 'quantity' => 2], $operator);
            $this->fail('Stock signed against another voucher covered the emergency replacement.');
        } catch (ValidationException) {
            $this->assertCount(0, $unit->components()->installed()->get());
        }

        $payload = [
            'station_id' => $station,
            'replacements' => array_map(fn ($lot) => ['replacement_identifier' => $lot->lot_number, 'quantity' => 1], $lots),
        ];
        $case = $workflow->recordReinstall($case, $payload, $operator);
        $ids = $unit->components()->installed()->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $ids);
        $this->assertSame($ids, $case->replacement_binding_ids);
        $this->assertNull($case->replacement_binding_id);
        $this->assertTrue($case->is($workflow->recordReinstall($case, $payload, $operator)));
        $this->assertTrue($case->is($workflow->recordReinstall($case, ['replacement_binding_ids' => array_reverse($ids)], $operator)));
        $this->executionAction('quality', 'ipqc', [
            'serial' => $unit->psn, 'number' => 1, 'station_id' => $station, 'scope' => 'unit', 'passed' => true, 'reason' => 'Replacements verified',
        ]);
        $inspection = DB::table('execution_ipqc')->where('card_id', $case->card_id)->sole();
        $this->assertSame('closed', $workflow->recordRetestAndClose($case, ['reinspection_id' => $inspection->id], $this->fixture['users']['quality'])->status);
    }

    public function test_emergency_written_off_shortage_can_be_redelivered_without_erasing_the_original_issue(): void
    {
        [$case, $voucher] = $this->emergencyForRemovedPart();
        $replacement = $this->stockLot('SHORT-SIGN-REPLACEMENT');
        $service = app(MaterialVoucherService::class);
        $warehouse = $this->fixture['users']['receiving'];
        $operator = $this->fixture['users']['operator'];
        $dispatch = ['lot' => $replacement->lot_number, 'quantity' => 1, 'reference' => 'INITIAL'];
        $line = $service->issueLine($voucher, $voucher->lines()->sole(), $dispatch, $warehouse);
        $old = $line->linked_transfer_ids[0];
        $service->receiveLine($voucher, $line, ['lot' => $replacement->lot_number, 'quantity' => 0], $operator);
        $this->writeOff($voucher, $old, $replacement->lot_number, 1);
        $this->assertSame('discrepancy', $voucher->fresh()->status);
        $this->assertSame('reissue_requested', $case->fresh()->status);
        try {
            $service->issueLine($voucher, $line, [...$dispatch, 'quantity' => 1.001, 'reference' => 'OVER'], $warehouse);
            $this->fail('Redelivery exceeded the written-off replacement quantity.');
        } catch (ValidationException) {
            $this->assertSame([$old], $line->fresh()->linked_transfer_ids);
        }

        $line = $service->issueLine($voucher, $line, [...$dispatch, 'reference' => 'REDELIVERY'], $warehouse);
        $this->assertSame('2.0000', $line->qty_issued);
        $this->assertDatabaseHas('execution_transfers', ['id' => $old, 'quantity' => 1, 'received_qty' => 0, 'written_off_qty' => 1]);
        $this->assertDatabaseHas('execution_transfer_adjustments', ['transfer_id' => $old, 'kind' => 'write_off', 'quantity' => 1]);
        $this->assertSame('reissue_requested', $case->fresh()->status);
        $service->receiveLine($voucher, $line, ['transfer_id' => $line->linked_transfer_ids[1], 'lot' => $replacement->lot_number, 'quantity' => 1], $operator);
        $this->assertSame('reissued', $case->fresh()->status);
        $this->assertSame('received', $voucher->fresh()->status);
        $this->assertSame('0.0000', $line->fresh()->qty_discrepancy);
    }

    public function test_warehouse_can_close_a_settled_emergency_exception_with_a_reason(): void
    {
        [$case, $voucher] = $this->emergencyForRemovedPart();
        $replacement = $this->stockLot('UNAVAILABLE-REPLACEMENT');
        $service = app(MaterialVoucherService::class);
        $warehouse = $this->fixture['users']['receiving'];
        $line = $service->issueLine($voucher, $voucher->lines()->sole(), ['lot' => $replacement->lot_number, 'quantity' => 1], $warehouse);
        $service->receiveLine($voucher, $line, ['lot' => $replacement->lot_number, 'quantity' => 0], $this->fixture['users']['operator']);
        try {
            $service->closeVoucher($voucher, $warehouse, 'Replacement unavailable');
            $this->fail('An open receipt shortage was treated as settled.');
        } catch (ValidationException) {
            $this->assertFalse($voucher->fresh()->status === 'closed');
        }
        $this->writeOff($voucher, $line->linked_transfer_ids[0], $replacement->lot_number, 1);
        try {
            $service->closeVoucher($voucher, $warehouse);
            $this->fail('The abandoned emergency was closed without a reason.');
        } catch (ValidationException) {
            $this->assertSame('reissue_requested', $case->fresh()->status);
        }
        $closed = $service->closeVoucher($voucher, $warehouse, 'Replacement unavailable');
        $this->assertSame('closed', $closed->status);
        $this->assertSame('Replacement unavailable', $closed->exception_reason);
        $this->assertSame('cancelled', $case->fresh()->status);
        $this->assertSame($voucher->id, $case->fresh()->emergency_voucher_id);
        $this->assertSame($warehouse->id, $case->fresh()->closed_by);
        $this->assertSame('1.0000', $line->fresh()->qty_discrepancy);
    }

    public function test_one_physical_milliunit_of_a_high_ratio_substitute_blocks_reissue_until_received(): void
    {
        [$case, $voucher] = $this->emergencyForRemovedPart();
        $warehouse = $this->fixture['users']['receiving'];
        $operator = $this->fixture['users']['operator'];
        $alternate = Material::where('code', 'CDU-WRONG')->sole();
        $lot = $this->stockLot('HIGH-RATIO-SUBSTITUTE', $alternate, 'R2', stockQuantity: 101);
        $approvals = app(SubstituteApprovals::class);
        $approvals->register($voucher->workOrder, [
            'step_no' => 1, 'primary_material_id' => $case->material_id, 'primary_revision' => 'A',
            'actual_material_code' => $alternate->code, 'actual_revision' => 'R2', 'scope' => 'order',
            'primary_quantity' => 1, 'actual_quantity' => 100, 'valid_from' => today()->toDateString(), 'valid_until' => today()->toDateString(),
            'requires_quality' => true, 'reason' => 'Verified alternate', 'engineering_reference' => 'ENG-FRACTION',
        ], $this->fixture['users']['engineer']);
        $approval = DB::table('execution_substitute_approvals')->sole();
        $approvals->confirmQuality($voucher->workOrder, $approval->id, 'QA-FRACTION', $this->fixture['users']['quality']);

        $service = app(MaterialVoucherService::class);
        $dispatch = ['lot' => $lot->lot_number, 'quantity' => '100.000', 'substitute_approval_id' => $approval->id];
        $line = $service->issueLine($voucher, $voucher->lines()->sole(), $dispatch, $warehouse);
        $first = $line->linked_transfer_ids[0];
        $service->receiveLine($voucher, $line, ['lot' => $lot->lot_number, 'quantity' => '99.999'], $operator);
        $this->assertSame('discrepancy', $voucher->fresh()->status);
        $this->writeOff($voucher, $first, $lot->lot_number, 0.001);
        $this->assertSame('0.0000', $line->fresh()->qty_discrepancy);
        $this->assertSame('discrepancy', $voucher->fresh()->status);
        $this->assertSame('reissue_requested', $case->fresh()->status);

        $line = $service->issueLine($voucher, $line, [...$dispatch, 'quantity' => '0.001'], $warehouse);
        $service->receiveLine($voucher, $line, [
            'transfer_id' => $line->linked_transfer_ids[1], 'lot' => $lot->lot_number, 'quantity' => '0.001',
        ], $operator);
        $this->assertSame('received', $voucher->fresh()->status);
        $this->assertSame('reissued', $case->fresh()->status);
    }

    public function test_quarantine_accepts_a_128_character_code_from_the_receiving_snapshot(): void
    {
        [$case] = $this->emergencyForRemovedPart(bin: str_repeat('Q', 128));
        $this->assertSame(str_repeat('Q', 128), $case->quarantine_bin_code);
        $this->assertSame($case->quarantine_bin_code, $case->quarantineLocation->code);
        $other = $this->userInOtherTenant(Execution::OPERATE);
        $warehouse = Warehouse::factory()->create(['tenant_id' => $other->tenant_id]);
        $sameCode = ReceivingLocation::create([
            'tenant_id' => $other->tenant_id, 'warehouse_id' => $warehouse->id, 'code' => $case->quarantine_bin_code,
            'name' => 'Separate tenant quarantine', 'is_quarantine' => true,
        ]);
        $this->assertNotSame($case->quarantine_location_id, $sameCode->id);
    }

    public function test_signed_non_device_structured_reinspection_closes_linked_bad_part_rework(): void
    {
        // The structured inspection migration is on the companion W1-E04 branch.
        if (! Schema::hasColumn('execution_reworks', 'inspection_hold_id')) {
            Schema::table('execution_reworks', fn (Blueprint $table) => $table->foreignId('inspection_hold_id')->nullable());
            Schema::table('execution_holds', fn (Blueprint $table) => $table->unsignedInteger('inspection_cycle')->nullable());
        }
        [$case, $voucher, $unit] = $this->emergencyForRemovedPart();
        $replacement = $this->stockLot('INSPECTED-REPLACEMENT');
        $materials = app(MaterialVoucherService::class);
        $operator = $this->fixture['users']['operator'];
        $quality = $this->fixture['users']['quality'];
        $workflow = app(BadPartWorkflowService::class);
        $movement = ['lot' => $replacement->lot_number, 'quantity' => 1];
        $line = $materials->issueLine($voucher, $voucher->lines()->sole(), $movement, $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $line, $movement, $operator);
        $case = $workflow->recordReinstall($case, [
            'station_id' => $this->fixture['stations'][0]->id,
            'replacement_identifier' => $replacement->lot_number,
        ], $operator);
        $card = Execution::card($unit);
        $hold = DB::table('execution_holds')->insertGetId([
            'batch_id' => $card->batch_id, 'card_id' => $card->id, 'kind' => 'process_inspection', 'step_no' => 1,
            'inspection_cycle' => 1, 'reason' => 'Process inspection failed', 'raised_by' => $quality->id, 'created_at' => now(),
        ]);
        $rework = DB::table('execution_reworks')->insertGetId([
            'card_id' => $card->id, 'target_step' => 1, 'test_step' => 1, 'reason' => 'Re-inspect the replacement',
            'status' => 'awaiting_retest', 'inspection_hold_id' => $hold, 'opened_by' => $quality->id,
            'repaired_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $case->update(['rework_id' => $rework]);
        DB::table('execution_cards')->where('id', $card->id)->update(['cycle' => 2]);
        try {
            $workflow->recordRetestAndClose($case, ['structured_reinspection_hold_id' => $hold], $quality);
            $this->fail('A pending structured re-inspection closed the bad-part case.');
        } catch (ValidationException) {
            $this->assertSame('reinstalled', $case->fresh()->status);
        }

        DB::table('execution_holds')->where('id', $hold)->update(['cleared_by' => $quality->id, 'cleared_at' => now(), 'clear_reason' => 'Signed passing inspection']);
        DB::table('execution_reworks')->where('id', $rework)->update(['status' => 'closed', 'closed_at' => now()]);
        $this->useFixtureRole('quality')->getJson("/api/mes/v1/quality/bad-parts/$case->id")->assertOk()
            ->assertJsonStructure(['data' => ['close_ipqc_step_no']])->assertJsonPath('data.close_ipqc_step_no', null)
            ->assertJsonPath('data.eligible_close_evidences.0.type', 'structured_reinspection_hold_id');
        $closed = $workflow->recordRetestAndClose($case, ['structured_reinspection_hold_id' => $hold], $quality);
        $this->assertSame('closed', $closed->status);
        $this->assertSame($hold, $closed->structured_reinspection_hold_id);
        $this->assertNull($closed->retest_id);
        $this->assertDatabaseCount('execution_tests', 0);
    }

    private function emergencyForRemovedPart(int $quantity = 1, string $bin = 'QUAR-01'): array
    {
        if ($quantity !== 1) {
            $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
            $rows = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR);
            $rows[0]['qty'] = $quantity;
            $bom->update(['materials' => Execution::json($rows)]);
        }
        $order = $this->releaseOrder(2);
        $lot = $this->stockLot('DEFECTIVE');
        $materials = app(MaterialVoucherService::class);
        $warehouse = $this->fixture['users']['receiving'];
        $operator = $this->fixture['users']['operator'];
        $release = Voucher::where('work_order_id', $order->id)->sole();
        $movement = ['lot' => $lot->lot_number, 'quantity' => $quantity];
        $line = $materials->issueLine($release, $release->lines()->sole(), $movement, $warehouse);
        $materials->receiveLine($release, $line, $movement, $operator);
        $unit = $this->launchUnit($order->id);
        $station = $this->fixture['stations'][0]->id;
        $this->executionAction('operator', 'bind', ['serial' => $unit->psn, 'station_id' => $station, 'number' => 1, ...$movement]);
        $workflow = app(BadPartWorkflowService::class);
        $case = $workflow->register([
            'serial_unit_id' => $unit->id, 'component_id' => $unit->components()->installed()->sole()->id,
            'station_id' => $station, 'defect_reason' => 'Damaged housing',
        ], $operator);
        $workflow->scanToQuarantine($case, $bin, $operator);

        return [$case->refresh(), $workflow->requestEmergencyReissue($case, $operator), $unit];
    }

    private function writeOff(Voucher $voucher, int $transferId, string $lot, float $quantity): void
    {
        $this->executionAction('receiving', 'write-off-material', [
            'order_id' => $voucher->work_order_id, 'transfer_id' => $transferId, 'lot' => $lot,
            'quantity' => $quantity, 'reference' => 'WRITE-OFF', 'reason' => 'Warehouse confirmed the missing amount',
        ]);
    }

    private function launchUnit(int $orderId): SerialUnit
    {
        $qualifications = app(UnitQualityService::class);
        foreach (['operator', 'quality', 'tester'] as $role) {
            foreach ($this->fixture['stations'] as $station) {
                $qualifications->assign($this->fixture['users'][$role], $station, today()->addYear()->toDateString(), $this->fixture['users']['supervisor']);
                $qualifications->certify(DB::table('execution_qualifications')->latest('id')->value('id'), $this->fixture['users']['engineer']);
            }
        }
        $this->executionAction('operator', 'launch', [
            'order_id' => $orderId, 'psn' => 'BAD-PART-UNIT', 'station_id' => $this->fixture['stations'][0]->id,
        ]);

        return SerialUnit::where('psn', 'BAD-PART-UNIT')->sole();
    }

    private function completeAssemblyAndTest(SerialUnit $unit, string $run, string $verdict): void
    {
        $assembly = ['serial' => $unit->psn, 'number' => 1, 'station_id' => $this->fixture['stations'][0]->id];
        $this->executionAction('quality', 'ipqc', [...$assembly, 'scope' => 'unit', 'passed' => true, 'reason' => 'Assembly verified']);
        $this->executionAction('operator', 'finish', [...$assembly, 'checks' => ['Verify installation']]);
        $this->executionAction('operator', 'start', ['serial' => $unit->psn, 'number' => 2, 'station_id' => $this->fixture['stations'][1]->id]);
        $clock = app(ProductionTimeService::class)->status(Execution::card($unit), 2, $this->fixture['users']['operator']);
        $this->useFixtureRole('operator')->post('/operator/production-time/stop', [
            'serial' => $unit->psn, 'run_id' => $clock['id'], 'revision' => $clock['revision'], 'action' => 'leave',
        ])->assertSessionHasNoErrors();
        $this->useFixtureRole('tester')->postJson('/api/v1/test-runs', [
            'serial_no' => $unit->psn, 'station' => 'CDU-S2', 'run_id' => $run, 'verdict' => $verdict, 'ended_at' => now()->utc()->toISOString(),
            'steps' => [['id' => 'Pressure', 'verdict' => $verdict, 'measurements' => [['name' => 'Pressure', 'value' => $verdict === 'pass' ? 1.1 : 0.8, 'unit' => 'MPa', 'low' => 1.0]]]],
        ])->assertCreated();
    }
}
