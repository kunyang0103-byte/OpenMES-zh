<?php

namespace Tests\Feature;

use App\Models\MaterialLot;
use App\Models\ScrapReason;
use App\Models\SerialUnit;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\UnitProductionService;
use App\Services\Traceability\BindingException;
use App\Services\Traceability\SerialTraceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

trait SemiFinishedIntegrityScenarios
{
    private function launchParentWithSignedLot(MaterialLot $lot): SerialUnit
    {
        $order = $this->mainOrder($lot->material);
        $voucher = $this->releaseVoucher($order);
        $materials = app(MaterialVoucherService::class);
        $dispatch = ['lot' => $lot->lot_number, 'quantity' => 1];
        $line = $materials->issueLine($voucher, $voucher->lines->sole(), $dispatch, $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $line, $dispatch, $this->operator);

        return $this->launchUnit($order);
    }

    public function test_only_a_controlled_parent_can_bind_the_original_stocked_sn_one_piece_at_a_time(): void
    {
        $box = $this->completeBox($this->boxOrder());
        $trace = app(SerialTraceService::class);
        $uncontrolled = SerialUnit::factory()->create();
        $this->assertThrows(fn () => $trace->bindComponent($uncontrolled, $box->serial_no, $this->operator), BindingException::class);
        $stock = $this->putAway($box);
        $lot = MaterialLot::findOrFail($stock['lot']['id']);
        $this->assertThrows(fn () => $trace->bindComponent($uncontrolled, $box->serial_no, $this->operator), BindingException::class);
        $this->assertThrows(fn () => app(BadPartWorkflowService::class)->register([
            'serial_unit_id' => $box->id, 'defect_reason' => '已入库后发现内部零件异常',
        ], $this->operator), ValidationException::class);
        $this->assertDatabaseMissing('execution_bad_part_cases', ['serial_unit_id' => $box->id]);

        $unit = $this->launchParentWithSignedLot($lot);
        $focus = $this->startUnit($unit);
        // Simulate a route that kept its original process code after final SN binding.
        $box->update(['psn' => 'BOX-PROCESS']);
        $this->scan($box->psn, $focus)->assertUnprocessable();
        $this->scan($lot->lot_number, $focus)->assertUnprocessable();
        $this->assertThrows(fn () => $trace->bindComponent($unit, $box->serial_no, $this->operator, [
            'step_number' => 1, 'workstation_id' => $this->station->id, 'quantity' => 2,
        ]), BindingException::class);
        $this->assertFalse($box->installedIn()->exists());
        $this->scan($box->serial_no, $focus)->assertOk();
        $this->assertSame($box->id, $unit->components()->sole()->component_serial_unit_id);
    }

    public function test_post_receipt_card_and_batch_holds_block_dispatch_selection_installation_and_parent_completion(): void
    {
        $order = $this->boxOrder(2);
        $box = $this->completeBox($order);
        $lot = MaterialLot::findOrFail($this->putAway($box)['lot']['id']);
        $other = $this->completeBox($order, 2);
        $this->assertSame($lot->id, $this->putAway($other)['lot']['id']);
        $card = Execution::card($box);
        $this->assertSame($card->batch_id, Execution::card($other)->batch_id);
        $unit = $this->launchParentWithSignedLot($lot);
        $focus = $this->startUnit($unit);
        $registry = app(LotSerialRegistry::class);
        $quality = $this->fixture['users']['quality'];
        $hold = [
            'batch_id' => $card->batch_id, 'step_no' => 1, 'reason' => '复核变更影响',
            'raised_by' => $quality->id, 'created_at' => now(),
        ];
        $clear = ['cleared_at' => now(), 'cleared_by' => $quality->id, 'clear_reason' => '复核通过'];
        $held = DB::table('execution_holds')->insertGetId($hold + ['kind' => 'engineering_change', 'card_id' => $card->id]);
        $this->assertSame(SerialUnit::STATUS_COMPLETED, $box->refresh()->status);
        $this->assertSame(1, $registry->listForLot($lot)['available_registered']);
        $remaining = fn (int $id) => $registry->poolsForLots($lot->tenant_id, collect([$lot]), excludeUnitIds: [$id])[$lot->id];
        $this->assertSame(0, $remaining($box->id)['serial_deficit']);
        $this->assertSame(1, $remaining($other->id)['serial_deficit']);
        $this->scan($box->serial_no, $focus)->assertUnprocessable();
        $this->assertFalse($unit->components()->exists());
        DB::table('execution_holds')->where('id', $held)->update($clear);
        $this->assertSame(2, $registry->listForLot($lot)['available_registered']);
        $this->scan($box->serial_no, $focus)->assertOk()->assertJsonPath('status', 'material_saved');

        $production = app(UnitProductionService::class);
        $plan = Execution::plan(Execution::card($unit)->release_id);
        $batchHold = DB::table('execution_holds')->insertGetId($hold + ['kind' => 'ipqc', 'card_id' => null]);
        $this->assertSame(0, $registry->listForLot($lot)['available_registered']);
        $this->assertSame(1, $production->materialProgress($unit, $plan, 1)[0]['invalid']);
        $this->assertThrows(fn () => $production->verifyFinalAssembly($unit, $plan), ValidationException::class);
        DB::table('execution_holds')->where('id', $batchHold)->update($clear);
        $this->assertSame(1, $registry->listForLot($lot)['available_registered']);
        $production->verifyFinalAssembly($unit, $plan);
        app(SerialTraceService::class)->blockUnit($box, $this->operator, ScrapReason::factory()->create());
        $this->assertThrows(fn () => $production->verifyFinalAssembly($unit, $plan), ValidationException::class);
    }

