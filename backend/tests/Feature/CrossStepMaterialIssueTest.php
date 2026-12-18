<?php

namespace Tests\Feature;

use App\Models\LinesideBalance;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\SerialUnitComponent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialPrepListService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\TerminalMaterialSignService;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\WorkOrderPreparation;
use App\Services\Traceability\SerialTraceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class CrossStepMaterialIssueTest extends TestCase
{
    use StationExecutionFixture;

    private function crossStepDesign(bool $graph = true): array
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['prep', 'order_preparation', ['text' => '核对工单与工装']]]],
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['finish_label', 'finish_step', []]]],
            ['station' => 0, 'actions' => [['wrap_start', 'timed_operation', []], ['wrap_finish', 'finish_step', []]]],
            ['station' => 1, 'actions' => [['mount_start', 'timed_operation', []], ['mount_bind', 'material_bind', []], ['mount_finish', 'finish_step', []]]],
        ], graph: $graph);
        $design['steps'][0]['name'] = '开工准备';
        $design['steps'][1]['name'] = '首次贴码';
        $design['steps'][2]['name'] = '板换包棉';
        $design['steps'][2]['stage'] = 'offline';
        $design['steps'][3]['name'] = '板换装配';
        $design['steps'][3]['stage'] = 'online';
        $design['fqc'] = ['外观检查合格'];
        $design['bom'] = [[
            'id' => $this->fixture['material']->id,
            'supply_mode' => 'factory_bind',
            'step_id' => 'operation_4',
            'issue_step_id' => 'operation_3',
            'qty' => 1,
            'revision' => 'A',
        ]];

        return $design;
    }

    public function test_issue_in_pre_step_and_bind_in_later_step_end_to_end_without_double_issue(): void
    {
        $design = $this->crossStepDesign(graph: true);

        // 1. 同一工序归一化稀疏编码，保证旧路线质量指纹逐字节一致
        $sameStepDesign = $design;
        $sameStepDesign['bom'][0]['issue_step_id'] = 'operation_4';
        $omittedDesign = $design;
        unset($omittedDesign['bom'][0]['issue_step_id']);
        $compiler = app(RouteCompiler::class);
        $compiledSame = $compiler->compile($this->fixture['revisions']['A'], $sameStepDesign, $this->fixture['users']['engineer']);
        $compiledOmitted = $compiler->compile($this->fixture['revisions']['A'], $omittedDesign, $this->fixture['users']['engineer']);
        $this->assertArrayNotHasKey('issue_step', $compiledSame['bom'][0]);
        $this->assertSame(
            RouteCompiler::qualityFingerprint($compiledOmitted),
            RouteCompiler::qualityFingerprint($compiledSame),
        );

        // 2. 发布跨工序领料路线，确认编译冻结快照
        $order = $this->createOrder($design, quantity: 2);
        $plan = Execution::plan($order->execution_release_id);
        $this->assertSame(4, $plan['bom'][0]['step']);
        $this->assertSame(3, $plan['bom'][0]['issue_step']);

        // 3. 下达仅生成 1 条发料单行，不翻倍；step_no 锚定安装工序 4，issue_step_no 锚定领料工序 3
        $voucher = $this->releaseVoucher($order);
        $lines = $voucher->lines()->get();
        $this->assertCount(1, $lines);
        $line = $lines->first();
        $this->assertSame(4, (int) $line->step_no);
        $this->assertSame(3, (int) $line->issue_step_no);
        $this->assertSame('2.0000', $line->qty_requested);

        // 4. 发料单详情与按工位备料清单按领料工序 3 投递并标明供工序 4 安装
        $detail = $this->useFixtureRole('receiving')
            ->getJson("/api/mes/v1/warehouse/vouchers/{$voucher->id}")
            ->assertOk()
            ->json('data.lines.0');
        $this->assertSame(4, $detail['step_no']);
        $this->assertSame(3, $detail['issue_step_no']);
        $this->assertSame(3, $detail['delivery_step_no']);
        $this->assertSame('板换包棉', $detail['step_name']);
        $this->assertSame('板换装配', $detail['install_step_name']);

        $prep = app(MaterialPrepListService::class)->build($voucher, $this->fixture['users']['receiving'], 'by_workstation');
        $this->assertCount(1, $prep['groups']);
        $this->assertSame(3, $prep['groups'][0]['step_no']);
        $this->assertSame('板换包棉', $prep['groups'][0]['step_name']);
        $this->assertSame(4, $prep['groups'][0]['items'][0]['step_no']);
        $this->assertSame(3, $prep['groups'][0]['items'][0]['issue_step_no']);
        $this->assertSame('板换装配', $prep['groups'][0]['items'][0]['install_step_name']);

        // 5. 仓库按单发料 2 件并产线签收（校验终端签收队列展示有效领料工序 3）
        $lot = $this->stockLot('HX-LOT-01', stockQuantity: 2);
        $vouchers = app(MaterialVoucherService::class);
        $vouchers->issueLine($voucher, $line, [
            'lot' => $lot->lot_number,
            'quantity' => 2,
            'serials' => ['HX-SN-001', 'HX-SN-002'],
        ], $this->fixture['users']['receiving']);

        $queue = app(TerminalMaterialSignService::class)->queue($this->fixture['stations'][0], $this->operator);
        $queuedItem = $queue['vouchers'][0]['items'][0];
        $this->assertSame(4, $queuedItem['step_no']);
        $this->assertSame(3, $queuedItem['issue_step_no']);
        $this->assertSame(3, $queuedItem['delivery_step_no']);

        $transfer = DB::table('execution_transfers')->where('voucher_line_id', $line->id)->where('material_lot_id', $lot->id)->sole();
        $vouchers->receiveLine($voucher, $line, [
            'lot' => $lot->lot_number,
            'quantity' => 2,
            'transfer_id' => $transfer->id,
        ], $this->operator);

        // 6. 整机走工单准备 -> 贴码 -> 工序 3（板换包棉：无需绑码、不扣线边仓） -> 工序 4（板换装配：扫码绑定 SN，只扣一次线边仓）
        app(WorkOrderPreparation::class)->complete($order, $order->execution_release_id, 'prep', $this->fixture['stations'][0]->id, $this->operator);
        $unit = $this->launchUnit($order, 'CDU-UNIT-001');
        app(UnitLabelService::class)->confirm($unit, $this->fixture['stations'][0]->id, 'CDU-UNIT-001', $this->operator);
        app(UnitProductionService::class)->finish($unit, 2, $this->fixture['stations'][0]->id, [], $this->operator);

        // 工序 3（板换包棉）：不绑码直接开工完工
        app(UnitProductionService::class)->start($unit, 3, $this->fixture['stations'][0]->id, $this->operator);
        app(UnitProductionService::class)->finish($unit, 3, $this->fixture['stations'][0]->id, [], $this->operator);
        $this->assertSame(0, SerialUnitComponent::where('serial_unit_id', $unit->id)->count());
        $balanceBeforeMount = (float) LinesideBalance::where('material_id', $this->fixture['material']->id)->value('on_hand_qty');
        $this->assertSame(2.0, $balanceBeforeMount);

        // 工序 4（板换装配）：progress 透出 issue_step_no=3，扫板换 SN 绑定并完工
        $progress = app(StepMaterials::class)->progress($plan, 4, $unit->id, app(StepMaterials::class)->forOrder($order));
        $this->assertCount(1, $progress);
        $this->assertSame(3, $progress[0]['issue_step_no']);
        $this->assertSame('板换包棉', $progress[0]['issue_step_name']);

        app(UnitProductionService::class)->start($unit, 4, $this->fixture['stations'][1]->id, $this->operator);
        app(SerialTraceService::class)->bindComponent($unit, 'HX-SN-001', $this->operator, [
            'quantity' => 1, 'workstation_id' => $this->fixture['stations'][1]->id,
        ]);
        app(UnitProductionService::class)->finish($unit, 4, $this->fixture['stations'][1]->id, [], $this->operator);

        // 确认只扣减一次线边仓且仅有一条装件记录
        $this->assertSame(1, SerialUnitComponent::where('serial_unit_id', $unit->id)->whereNull('unbound_at')->count());
        $balanceAfterMount = (float) LinesideBalance::where('material_id', $this->fixture['material']->id)->value('on_hand_qty');
        $this->assertSame(1.0, $balanceAfterMount);
    }

    public function test_validation_matrix_for_issue_step_id_rules(): void
    {
        $compiler = app(RouteCompiler::class);
        $engineer = $this->fixture['users']['engineer'];
        $revision = $this->fixture['revisions']['A'];
        $baseGraph = $this->crossStepDesign(graph: true);
        $baseLinear = $baseGraph;
        unset($baseLinear['graph']);

        // 1. 不存在的领料工序 -> 422
        $missing = $baseLinear;
        $missing['bom'][0]['issue_step_id'] = 'nonexistent_step';
        $this->assertCompileFailsWith($compiler, $revision, $missing, $engineer, 'bom.0.issue_step_id');

        // 2. 线性路线：领料工序晚于安装工序 -> 422
        $laterLinear = $baseLinear;
        $laterLinear['steps'][2]['actions'] = [
            $baseLinear['steps'][2]['actions'][0],
            $baseLinear['steps'][3]['actions'][1],
            $baseLinear['steps'][2]['actions'][1],
        ];
        $laterLinear['steps'][3]['actions'] = [
            $baseLinear['steps'][3]['actions'][0],
            $baseLinear['steps'][3]['actions'][2],
        ];
        $laterLinear['bom'][0]['step_id'] = 'operation_3';
        $laterLinear['bom'][0]['issue_step_id'] = 'operation_4';
        $this->assertCompileFailsWith($compiler, $revision, $laterLinear, $engineer, 'bom.0.issue_step_id');

        // 3. 供应商随件设置提前领料工序 -> 422
        $supplier = $baseGraph;
        $supplier['steps'][3]['actions'] = [
            $baseGraph['steps'][3]['actions'][0],
            $baseGraph['steps'][3]['actions'][2],
        ];
        $supplier['bom'][0]['supply_mode'] = 'supplier_provided';
        $supplier['bom'][0]['supplier_qty'] = 1;
        $supplier['bom'][0]['qty'] = 0;
        $this->assertCompileFailsWith($compiler, $revision, $supplier, $engineer, 'bom.0.issue_step_id');

        // 4. DAG 并行无关分支作为领料工序 -> 422；join_mode=all 合流分支作为领料工序 -> 通过；join_mode=any 汇合非支配分支 -> 422
        $parallel = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['p_label', 'unit_label_confirm', []], ['p_f1', 'finish_step', []]]],
            ['station' => 0, 'actions' => [['p_a_start', 'timed_operation', []], ['p_f2', 'finish_step', []]]],
            ['station' => 0, 'actions' => [['p_b_start', 'timed_operation', []], ['p_b_bind', 'material_bind', []], ['p_f3', 'finish_step', []]]],
            ['station' => 1, 'actions' => [['p_m_start', 'timed_operation', []], ['p_m_bind', 'material_bind', []], ['p_f4', 'finish_step', []]]],
        ], graph: true);
        $parallel['fqc'] = ['终检'];
        $parallel['graph']['edges'] = [
            ['from' => 'operation_1', 'to' => 'operation_2'],
            ['from' => 'operation_1', 'to' => 'operation_3'],
            ['from' => 'operation_2', 'to' => 'operation_4'],
            ['from' => 'operation_3', 'to' => 'operation_4'],
        ];
        // operation_2 与 operation_3 并行无关 -> 拒绝
        $parallel['bom'] = [[
            'id' => $this->fixture['material']->id, 'supply_mode' => 'factory_bind',
            'step_id' => 'operation_3', 'issue_step_id' => 'operation_2', 'qty' => 1, 'revision' => 'A',
        ]];
        $this->assertCompileFailsWith($compiler, $revision, $parallel, $engineer, 'bom.0.issue_step_id');

        // operation_4 默认 join_mode=all 合流，从 operation_2 领料并在 operation_4 绑码 -> 通过
        $parallel['steps'][2]['actions'] = [$parallel['steps'][2]['actions'][0], $parallel['steps'][2]['actions'][2]];
        $parallel['bom'][0]['step_id'] = 'operation_4';
        $parallel['bom'][0]['issue_step_id'] = 'operation_2';
        $compiledAll = $compiler->compile($revision, $parallel, $engineer);
        $this->assertSame(2, $compiledAll['bom'][0]['issue_step']);

        // operation_4 改为 join_mode=any，operation_2 可被绕过 -> 拒绝
        $parallel['steps'][3]['join_mode'] = 'any';
        $this->assertCompileFailsWith($compiler, $revision, $parallel, $engineer, 'bom.0.issue_step_id');

        // 5. 选配未覆盖安装工序 -> 422
        $conditional = $baseGraph;
        $conditional['graph']['options'] = [['id' => 'opt_hx', 'label' => '配置', 'values' => [['id' => 'std', 'label' => '标准'], ['id' => 'pro', 'label' => '高配']], 'selected' => 'std']];
        $conditional['graph']['conditions'] = [['step_id' => 'operation_3', 'option' => 'opt_hx', 'equals' => 'pro']];
        $this->assertCompileFailsWith($compiler, $revision, $conditional, $engineer, 'bom.0.issue_step_id');

        // 6. order_preparation 作为提前领料工序 -> 通过
        $prepIssue = $baseGraph;
        $prepIssue['bom'][0]['issue_step_id'] = 'operation_1';
        $compiledPrep = $compiler->compile($revision, $prepIssue, $engineer);
        $this->assertSame(1, $compiledPrep['bom'][0]['issue_step']);
    }

    public function test_substitute_approval_and_tenant_isolation_with_cross_step_issue(): void
    {
        $design = $this->crossStepDesign(graph: true);
        $order = $this->createOrder($design, quantity: 1);
        $voucher = $this->releaseVoucher($order);
        $line = $voucher->lines()->sole();

        // 登记替代料仍锚定安装工序 4，发料单按 line->step_no=4 精准匹配
        $alt = Material::factory()->create([
            'tenant_id' => $this->fixture['material']->tenant_id,
            'code' => 'ALT-HX-01', 'name' => '替代板换', 'tracking_type' => 'serial',
            'unit_of_measure' => $this->fixture['material']->unit_of_measure, 'is_active' => true,
        ]);
        app(SubstituteApprovals::class)->register($order, [
            'step_no' => 4,
            'primary_material_id' => $this->fixture['material']->id,
            'primary_revision' => 'A',
            'actual_material_code' => $alt->code,
            'actual_revision' => 'B',
            'primary_quantity' => 1,
            'actual_quantity' => 1,
            'scope' => 'order',
            'valid_from' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
            'reason' => '交期紧张使用替代板换',
            'engineering_reference' => 'ECN-HX-01',
            'requires_quality' => false,
        ], $this->fixture['users']['engineer']);
        $approval = DB::table('execution_substitute_approvals')->latest('id')->first();

        $altLot = MaterialLot::factory()->create([
            'tenant_id' => $alt->tenant_id, 'material_id' => $alt->id, 'warehouse_id' => $this->fixture['line']->warehouse_id,
            'lot_number' => 'ALT-LOT-01', 'quantity_received' => 1, 'quantity_available' => 1,
            'unit_of_measure' => $alt->unit_of_measure, 'status' => MaterialLot::STATUS_RELEASED, 'extra_data' => ['revision' => 'B'],
        ]);
        \App\Models\WarehouseStock::factory()->create([
            'warehouse_id' => $altLot->warehouse_id, 'material_id' => $alt->id,
            'material_lot_id' => $altLot->id, 'quantity' => 1, 'unit_of_measure' => $alt->unit_of_measure,
        ]);
        $alt->update(['stock_quantity' => 1]);

        $vouchers = app(MaterialVoucherService::class);
        $vouchers->issueLine($voucher, $line, [
            'lot' => $altLot->lot_number, 'quantity' => 1,
            'substitute_approval_id' => $approval->id, 'serials' => ['ALT-HX-SN-01'],
        ], $this->fixture['users']['receiving']);
        $transfer = DB::table('execution_transfers')->where('voucher_line_id', $line->id)->where('material_lot_id', $altLot->id)->sole();
        $vouchers->receiveLine($voucher, $line, [
            'lot' => $altLot->lot_number, 'quantity' => 1, 'transfer_id' => $transfer->id,
        ], $this->operator);

        app(WorkOrderPreparation::class)->complete($order, $order->execution_release_id, 'prep', $this->fixture['stations'][0]->id, $this->operator);
        $unit = $this->launchUnit($order, 'CDU-ALT-001');
        app(UnitLabelService::class)->confirm($unit, $this->fixture['stations'][0]->id, 'CDU-ALT-001', $this->operator);
        app(UnitProductionService::class)->finish($unit, 2, $this->fixture['stations'][0]->id, [], $this->operator);
        app(UnitProductionService::class)->start($unit, 3, $this->fixture['stations'][0]->id, $this->operator);
        app(UnitProductionService::class)->finish($unit, 3, $this->fixture['stations'][0]->id, [], $this->operator);
        app(UnitProductionService::class)->start($unit, 4, $this->fixture['stations'][1]->id, $this->operator);
        app(SerialTraceService::class)->bindComponent($unit, 'ALT-HX-SN-01', $this->operator, [
            'quantity' => 1, 'workstation_id' => $this->fixture['stations'][1]->id, 'substitute_approval_id' => $approval->id,
        ]);
        app(UnitProductionService::class)->finish($unit, 4, $this->fixture['stations'][1]->id, [], $this->operator);

        $this->assertSame(1, SerialUnitComponent::where('serial_unit_id', $unit->id)->where('substitute_approval_id', $approval->id)->count());

        // 跨租户与无权限隔离校验
        $otherTenant = Tenant::factory()->create();
        $foreignUser = User::factory()->admin()->create(['tenant_id' => $otherTenant->id]);
        $this->actingAs($foreignUser)
            ->getJson("/api/mes/v1/warehouse/vouchers/{$voucher->id}")
            ->assertNotFound();

        $this->useFixtureRole('operator')
            ->postJson('/api/mes/v1/engineering/routes/'.$this->fixture['revisions']['A']->id.'/draft')
            ->assertForbidden();
    }

    private function assertCompileFailsWith(RouteCompiler $compiler, $revision, array $design, User $actor, string $field): void
    {
        try {
            $compiler->compile($revision, $design, $actor);
            $this->fail("Expected ValidationException for field {$field}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }
}
