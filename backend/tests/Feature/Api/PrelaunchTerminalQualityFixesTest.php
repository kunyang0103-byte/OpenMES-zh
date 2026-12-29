<?php

namespace Tests\Feature\Api;

use App\Models\InspectionPlan;
use App\Models\LinesideMovement;
use App\Models\ReceivingLocation;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class PrelaunchTerminalQualityFixesTest extends TestCase
{
    use StationExecutionFixture;

    private const PLANS = '/api/mes/v1/quality/iqc/plans';

    private const PARTS = '/api/mes/v1/quality/bad-parts';

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_terminal_unmounted_part_can_be_quarantined_once_without_removing_an_installed_part(bool $sameLotInstalled): void
    {
        $quantity = $sameLotInstalled ? 2 : 1;
        $order = $this->createOrder($this->assemblyDesign(), $quantity);
        $voucher = $this->releaseVoucher($order);
        $lot = $this->stockLot('SIGNED-PUMP', stockQuantity: $quantity);
        $materials = app(MaterialVoucherService::class);
        $input = ['lot' => $lot->lot_number, 'quantity' => $quantity];
        $line = $materials->issueLine($voucher, $voucher->lines()->sole(), $input, $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $line, $input, $this->operator);
        $unit = $this->launchUnit($order);
        $focus = $this->startUnit($unit);
        if ($sameLotInstalled) {
            $this->scan($lot->lot_number, $focus)->assertOk()->assertJsonPath('status', 'material_saved');
        }
        $this->getJson("/station-terminal/inline/bad-parts/options?work_order_id=$order->id&unit_id=$unit->id&step=1", $this->headers)
            ->assertOk()->assertJsonPath('data.signed_lots.0.material_lot_id', $lot->id)
            ->assertJsonPath('data.signed_lots.0.available_quantity', 1);
        $payload = [
            'unit_id' => $unit->id, 'step' => 1, 'cycle' => $focus['cycle'], 'release' => $focus['release'],
            'material_id' => $lot->material_id, 'material_revision' => 'A', 'material_lot_id' => $lot->id,
            'defective_identifier' => $sameLotInstalled ? $lot->lot_number : null,
            'quantity' => '1', 'defect_reason' => '安装前发现破损', 'operation' => (string) Str::uuid(),
        ];
        $case = $this->inline('bad-part', $payload)->assertCreated()
            ->assertJsonPath('data.serial_unit_id', $unit->id)->assertJsonPath('data.removed_component_id', null)
            ->assertJsonPath('data.material_lot_id', $lot->id)->json('data.id');
        $this->inline('bad-part', $payload)->assertCreated()->assertJsonPath('data.id', $case);
        $this->inline('bad-part', [...$payload, 'operation' => (string) Str::uuid()])->assertUnprocessable()
            ->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_bad_part_cases', 1);
        $this->assertSame((int) $sameLotInstalled, $unit->components()->installed()->count());

        $bin = ReceivingLocation::create(['warehouse_id' => $lot->warehouse_id, 'code' => 'QUAR-PUMP', 'name' => '隔离区',
            'is_active' => true, 'is_quarantine' => true]);
        $url = self::PARTS."/$case/quarantine-scan";
        $this->useFixtureRole('quality')->postJson($url, ['bin_code' => $bin->code])->assertOk()
            ->assertJsonPath('data.status', 'quarantined')->assertJsonPath('data.material_lot_id', $lot->id);
        $this->postJson($url, ['bin_code' => $bin->code])->assertOk()->assertJsonPath('data.status', 'quarantined');
        $debit = LinesideMovement::where('work_order_id', $order->id)->where('movement_type', 'bad_part_quarantine')->sole();
        $this->assertSame($lot->id, $debit->material_lot_id);
        $this->assertEquals(-1, $debit->quantity_delta);
        $this->asForeignUser(Execution::QUALITY)->getJson(self::PARTS."/$case")->assertNotFound();
    }

    public function test_terminal_rejects_unsigned_and_overdrawn_lots_before_registration(): void
    {
        $order = $this->createOrder($this->assemblyDesign());
        $signed = $this->supply($this->releaseVoucher($order), 'VALID-PUMP');
        $unsigned = $this->stockLot('UNSIGNED-PUMP');
        $unit = $this->launchUnit($order);
        $this->startUnit($unit);
        $payload = ['unit_id' => $unit->id, 'step' => 1, 'material_id' => $signed->material_id,
            'material_revision' => 'A', 'material_lot_id' => $signed->id, 'quantity' => 1, 'defect_reason' => '外观破损'];
        $this->inline('bad-part', [...$payload, 'material_lot_id' => 0])->assertUnprocessable()
            ->assertJsonPath('errors.material_lot_id.0', '请选择该工单已签收的物料批次。');
        $this->inline('bad-part', [...$payload, 'material_lot_id' => $unsigned->id])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->inline('bad-part', [...$payload, 'quantity' => 2])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->inline('bad-part', [...$payload, 'station_id' => $this->fixture['stations'][1]->id])->assertForbidden();
        $this->assertDatabaseCount('execution_bad_part_cases', 0);
    }

    public function test_iqc_draft_accepts_independent_measurement_limits_on_create_and_update(): void
    {
        $criteria = [];
        foreach ([[null, '0'], ['-2', null], ['0', '0'], [null, null]] as $index => [$min, $max]) {
            $criteria[] = ['name' => '尺寸'.($index + 1), 'type' => 'measurement', 'required' => true, 'spec_min' => $min, 'spec_max' => $max];
        }
        $payload = ['name' => '来料尺寸检验', 'criteria' => $criteria, 'operation' => (string) Str::uuid()];
        $id = $this->useFixtureRole('quality')->postJson(self::PLANS, $payload)->assertCreated()
            ->assertJsonPath('data.criteria', $criteria)->json('data.id');
        $this->postJson(self::PLANS, $payload)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson(self::PLANS, [...$payload, 'name' => '重复请求改名'])->assertConflict();
        $criteria[0]['spec_max'] = '-0.5';
        $criteria[2]['spec_max'] = '2.5';
        $this->putJson(self::PLANS."/$id", ['name' => $payload['name'], 'criteria' => $criteria])->assertOk()
            ->assertJsonPath('data.id', $id)->assertJsonPath('data.criteria', $criteria);
        $this->assertEquals($criteria, InspectionPlan::findOrFail($id)->criteria);
    }

    public function test_iqc_invalid_limits_are_localized_and_rejected_without_changing_the_draft(): void
    {
        $criterion = ['name' => '偏差', 'type' => 'measurement', 'spec_min' => null, 'spec_max' => '0'];
        $draft = ['name' => '公差检验', 'criteria' => [$criterion]];
        $this->postJson(self::PLANS, $draft)->assertUnauthorized();
        $this->useFixtureRole('operator')->postJson(self::PLANS, $draft)->assertForbidden();
        $this->useFixtureRole('quality');
        $invalid = [...$draft, 'criteria' => [$criterion, [...$criterion, 'spec_min' => '0.01']]];
        $response = $this->postJson(self::PLANS, $invalid)->assertUnprocessable()->assertJsonValidationErrors('criteria.1.spec_max');
        $this->assertSame(['检验项上限不能小于下限。'], $response->json('errors')['criteria.1.spec_max']);
        $this->assertStringNotContainsString('criteria.', $response->json('message'));
        $id = $this->postJson(self::PLANS, $draft)->assertCreated()->json('data.id');
        $url = self::PLANS."/$id";
        $this->putJson($url, $invalid)->assertUnprocessable()->assertJsonValidationErrors('criteria.1.spec_max');
        $invalid['criteria'][1]['spec_max'] = '非数字';
        $response = $this->putJson($url, $invalid)->assertUnprocessable();
        $this->assertSame(['检验项上限须为数字。'], $response->json('errors')['criteria.1.spec_max']);
        $this->assertEquals($draft['criteria'], InspectionPlan::findOrFail($id)->criteria);
        $this->asForeignUser(Execution::QUALITY)->putJson($url, $draft)->assertNotFound();
    }

    public function test_preassembly_batch_search_accepts_128_characters_and_rejects_129(): void
    {
        $path = '/api/mes/v1/preassembly/batches?tab=parts&q=';
        $this->getJson($path.'ABC')->assertUnauthorized();
        $this->useFixtureRole('operator');
        foreach ([120, 121, 128] as $length) {
            $this->getJson($path.str_repeat('A', $length))->assertOk()->assertJsonPath('meta.total', 0);
        }
        $this->getJson($path.str_repeat('A', 129))->assertUnprocessable()->assertJsonPath('errors.q.0', '查询内容最多 128 个字符。');
        $this->getJson('/api/mes/v1/preassembly?q='.str_repeat('A', 121))->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_invalid_measurement_and_conflicting_inspection_values_have_chinese_messages(): void
    {
        $task = Str::uuid();
        $response = $this->useFixtureRole('quality')->post("/api/mes/v1/orders/testing/tasks/$task/manual", [
            'original' => UploadedFile::fake()->create('report.txt', 1), 'run_key' => 'MEASURE', 'verdict' => 'pass',
            'ended_at' => now()->toIso8601String(), 'reason' => '核对读数',
            'measurements' => [['value' => 1], str_repeat('1', 201)],
        ])->assertUnprocessable();
        $this->assertSame(['请输入有效的测试项标识与实测值。'], $response->json('errors')['measurements.0']);
        $this->assertSame(['请输入有效的测试实测值。'], $response->json('errors')['measurements.1']);
        $this->patchJson('/api/mes/v1/quality/iqc/1/results/1', ['value_boolean' => false, 'value_numeric' => 0])
            ->assertUnprocessable()->assertJsonPath('errors.value_numeric.0', '每次请仅提交一项检验结果。');
    }
}
