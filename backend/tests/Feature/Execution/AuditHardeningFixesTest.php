<?php

namespace Tests\Feature\Execution;

use App\Services\Execution\Execution;
use App\Services\Execution\StationActionSequence;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Traceability\SerialTraceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class AuditHardeningFixesTest extends TestCase
{
    use StationExecutionFixture;

    public function test_fixed_non_timed_packing_can_start_again_without_opening_a_timed_pass(): void
    {
        $design = $this->assemblyDesign(nextSteps: [['station' => 1, 'actions' => [['pack', 'pack_to_stock', []]]]]);
        $design['fqc'] = ['外观合格'];
        [$unit, $lot] = $this->signedAssembly($design);
        $production = app(UnitProductionService::class);
        $assembly = $this->station->id;
        app(UnitLabelService::class)->confirm($unit, $assembly, $unit->serial_no, $this->operator);
        $this->assertThrows(fn () => $production->start($unit, 1, $assembly, $this->operator),
            ValidationException::class, '本工序没有登记开工动作。');
        app(SerialTraceService::class)->bindComponent($unit, $lot->lot_number, $this->operator, [
            'workstation_id' => $assembly, 'step_number' => 1, 'quantity' => 1,
        ]);
        $production->finish($unit, 1, $assembly, [], $this->operator);

        $card = Execution::card($unit);
        $step = Execution::unitStep(Execution::plan($card->release_id), 2);
        $this->assertNull($step['capability_id']);
        $this->assertArrayNotHasKey('stations', $step);
        $this->assertFalse($step['timed']);
        $this->assertTrue($step['traveler']['pack_to_stock']);
        $this->assertThrows(fn () => $production->start($unit, 2, $assembly, $this->operator),
            ValidationException::class, '扫描工位不属于本台锁定的工序。');
        $packing = $this->fixture['stations'][1]->id;
        $production->start($unit, 2, $packing, $this->operator);
        $production->start($unit, 2, $packing, $this->operator);
        $this->assertFalse(StationActionSequence::pass($card, $step)->whereNotNull('started_at')->exists());
        $this->assertThrows(fn () => $production->finish($unit, 2, $packing, [], $this->operator),
            ValidationException::class, '请先完成成品质检和包装');
    }

    public function test_only_the_original_signer_can_replay_a_receipt_without_another_credit(): void
    {
        ProcessInspectionFixture::publish($this->fixture, $this->assemblyDesign());
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'WO-SIGN');
        $transfer = DB::table('execution_transfers')->where('work_order_id', $order->id)->sole();
        $receipt = ['order_id' => $order->id, 'transfer_id' => $transfer->id, 'lot' => $lot->lot_number, 'quantity' => 1];
        $this->executionAction('operator', 'sign-material', $receipt);
        $path = '/operator/execution/sign-material';
        $this->postJson($path, [...$receipt, 'quantity' => 0])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '原签收实收数量已锁定，请通过差异处理登记补签。');
        $this->useFixtureRole('quality')->postJson($path, $receipt)->assertForbidden();
        $this->fixture['users']['quality']->givePermissionTo(Execution::MATERIAL_SIGN);
        $this->postJson($path, $receipt)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该笔发料已由其他人员完成签收，请刷新核对最新状态。');
        $this->assertDatabaseHas('execution_transfers', [
            'id' => $transfer->id, 'signed_by' => $this->operator->id, 'received_qty' => 1,
        ]);
        $credit = DB::table('lineside_movements')->where('work_order_id', $order->id)->where('movement_type', 'receive_transfer')->sole();
        $this->assertSame(1.0, (float) $credit->quantity_delta);
        $this->assertSame($this->operator->id, $credit->performed_by);
    }

    public function test_published_route_with_quality_controls_does_not_imply_a_required_review(): void
    {
        $design = $this->assemblyDesign();
        $design['fqc'] = ['外观合格'];
        ProcessInspectionFixture::publish($this->fixture, $design);
        $url = '/api/mes/v1/engineering/routes/'.$this->fixture['revisions']['A']->id.'?version=1';
        $this->useFixtureRole('engineer')->getJson($url)->assertOk()
            ->assertJsonPath('data.selected_version', 1)
            ->assertJsonPath('data.inspection.frozen.fqc', $design['fqc'])
            ->assertJsonPath('data.inspection.requires_quality', false)
            ->assertJsonPath('data.inspection.reviewed', false);
    }
}
