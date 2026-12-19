<?php

namespace Tests\Feature\Api;

use App\Enums\ApiScope;
use App\Models\ApiKey;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionUnitShortage;
use App\Models\Line;
use App\Models\LotSequence;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Services\Erp\ErpInboundReceiptSyncService;
use App\Services\Execution\Execution;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialVoucherService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class CoreSnEscapeAndSupplementTest extends TestCase
{
    use StationExecutionFixture;

    private const LOTS = '/api/mes/v1/warehouse/lots';

    private const IMPORT = '/api/v1/erp/material-dispatches/import';

    private const JIT = 'sn-escape/jit-register';

    private const GENERATE = 'sn-escape/generate-label';

    private function assertMaterialPdf(TestResponse $response): void
    {
        $pdf = $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        // 80 × 60 mm expressed in PDF points.
        $this->assertMatchesRegularExpression('~/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+226\.77\d*\s+170\.0(?:79|8)\d*\s*\]~', $pdf);
    }

    public function test_warehouse_supplements_by_list_and_by_rule_without_reusing_or_overallocating_serials(): void
    {
        $material = $this->fixture['material'];
        $material->update(['tracking_type' => 'serial']);
        $lot = $this->stockLot('PUMP-IN', stockQuantity: 4);
        $url = self::LOTS."/{$lot->id}/serials";
        $labels = self::LOTS."/{$lot->id}/serial-labels";
        $this->getJson($url)->assertUnauthorized();
        $this->useFixtureRole('operator')->postJson($url, ['serials' => ['PUMP-1']])->assertForbidden();
        $this->useFixtureRole('receiving')->getJson($url)->assertOk()->assertJsonPath('data.supplementable_count', 4);
        $this->postJson($url, ['serials' => ['PUMP-1', 'PUMP-2'], 'external_source' => '供应商', 'delivery_note_no' => 'DEL-1'])
            ->assertOk()->assertJsonPath('data.created_serials', ['PUMP-1', 'PUMP-2'])
            ->assertJsonPath('data.serials.0.delivery_note_no', 'DEL-1')->assertJsonPath('data.serials.1.external_source', '供应商');
        $this->postJson($url, ['serials' => ['PUMP-3', 'PUMP-1']])->assertUnprocessable();
        $this->postJson($url, ['serials' => ['PUMP-3'], 'auto_generate_count' => 1])->assertUnprocessable();
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'PUMP-3']);
        $sequence = LotSequence::create([
            'material_id' => $material->id, 'name' => '水泵编号', 'purpose' => LotSequence::PURPOSE_MATERIAL_SERIAL,
            'pattern' => 'P-[seq]', 'prefix' => 'P', 'next_number' => 41, 'pad_size' => 4,
        ]);
        $this->postJson($url, ['auto_generate_count' => 3])->assertUnprocessable();
        $this->assertSame(41, $sequence->refresh()->next_number);
        $this->postJson($url, ['auto_generate_count' => 2])->assertOk()->assertJsonPath('data.created_serials', ['P-0041', 'P-0042'])
            ->assertJsonPath('data.supplementable_count', 0)->assertJsonPath('data.registered_count', 4);
        $this->postJson($url, ['auto_generate_count' => 1])->assertUnprocessable();
        $this->assertSame(43, $sequence->refresh()->next_number);
        $this->getJson($labels.'?serials[]=UNKNOWN')->assertUnprocessable();
        $this->assertMaterialPdf($this->get($labels.'?serials[]=P-0041'));
    }

    public function test_fallback_counter_spans_lots_and_non_serial_or_foreign_lots_are_rejected(): void
    {
        $batch = $this->stockLot('BATCH');
        $this->useFixtureRole('receiving')->postJson(self::LOTS."/{$batch->id}/serials", ['serials' => ['INVALID']])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $prefix = 'MSN-CDU-PUMP-'.now()->format('ymd').'-';
        foreach (['0001', '0002'] as $suffix) {
            $lot = $this->stockLot('PUMP-'.$suffix, stockQuantity: 1);
            $this->postJson(self::LOTS."/{$lot->id}/serials", ['auto_generate_count' => 1])
                ->assertOk()->assertJsonPath('data.created_serials', [$prefix.$suffix])->assertJsonPath('data.serials.0.auto_generated', true);
        }
        $foreign = app(TenantContext::class)->within(Tenant::factory()->create()->id, fn () => MaterialLot::factory()->create());
        $this->getJson(self::LOTS."/{$foreign->id}/serials")->assertNotFound();
        $this->postJson(self::LOTS."/{$foreign->id}/serials", ['serials' => ['FOREIGN']])->assertNotFound();
        $this->getJson(self::LOTS."/{$foreign->id}/serial-labels")->assertNotFound();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_erp_inbound_and_dispatch_replay_preserve_physical_identifiers_and_delivery_provenance(bool $downgrade): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $order = $this->createOrder($this->assemblyDesign(), 2);
        $row = [
            'material_code' => $this->fixture['material']->code, 'material_revision' => 'A', 'warehouse_code' => 'CDU-RAW',
            'quantity' => 2, 'delivery_note_no' => 'DEL-ERP', 'external_source' => '供应商平台',
        ];
        $receipt = $row + ['lot_number' => 'IN-LOT', 'erp_receipt_no' => 'IN-1', 'serials' => ['IN-SN']];
        $report = app(ErpInboundReceiptSyncService::class)->import([$receipt, $receipt, [...$receipt, 'serials' => ['CHANGED']]]);
        $this->assertSame(1, $report['imported']);
        $this->assertSame(1, $report['skipped']);
        $this->assertTrue($report['results'][1]['idempotent_replay']);
        $this->assertSame($report['results'][0]['stock_document_id'], $report['results'][1]['stock_document_id']);
        $this->assertStringContainsString('零件序列号与首笔不一致', $report['errors'][0]['message']);
        if ($downgrade) {
            $this->fixture['material']->update(['tracking_type' => 'batch']);
        }
        $dispatch = $row + [
            'lot_number' => 'OUT-LOT', 'work_order_no' => $order->order_no,
            'external_reference' => 'DISPATCH-1', 'serials' => ['OUT-SN'],
        ];
        [, $key] = ApiKey::issue(['name' => '发料测试', 'tenant_id' => $order->tenant_id, 'scopes' => [ApiScope::StockWrite->value]]);
        $send = fn (array $data) => $this->postJson(self::IMPORT, ['dispatches' => [$data]], ['X-Api-Key' => $key]);
        $send([...$dispatch, 'serials' => [str_repeat('A', 101)]])->assertUnprocessable()->assertJsonValidationErrors('dispatches.0.serials.0');
        $send($dispatch)->assertOk()->assertJsonPath('data.imported', 1);
        $send($dispatch)->assertOk()->assertJsonPath('data.skipped', 1)->assertJsonPath('data.results.0.idempotent_replay', true);
        $send([...$dispatch, 'serials' => ['CHANGED']])->assertStatus(207)->assertJsonPath('data.imported', 0)
            ->assertJsonPath('data.errors.0.message', '同一 ERP 凭据的零件序列号与首笔不一致。');
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertDatabaseCount('execution_erp_inbound_links', 1);
        $this->assertDatabaseHas('execution_transfers', ['reference' => 'DISPATCH-1', 'requires_serial' => true]);
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'CHANGED']);
        foreach (['IN', 'OUT'] as $source) {
            $lot = MaterialLot::where('lot_number', $source.'-LOT')->sole();
            $part = SerialUnit::where('serial_no', $source.'-SN')->sole();
            $this->assertSame($lot->id, $part->extra_data['received_lot_id']);
            foreach ([$lot, $part] as $record) {
                $this->assertSame('DEL-ERP', $record->extra_data['delivery_note_no']);
                $this->assertSame('供应商平台', $record->extra_data['external_source']);
            }
        }
    }

    private function bindIssuedSerial(): array
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $order = $this->createOrder($this->assemblyDesign(), 2);
        $voucher = $this->releaseVoucher($order);
        $lot = $this->stockLot('SIGNED-SERIAL', stockQuantity: 2);
        $materials = app(MaterialVoucherService::class);
        $input = ['lot' => $lot->lot_number, 'quantity' => 2];
        $line = $materials->issueLine($voucher, $voucher->lines()->sole(), $input + [
            'serials' => ['PART-A', 'PART-B'],
        ], $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $line, $input, $this->operator);
        $unit = $this->launchUnit($order);
        $focus = $this->startUnit($unit);
        $this->scan('PART-A', $focus)->assertOk()->assertJsonPath('job.installed_components.0.can_undo_mistake', true);
        $binding = $unit->components()->installed()->sole();
        $undo = $focus + ['kind' => 'unbind_mistake', 'component_id' => $binding->id, 'operation' => (string) Str::uuid()];

        return [$unit, $binding, $undo];
    }

    public function test_serial_mistake_restores_one_debit_and_releases_the_part_for_another_unit(): void
    {
        [$unit, $binding, $undo] = $this->bindIssuedSerial();
        $handoff = app(MaterialHandoffService::class);
        $lot = $binding->materialLot;
        $this->assertSame(1.0, $handoff->used($unit->work_order_id, $lot->id));
        $this->assertDatabaseHas('lineside_balances', ['material_id' => $lot->material_id, 'on_hand_qty' => 1]);
        $this->postJson('/station-terminal/action', $undo, $this->headers)->assertOk()
            ->assertJsonPath('message', '已撤销误绑物料并恢复领料余量。')->assertJsonCount(0, 'job.installed_components');
        $this->postJson('/station-terminal/action', $undo, $this->headers)->assertOk()->assertJsonPath('replayed', true);
        $this->postJson('/station-terminal/action', $undo + ['reason' => '其他原因'], $this->headers)->assertConflict();
        $this->assertNotNull($binding->refresh()->unbound_at);
        $this->assertTrue($binding->restores_lot_quota);
        $this->assertSame(0.0, $handoff->used($unit->work_order_id, $lot->id));
        $this->assertSame(2, app(LotSerialRegistry::class)->listForLot($lot)['available_registered']);
        $this->assertDatabaseHas('lineside_balances', ['material_id' => $lot->material_id, 'on_hand_qty' => 2]);
        $this->assertSame(1, DB::table('lineside_movements')->where('movement_type', 'bind_restore')->where('quantity_delta', 1)->count());

        $focus = array_intersect_key($undo, array_flip(['unit', 'cycle', 'step', 'release']));
        $this->scan('PART-B', $focus)->assertOk()->assertJsonPath('job.next.kind', 'finish');
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'completed');
        $other = $this->launchUnit($unit->workOrder, 'SECOND-UNIT');
        $this->scan('PART-A', $this->startUnit($other))->assertOk()->assertJsonPath('job.next.kind', 'finish');
        $this->assertSame($binding->component_serial_unit_id, $other->components()->installed()->sole()->component_serial_unit_id);
        $this->assertSame(2.0, $handoff->used($unit->work_order_id, $lot->id));
        $this->assertDatabaseHas('lineside_balances', ['material_id' => $lot->material_id, 'on_hand_qty' => 0]);
    }

    #[TestWith(['scrapped'])]
    #[TestWith(['shipped'])]
    #[TestWith(['blocked'])]
    #[TestWith(['held'])]
    #[TestWith(['non_lot'])]
    public function test_unavailable_and_non_lot_children_cannot_be_undone(string $state): void
    {
        [, $binding, $undo] = $this->bindIssuedSerial();
        $error = '该序列号零件已冻结或状态异常，无法撤销误绑，请联系质量人员处理。';
        if ($state === 'non_lot') {
            $binding->update(['material_lot_id' => null]);
            $error = '仅已签收批次的误扫物料可撤销误绑并恢复余量。';
        } elseif ($state === 'held') {
            $stop = DB::table('execution_lot_stops')->insertGetId([
                'material_lot_id' => $binding->material_lot_id, 'previous_status' => $binding->materialLot->status,
                'reason' => '隔离待复核', 'stopped_at' => now(), 'stopped_by' => $this->admin->id,
            ]);
            DB::table('execution_lot_stop_units')->insert(['stop_id' => $stop, 'serial_unit_id' => $binding->component_serial_unit_id,
                'status_at_stop' => SerialUnit::STATUS_COMPLETED, 'held' => true]);
        } else {
            $binding->componentUnit->update(['status' => $state]);
        }
        $this->getJson('/station-terminal/work', $this->headers)->assertOk()->assertJsonPath('job.installed_components.0.can_undo_mistake', false);
        $this->postJson('/station-terminal/action', $undo, $this->headers)->assertUnprocessable()->assertJsonPath('errors.execution.0', $error);
        $this->assertNull($binding->refresh()->unbound_at);
        $this->assertDatabaseMissing('lineside_movements', ['movement_type' => 'bind_restore']);
    }

    #[TestWith(['removed_component_id'])]
    #[TestWith(['replacement_binding_id'])]
    #[TestWith(['replacement_binding_ids'])]
    #[TestWith(['resolution_binding_ids'])]
    public function test_bad_part_and_shortage_credits_prevent_serial_undo(string $link): void
    {
        [$unit, $binding, $undo] = $this->bindIssuedSerial();
        $context = ['work_order_id' => $unit->work_order_id, 'serial_unit_id' => $unit->id, 'card_id' => Execution::card($unit)->id,
            'step_no' => 1, 'cycle' => 1, 'material_id' => $binding->material_id, 'material_code' => $binding->material->code];
        if ($link === 'resolution_binding_ids') {
            $shortage = ExecutionUnitShortage::create($context + [
                'reason' => '已补料', 'kind' => ExecutionUnitShortage::KIND_MISSING_MATERIAL, 'status' => ExecutionUnitShortage::STATUS_RESOLVED,
                'qty_short' => 1, 'qty_resolved' => 1, 'authorized_by' => $this->admin->id, 'authorized_at' => now(),
                'resolved_by' => $this->operator->id, 'resolved_at' => now(), $link => [$binding->id],
            ]);
            $error = '已用于补齐欠料的物料不能撤销误扫。';
        } else {
            ExecutionBadPartCase::create($context + [
                'case_no' => 'BAD-SERIAL', 'defect_reason' => '更换记录', 'reported_by' => $this->operator->id, 'reported_at' => now(),
                'status' => ExecutionBadPartCase::CLOSED, $link => $link === 'replacement_binding_ids' ? [$binding->id] : $binding->id,
            ]);
            $error = '已登记坏件或复装的物料不能撤销误扫。';
        }
        $this->getJson('/station-terminal/work', $this->headers)->assertOk()->assertJsonPath('job.installed_components.0.can_undo_mistake', false);
        $this->postJson('/station-terminal/action', $undo, $this->headers)->assertUnprocessable()->assertJsonPath('errors.execution.0', $error);
        $this->assertNull($binding->refresh()->unbound_at);
        if (isset($shortage)) {
            $shortage->update(['status' => ExecutionUnitShortage::STATUS_CANCELLED]);
            $this->getJson('/station-terminal/work', $this->headers)->assertOk()->assertJsonPath('job.installed_components.0.can_undo_mistake', true);
        }
    }

    public function test_serial_undo_requires_the_same_tenant_and_an_unblocked_unfinished_step(): void
    {
        [$unit, $binding] = $this->bindIssuedSerial();
        $url = '/api/mes/v1/orders/execution/remove';
        $payload = ['unit_id' => $unit->id, 'component_id' => $binding->id, 'station_id' => $this->station->id,
            'step' => 1, 'reason' => '误扫零件', 'restore_quota' => true];
        $unit->update(['status' => SerialUnit::STATUS_BLOCKED]);
        $this->useFixtureRole('operator')->postJson($url, $payload)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '整机已冻结、已结束或物料已拆除，无法撤销误扫。');
        $unit->update(['status' => SerialUnit::STATUS_IN_PRODUCTION]);
        $this->postJson('/api/mes/v1/orders/execution/finish', [
            'unit_id' => $unit->id, 'station_id' => $this->station->id, 'step' => 1, 'checks' => [],
        ])->assertOk();
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonPath('errors.execution.0', '本轮工序已完工，无法撤销误扫。');
        $this->asForeignUser(Execution::OPERATE)->postJson($url, $payload)->assertNotFound();
        $this->assertNull($binding->refresh()->unbound_at);
    }

    private function startWithDeficit(): array
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        [$unit, $lot] = $this->signedAssembly();
        $this->assertSame(1, app(LotSerialRegistry::class)->listForLot($lot->refresh())['serial_deficit']);
        $this->assertEquals(1, app(MaterialHandoffService::class)->signedLots($unit->work_order_id)->get($lot->id));
        $focus = $this->startUnit($unit);
        $payload = [
            'unit_id' => $unit->id, 'step' => $focus['step'], 'cycle' => $focus['cycle'], 'release' => $focus['release'],
            'lot_id' => $lot->id, 'material_id' => $lot->material_id, 'operation' => (string) Str::uuid(),
        ];

        return [$unit, $lot, $focus, $payload];
    }

    public function test_frozen_serial_step_can_register_after_downgrade_without_opening_warehouse_supplementation(): void
    {
        [$unit, $lot, $focus, $data] = $this->startWithDeficit();
        $this->fixture['material']->update(['tracking_type' => 'batch']);
        $sn = 'SN-FROZEN';
        $this->scan($sn, $focus)->assertOk()->assertJsonPath('status', 'sn_jit_candidate')
            ->assertJsonPath('candidate.lot_id', $lot->id);
        $this->inline(self::JIT, $data + ['serial_no' => $sn])->assertOk()->assertJsonPath('data.bound', true);
        $this->assertSame('serial', $unit->components()->sole()->captured_tracking_type);
        $this->useFixtureRole('receiving')->postJson(self::LOTS."/{$lot->id}/serials", ['serials' => ['NOT-ALLOWED']])
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', '仅序列号跟踪物料可登记零件 SN。');
    }

    public function test_unknown_physical_sn_is_only_a_hint_until_explicit_registration_binds_it_once(): void
    {
        [$unit, $lot, $focus, $data] = $this->startWithDeficit();
        $sn = 'PHYSICAL-01';
        $this->scan($sn, $focus)->assertOk()->assertJsonPath('status', 'sn_jit_candidate')
            ->assertJsonPath('candidate.serial_no', $sn)->assertJsonPath('candidate.lot_id', $lot->id)
            ->assertJsonCount(1, 'candidates')->assertJsonPath('candidates.0.serial_deficit', 1);
        $this->assertDatabaseMissing('serial_units', ['serial_no' => $sn]);
        $foreign = SerialUnit::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $data['serial_no'] = $sn;
        $this->inline(self::JIT, [...$data, 'unit_id' => $foreign->id])->assertNotFound();
        $this->inline(self::JIT, [...$data, 'serial_no' => $unit->serial_no])->assertUnprocessable();
        $result = $this->inline(self::JIT, $data)->assertOk()->assertJsonPath('data.bound', true)->json('data');
        $this->inline(self::JIT, $data)->assertOk()->assertJsonPath('data', $result);
        $this->inline(self::JIT, [...$data, 'serial_no' => 'DIFFERENT'])->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->inline(self::JIT, [...$data, 'operation' => (string) Str::uuid()])->assertUnprocessable();
        $binding = $unit->components()->sole();
        $this->assertSame($result['binding_id'], $binding->id);
        $this->assertSame($result['serial_unit_id'], $binding->component_serial_unit_id);
        $this->assertSame($lot->id, $binding->material_lot_id);
        $state = app(LotSerialRegistry::class)->listForLot($lot);
        $this->assertTrue($state['serials'][0]['registered_at_station']);
        $this->assertSame(0, $state['serial_deficit']);
    }

    #[TestWith(['quality'])]
    #[TestWith(['supervisor'])]
    public function test_generated_label_requires_an_independent_signer_and_a_physical_rescan(string $role): void
    {
        [$unit, $lot, $focus, $data] = $this->startWithDeficit();
        $this->inline(self::GENERATE, $data)->assertForbidden();
        $this->assertSame(0, app(LotSerialRegistry::class)->listForLot($lot)['registered_count']);
        $signed = $data + $this->secondary($role);
        $result = $this->inline(self::GENERATE, $signed)->assertOk()->assertJsonPath('data.bound', false)
            ->assertJsonPath('data.binding_id', null)->assertJsonPath('data.authorized_by_id', $this->fixture['users'][$role]->id)->json('data');
        $this->inline(self::GENERATE, $signed)->assertOk()->assertJsonPath('data', $result);
        $this->inline(self::GENERATE, [...$signed, 'operation' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame(0, $unit->components()->count());
        $this->assertSame(0, app(LotSerialRegistry::class)->listForLot($lot)['serial_deficit']);
        $this->assertMaterialPdf($this->get($result['label_url'], $this->headers));
        $this->getJson('/station-terminal/inline/sn-escape/label/'.$unit->id, $this->headers)->assertNotFound();
        $this->scan($result['serial_no'], $focus)->assertOk()->assertJsonPath('status', 'material_saved');
        $this->assertSame($result['serial_unit_id'], $unit->components()->sole()->component_serial_unit_id);
    }

    public function test_station_label_can_be_reprinted_after_the_material_is_downgraded_to_batch(): void
    {
        [, , , $data] = $this->startWithDeficit();
        $url = $this->inline(self::GENERATE, $data + $this->secondary('quality'))->assertOk()->json('data.label_url');
        $this->assertMaterialPdf($this->get($url, $this->headers));

        $this->fixture['material']->update(['tracking_type' => 'batch']);
        $this->assertMaterialPdf($this->get($url, $this->headers));
        $this->enterStation(station: $this->fixture['stations'][1]);
        $this->getJson($url, $this->headers)->assertNotFound();
    }

    public function test_generated_label_is_restricted_to_its_original_bench_and_parent_line(): void
    {
        [$unit, , , $data] = $this->startWithDeficit();
        $url = $this->inline(self::GENERATE, $data + $this->secondary('quality'))->assertOk()->json('data.label_url');
        $this->enterStation(station: $this->fixture['stations'][1]);
        $this->getJson($url, $this->headers)->assertNotFound();

        // Even a worker authorized for both lines cannot fetch a label for a different parent line.
        $line = Line::factory()->create(['tenant_id' => $unit->tenant_id, 'is_active' => true]);
        $this->operator->lines()->attach($line->id);
        DB::table('work_orders')->where('id', $unit->work_order_id)->update(['line_id' => $line->id]);
        $this->enterStation();
        $this->getJson($url, $this->headers)->assertNotFound();
    }
}