    public function test_held_subassembly_cannot_be_replaced_by_a_new_sn_and_reenters_its_pool_after_signed_release(): void
    {
        $box = $this->completeBox($this->boxOrder());
        $stock = $this->putAway($box);
        $lot = MaterialLot::findOrFail($stock['lot']['id']);
        $voucher = $this->releaseVoucher($this->mainOrder($lot->material));
        $line = $voucher->lines->sole();
        $registry = app(LotSerialRegistry::class);
        $trace = app(SerialTraceService::class);
        $box = $trace->blockUnit($box, $this->operator, ScrapReason::factory()->create());
        $this->assertSame(0, $registry->listForLot($lot)['available_registered']);
        $this->assertThrows(fn () => app(MaterialVoucherService::class)->issueLine($voucher, $line, [
            'lot' => $lot->lot_number, 'quantity' => 1, 'serials' => ['UNVERIFIED-BOX'],
        ], $this->fixture['users']['receiving']), ValidationException::class);
        $this->assertThrows(fn () => $registry->supplementLotSerials($lot, ['UNVERIFIED-BOX']), ValidationException::class);
        $this->assertThrows(fn () => $registry->registerForIssue($lot, $line, 1, $line->material_revision, ['UNVERIFIED-BOX']), ValidationException::class);
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'UNVERIFIED-BOX']);
        $this->assertDatabaseMissing('execution_transfers', ['material_lot_id' => $lot->id]);
        $this->assertEquals(1, $lot->refresh()->quantity_available);

        $signer = $this->fixture['users']['supervisor'];
        $signer->assignRole('Supervisor');
        $pin = (string) random_int(100000, 999999);
        $signer->update(['pin' => Hash::make($pin)]);
        $request = Request::create('/', 'POST');
        $request->setLaravelSession($this->app['session']->driver());
        $request->setUserResolver(fn () => $signer);
        $note = '复核通过';
        $challenge = $trace->prepareUnblockSignature($request, $box, $signer, $note);
        $request->merge(['quality_challenge' => $challenge['challenge'], 'quality_method' => 'pin', 'quality_credential' => $pin]);
        $box = $trace->unblockUnit($box, $signer, $note, request: $request);
        $this->assertSame(SerialUnit::STATUS_COMPLETED, $box->status);
        $this->assertSame(1, $registry->listForLot($lot)['free_serials']);
        $this->assertSame([], $registry->prepareForIssue($lot, $line, 1, []));
        $line->capture_mode = 'batch';
        $this->assertThrows(fn () => $registry->prepareForIssue($lot, $line, 1, []), ValidationException::class);

        // A later master edit cannot hide original serials when checking a receipt reversal.
        $lot->material->update(['tracking_type' => 'batch']);
        $pool = $registry->poolsForLots($lot->tenant_id, collect([$lot->refresh()]))[$lot->id];
        $this->assertSame(1, $pool['free_serials']);
    }
}
