<?php

namespace Tests\Feature\Api;

use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\LinesideMovement;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\UnitQualityService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class ReworkHandoverAndBadPartClosedLoopTest extends TestCase
{
    use StationExecutionFixture;

    private const CODES = '/api/mes/v1/quality/defect-codes';

    private const PARTS = '/api/mes/v1/quality/bad-parts';

    private const REWORK = '/api/mes/v1/quality/rework';

    private const HOLDS = '/api/mes/v1/quality/holds';

    private const DEFECT = ['code' => 'PUMP-NG', 'name' => '安装不到位', 'category' => 'assembly', 'severity' => 'major'];

    public function test_defect_catalog_is_tenant_scoped_and_stations_only_offer_active_codes(): void
    {
        $this->getJson(self::CODES)->assertUnauthorized();
        $this->useFixtureRole('operator')->postJson(self::CODES, self::DEFECT)->assertForbidden();
        $this->useFixtureRole('quality')->postJson(self::CODES, [...self::DEFECT, 'severity' => 'unknown'])
            ->assertUnprocessable()->assertJsonValidationErrors('severity');
        $id = $this->postJson(self::CODES, self::DEFECT)->assertCreated()->json('data.id');
        $this->postJson(self::CODES, self::DEFECT)->assertUnprocessable()->assertJsonValidationErrors('code');
        $url = self::CODES."/$id";
        $this->patchJson($url, ['name' => '泵体偏位', 'is_active' => false])->assertOk()->assertJsonPath('data.name', '泵体偏位');
        $this->getJson(self::CODES.'?is_active=0&q=PUMP-NG')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->postJson(self::CODES, [...self::DEFECT, 'code' => 'PUMP-OPEN'])->assertCreated();
        $this->enterStation();
        $this->getJson('/station-terminal/inline/defect-codes?q=PUMP-&is_active=0', $this->headers)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'PUMP-OPEN');

        $this->asForeignUser(Execution::QUALITY);
        $this->getJson(self::CODES.'?q=PUMP-')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson($url, ['is_active' => true])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->useFixtureRole('supervisor')->deleteJson($url)->assertOk();
        $this->assertSoftDeleted('execution_defect_codes', ['id' => $id]);
        $trash = '/api/mes/v1/settings/trash';
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin, 'web')->getJson("$trash?type=execution_defect_codes")->assertOk()
            ->assertJsonPath('data.items.0.id', $id)->assertJsonPath('data.items.0.type_label', '缺陷代码');
        $this->postJson("$trash/execution_defect_codes/$id/restore")->assertOk()->assertJsonPath('data.id', $id);
        $this->assertNotSoftDeleted('execution_defect_codes', ['id' => $id]);
        $this->useFixtureRole('supervisor')->deleteJson($url)->assertOk();
        $this->postJson(self::CODES, self::DEFECT)->assertCreated();
    }

    public function test_station_claim_locks_the_bench_and_handover_transfers_repair_rights_once(): void
    {
        [$unit, $defect] = $this->failedInspection();
        $id = $this->openRework($unit);
        $next = $this->qualifiedRelief();
        $this->enterStation();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'rework_open')
            ->assertJsonPath('job.next.kind', 'rework_claim')->assertJsonPath('job.rework_id', $id)
            ->assertJsonPath('job.defect_code.id', $defect)->assertJsonPath('job.defect_code.code', self::DEFECT['code']);
        $focus = ['unit_id' => $unit->id, 'rework_id' => $id];
        $this->inline('rework/claim', $focus)->assertUnprocessable();
        $this->inline('rework/claim', $focus + ['scanned_unit' => 'WRONG-UNIT'])->assertUnprocessable();
        $claim = $focus + ['scanned_unit' => $unit->serial_no, 'operation' => (string) Str::uuid()];
        $this->inline('rework/claim', $claim)->assertOk()->assertJsonPath('data.claimed_by', $this->operator->id);
        $this->inline('rework/claim', $claim)->assertOk()->assertJsonPath('data.status', 'claimed');
        $this->inline('rework/claim', [...$claim, 'operation' => (string) Str::uuid()])->assertUnprocessable();
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'rework_claimed')
            ->assertJsonPath('job.next.kind', 'rework_repair');

        $this->enterStation($next, $this->fixture['stations'][1]);
        $this->scan($unit->serial_no)->assertUnprocessable()->assertJsonPath('errors.execution.0',
            "设备「{$unit->display_id}」的返工工序「Operation 1」已锁定工位「{$this->station->name}」，当前签收人「{$this->operator->name}」，请到该工位办理返工。");
        $this->enterStation($next);
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'rework_handover')
            ->assertJsonPath('job.claimed_by', $this->operator->id)->assertJsonPath('job.next.kind', 'rework_handover');
        $this->inline('rework/repair', $focus + ['reason' => '尚未交接'])->assertUnprocessable();
        $handover = $focus + ['operation' => (string) Str::uuid(), 'reason' => '换班交接'];
        $this->inline('rework/handover', $handover)->assertOk()->assertJsonPath('data.claimed_by', $next->id)
            ->assertJsonPath('data.last_handover_from', $this->operator->id)->assertJsonPath('data.handover_count', 1);
        $this->inline('rework/handover', $handover)->assertOk()->assertJsonPath('data.handover_count', 1);
        $this->inline('rework/handover', [...$handover, 'reason' => '修改交接原因'])->assertConflict();
        $this->inline('rework/repair', $focus)->assertUnprocessable();
        $this->inline('rework/repair', $focus + ['reason' => '重新定位并紧固'])->assertOk()
            ->assertJsonPath('data.status', 'awaiting_retest')->assertJsonPath('data.repair_notes', '重新定位并紧固');
        $this->assertSame(1, $unit->history()->where('parameters->event', 'rework_handover')->count());
    }

    #[TestWith(['quality'])]
    #[TestWith(['supervisor'])]
    public function test_reassignment_is_privileged_and_only_the_owner_or_a_manager_can_release(string $manager): void
    {
        [$unit] = $this->failedInspection();
        $this->travel(2)->seconds();
        $id = $this->openRework($unit);
        $next = $this->qualifiedRelief();
        $focus = ['unit_id' => $unit->id, 'station_id' => $this->station->id, 'rework_id' => $id];
        $claim = $focus + ['scanned_unit' => $unit->serial_no];
        $assign = self::REWORK.'/reassign';
        $release = self::REWORK.'/release-claim';
        $traveler = "/api/mes/v1/orders/{$unit->work_order_id}/traveler?unit_id={$unit->id}";
        $this->useFixtureRole('operator')->getJson($traveler)->assertOk()->assertJsonMissingPath('data.rework_operators');
        $this->postJson(self::REWORK.'/claim', $claim)->assertOk();
        $this->postJson($release, $focus)->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.claimed_by', null);
        $this->postJson(self::REWORK.'/claim', $claim)->assertOk();
        $this->postJson($assign, $focus + ['target_user_id' => $next->id])->assertForbidden();
        $foreign = $this->userInOtherTenant(Execution::OPERATE);
        $operators = $this->useFixtureRole($manager)->getJson($traveler)->assertOk()->json('data.rework_operators');
        $this->assertContains($next->id, array_column($operators, 'id'));
        $this->postJson($assign, $focus + ['target_user_id' => $foreign->id])->assertNotFound();
        $this->postJson($assign, $focus + ['target_user_id' => $next->id, 'cycle' => 99])->assertConflict();
        $this->postJson($assign, $focus + ['target_user_id' => $next->id])->assertOk()
            ->assertJsonPath('data.claimed_by', $next->id)->assertJsonPath('data.reassigned_by', $this->fixture['users'][$manager]->id);
        $this->useFixtureRole('operator')->postJson($release, $focus)->assertForbidden();
        $this->useFixtureRole($manager)->postJson($release, $focus)->assertOk()->assertJsonPath('data.status', 'open');
        $this->assertDatabaseHas('execution_reworks', ['id' => $id, 'claimed_by' => null, 'claimed_at' => null, 'handover_count' => 1]);
        $card = Execution::card($unit);
        $this->assertDatabaseMissing('execution_station_claims', ['card_id' => $card->id, 'step_no' => 1, 'cycle' => Execution::stepCycle($card, 1)]);
    }

    public function test_exceeding_the_rework_limit_requires_an_audited_override(): void
    {
        [$unit] = $this->failedInspection();
        $limit = (int) config('execution.max_rework_count', 3);
        $this->assertSame(3, $limit);
        $card = Execution::card($unit);
        for ($i = 0; $i < $limit; $i++) {
            DB::table('execution_reworks')->insert([
                'card_id' => $card->id, 'target_step' => 1, 'test_step' => 2, 'status' => 'closed',
                'reason' => '历史返修', 'opened_by' => $this->fixture['users']['quality']->id,
                'created_at' => now()->subDay(), 'updated_at' => now(), 'closed_at' => now(),
            ]);
        }
        $input = $this->ticket($unit);
        $this->useFixtureRole('quality')->postJson(self::REWORK, $input)->assertUnprocessable()
            ->assertJsonPath('code', 'MAX_REWORK_LIMIT_REACHED')->assertJsonPath('max_rework_count', $limit)
            ->assertJsonValidationErrors('max_rework_override_reason');
        $this->assertSame($limit, DB::table('execution_reworks')->where('card_id', $card->id)->count());
        $override = ['max_rework_override_reason' => '工程复核后批准再次调整', 'operation' => (string) Str::uuid()];
        $id = $this->postJson(self::REWORK, $input + $override)->assertCreated()->json('data.id');
        $this->postJson(self::REWORK, $input + $override)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseHas('execution_reworks', [
            'id' => $id, 'max_rework_override_by' => $this->fixture['users']['quality']->id,
            'max_rework_override_reason' => $override['max_rework_override_reason'],
        ]);
        $this->assertSame($limit + 1, DB::table('execution_reworks')->where('card_id', $card->id)->count());
    }

    public function test_failed_retests_count_toward_the_limit_even_when_the_same_ticket_reopens(): void
    {
        $design = $this->assemblyDesign(nextSteps: [['station' => 1, 'actions' => [
            ['test', 'device_test', []], ['tested', 'finish_step', []],
        ]]]);
        [$unit, $lot] = $this->signedAssembly($design);
        $this->completeAssembly($unit, $lot);
        $this->operator->givePermissionTo(Execution::DEVICE);
        $station = $this->fixture['stations'][1]->id;
        $service = app(UnitQualityService::class);
        $input = ['unit_id' => $unit->id, 'step' => 2, 'test_step' => 2, 'reason' => '复核气密性'];
        $id = $this->useFixtureRole('quality')->postJson(self::REWORK, $input)->assertCreated()->json('data.id');
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $service->claimRework($unit, $this->operator, $station, $unit->serial_no);
            $service->repair($unit, 'repair', '调整密封', $this->operator, $station);
            $this->travel(2)->seconds();
            $entry = $unit->history()->create([
                'operator_id' => $this->operator->id, 'workstation_id' => $station, 'processed_at' => now(), 'result' => 'fail',
                'parameters' => ['run_id' => "RETEST-$attempt", 'ended_at' => now()->toIso8601String()],
            ]);
            $service->capture($unit, $entry, $this->operator, number: 2);
            $this->assertDatabaseHas('execution_reworks', ['id' => $id, 'status' => $attempt < 3 ? 'open' : 'retest_failed']);
        }
        $card = Execution::card($unit);
        $this->assertNull(Execution::openRework($card));
        $this->assertTrue(Execution::holds($card)->where('kind', 'test')->exists());
        $this->postJson(self::REWORK, $input)->assertUnprocessable()->assertJsonPath('code', 'MAX_REWORK_LIMIT_REACHED');
        $this->postJson(self::REWORK, $input + ['max_rework_override_reason' => '质量复核后批准再次调整'])->assertCreated();
    }

    public function test_unmounted_quarantine_requires_a_signed_lot_and_cannot_overdraw_the_lineside_balance(): void
    {
        [$order, $lot, $payload] = $this->unboxing();
        $this->assertNotNull($order->tenant_id);
        $this->useFixtureRole('operator')->getJson(self::PARTS."/options?work_order_id={$order->id}")->assertOk()
            ->assertJsonPath('data.work_orders.0.id', $order->id)->assertJsonMissingPath('data.work_orders.0.tenant_id')
            ->assertJsonPath('data.signed_lots.0.material_lot_id', $lot->id)->assertJsonPath('data.signed_lots.0.available_quantity', 1)
            ->assertJsonStructure(['data' => ['signed_lots' => [['serial_deficit']]]])->assertJsonPath('data.signed_lots.0.serial_deficit', null);
        $unit = $this->launchUnit($order);
        $bin = ReceivingLocation::create(['warehouse_id' => $lot->warehouse_id, 'code' => 'QUAR-EMPTY', 'name' => '隔离区',
            'is_active' => true, 'is_quarantine' => true]);
        $withoutLot = $this->postJson(self::PARTS, ['unit_id' => $unit->id, 'material_id' => $lot->material_id,
            'step' => 1, 'reason' => '来源待核实'])->assertCreated()->json('data.id');
        $this->postJson(self::PARTS."/$withoutLot/quarantine-scan", ['bin_code' => $bin->code])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->getJson(self::PARTS."?unit_id={$unit->id}")->assertOk()->assertJsonPath('data.0.order_no', $order->order_no)
            ->assertJsonPath('data.0.serial_no', $unit->serial_no)->assertJsonPath('data.0.psn', $unit->psn);

        $case = $this->postJson(self::PARTS, $payload)->assertCreated()->json('data.id');
        $movement = app(LinesideWarehouseService::class)->manual($this->admin, [
            'line_id' => $order->line_id, 'material_id' => $lot->material_id, 'material_revision' => 'A', 'category' => 'main_material',
            'movement_type' => 'manual_consume', 'quantity' => 1, 'reason' => '线边已消耗', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $this->postJson(self::PARTS."/$case/quarantine-scan", ['bin_code' => $bin->code])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '扣减数量不能超过线边仓现存量。');
        $this->assertDatabaseHas('execution_bad_part_cases', ['id' => $case, 'status' => 'registered', 'quarantine_scanned_at' => null]);
        $this->assertDatabaseHas('lineside_balances', ['id' => $movement->balance_id, 'on_hand_qty' => 0]);
        $this->assertDatabaseMissing('lineside_movements', ['movement_type' => 'bad_part_quarantine']);
    }

    #[TestWith(['scrapped'])]
    #[TestWith(['returned_to_supplier'])]
    public function test_unmounted_serial_is_excluded_from_stock_and_binding_demand_through_disposal(string $disposition): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $order = $this->createOrder($this->assemblyDesign(), 3);
        $voucher = $this->releaseVoucher($order);
        $lot = $this->stockLot('SERIAL-PUMP', stockQuantity: 3);
        $materials = app(MaterialVoucherService::class);
        $input = ['lot' => $lot->lot_number, 'quantity' => 3];
        $line = $materials->issueLine($voucher, $voucher->lines()->sole(), $input + [
            'serials' => ['INSTALLED', 'BAD-SN', 'SPARE'],
        ], $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $line, $input, $this->operator);
        $registry = app(LotSerialRegistry::class);
        $registry->supplementLotSerials($this->stockLot('OTHER-LOT'), ['OTHER-SN']);
        $unit = $this->launchUnit($order);
        $focus = $this->startUnit($unit);
        $this->scan('INSTALLED', $focus)->assertOk()->assertJsonPath('status', 'material_saved');
        $payload = ['work_order_id' => $order->id, 'material_id' => $lot->material_id, 'material_lot_id' => $lot->id,
            'quantity' => 1, 'step' => 1, 'reason' => '开箱破损'];
        $this->useFixtureRole('operator');
        foreach (['other-sn', 'installed'] as $sn) {
            $this->postJson(self::PARTS, $payload + ['defective_identifier' => $sn])->assertUnprocessable()->assertJsonValidationErrors('execution');
        }
        $payload['defective_identifier'] = ' bad- sn ';
        $id = $this->postJson(self::PARTS, $payload)->assertCreated()->assertJsonPath('data.defective_identifier', 'BAD-SN')->json('data.id');
        $this->assertSame(2, $registry->listForLot($lot)['available_registered']);
        $this->quarantine($id, $lot, 'BAD-SN');
        $pool = $registry->listForLot($lot);
        $this->assertSame(1, $pool['available_registered']);
        $this->assertEquals(1, $pool['outstanding_binding']);
        $this->assertFalse(collect($pool['serials'])->firstWhere('serial_no', 'BAD-SN')['available']);
        $this->postJson(self::PARTS, $payload)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->postJson(self::PARTS."/$id/dispose", ['disposition' => $disposition])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame($pool['pool'], $registry->listForLot($lot)['pool']);
        $this->postJson(self::PARTS, $payload)->assertUnprocessable()->assertJsonValidationErrors('execution');
    }

    #[TestWith(['scrapped', true])]
    #[TestWith(['returned_to_supplier', false])]
    #[TestWith(['reinspected_ok', false])]
    public function test_unboxing_quarantine_debits_once_and_only_reinspection_restores_warehouse_stock(string $disposition, bool $inline): void
    {
        [$order, $lot, $payload] = $this->unboxing();
        $handoff = app(MaterialHandoffService::class);
        $transfer = DB::table('execution_transfers')->where('material_lot_id', $lot->id)->sole();
        $this->assertEquals(1, $handoff->returnable($order, $lot, $transfer));
        $this->assertEquals(1, app(StepMaterials::class)->unreserved($order, $lot));
        $this->useFixtureRole('operator')->postJson(self::PARTS, [...$payload, 'quantity' => 2])->assertUnprocessable();
        $this->postJson(self::PARTS, $payload + ['raise_hold' => true])->assertUnprocessable();
        if ($inline) {
            $this->enterStation();
        }
        $register = fn () => $inline ? $this->inline('bad-part', $payload) : $this->postJson(self::PARTS, $payload);
        $case = $register()->assertCreated()->assertJsonPath('data.serial_unit_id', null)->assertJsonPath('data.card_id', null)
            ->assertJsonPath('data.status', 'registered')->json('data.id');
        $register()->assertCreated()->assertJsonPath('data.id', $case);
        $url = self::PARTS."/$case";
        $this->useFixtureRole('operator')->postJson("$url/emergency-reissue")->assertConflict();
        $this->quarantine($case, $lot);
        $debit = LinesideMovement::where('work_order_id', $order->id)->where('movement_type', 'bad_part_quarantine')->sole();
        $this->assertSame($lot->id, $debit->material_lot_id);
        $this->assertEquals(-1, $debit->quantity_delta);
        $this->assertEquals(0, $debit->balance_after);
        $this->assertEquals(0, $handoff->returnable($order, $lot, $transfer));
        $this->assertEquals(0, app(StepMaterials::class)->unreserved($order, $lot));
        $this->postJson("$url/dispose", ['disposition' => 'unknown'])->assertUnprocessable();
        $this->useFixtureRole('operator')->postJson("$url/dispose", ['disposition' => $disposition])->assertForbidden();
        if ($disposition !== 'reinspected_ok') {
            $voucher = $this->emergency($case, 'reissue_requested');
            $this->supply($voucher, 'REISSUED-PUMP');
            $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'reissued');
        }
        $before = DB::table('stock_documents')->count();
        $decision = ['disposition' => $disposition, 'notes' => '质量复判', 'reference' => 'QC-REPORT'];
        $document = $this->useFixtureRole('quality')->postJson("$url/dispose", $decision)->assertOk()
            ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.quarantine_disposition', $disposition)
            ->assertJsonPath('data.quarantine_disposed_by', $this->fixture['users']['quality']->id)->json('data.quarantine_stock_document_id');
        $this->postJson("$url/dispose", $decision)->assertConflict();
        $restored = $disposition === 'reinspected_ok';
        $this->assertSame($before + (int) $restored, DB::table('stock_documents')->count());
        $this->assertEquals((int) $restored, $lot->refresh()->quantity_available);
        if ($restored) {
            $this->assertDatabaseHas('stock_documents', ['id' => $document, 'status' => 'posted']);
            $this->useFixtureRole('operator')->postJson("$url/emergency-reissue")->assertConflict();
            $this->assertDatabaseMissing('execution_material_vouchers', ['bad_part_case_id' => $case]);
        } else {
            $this->assertNull($document);
        }
        $this->asForeignUser(Execution::QUALITY);
        $this->getJson($url)->assertNotFound();
        $this->postJson("$url/dispose", $decision)->assertNotFound();
    }

    public function test_scrapped_unboxing_case_reopens_for_one_reissue_and_closes_on_receipt(): void
    {
        [$order, $lot, $payload] = $this->unboxing();
        $case = $this->useFixtureRole('operator')->postJson(self::PARTS, $payload)->assertCreated()->json('data.id');
        $this->quarantine($case, $lot);
        $url = self::PARTS."/$case";
        $decision = ['disposition' => 'scrapped', 'reference' => 'QC-SCRAP', 'notes' => '泵体破裂'];
        $disposed = $this->postJson("$url/dispose", $decision)->assertOk()->assertJsonPath('data.status', 'closed')->json('data');
        $this->getJson(self::PARTS."?work_order_id={$order->id}&status=closed")->assertOk()
            ->assertJsonStructure(['data' => [['serial_unit_id', 'emergency_voucher_id', 'quarantine_scanned_at']]])
            ->assertJsonPath('data.0.id', $case)->assertJsonPath('data.0.status', 'closed')->assertJsonPath('data.0.serial_unit_id', null)
            ->assertJsonPath('data.0.quarantine_scanned_at', $disposed['quarantine_scanned_at'])
            ->assertJsonPath('data.0.quarantine_disposition', 'scrapped')->assertJsonPath('data.0.emergency_voucher_id', null);
        $this->postJson("$url/emergency-reissue")->assertForbidden();
        $this->useFixtureRole('operator')->postJson("$url/emergency-reissue", ['notes' => str_repeat('补', 1501)])
            ->assertUnprocessable()->assertJsonValidationErrors('notes');

        $this->travel(5)->seconds();
        $reissue = $this->postJson("$url/emergency-reissue")->assertCreated()
            ->assertJsonPath('data.case.status', 'reissue_requested')->assertJsonPath('data.case.closed_at', null)
            ->assertJsonPath('data.case.closed_by', null)->assertJsonPath('data.case.quarantine_disposition', 'scrapped')
            ->assertJsonPath('data.case.quarantine_disposition_ref', $decision['reference'])
            ->assertJsonPath('data.case.quarantine_disposition_notes', $decision['notes'])
            ->assertJsonPath('data.case.quarantine_disposed_at', $disposed['quarantine_disposed_at'])->json('data');
        $voucher = Voucher::findOrFail($reissue['voucher']['id']);
        $this->assertSame($voucher->id, $reissue['case']['emergency_voucher_id']);
        $this->postJson("$url/emergency-reissue")->assertCreated()->assertJsonPath('data.voucher.id', $voucher->id);
        $this->postJson("$url/cancel", ['reason' => '已处置的坏件不可作废'])->assertUnprocessable();

        $replacement = $this->supply($voucher, 'REISSUED-AFTER-SCRAP');
        $this->assertSame(Voucher::RECEIVED, $voucher->refresh()->status);
        $this->assertEquals(1, app(StepMaterials::class)->unreserved($order, $replacement));
        $closedAt = $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.closed_by', $disposed['quarantine_disposed_by'])
            ->assertJsonPath('data.quarantine_disposition', 'scrapped')->assertJsonPath('data.emergency_voucher_id', $voucher->id)
            ->json('data.closed_at');
        $this->assertNotNull($closedAt);
        $this->assertNotSame($disposed['closed_at'], $closedAt);
        $this->postJson("$url/emergency-reissue")->assertCreated()->assertJsonPath('data.voucher.id', $voucher->id)
            ->assertJsonPath('data.case.status', 'closed');
        $this->assertSame(1, Voucher::where('bad_part_case_id', $case)->count());
        $this->asForeignUser(Execution::OPERATE)->postJson("$url/emergency-reissue")->assertNotFound();
    }

    public function test_cancelling_an_unissued_voucher_restores_the_disposed_unboxing_case(): void
    {
        [, $lot, $payload] = $this->unboxing();
        $case = $this->useFixtureRole('operator')->postJson(self::PARTS, $payload)->assertCreated()->json('data.id');
        $this->quarantine($case, $lot);
        $url = self::PARTS."/$case";
        $closed = $this->postJson("$url/dispose", ['disposition' => 'returned_to_supplier'])
            ->assertOk()->assertJsonPath('data.status', 'closed')->json('data');
        $this->travel(5)->seconds();
        $voucher = $this->emergency($case, 'reissue_requested');
        $this->useFixtureRole('receiving')->postJson("/api/mes/v1/warehouse/vouchers/{$voucher->id}/cancel", ['reason' => '暂缓补料'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.emergency_voucher_id', null)
            ->assertJsonPath('data.closed_at', $closed['quarantine_disposed_at'])->assertJsonPath('data.closed_by', $closed['quarantine_disposed_by'])
            ->assertJsonPath('data.quarantine_disposition', 'returned_to_supplier');
        $this->assertNotSame($voucher->id, $this->emergency($case, 'reissue_requested')->id);
    }

    public function test_exception_closing_a_returned_emergency_voucher_restores_disposed_unboxing_case_and_keeps_debit(): void
    {
        [$order, $lot, $payload] = $this->unboxing();
        $case = $this->useFixtureRole('operator')->postJson(self::PARTS, $payload)->assertCreated()->json('data.id');
        $this->quarantine($case, $lot);
        $url = self::PARTS."/$case";
        $closed = $this->postJson("$url/dispose", ['disposition' => 'scrapped'])
            ->assertOk()->assertJsonPath('data.status', 'closed')->json('data');
        $voucher = $this->emergency($case, 'reissue_requested');
        $vouchers = app(MaterialVoucherService::class);
        $issuer = $this->fixture['users']['receiving'];
        $lost = $this->stockLot('UNBOX-REISSUE-LOSS', stockQuantity: 1);
        $line = $vouchers->issueLine($voucher, $voucher->lines()->sole(), ['lot' => $lost->lot_number, 'quantity' => 1], $issuer);
        $vouchers->receiveLine($voucher, $line, ['lot' => $lost->lot_number, 'quantity' => 0], $this->operator);
        app(MaterialHandoffService::class)->adjustDiscrepancy($order, $line->linked_transfer_ids[0],
            $lost->lot_number, 1, 'UNBOX-WRITE-OFF', '补料未到货核销', $issuer, writeOff: true);
        $vouchers->closeVoucher($voucher, $issuer, '放弃本次紧急补发');
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.emergency_voucher_id', null)
            ->assertJsonPath('data.closed_at', $closed['quarantine_disposed_at'])
            ->assertJsonPath('data.closed_by', $closed['quarantine_disposed_by'])
            ->assertJsonPath('data.quarantine_disposition', 'scrapped');
        $this->assertEquals(0, app(StepMaterials::class)->unreserved($order, $lot));
    }

    public function test_stations_and_quality_can_attach_photos_but_access_and_deletion_are_scoped(): void
    {
        Storage::fake('local');
        [, , $payload] = $this->unboxing();
        $case = $this->useFixtureRole('operator')->postJson(self::PARTS, $payload)->assertCreated()->json('data.id');
        $url = self::PARTS."/$case/evidences";
        $headers = ['Accept' => 'application/json'];
        $this->useFixtureRole('quality')->post($url, ['photo' => UploadedFile::fake()->create('not-image.pdf', 5, 'application/pdf')], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->post($url, ['photo' => UploadedFile::fake()->image('large.png')->size(10241)], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('photo');
        $photo = $this->post($url, ['photo' => UploadedFile::fake()->image('pump.png', 60, 40)], $headers)
            ->assertCreated()->assertJsonMissingPath('data.storage_path')->json('data');
        $stream = $url.'/'.$photo['id'];
        $this->assertSame($stream, $photo['download_url']);
        $bytes = $this->get($stream)->assertOk()->assertHeader('Content-Type', $photo['mime_type'])
            ->assertHeader('X-Content-Type-Options', 'nosniff')->getContent();
        $this->assertSame($photo['sha256'], hash('sha256', $bytes));
        $this->assertSame($photo['size_bytes'], strlen($bytes));
        $this->enterStation();
        $inline = "/station-terminal/inline/bad-parts/$case/evidences";
        $this->post($inline, ['photo' => UploadedFile::fake()->image('on-line.png')], $headers + $this->headers)
            ->assertCreated()->assertJsonPath('data.uploaded_by', $this->operator->id);
        $this->useFixtureRole('operator')->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->deleteJson($stream)->assertForbidden();
        $this->asForeignUser(Execution::QUALITY);
        $this->getJson($stream)->assertNotFound();
        $this->deleteJson($stream)->assertNotFound();
        $this->useFixtureRole('quality')->deleteJson($stream)->assertOk();
        $this->getJson($stream)->assertNotFound();
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_lineside_swap_can_precede_replenishment_and_recovery_remains_pending_until_disposed(): void
    {
        [$unit, , $original, $spare] = $this->failedInspection(withSpare: true);
        $ticket = $this->openRework($unit);
        $this->enterStation();
        $this->inline('rework/claim', ['unit_id' => $unit->id, 'rework_id' => $ticket, 'scanned_unit' => $unit->serial_no])->assertOk();
        $removed = $unit->components()->installed()->sole();
        $case = $this->inline('bad-part', ['unit_id' => $unit->id, 'component_id' => $removed->id, 'step' => 1, 'reason' => '泵体裂纹'])
            ->assertCreated()->assertJsonPath('data.removed_component_id', $removed->id)->json('data.id');
        $this->assertNotNull($removed->refresh()->unbound_at);
        $holds = self::HOLDS."?unit_id={$unit->id}";
        $meta = $this->useFixtureRole('quality')->getJson($holds)->assertOk()
            ->assertJsonPath('meta.pending_recoveries.0.binding_id', $removed->id)
            ->assertJsonPath('meta.pending_recoveries.0.unit_id', $unit->id)->json('meta');
        $this->assertContains($this->operator->id, array_column($meta['rework_operators'], 'id'));
        $this->quarantine($case, $original);
        $url = self::PARTS."/$case";
        $input = ['station_id' => $this->station->id, 'replacement_identifier' => $spare->lot_number, 'quantity' => 1];
        $this->useFixtureRole('operator')->postJson("$url/reinstall", $input)->assertUnprocessable();
        $input += ['replacement_source_mode' => 'lineside_pool', 'operation' => (string) Str::uuid()];
        $installed = $this->postJson("$url/reinstall", $input)->assertOk()->assertJsonPath('data.status', 'reinstalled')
            ->assertJsonPath('data.replacement_source_mode', 'lineside_pool')->assertJsonPath('data.emergency_voucher_id', null)
            ->json('data.replacement_binding_id');
        $this->postJson("$url/reinstall", $input)->assertOk()->assertJsonPath('data.replacement_binding_id', $installed);
        $this->assertSame($spare->id, $unit->components()->installed()->sole()->material_lot_id);
        $vouchers = app(MaterialVoucherService::class);
        $voucher = $this->emergency($case, 'reinstalled');
        $vouchers->cancelVoucher($voucher, $this->operator, '撤销补库申请');
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'reinstalled')->assertJsonPath('data.emergency_voucher_id', null);
        DB::table('execution_cards')->where('serial_unit_id', $unit->id)->update(['completed_at' => now()]);
        $lost = $this->stockLot('POOL-LOSS', stockQuantity: 1);
        $issuer = $this->fixture['users']['receiving'];
        $voucher = $this->emergency($case, 'reinstalled');
        $line = $vouchers->issueLine($voucher, $voucher->lines()->sole(), ['lot' => $lost->lot_number, 'quantity' => 1], $issuer);
        $vouchers->receiveLine($voucher, $line, ['lot' => $lost->lot_number, 'quantity' => 0], $this->operator);
        app(MaterialHandoffService::class)->adjustDiscrepancy($unit->workOrder, $line->linked_transfer_ids[0],
            $lost->lot_number, 1, 'POOL-WRITE-OFF', '补料未到货', $issuer, writeOff: true);
        $vouchers->closeVoucher($voucher, $issuer, '核销未到货的补料');
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'reinstalled')->assertJsonPath('data.emergency_voucher_id', null);
        $voucher = $this->emergency($case, 'reinstalled');
        $refill = $this->supply($voucher, 'POOL-REFILL');
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'reinstalled')
            ->assertJsonPath('data.replacement_binding_id', $installed);
        $this->assertEquals(1, app(StepMaterials::class)->unreserved($unit->workOrder, $refill));
        $this->useFixtureRole('quality')->postJson("$url/dispose", ['disposition' => 'scrapped'])->assertOk()
            ->assertJsonPath('data.status', 'reinstalled');
        $this->getJson($holds)->assertOk()->assertJsonCount(0, 'meta.pending_recoveries');
        $this->assertDatabaseHas('execution_component_recoveries', ['binding_id' => $removed->id, 'decision' => 'rejected']);
    }

    private function qualifiedRelief(): User
    {
        $worker = $this->fixture['users']['tester'];
        $worker->givePermissionTo(Execution::OPERATE);
        foreach ($this->fixture['stations'] as $station) {
            DB::table('execution_qualifications')->insert([
                'user_id' => $worker->id, 'workstation_id' => $station->id, 'valid_until' => today()->addMonth(),
                'assigned_by' => $this->fixture['users']['supervisor']->id, 'approved_by' => $this->fixture['users']['engineer']->id,
            ]);
        }

        return $worker;
    }

    private function failedInspection(bool $withSpare = false): array
    {
        $defect = $this->useFixtureRole('quality')->postJson(self::CODES, self::DEFECT)->assertCreated()->json('data.id');
        $sheet = ['title' => '安装检查', 'sign_policy' => 'self', 'items' => [
            ['id' => 'seated', 'label' => '安装到位', 'type' => 'boolean', 'required' => true],
        ]];
        $design = $this->assemblyDesign(nextSteps: [['station' => 1, 'actions' => [
            ['visual', 'inspection_sheet', $sheet], ['checked', 'finish_step', []],
        ]]], claimable: true);
        $design['steps'][1]['failure_routing'] = ['mode' => 'quality_review', 'allow_concession' => true];
        $order = $this->createOrder($design, $withSpare ? 2 : 1);
        $voucher = $this->releaseVoucher($order);
        $lot = $this->supply($voucher, 'ORIGINAL-PUMP');
        $spare = $withSpare ? $this->supply($voucher, 'SPARE-PUMP') : null;
        $unit = $this->launchUnit($order);
        $this->completeAssembly($unit, $lot);
        $base = "/api/mes/v1/orders/units/{$unit->id}/inspection";
        $card = Execution::card($unit);
        $focus = ['station_id' => $this->fixture['stations'][1]->id, 'step' => 2, 'action_id' => 'visual',
            'cycle' => Execution::stepCycle($card, 2), 'release' => $card->release_id];
        $this->postJson("$base/record", $focus + ['values' => ['seated' => false]])->assertOk();
        $this->postJson("$base/ng-hold", $focus + ['reason' => '安装不到位', 'defect_code_id' => $defect])->assertForbidden();
        $hold = $this->useFixtureRole('quality')->postJson("$base/ng-hold", $focus + ['reason' => '安装不到位', 'defect_code_id' => $defect])
            ->assertOk()->json('data.hold_id');
        $this->assertDatabaseHas('execution_holds', ['id' => $hold, 'defect_code_id' => $defect, 'card_id' => $card->id]);

        return [$unit, $defect, $lot, $spare];
    }

    private function completeAssembly(SerialUnit $unit, MaterialLot $lot): void
    {
        $this->useFixtureRole('operator')->postJson("/api/mes/v1/orders/units/{$unit->id}/label-confirm",
            ['station_id' => $this->station->id, 'scan' => $unit->serial_no])->assertOk();
        $assembly = ['unit_id' => $unit->id, 'station_id' => $this->station->id, 'step' => 1];
        $this->postJson('/api/mes/v1/orders/execution/bind', $assembly + ['lot' => $lot->lot_number, 'quantity' => 1])->assertOk();
        $this->postJson('/api/mes/v1/orders/execution/finish', $assembly + ['checks' => []])->assertOk();
    }

    private function ticket(SerialUnit $unit): array
    {
        return ['unit_id' => $unit->id, 'step' => 1, 'test_step' => 2, 'reason' => '重新安装水泵'];
    }

    private function openRework(SerialUnit $unit): int
    {
        return $this->useFixtureRole('quality')->postJson(self::REWORK, $this->ticket($unit))
            ->assertCreated()->assertJsonPath('data.status', 'open')->json('data.id');
    }

    private function unboxing(): array
    {
        $order = $this->createOrder($this->assemblyDesign());
        $lot = $this->supply($this->releaseVoucher($order), 'UNBOXING-PUMP');

        return [$order, $lot, [
            'work_order_id' => $order->id, 'material_id' => $lot->material_id, 'material_lot_id' => $lot->id,
            'quantity' => 1, 'material_revision' => 'A', 'step' => 1, 'reason' => '开箱发现破损', 'operation' => (string) Str::uuid(),
        ]];
    }

    private function quarantine(int $case, MaterialLot $lot, ?string $serial = null): void
    {
        ReceivingLocation::create(['warehouse_id' => $lot->warehouse_id, 'code' => 'QUAR-PUMP', 'name' => '隔离区',
            'is_active' => true, 'is_quarantine' => true]);
        $url = self::PARTS."/$case/quarantine-scan";
        $this->useFixtureRole('quality')->postJson($url, ['bin_code' => 'QUAR-PUMP', 'code' => 'OTHER'])->assertConflict();
        $input = ['bin_code' => 'QUAR-PUMP', 'code' => $serial ?? $lot->lot_number];
        $this->postJson($url, $input)->assertOk()->assertJsonPath('data.status', 'quarantined');
        $this->postJson($url, $input)->assertOk()->assertJsonPath('data.status', 'quarantined');
    }

    private function emergency(int $case, string $status): Voucher
    {
        $url = self::PARTS."/$case/emergency-reissue";
        $id = $this->useFixtureRole('operator')->postJson($url, ['notes' => '补足线边库存'])->assertCreated()
            ->assertJsonPath('data.case.status', $status)->json('data.voucher.id');
        $this->postJson($url, ['notes' => '补足线边库存'])->assertCreated()->assertJsonPath('data.voucher.id', $id);

        return Voucher::findOrFail($id);
    }
}
