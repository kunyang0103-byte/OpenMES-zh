<?php

namespace Tests\Feature\Api;

use App\Enums\ApiScope;
use App\Models\ApiKey;
use App\Models\Line;
use App\Models\LotSequence;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Services\Erp\ErpInboundReceiptSyncService;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialHandoffService;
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
