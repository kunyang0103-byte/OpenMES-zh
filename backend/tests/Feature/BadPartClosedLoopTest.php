<?php

namespace Tests\Feature;

use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Warehouse;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\UnitQualityService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\MaterialVoucherFixture;
use Tests\TestCase;

class BadPartClosedLoopTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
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
        $case = $workflow->recordRetestAndClose($case, ['retest_id' => $test->id], $quality);
        $this->assertSame('closed', $case->status);
        $this->assertSame($test->id, $case->retest_id);
        $this->assertSame($quality->id, $case->closed_by);
        $this->assertNotNull($case->closed_at);
        $this->assertDatabaseHas('execution_reworks', ['id' => $case->rework_id, 'status' => 'closed']);
        $this->assertFalse(Execution::holds(Execution::card($unit))->exists());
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
