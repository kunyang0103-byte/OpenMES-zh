<?php

namespace Tests\Feature\Production;

use App\Models\ExecutionBadPartCase as BadPartCase;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine as VoucherLine;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\Shift;
use App\Models\WorkOrder;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialReadiness;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\StepCrew;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Traceability\SerialTraceService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\ProcessInspectionFixture;
use Tests\TestCase;

class MaterialDeadlockAndRecoveryTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const CASES = '/api/mes/v1/quality/bad-parts';

    private const WAREHOUSE = '/api/mes/v1/warehouse';

    private MaterialVoucherService $vouchers;

    private MaterialHandoffService $handoff;

    private BadPartWorkflowService $workflow;

    private SerialTraceService $trace;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->prepareVoucherFixture();
        ProcessInspectionFixture::qualify($this->fixture);
        $this->vouchers = app(MaterialVoucherService::class);
        $this->handoff = app(MaterialHandoffService::class);
        $this->workflow = app(BadPartWorkflowService::class);
        $this->trace = app(SerialTraceService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function release(int $target = 1, int $perUnit = 1): array
    {
        if ($perUnit !== 1) {
            $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
            $items = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR);
            $items[0]['qty'] = $perUnit;
            $bom->update(['materials' => Execution::json($items)]);
        }
        $order = $this->releaseOrder($target);

        return [$order, Voucher::where('work_order_id', $order->id)->sole()];
    }

    private function supply(Voucher $voucher, MaterialLot $lot, float $qty, ?VoucherLine $line = null, ?int $approval = null): int
    {
        $payload = ['lot' => $lot->lot_number, 'quantity' => $qty, 'substitute_approval_id' => $approval];
        $line = $this->vouchers->issueLine($voucher, $line ?? $voucher->lines()->sole(), $payload, $this->fixture['users']['receiving']);
        $id = last($line->linked_transfer_ids);
        $this->vouchers->receiveLine($voucher, $line, [...$payload, 'transfer_id' => $id], $this->fixture['users']['operator']);

        return $id;
    }

    private function launch(WorkOrder $order, string $code = 'UNIT-001'): SerialUnit
    {
        $this->executionAction('operator', 'launch', ['order_id' => $order->id, 'psn' => $code, 'station_id' => $this->fixture['stations'][0]->id]);

        return SerialUnit::where('psn', $code)->sole();
    }

    private function bind(SerialUnit $unit, MaterialLot $lot, float $qty = 1, bool $strict = true, ?int $approval = null): SerialUnitComponent
    {
        return $this->trace->bindComponent($unit, $lot->lot_number, $this->fixture['users']['operator'], [
            'workstation_id' => $this->fixture['stations'][0]->id, 'step_number' => 1, 'quantity' => $qty,
            'reject_duplicate' => $strict, 'substitute_approval_id' => $approval,
        ]);
    }

    private function register(SerialUnit $unit, ?SerialUnitComponent $binding = null, int $qty = 1): BadPartCase
    {
        return $this->workflow->register([
            'serial_unit_id' => $unit->id, 'component_id' => $binding?->id, 'material_id' => $this->fixture['material']->id,
            'quantity' => $qty, 'step_no' => 1, 'defect_reason' => '泵壳损坏', 'station_id' => $this->fixture['stations'][0]->id,
        ], $this->fixture['users']['operator']);
    }

    private function emergency(BadPartCase $case): Voucher
    {
        $operator = $this->fixture['users']['operator'];
        $this->workflow->scanToQuarantine($case, 'QUAR-01', $operator);

        return $this->workflow->requestEmergencyReissue($case, $operator);
    }

    private function invalid(callable $operation, string $message = ''): void
    {
        try {
            $operation();
            $this->fail('预期操作被拒绝。');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
            if ($message !== '') {
                $this->assertStringContainsString($message, $exception->errors()['execution'][0]);
            }
        }
    }

    private function finishAssembly(SerialUnit $unit): void
    {
        $step = ['serial' => $unit->psn, 'number' => 1, 'station_id' => $this->fixture['stations'][0]->id];
        $this->executionAction('quality', 'ipqc', [...$step, 'scope' => 'unit', 'passed' => true, 'reason' => '装配合格']);
        $this->executionAction('operator', 'finish', [...$step, 'checks' => ['Verify installation']]);
    }

    public function test_same_lot_scans_fill_two_positions_with_separate_rows_and_only_full_line_replays(): void
    {
        [$order, $voucher] = $this->release(perUnit: 2);
        $lot = $this->stockLot('PAIR');
        $this->supply($voucher, $lot, 2);
        $unit = $this->launch($order);
        $first = $this->bind($unit, $lot);
        $this->invalid(fn () => $this->bind($unit, $lot, 2), '超出 BOM');
        $second = $this->bind($unit, $lot);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($unit->batch->steps()->where('step_number', 1)->sole()->id, $first->batch_step_id);
        $this->assertSame($first->batch_step_id, $second->batch_step_id);
        $this->invalid(fn () => $this->bind($unit, $lot), '请勿重复扫描');
        $this->assertTrue($first->is($this->bind($unit, $lot, strict: false)));
        $this->assertSame(2, $unit->components()->installed()->count());
        $this->finishAssembly($unit);
        $this->invalid(fn () => $this->trace->unbindComponent($second, $this->fixture['users']['operator'], '误扫',
            $this->fixture['stations'][0]->id, restoreQuota: true), '本轮工序已完工');
        $this->assertSame(2.0, $this->handoff->used($order->id, $lot->id));
    }

    public function test_mistaken_scan_restores_signed_stock_but_removal_and_bad_part_keep_consumption(): void
    {
        [$order, $voucher] = $this->release(perUnit: 2);
        $lot = $this->stockLot('UNDO');
        $this->supply($voucher, $lot, 2);
        $unit = $this->launch($order);
        $operator = $this->fixture['users']['operator'];
        $station = $this->fixture['stations'][0]->id;
        $mistake = $this->bind($unit, $lot);
        $this->trace->unbindComponent($mistake, $operator, '误扫', $station, restoreQuota: true);
        $this->assertTrue($mistake->fresh()->restores_lot_quota);
        $this->assertTrue($unit->history()->get()->last()->parameters['restore_quota']);
        $this->assertDatabaseMissing('execution_component_recoveries', ['binding_id' => $mistake->id]);
        $this->assertSame(0.0, $this->handoff->used($order->id, $lot->id));
        $this->invalid(fn () => $this->register($unit, $mistake));
        $physical = $this->bind($unit, $lot);
        $bad = $this->bind($unit, $lot);
        $this->trace->unbindComponent($physical, $operator, '实物拆除', $station);
        $case = $this->register($unit, $bad);
        $this->assertFalse($physical->fresh()->restores_lot_quota);
        $this->assertFalse($bad->fresh()->restores_lot_quota);
        $this->assertDatabaseHas('execution_component_recoveries', ['binding_id' => $bad->id]);
        $this->invalid(fn () => $this->trace->unbindComponent($bad, $operator, '误扫', $station, restoreQuota: true));
        $this->assertSame(2.0, $this->handoff->used($order->id, $lot->id));
        $this->assertSame(BadPartCase::REGISTERED, $case->status);
        $this->invalid(fn () => $this->bind($unit, $lot));
    }

    public function test_serialized_parts_are_single_use_and_require_physical_removal(): void
    {
        [$order, $voucher] = $this->release(perUnit: 2);
        $lot = $this->stockLot('SERIAL-SOURCE');
        $this->supply($voucher, $lot, 2);
        $unit = $this->launch($order);
        $part = SerialUnit::factory()->create([
            'tenant_id' => $order->tenant_id, 'serial_no' => 'PART-SN-1', 'material_id' => $lot->material_id,
            'status' => SerialUnit::STATUS_COMPLETED, 'extra_data' => ['received_lot_id' => $lot->id],
        ]);
        $operator = $this->fixture['users']['operator'];
        $station = $this->fixture['stations'][0]->id;
        $context = ['step_number' => 1, 'workstation_id' => $station, 'reject_duplicate' => true];
        $binding = $this->trace->bindComponent($unit, $part->serial_no, $operator, $context);
        $this->invalid(fn () => $this->trace->bindComponent($unit, $part->serial_no, $operator, $context), '请勿重复扫描');
        $this->invalid(fn () => $this->trace->unbindComponent($binding, $operator, '误扫', $station, restoreQuota: true));
        $this->assertNull($binding->fresh()->unbound_at);
        $this->assertSame(1.0, $this->handoff->used($order->id, $lot->id));
    }

    public function test_shift_support_only_allows_bad_part_operations_during_the_grant(): void
    {
        [$order, $release] = $this->release();
        $lot = $this->stockLot('SHIFT');
        $this->supply($release, $lot, 1);
        $unit = $this->launch($order);
        $binding = $this->bind($unit, $lot);
        $operator = $this->fixture['users']['operator'];
        $operator->lines()->detach($order->line_id);
        $payload = ['unit_id' => $unit->id, 'step' => 1, 'component_id' => $binding->id, 'defect_reason' => '支援人员发现损坏'];
        $this->useFixtureRole('operator')->postJson(self::CASES, $payload)->assertNotFound();
        $shift = Shift::create(['name' => '支援班次', 'line_id' => $order->line_id, 'start_time' => '00:00', 'end_time' => '23:59', 'is_active' => true]);
        $grant = DB::table('execution_shift_support')->insertGetId([
            'line_id' => $order->line_id, 'user_id' => $operator->id, 'shift_id' => $shift->id, 'reason' => '临时支援',
            'granted_by' => $this->fixture['users']['supervisor']->id, 'granted_at' => now()->utc(),
            'shift_started_at' => now()->utc()->subHour(), 'expires_at' => now()->utc()->addHour(),
        ]);
        $caseId = $this->postJson(self::CASES, $payload)->assertCreated()->json('data.id');
        $this->postJson(self::CASES.'/'.$caseId.'/quarantine-scan', ['bin_code' => 'QUAR-01'])->assertOk();
        DB::table('execution_shift_support')->where('id', $grant)->update(['expires_at' => now()->utc()]);
        $this->postJson(self::CASES.'/'.$caseId.'/cancel', ['reason' => '无权限'])->assertNotFound();
    }

    private function approvedSubstitute(WorkOrder $order): array
    {
        $alternate = Material::where('code', 'CDU-WRONG')->sole();
        $lot = $this->stockLot('ALT', $alternate, 'R2');
        $substitutes = app(SubstituteApprovals::class);
        $substitutes->register($order, [
            'step_no' => 1, 'primary_material_id' => $this->fixture['material']->id, 'primary_revision' => 'A',
            'actual_material_code' => $alternate->code, 'actual_revision' => 'R2', 'scope' => 'order',
            'primary_quantity' => 1, 'actual_quantity' => 2, 'valid_from' => today()->toDateString(), 'valid_until' => today()->toDateString(),
            'requires_quality' => true, 'reason' => '批准替代', 'engineering_reference' => 'ENG-ALT',
        ], $this->fixture['users']['engineer']);
        $approval = DB::table('execution_substitute_approvals')->sole()->id;
        $substitutes->confirmQuality($order, $approval, 'QA-ALT', $this->fixture['users']['quality']);

        return [$lot, $approval];
    }

    public function test_substitute_undo_releases_the_physical_and_projected_quantities(): void
    {
        [$order, $voucher] = $this->release();
        [$lot, $approval] = $this->approvedSubstitute($order);
        $this->supply($voucher, $lot, 2, approval: $approval);
        $unit = $this->launch($order);
        $first = $this->bind($unit, $lot, approval: $approval);
        $this->bind($unit, $lot, approval: $approval);
        $this->trace->unbindComponent($first, $this->fixture['users']['operator'], '误扫', $this->fixture['stations'][0]->id, restoreQuota: true);
        $this->assertSame(1.0, $this->handoff->used($order->id, $lot->id, $approval, $order->execution_release_id));
        $this->assertNotSame($first->id, $this->bind($unit, $lot, approval: $approval)->id);
        $this->invalid(fn () => $this->bind($unit, $lot, approval: $approval), '请勿重复扫描');
    }

    public function test_blocked_and_defective_units_do_not_starve_healthy_cards_or_overreserve_stock(): void
    {
        [$order, $voucher] = $this->release(3);
        $lot = $this->stockLot('HEALTHY');
        $this->supply($voucher, $lot, 1);
        $first = $this->launch($order);
        $first->update(['status' => SerialUnit::STATUS_BLOCKED]);
        $second = $this->launch($order, 'UNIT-002');
        $case = $this->register($second);
        $third = $this->launch($order, 'UNIT-003');
        $materials = app(StepMaterials::class);
        $inventory = $materials->forOrder($order);
        $this->assertSame([Execution::card($third)->id], array_keys($inventory['reservations']));
        $this->assertSame(10000, array_sum($inventory['reserved']));
        $this->bind($third, $lot);
        $this->workflow->cancel($case, '已确认合格', $this->fixture['users']['quality']);
        $first->update(['status' => SerialUnit::STATUS_IN_PRODUCTION]);
        $this->supply($voucher, $lot, 0.5);
        $inventory = $materials->forOrder($order);
        $this->assertSame(5000, array_sum($inventory['available']));
        $this->assertSame(5000, array_sum($inventory['reserved']));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_signed_replacements_are_reserved_even_while_blocked_and_can_be_returned_before_reinstall(bool $substitute): void
    {
        [$order, $voucher] = $this->release(3);
        $original = $this->stockLot('L1');
        $this->supply($voucher, $original, 1);
        // The competing card comes first in normal allocation order.
        $other = $this->launch($order, 'UNIT-B');
        $other->update(['status' => SerialUnit::STATUS_BLOCKED]);
        $unit = $this->launch($order, 'UNIT-A');
        $case = $this->register($unit, $this->bind($unit, $original));
        $unit->update(['status' => SerialUnit::STATUS_BLOCKED]);
        $emergency = $this->emergency($case);
        [$lot, $approval] = $substitute ? $this->approvedSubstitute($order) : [$this->stockLot('L2'), null];
        $quantity = $substitute ? 2 : 1;
        $transfer = $this->supply($emergency, $lot, $quantity, approval: $approval);
        $this->assertSame(BadPartCase::REISSUED, $case->fresh()->status);

        $materials = app(StepMaterials::class);
        $plan = Execution::plan($order->execution_release_id);
        $inventory = $materials->forOrder($order);
        $this->assertSame(10000, array_sum($inventory['emergency_reservations'][$case->id]));
        $this->assertSame($inventory['emergency_reservations'][$case->id], $inventory['reservations'][$case->card_id]);
        $this->assertEquals(1, app(UnitProductionService::class)->launchShortages($order, $plan, $inventory)[0]['short']);
        $other->update(['status' => SerialUnit::STATUS_IN_PRODUCTION]);
        $inventory = $materials->forOrder($order);
        $this->assertSame([], $materials->shortages($plan, 1, $inventory, $case->card_id));
        $this->assertEquals(1, $materials->shortages($plan, 1, $inventory, Execution::card($other)->id)[0]['short']);
        $this->invalid(fn () => $this->bind($other, $lot, $quantity, approval: $approval), '合格物料不足');

        $warehouse = $this->fixture['users']['receiving'];
        $this->handoff->returnMaterial($order, $transfer, $lot->lot_number, $quantity, 'UNUSED', '未用新件退回', $warehouse);
        $this->assertSame(BadPartCase::REISSUE_REQUESTED, $case->fresh()->status);
        $this->assertSame([], $materials->forOrder($order)['emergency_reservations']);
        $unit->update(['status' => SerialUnit::STATUS_IN_PRODUCTION]);
        $this->supply($emergency, $lot, $quantity, approval: $approval);
        $payload = ['replacement_identifier' => $lot->lot_number, 'quantity' => $quantity, 'substitute_approval_id' => $approval];
        $reinstalled = $this->workflow->recordReinstall($case, $payload, $this->fixture['users']['operator']);
        $this->assertSame(BadPartCase::REINSTALLED, $reinstalled->status);
        $this->assertSame($lot->id, $reinstalled->replacementBinding->material_lot_id);
        $this->assertSame([], $materials->forOrder($order)['emergency_reservations']);
        $this->supply($voucher, $original, 1);
        $this->assertSame($original->id, $this->bind($other, $original)->material_lot_id);
    }

    public function test_unmounted_replacement_is_capped_across_cases_and_can_close_with_a_verified_pass(): void
    {
        [$order, $voucher] = $this->release(perUnit: 2);
        $original = $this->stockLot('UNMOUNTED');
        $this->supply($voucher, $original, 2);
        $unit = $this->launch($order);
        $case = $this->register($unit, qty: 2);
        $emergency = $this->emergency($case);
        $new = $this->stockLot('EMERGENCY');
        $transfer = $this->supply($emergency, $new, 2);
        $this->assertDatabaseHas('execution_transfers', ['id' => $transfer, 'replacement_case_id' => $case->id]);
        $this->assertSame(BadPartCase::REISSUED, $case->fresh()->status);
        $duplicate = $this->register($unit);
        $extra = $this->emergency($duplicate);
        $this->invalid(fn () => $this->supply($extra, $new, 1), '累计补发量');
        $this->workflow->cancel($duplicate, '重复登记', $this->fixture['users']['operator']);

        $ids = [$this->bind($unit, $new)->id, $this->bind($unit, $new)->id];
        $url = self::CASES.'/'.$case->id;
        $this->useFixtureRole('operator')->getJson($url)->assertOk()->assertJsonCount(2, 'data.candidate_replacement_bindings');
        $this->getJson(self::CASES.'?status=reissued')->assertOk()
            ->assertJsonPath('data.0.candidate_replacement_bindings.1.id', $ids[1]);
        $this->postJson($url.'/reinstall', ['replacement_binding_ids' => [$ids[0], $ids[0]]])->assertUnprocessable();
        $this->postJson($url.'/reinstall', ['replacement_binding_ids' => array_reverse($ids)])
            ->assertOk()->assertJsonPath('data.replacement_binding_ids', $ids);
        $entry = ['replacement_identifier' => $new->lot_number, 'quantity' => 1];
        $this->postJson($url.'/reinstall', ['replacements' => [$entry, $entry]])->assertOk()
            ->assertJsonPath('data.replacement_binding_ids', $ids);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.eligible_close_evidences');
        $this->invalid(fn () => $this->trace->unbindComponent(SerialUnitComponent::findOrFail($ids[0]),
            $this->fixture['users']['operator'], '误扫', $this->fixture['stations'][0]->id, restoreQuota: true), '已登记坏件或复装');

        $this->finishAssembly($unit);
        $pass = DB::table('execution_passes')->where('card_id', $case->card_id)->where('step_no', 1)->sole();
        $close = ['verified_pass_id' => $pass->id];
        $this->useFixtureRole('quality')->getJson(self::CASES.'?status=reinstalled')->assertOk()
            ->assertJsonFragment(['type' => 'verified_pass_id', 'id' => $pass->id])->assertJsonFragment(['type' => 'reinspection_id']);
        $this->postJson($url.'/close', [...$close, 'reinspection_id' => 1])->assertUnprocessable();
        DB::table('execution_passes')->where('id', $pass->id)->update(['invalidated_at' => now()]);
        $this->getJson($url)->assertOk()->assertJsonMissing(['type' => 'verified_pass_id']);
        $this->postJson($url.'/close', $close)->assertNotFound();
        DB::table('execution_passes')->where('id', $pass->id)->update(['invalidated_at' => null]);
        $this->postJson($url.'/close', $close)->assertOk()->assertJsonPath('data.verified_pass_id', $pass->id);
        $this->postJson($url.'/close', $close)->assertOk()->assertJsonPath('data.status', BadPartCase::CLOSED);
        $this->postJson($url.'/close', ['verified_pass_id' => $pass->id + 1])->assertUnprocessable();
    }

    public function test_cancel_is_scoped_and_idempotent_and_cannot_discard_in_transit_stock(): void
    {
        [$order, $release] = $this->release();
        $lot = $this->stockLot('CANCEL');
        $this->supply($release, $lot, 1);
        $unit = $this->launch($order);
        $case = $this->register($unit);
        $emergency = $this->emergency($case);
        $url = self::CASES.'/'.$case->id.'/cancel';
        $reason = ['reason' => '误登记'];
        $this->useFixtureRole('receiving')->postJson($url, $reason)->assertForbidden();
        $this->useFixtureRole('quality')->postJson($url, ['reason' => ' '])->assertUnprocessable();
        $this->postJson($url, $reason)->assertOk()->assertJsonPath('data.status', BadPartCase::CANCELLED);
        $this->postJson($url, $reason)->assertOk()->assertJsonPath('data.closed_by', $this->fixture['users']['quality']->id);
        $this->assertSame(Voucher::CANCELLED, $emergency->fresh()->status);
        $this->assertSame($reason['reason'], $emergency->fresh()->cancelled_reason);

        $case = $this->register($unit);
        $emergency = $this->emergency($case);
        $line = $this->vouchers->issueLine($emergency, $emergency->lines()->sole(), [
            'lot' => $lot->lot_number, 'quantity' => 1,
        ], $this->fixture['users']['receiving']);
        $this->invalid(fn () => $this->workflow->cancel($case, '撤单', $this->fixture['users']['operator']), '请先完成退料或核销');
        $this->vouchers->receiveLine($emergency, $line, ['lot' => $lot->lot_number, 'quantity' => 0], $this->fixture['users']['operator']);
        $this->handoff->adjustDiscrepancy($order, $line->linked_transfer_ids[0], $lot->lot_number, 1, 'WRITE-OFF', '未到货',
            $this->fixture['users']['receiving'], true);
        $this->workflow->cancel($case, '核销完成', $this->fixture['users']['supervisor']);
        $this->assertSame(Voucher::CLOSED, $emergency->fresh()->status);
        $this->assertSame(BadPartCase::CANCELLED, $case->fresh()->status);

        $this->expectException(ModelNotFoundException::class);
        $this->workflow->cancel($case, '越权', $this->userInOtherTenant(Execution::OPERATE));
    }

    public function test_returned_emergency_stock_can_close_with_a_reason_while_physical_removal_stays_used(): void
    {
        [$order, $release] = $this->release();
        $lot = $this->stockLot('DAMAGED');
        $this->supply($release, $lot, 1);
        $unit = $this->launch($order);
        $case = $this->register($unit, $this->bind($unit, $lot));
        $emergency = $this->emergency($case);
        $new = $this->stockLot('RETURN');
        $transfer = $this->supply($emergency, $new, 1);
        $warehouse = $this->fixture['users']['receiving'];
        $path = self::WAREHOUSE.'/vouchers/'.$emergency->id;
        $this->useFixtureRole('receiving')->getJson($path)->assertOk()->assertJsonPath('data.execution_transfers.0.returnable_qty', 1);
        $this->invalid(fn () => $this->handoff->returnMaterial($order, $transfer, $new->lot_number, 2, 'OVER', '退回', $warehouse),
            '当前可退 1，已签收 1，已投用 0');
        $this->postJson(self::WAREHOUSE.'/returns', [
            'transfer_id' => $transfer, 'lot' => $new->lot_number, 'quantity' => 1, 'reference' => 'RETURN', 'reason' => '退回',
        ])->assertCreated();
        $this->getJson($path)->assertOk()->assertJsonPath('data.lines.0.qty_returned', '1.0000')
            ->assertJsonPath('data.lines.0.execution_transfers.0.returnable_qty', 0);
        $this->invalid(fn () => $this->vouchers->closeVoucher($emergency, $warehouse));
        $this->assertSame(Voucher::CLOSED, $this->vouchers->closeVoucher($emergency, $warehouse, '已退回')->status);
        $this->assertSame(BadPartCase::CANCELLED, $case->fresh()->status);
        $this->assertSame(1.0, $this->handoff->used($order->id, $lot->id));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_partial_emergency_return_blocks_abandonment_until_full_return_or_scrap(bool $scrap): void
    {
        [$order, $voucher] = $this->release(perUnit: 2);
        $original = $this->stockLot('ORIGINAL');
        $this->supply($voucher, $original, 2);
        $unit = $this->launch($order);
        $case = $this->register($unit, $this->bind($unit, $original, 2), 2);
        $emergency = $this->emergency($case);
        $lot = $this->stockLot('PARTIAL-RETURN');
        $transfer = $this->supply($emergency, $lot, 2);
        $warehouse = $this->fixture['users']['receiving'];
        $this->handoff->returnMaterial($order, $transfer, $lot->lot_number, 1, 'RET-1', '首件退回', $warehouse);
        $this->assertSame(BadPartCase::REISSUE_REQUESTED, $case->fresh()->status);
        $this->assertTrue($this->vouchers->hasNetIssuedMaterial($emergency));
        $this->useFixtureRole('operator')->postJson(self::WAREHOUSE."/vouchers/$emergency->id/close",
            ['exception_reason' => '放弃补发'])->assertForbidden();
        $close = fn () => $this->vouchers->closeVoucher($emergency, $warehouse, '放弃补发');
        $this->invalid($close, '该紧急补发单仍有净发料余量，请先办结退料后再关闭并作废坏件单。');
        $this->assertSame(BadPartCase::REISSUE_REQUESTED, $case->fresh()->status);
        $this->assertSame(Voucher::DISCREPANCY, $emergency->fresh()->status);

        $quality = $this->fixture['users']['quality'];
        if ($scrap) {
            app(WorkOrderPlanService::class)->recordScrap($order, $unit, [
                'approval_reference' => 'SCRAP-RET', 'approved_by_name' => '质量主管', 'approved_on' => today()->toDateString(), 'reason' => '整机报废',
            ], $quality);
            $this->assertSame(BadPartCase::CANCELLED, $case->fresh()->status);
            $this->assertTrue($this->vouchers->hasNetIssuedMaterial($emergency));
        } else {
            $this->handoff->returnMaterial($order, $transfer, $lot->lot_number, 1, 'RET-2', '余量退回', $warehouse);
            $this->assertFalse($this->vouchers->hasNetIssuedMaterial($emergency));
        }
        $this->assertSame(Voucher::CLOSED, $close()->status);
        $this->assertSame(Voucher::CLOSED, $close()->status);
        $this->assertSame(BadPartCase::CANCELLED, $case->fresh()->status);
        $this->assertSame($scrap ? $quality->id : $warehouse->id, $case->fresh()->closed_by);
    }

    public function test_plan_reductions_keep_the_net_issue_floor_and_refresh_status(): void
    {
        [$order, $voucher] = $this->release(5, 2);
        $line = $voucher->lines()->sole();
        $this->assertSame('10.0000', $line->qty_requested);
        $this->supply($voucher, $this->stockLot('REDUCE'), 3);
        $planner = app(WorkOrderPlanService::class);
        $adjust = fn ($target) => $planner->adjust($order, [
            'new_target' => $target, 'request_key' => 'PLAN-'.$target, 'reason' => '计划减量',
        ], $this->fixture['users']['pmc']);
        $adjust(3);
        $adjust(3);
        $this->assertSame('6.0000', $line->fresh()->qty_requested);
        $this->assertSame(Voucher::PARTIAL_RECEIVED, $voucher->fresh()->status);
        $adjust(1);
        $this->assertSame('3.0000', $line->fresh()->qty_requested);
        $this->assertSame(Voucher::RECEIVED, $voucher->fresh()->status);
    }

    public function test_expired_lots_are_hidden_and_stock_is_limited_by_the_selected_warehouse(): void
    {
        [$order, $voucher] = $this->release();
        $this->stockLot('EXPIRED')->update(['expiry_date' => today()->subDay()->toDateString()]);
        $good = $this->stockLot('TODAY');
        $good->update(['expiry_date' => today()->toDateString()]);
        DB::table('warehouse_stocks')->where('material_lot_id', $good->id)->update(['quantity' => '1.2345']);
        $item = app(MaterialReadiness::class)->forOrder($order, $this->fixture['users']['operator'])['items'][0];
        $this->assertSame(1.2345, $item['available']);
        $this->assertSame(['TODAY'], array_column($item['lots'], 'code'));
        $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE.'/vouchers/'.$voucher->id)->assertOk()
            ->assertJsonCount(1, 'data.lines.0.available_lots')->assertJsonPath('data.lines.0.available_lots.0.quantity_available', 1.2345);
    }

    public function test_consumable_receipts_do_not_cover_binding_demand_for_the_same_lot(): void
    {
        [$order, $voucher] = $this->release();
        $lot = $this->stockLot('BOTH');
        $plan = Execution::plan($order->execution_release_id);
        $plan['direct_bom'] = array_values(Execution::directBom($plan));
        $plan['direct_bom'][] = [...$plan['direct_bom'][0], 'supply_mode' => 'factory_consumable', 'step' => 2];
        DB::table('execution_releases')->where('id', $order->execution_release_id)->update(['plan' => Execution::json($plan)]);
        $line = $voucher->lines()->sole();
        $consumable = $voucher->lines()->save($line->replicate()->fill([
            'line_no' => 2, 'step_no' => 2, 'supply_mode' => 'factory_consumable', 'is_consumable' => true,
        ]));
        $id = $this->supply($voucher, $lot, 1, $consumable);
        $this->assertSame(0.0, $this->handoff->netSigned($order->id, $lot->id));
        $this->assertTrue($this->handoff->signedLots($order->id)->isEmpty());
        $this->supply($voucher, $lot, 1, $line);
        $this->assertSame(1.0, $this->handoff->netSigned($order->id, $lot->id));
        $unit = $this->launch($order);
        $this->bind($unit, $lot);
        $this->handoff->returnMaterial($order, $id, $lot->lot_number, 1, 'CONSUMABLE', '未用辅料退回', $this->fixture['users']['receiving']);
        $this->assertSame(1.0, $this->handoff->netSigned($order->id, $lot->id));
    }

    public function test_four_decimal_movements_and_regular_write_off_redelivery_preserve_the_gross_ledger(): void
    {
        [$order, $voucher] = $this->release();
        $lot = $this->stockLot('FRACTION');
        $line = $voucher->lines()->sole();
        $path = self::WAREHOUSE."/vouchers/$voucher->id/lines/$line->id";
        $payload = ['lot' => $lot->lot_number, 'quantity' => '0.0001'];
        $this->useFixtureRole('receiving')->postJson($path.'/issue', [...$payload, 'quantity' => '0.00001'])->assertUnprocessable();
        $this->postJson($path.'/issue', $payload)->assertOk()->assertJsonPath('data.lines.0.qty_issued', '0.0001');
        $this->useFixtureRole('operator')->postJson($path.'/receive', $payload)->assertOk()->assertJsonPath('data.lines.0.qty_received', '0.0001');
        $this->assertSame(0.0001, $this->handoff->netSigned($order->id, $lot->id));
        $this->executionAction('receiving', 'return-material', [
            ...$payload, 'order_id' => $order->id, 'transfer_id' => $line->fresh()->linked_transfer_ids[0], 'reason' => '退回余料', 'reference' => 'RET',
        ]);
        $this->assertSame('0.0001', $line->fresh()->qty_returned);

        $issue = ['lot' => $lot->lot_number, 'quantity' => 1];
        $line = $this->vouchers->issueLine($voucher, $line, $issue, $this->fixture['users']['receiving']);
        $id = last($line->linked_transfer_ids);
        $this->vouchers->receiveLine($voucher, $line, [...$issue, 'quantity' => 0, 'transfer_id' => $id], $this->fixture['users']['operator']);
        $this->handoff->adjustDiscrepancy($order, $id, $lot->lot_number, 1, 'WRITE-OFF', '核销短缺', $this->fixture['users']['receiving'], true);
        $this->supply($voucher, $lot, 1);
        $this->useFixtureRole('operator')->getJson(self::WAREHOUSE.'/vouchers/'.$voucher->id)->assertOk()
            ->assertJsonPath('data.status', Voucher::RECEIVED)
            ->assertJsonPath('data.lines.0.qty_issued', '2.0001')->assertJsonPath('data.lines.0.qty_written_off', '1.0000')
            ->assertJsonPath('data.lines.0.qty_returned', '0.0001')
            ->assertJsonStructure(['data' => ['execution_transfers' => [['written_off_qty', 'returned_qty', 'returnable_qty']]]]);
        $this->invalid(fn () => $this->supply($voucher, $lot, 0.0001));
    }

    public function test_operator_can_cancel_unissued_voucher_but_unrelated_role_cannot(): void
    {
        [$order, $release] = $this->release();
        $reason = ['reason' => '重复单据'];
        $this->assertSame(Voucher::AUTO_ON_RELEASE, $release->voucher_type);
        $this->useFixtureRole('operator')->postJson(self::WAREHOUSE."/vouchers/$release->id/cancel", $reason)->assertForbidden();
        $this->assertSame(Voucher::REQUESTED, $release->fresh()->status);

        $lines = [['material_id' => $this->fixture['material']->id, 'quantity' => 1]];
        $voucher = $this->vouchers->createProductionRequest($order, $lines, $this->fixture['users']['operator']);
        $this->assertSame(Voucher::PRODUCTION_REQUEST, $voucher->voucher_type);
        $path = self::WAREHOUSE."/vouchers/$voucher->id/cancel";
        $this->useFixtureRole('tester')->postJson($path, $reason)->assertForbidden();
        $this->assertSame(Voucher::REQUESTED, $voucher->fresh()->status);
        $this->useFixtureRole('operator')->postJson($path, $reason)->assertOk()->assertJsonPath('data.status', Voucher::CANCELLED);
        $this->assertSame(Voucher::CANCELLED, $voucher->fresh()->status);
    }

    public function test_scrap_releases_station_crew_clock_and_serial_and_settles_open_cases_and_rework(): void
    {
        [$order, $release] = $this->release();
        $lot = $this->stockLot('SCRAP');
        $this->supply($release, $lot, 1);
        $unit = $this->launch($order);
        $this->bind($unit, $lot);
        $this->finishAssembly($unit);
        $station = $this->fixture['stations'][1]->id;
        $this->executionAction('operator', 'start', ['serial' => $unit->psn, 'number' => 2, 'station_id' => $station]);
        $card = Execution::card($unit);
        $key = ['card_id' => $card->id, 'cycle' => Execution::stepCycle($card, 2), 'step_no' => 2, 'workstation_id' => $station];
        $operator = $this->fixture['users']['operator'];
        DB::table('execution_station_claims')->updateOrInsert($key, ['claimed_by' => $operator->id, 'claimed_at' => now()]);
        DB::table(StepCrew::TABLE)->insert([...$key, 'serial_unit_id' => $unit->id, 'tenant_id' => $order->tenant_id,
            'user_id' => $this->fixture['users']['quality']->id, 'method' => 'badge', 'checked_in_at' => now()]);
        Execution::reserveFinalSerial($unit, 'SCRAP-RESERVED', 2);
        $case = $this->register($unit);
        $voucher = $this->emergency($case);
        DB::table('execution_reworks')->insert(['card_id' => $card->id, 'target_step' => 1, 'test_step' => 2, 'status' => 'open',
            'opened_by' => $this->fixture['users']['quality']->id, 'reason' => '待维修']);
        $this->assertDatabaseHas('execution_time_runs', ['state' => 'active']);
        $input = ['approval_reference' => 'SCRAP-001', 'approved_by_name' => '质量主管', 'approved_on' => today()->toDateString(), 'reason' => '无法维修'];
        $plans = app(WorkOrderPlanService::class);
        $plans->recordScrap($order, $unit, $input, $this->fixture['users']['quality']);
        $plans->recordScrap($order, $unit, $input, $this->fixture['users']['quality']);
        $this->assertDatabaseHas('execution_time_runs', ['state' => 'interrupted']);
        $this->assertDatabaseMissing('execution_identifiers', ['identifier' => 'SCRAP-RESERVED']);
        $this->assertDatabaseHas('execution_identifiers', ['identifier' => $unit->psn]);
        $this->assertDatabaseMissing('execution_station_claims', [...$key, 'released_at' => null]);
        $this->assertDatabaseMissing(StepCrew::TABLE, [...$key, 'checked_out_at' => null]);
        $this->assertDatabaseHas('execution_reworks', ['card_id' => $card->id, 'status' => 'cancelled']);
        $this->assertNull(Execution::openRework($card));
        $this->assertSame(BadPartCase::CANCELLED, $case->fresh()->status);
        $this->assertSame(Voucher::CANCELLED, $voucher->fresh()->status);
        $this->assertSame(SerialUnit::STATUS_SCRAPPED, $unit->fresh()->status);
    }
}
