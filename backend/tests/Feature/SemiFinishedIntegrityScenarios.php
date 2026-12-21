<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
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

    public function test_inventory_separates_received_boxes_from_raw_lots_and_lists_only_available_serials(): void
    {
        $order = $this->boxOrder(2, consumablesOnly: true);
        $first = $this->completeBox($order);
        $stock = $this->putAway($first);
        $second = $this->completeBox($order, 2);
        $this->assertSame($stock['lot']['id'], $this->putAway($second)['lot']['id']);
        $this->stockLot('RAW-LOT');

        $url = self::WAREHOUSE.'/inventory/materials';
        $this->useFixtureRole('receiving');
        foreach (['', '?scope=raw'] as $query) {
            $this->getJson($url.$query)->assertOk()->assertJsonFragment(['lot_number' => 'RAW-LOT'])
                ->assertJsonMissing(['lot_number' => 'SF-WO-BOX']);
        }
        $this->getJson($url.'?scope=all')->assertOk()->assertJsonFragment(['lot_number' => 'RAW-LOT'])
            ->assertJsonFragment(['lot_number' => 'SF-WO-BOX']);
        $semi = $url.'?scope=semi_finished';
        $units = $this->getJson($semi)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.lot_number', 'SF-WO-BOX')->assertJsonPath('data.0.material.code', 'CONTROL-BOX')
            ->assertJsonPath('data.0.revision', 'BOX-R1')->assertJsonPath('data.0.warehouse.code', 'SF-WH')
            ->assertJsonPath('data.0.bin.code', 'SF-1')->json('data.0.semi_finished_units');
        $this->assertEqualsCanonicalizing(['BOX-1', 'BOX-2'], array_column($units, 'serial_no'));

        app(SerialTraceService::class)->blockUnit($second, $this->operator, ScrapReason::factory()->create());
        $this->getJson($semi)->assertOk()->assertJsonCount(1, 'data.0.semi_finished_units')
            ->assertJsonPath('data.0.semi_finished_units.0.id', $first->id)
            ->assertJsonPath('data.0.semi_finished_units.0.serial_no', 'BOX-1')
            ->assertJsonPath('data.0.semi_finished_units.0.work_order_id', $order->id)
            ->assertJsonPath('data.0.semi_finished_units.0.order_no', 'WO-BOX');
        $first->update(['status' => SerialUnit::STATUS_SCRAPPED]);
        $this->getJson($semi)->assertOk()->assertJsonCount(0, 'data.0.semi_finished_units');
    }

    public function test_putaway_accepts_the_full_bin_code_length_but_rejects_an_overlong_scan(): void
    {
        $unit = $this->completeBox($this->boxOrder(consumablesOnly: true));
        $code = str_repeat('B', 128);
        ReceivingLocation::where('code', 'SF-1')->update(['code' => $code]);
        $this->useFixtureRole('operator')->postJson($this->storeUrl($unit), ['location_code' => $code.'X'])
            ->assertUnprocessable()->assertJsonValidationErrors('location_code');
        $this->putAway($unit, $code);
    }

    public function test_serial_dossier_links_the_receipt_and_current_parent_and_uses_each_units_released_step_names(): void
    {
        $box = $this->completeBox($this->boxOrder());
        $receipt = $this->putAway($box);
        $lookup = self::API.'/trace/search?type=serial&q=';
        $this->getJson($lookup.'BOX-1')->assertOk()->assertJsonPath('data.installed_in', null);
        $parent = $this->launchParentWithSignedLot(MaterialLot::findOrFail($receipt['lot']['id']));
        $this->scan($box->serial_no, $this->startUnit($parent))->assertOk()->assertJsonPath('status', 'material_saved');
        // A change to the batch label must not override either unit's frozen release.
        DB::table('batch_steps')->whereIn('id', [
            $parent->components()->sole()->batch_step_id, $box->components()->sole()->batch_step_id,
        ])->update(['name' => '临时工序名称']);
        $this->useFixtureRole('operator')->getJson($lookup.$parent->serial_no)->assertOk()
            ->assertJsonPath('data.unit.product_kind', 'finished')
            ->assertJsonStructure(['data' => ['semi_finished_stock', 'installed_in']])
            ->assertJsonPath('data.semi_finished_stock', null)->assertJsonPath('data.installed_in', null)
            ->assertJsonPath('data.material_tree.0.is_subassembly', true)
            ->assertJsonPath('data.material_tree.0.step_no', 1)->assertJsonPath('data.material_tree.0.step_name', '整机接线')
            ->assertJsonPath('data.material_tree.0.child_order_no', 'WO-BOX')
            ->assertJsonPath('data.material_tree.0.child_consumable_count', 1)
            ->assertJsonPath('data.material_tree.0.uom', '件')
            ->assertJsonPath('data.material_tree.0.children.0.is_subassembly', false)
            ->assertJsonPath('data.material_tree.0.children.0.component_sn', 'CHILD-1')
            ->assertJsonPath('data.material_tree.0.children.0.step_name', '控制箱装配')
            ->assertJsonPath('data.materials.0.child_order_no', 'WO-BOX')
            ->assertJsonPath('data.materials.1.is_subassembly', false);

        $history = $this->getJson($lookup.'BOX-1')->assertOk()
            ->assertJsonPath('data.unit.product_kind', 'semi_finished')->assertJsonPath('data.unit.revision_code', 'BOX-R1')
            ->assertJsonPath('data.unit.product_code', 'CONTROL-BOX')->assertJsonPath('data.unit.product_name', '控制箱')
            ->assertJsonPath('data.semi_finished_stock.warehouse_code', 'SF-WH')
            ->assertJsonPath('data.semi_finished_stock.warehouse_name', '半成品仓')
            ->assertJsonPath('data.semi_finished_stock.bin_code', 'SF-1')->assertJsonPath('data.semi_finished_stock.bin_name', 'SF-1')
            ->assertJsonPath('data.semi_finished_stock.lot_number', 'SF-WO-BOX')
            ->assertJsonPath('data.semi_finished_stock.document_no', $receipt['document']['document_no'])
            ->assertJsonPath('data.semi_finished_stock.received_at', fn ($date) => filled($date))
            ->assertJsonPath('data.installed_in.unit_id', $parent->id)->assertJsonPath('data.installed_in.serial_no', $parent->serial_no)
            ->assertJsonPath('data.installed_in.work_order_id', $parent->work_order_id)
            ->assertJsonPath('data.installed_in.order_no', 'WO-ASSEMBLY')->assertJsonPath('data.installed_in.step_no', 1)
            ->assertJsonPath('data.installed_in.bound_at', fn ($date) => filled($date))
            ->assertJsonCount(1, 'data.order_consumable_batches')->json('data.history');
        $summaries = collect($history)->pluck('summary', 'parameters.event');
        $this->assertStringContainsString('CHILD-1', $summaries['component_bound']);
        $this->assertStringContainsString('CDU-PUMP', $summaries['component_bound']);
        $this->assertStringContainsString('控制箱装配', $summaries['unit_step_completed']);
        foreach ([$receipt['document']['document_no'], 'SF-WO-BOX', 'SF-1'] as $detail) {
            $this->assertStringContainsString($detail, $summaries['semi_finished_stock_received']);
        }

        $this->getJson(self::API.'/trace/search?type=component_sn&q=CHILD-1')->assertOk()
            ->assertJsonPath('data.bindings.0.unit.sn', 'BOX-1');
        $otherLine = Line::factory()->create(['tenant_id' => $box->tenant_id]);
        DB::table('work_orders')->where('id', $box->work_order_id)->update(['line_id' => $otherLine->id]);
        $this->getJson($lookup.$parent->serial_no)->assertOk()->assertJsonCount(1, 'data.materials')
            ->assertJsonPath('data.material_tree.0.component_sn', 'BOX-1')
            ->assertJsonPath('data.material_tree.0.child_order_no', null)
            ->assertJsonPath('data.material_tree.0.child_consumable_count', 0)
            ->assertJsonPath('data.material_tree.0.children', []);
        $this->getJson($lookup.'BOX-1')->assertNotFound();
        $this->asForeignUser('view work orders')->getJson($lookup.'BOX-1')->assertNotFound();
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
