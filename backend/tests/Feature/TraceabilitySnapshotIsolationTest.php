<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialTrackingChange;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\WorkOrder;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\EngineeringChangeService;
use App\Services\Execution\Execution;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\ReleaseService;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\TerminalMaterialSignService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Quality\ComponentRecoveryService;
use App\Services\Traceability\SerialTraceService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\InspectionPermissions;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class TraceabilitySnapshotIsolationTest extends TestCase
{
    use StationExecutionFixture;

    private const VOUCHERS = '/api/mes/v1/warehouse/vouchers';

    private const TRACE = '/api/mes/v1/trace/search';

    private function issuePath(Voucher $voucher): string
    {
        return self::VOUCHERS."/{$voucher->id}/lines/{$voucher->lines->sole()->id}/issue";
    }

    private function progress(SerialUnit $unit): array
    {
        $materials = app(StepMaterials::class);
        $plan = Execution::plan(Execution::card($unit)->release_id);

        return $materials->progress($plan, 1, $unit->id, $materials->forOrder($unit->workOrder))[0];
    }

    private function focus(SerialUnit $unit, string $mode): array
    {
        $job = $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.next.name', $mode === 'serial' ? '扫描核心件 SN' : '扫描物料批次')
            ->assertJsonPath('job.next.materials.0.tracking_type', $mode)
            ->assertJsonPath('job.next.materials.0.capture_mode', $mode)->json('job');

        return array_intersect_key($job, array_flip(['unit', 'step', 'cycle', 'release']));
    }

    public function test_master_upgrade_only_affects_new_releases_even_when_two_orders_share_a_lot(): void
    {
        $first = $this->createOrder($this->assemblyDesign());
        $material = $this->fixture['material'];
        $url = "/api/mes/v1/engineering/materials/{$material->id}";
        $payload = ['tracking_type' => 'serial', 'tracking_reason' => '新工单改为逐件追溯'];
        $this->useFixtureRole('engineer')->getJson($url.'/tracking-impact?to=serial')->assertOk()
            ->assertJsonPath('data.has_impact', true)->assertJsonPath('data.counts.open_voucher_lines_count', 1);
        $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirm_impact');
        $this->patchJson($url, $payload + ['confirm_impact' => true])->assertOk()->assertJsonPath('data.tracking_type', 'serial');
        $change = MaterialTrackingChange::forMaterial($material)->sole();
        $this->assertSame('batch', $change->from_type);
        $this->assertSame('serial', $change->to_type);
        $this->assertSame($payload['tracking_reason'], $change->reason);
        $this->assertSame($this->fixture['users']['engineer']->id, $change->performed_by);
        $audit = AuditLog::where('action', 'material.tracking_type_changed')
            ->where('entity_type', Material::class)->where('entity_id', $material->id)->sole();
        $this->assertSame($change->performed_by, $audit->user_id);
        $this->assertSame($change->from_type, $audit->before_state['tracking_type']);
        $this->assertSame($change->to_type, $audit->after_state['tracking_type']);
        $this->assertSame($change->reason, $audit->after_state['reason']);
        $this->assertEquals($change->impact['counts'], $audit->after_state['impact']);

        $second = app(WorkOrderPlanService::class)->create([
            'order_no' => 'WO-NEW', 'line_id' => $first->line_id, 'quantity' => 1,
        ], $this->fixture['revisions']['A'], $this->fixture['users']['pmc'])['order'];
        $this->assertSame('batch', $first->fresh()->process_snapshot['bom'][0]['tracking_type']);
        $this->assertSame('serial', $second->process_snapshot['bom'][0]['tracking_type']);
        $batch = $this->releaseVoucher($first);
        $serial = $this->releaseVoucher($second);
        $lot = $this->stockLot('SHARED-LOT', stockQuantity: 2);
        $issue = ['lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'ISSUE'];
        $this->useFixtureRole('receiving')->getJson(self::VOUCHERS."/{$batch->id}")->assertOk()
            ->assertJsonPath('data.lines.0.capture_mode', 'batch')->assertJsonPath('data.lines.0.tracking_type', 'batch')
            ->assertJsonPath('data.lines.0.material_tracking_type', 'batch')
            ->assertJsonPath('data.lines.0.available_lots.0.tracking_type', 'serial');
        $this->postJson($this->issuePath($batch), $issue)->assertOk();
        $this->postJson($this->issuePath($batch), $issue)->assertOk()->assertJsonCount(1, 'data.execution_transfers');
        $this->postJson($this->issuePath($serial), $issue)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该核心件批次（SHARED-LOT）缺少零件序列号，发料须补录 1 个零件 SN。');
        $this->postJson($this->issuePath($serial), $issue + ['serials' => ['PART-NEW']])->assertOk();

        foreach ([[$batch, 'batch'], [$serial, 'serial']] as [$voucher, $mode]) {
            $queue = app(TerminalMaterialSignService::class)->queue($this->station, $this->operator, $voucher->id);
            $item = $queue['active_voucher']['items'][0];
            $this->assertSame($mode, $item['tracking_type']);
            $this->assertSame($mode, $item['capture_mode']);
            $this->assertSame($mode, $item['material_tracking_type']);
            app(MaterialVoucherService::class)->receiveLine($voucher, $voucher->lines->sole(), $issue, $this->operator);
        }
        $oldUnit = $this->launchUnit($first, 'OLD-UNIT');
        $newUnit = $this->launchUnit($second, 'NEW-UNIT');
        $this->assertSame('batch', $this->progress($oldUnit)['tracking_type']);
        $this->assertSame('serial', $this->progress($newUnit)['capture_mode']);
        $this->enterStation();
        $oldFocus = $this->focus($oldUnit, 'batch');
        $this->inline('shortages/request', [
            'unit_id' => $oldUnit->id, 'step_no' => 1, 'material_id' => $material->id, 'material_revision' => 'A',
            'kind' => 'deferred_sn', 'qty_short' => 1, 'reason' => '等待补录', 'operation' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonPath('errors.execution.0', '待补录 SN 仅适用于序列号追溯物料，数量须为剩余范围内的正整数。');
        $oldFocus['operation'] = (string) Str::uuid();
        $this->scan($lot->lot_number, $oldFocus)->assertOk()->assertJsonPath('status', 'material_saved');
        $this->scan($lot->lot_number, $oldFocus)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame('batch', $oldUnit->components()->sole()->captured_tracking_type);
        $pool = app(LotSerialRegistry::class)->poolsForLots($lot->tenant_id, collect([$lot]))[$lot->id];
        $this->assertEquals(1, $pool['outstanding_binding']);
        $this->assertSame(0, $pool['free_serials']);
        $this->travel(3)->seconds();
        $this->scan($oldUnit->serial_no)->assertOk()->assertJsonPath('status', 'completed');
        $newFocus = $this->focus($newUnit, 'serial');
        $this->scan($lot->lot_number, $newFocus)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '序列号物料须逐件扫描已登记的零件 SN。');
        $this->scan('PART-NEW', $newFocus)->assertOk()->assertJsonPath('status', 'material_saved');
        $this->assertSame('serial', $newUnit->components()->sole()->captured_tracking_type);
    }

    public function test_change_remaining_keeps_the_launched_card_on_its_own_tracking_snapshot(): void
    {
        $design = $this->assemblyDesign();
        $order = $this->createOrder($design, 2);
        $oldRelease = $order->execution_release_id;
        $production = app(UnitProductionService::class);
        $first = $production->batchLaunch($order, 1, $this->operator, serials: ['BEFORE-CHANGE'])->sole();

        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $revision = $this->fixture['revisions']['B'];
        $design['bom'][0]['revision'] = 'B';
        ProcessInspectionFixture::publish([...$this->fixture, 'revisions' => ['A' => $revision]], $design);
        app(ReleaseService::class)->changeRemaining($order->id, $revision, '剩余设备换版', $this->fixture['users']['engineer']);
        $order->refresh();
        $second = $production->batchLaunch($order, 1, $this->operator, serials: ['AFTER-CHANGE'])->sole();
        $this->assertNotSame($oldRelease, $order->execution_release_id);
        $this->assertSame($oldRelease, Execution::card($first)->release_id);
        $this->assertSame($order->execution_release_id, Execution::card($second)->release_id);
        $this->assertSame('batch', $this->progress($first)['capture_mode']);
        $this->assertSame('serial', $this->progress($second)['capture_mode']);
        $this->assertSame('serial', $order->process_snapshot['bom'][0]['tracking_type']);
    }

    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    public function test_engineering_change_ignores_new_master_metadata_but_detects_effective_capture_changes(bool $graph, bool $legacy): void
    {
        $material = $this->fixture['material'];
        $material->update(['tracking_type' => 'serial']);
        $design = $this->assemblyDesign(nextSteps: [
            ['station' => 1, 'actions' => [['final_finish', 'finish_step', []]]],
        ]);
        if ($graph) {
            $design['graph'] = ['version' => 1, 'edges' => [['from' => 'operation_1', 'to' => 'operation_2']]];
        }
        if (! $legacy) {
            $design['bom'][0]['capture_mode'] = 'batch';
        }
        $order = $this->createOrder($design, 2);
        $plan = Execution::plan($order->execution_release_id);
        if ($legacy) {
            unset($plan['bom'][0]['tracking_type'], $plan['bom'][0]['capture_mode']);
        } else {
            $material->update(['tracking_type' => 'batch']);
        }
        $plan['direct_bom'] = $plan['bom'];
        DB::table('execution_releases')->where('id', $order->execution_release_id)->update(['plan' => Execution::json($plan)]);
        app(UnitProductionService::class)->batchLaunch($order, 1, $this->operator, serials: ['EC-UNIT']);
        $service = app(EngineeringChangeService::class);
        $propose = fn () => $service->propose($order->fresh(), $this->fixture['revisions']['A'], '调整安装工艺', $this->fixture['users']['engineer']);
        $this->assertThrows($propose, ValidationException::class, '没有需要发布到该工单的工程变更。');
        $this->assertDatabaseCount('execution_engineering_changes', 0);

        $design['steps'][1]['name'] = '复核工位';
        ProcessInspectionFixture::publish($this->fixture, $design);
        $request = $propose();
        $impact = $service->workbench($order->fresh());
        $this->assertSame(2, $impact['boundary']);
        $this->assertTrue($impact['units'][0]['can_migrate']);
        if ($graph) {
            $this->assertSame(['operation_2'], $impact['units'][0]['changed_steps']);
        }
        $service->withdraw($request, $this->fixture['users']['engineer']);
        $design['bom'][0]['capture_mode'] = $legacy ? 'batch' : 'none';
        ProcessInspectionFixture::publish($this->fixture, $design);
        $propose();
        $impact = $service->workbench($order->fresh());
        $this->assertSame(1, $impact['boundary']);
        if ($graph) {
            $this->assertSame(['operation_1', 'operation_2'], $impact['units'][0]['changed_steps']);
        }
    }

    public function test_batch_quarantine_does_not_discharge_another_orders_serial_reservation_on_the_same_lot(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $design = $this->assemblyDesign();
        $batchOrder = $this->createOrder([...$design, 'bom' => [[...$design['bom'][0], 'capture_mode' => 'batch']]]);
        ProcessInspectionFixture::publish($this->fixture, $design);
        $serialOrder = app(WorkOrderPlanService::class)->create([
            'order_no' => 'WO-SHARED-SERIAL', 'line_id' => $batchOrder->line_id, 'quantity' => 1,
        ], $this->fixture['revisions']['A'], $this->fixture['users']['pmc'])['order'];
        $lot = $this->stockLot('SHARED-QUARANTINE', stockQuantity: 2);
        $registry = app(LotSerialRegistry::class);
        $registry->supplementLotSerials($lot, ['RESERVED-PART']);
        $materials = app(MaterialVoucherService::class);
        $input = ['lot' => $lot->lot_number, 'quantity' => 1];
        foreach ([$serialOrder, $batchOrder] as $order) {
            $voucher = $this->releaseVoucher($order);
            $line = $materials->issueLine($voucher, $voucher->lines->sole(), $input, $this->fixture['users']['receiving']);
            $materials->receiveLine($voucher, $line, $input, $this->operator);
            $this->assertDatabaseHas('execution_transfers', ['voucher_line_id' => $line->id, 'requires_serial' => $order === $serialOrder]);
        }
        $pool = fn () => $registry->poolsForLots($lot->tenant_id, collect([$lot]))[$lot->id];
        $before = $pool();
        $this->assertEquals(1, $before['outstanding_binding']);
        $this->assertSame(0, $before['free_serials']);
        $workflow = app(BadPartWorkflowService::class);
        $case = $workflow->register([
            'work_order_id' => $batchOrder->id, 'material_id' => $lot->material_id, 'material_lot_id' => $lot->id,
            'quantity' => 1, 'defect_reason' => '开箱外观损伤',
        ], $this->operator);
        $this->assertSame('batch', $case->fresh()->capture_mode);
        $bin = ReceivingLocation::create(['warehouse_id' => $lot->warehouse_id, 'code' => 'HOLD',
            'name' => '隔离区', 'is_active' => true, 'is_quarantine' => true]);
        $workflow->scanToQuarantine($case, $bin->code, $this->operator);
        $this->assertSame($before, $pool());

        // A pre-migration transfer can still have a voucher with a master-only snapshot.
        DB::table('execution_transfers')->where('work_order_id', $batchOrder->id)->update(['requires_serial' => null]);
        $this->releaseVoucher($batchOrder)->lines()->update(['tracking_type' => 'batch', 'capture_mode' => null]);
        $this->assertSame($before, $pool());
        $case->update(['capture_mode' => null]);
        $this->assertEquals(0, $pool()['outstanding_binding']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_substitute_batch_issue_keeps_its_scan_mode_and_serial_pool_after_a_master_upgrade(bool $mixed): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $order = $this->createOrder($this->assemblyDesign(), $mixed ? 2 : 1);
        $voucher = $this->releaseVoucher($order);
        $actual = Material::factory()->create(['tenant_id' => $order->tenant_id, 'unit_of_measure' => 'pcs',
            'tracking_type' => 'batch', 'is_active' => true]);
        $lot = $this->stockLot('ALT-BATCH', $actual, stockQuantity: 2);
        $approvals = app(SubstituteApprovals::class);
        $approvals->register($order, [
            'scope' => 'order', 'step_no' => 1, 'primary_material_id' => $this->fixture['material']->id, 'primary_revision' => 'A',
            'actual_material_code' => $actual->code, 'actual_revision' => 'A', 'primary_quantity' => 1, 'actual_quantity' => 1,
            'valid_from' => today()->toDateString(), 'valid_until' => today()->addDay()->toDateString(),
            'engineering_reference' => 'ALT-BATCH-ENG', 'requires_quality' => true, 'reason' => '批准按批替代',
        ], $this->fixture['users']['engineer']);
        $approval = DB::table('execution_substitute_approvals')->sole();
        $approvals->confirmQuality($order, $approval->id, 'ALT-BATCH-QA', $this->fixture['users']['quality']);
        $input = ['lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'ALT-ISSUE', 'substitute_approval_id' => $approval->id];
        $materials = app(MaterialVoucherService::class);
        $line = $materials->issueLine($voucher, $voucher->lines->sole(), $input, $this->fixture['users']['receiving']);
        $this->assertDatabaseHas('execution_transfers', ['voucher_line_id' => $line->id, 'requires_serial' => false]);
        $actual->update(['tracking_type' => 'serial']);
        $materials->issueLine($voucher, $line, $input, $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $line, $input, $this->operator);
        $pool = fn () => app(LotSerialRegistry::class)->poolsForLots($lot->tenant_id, collect([$lot->fresh()]))[$lot->id];
        $this->assertSame(0, $pool()['serial_deficit']);
        if ($mixed) {
            $second = [...$input, 'reference' => 'ALT-ISSUE-2', 'serials' => ['ALT-SN']];
            $line = $materials->issueLine($voucher, $line, $second, $this->fixture['users']['receiving']);
            $transfer = DB::table('execution_transfers')->where('voucher_line_id', $line->id)->whereNull('signed_at')->sole();
            $this->assertTrue((bool) $transfer->requires_serial);
            $materials->receiveLine($voucher, $line, $input + ['transfer_id' => $transfer->id], $this->operator);
            $actual->update(['tracking_type' => 'batch']);
        }
        $unit = $this->launchUnit($order);
        $focus = $this->startUnit($unit) + ['substitute_approval_id' => $approval->id];
        if ($mixed) {
            $this->scan($lot->lot_number, $focus)->assertUnprocessable()
                ->assertJsonPath('errors.execution.0', '序列号物料须逐件扫描已登记的零件 SN。');
            $this->scan('ALT-SN', $focus)->assertOk()->assertJsonPath('status', 'material_saved');
            $this->assertSame('serial', $unit->components()->sole()->captured_tracking_type);

            return;
        }
        $this->scan($lot->lot_number, $focus)->assertOk()->assertJsonPath('status', 'material_saved');
        $binding = $unit->components()->sole();
        $this->assertSame('batch', $binding->captured_tracking_type);
        $this->assertSame($approval->id, $binding->substitute_approval_id);
        $this->assertSame(0, $pool()['serial_deficit']);
        $this->assertEquals(0, $pool()['outstanding_binding']);
    }

    public function test_explicit_batch_capture_on_a_serial_material_never_reserves_a_serial(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $design = $this->assemblyDesign();
        $design['bom'][0]['capture_mode'] = 'batch';
        $order = $this->createOrder($design);
        $plan = Execution::plan($order->execution_release_id);
        $this->assertSame('serial', $plan['bom'][0]['tracking_type']);
        $this->assertSame('batch', Execution::directBom($plan)[0]['capture_mode']);
        $this->assertSame('batch', $order->process_snapshot['bom'][0]['tracking_type']);
        $this->assertSame('serial', $order->process_snapshot['bom'][0]['material_tracking_type']);
        $voucher = $this->releaseVoucher($order);
        $line = $voucher->lines->sole();
        $this->assertSame('serial', $line->tracking_type);
        $this->assertSame('batch', $line->capture_mode);
        $lot = $this->stockLot('DOWNGRADED', stockQuantity: 2);
        $registry = app(LotSerialRegistry::class);
        $registry->supplementLotSerials($lot, ['STILL-FREE']);
        $input = ['lot' => $lot->lot_number, 'quantity' => 1];
        $this->useFixtureRole('receiving')->postJson($this->issuePath($voucher), $input + ['serials' => ['UNNEEDED']])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->postJson($this->issuePath($voucher), $input)->assertOk()->assertJsonPath('data.lines.0.tracking_type', 'batch')
            ->assertJsonPath('data.lines.0.material_tracking_type', 'serial')
            ->assertJsonPath('data.lines.0.available_lots.0.free_serial_count', 1);
        $pool = $registry->poolsForLots($lot->tenant_id, collect([$lot]))[$lot->id];
        $this->assertEquals(0, $pool['outstanding_binding']);
        $this->assertSame(0, $pool['serial_deficit']);
        app(MaterialVoucherService::class)->receiveLine($voucher, $line, $input, $this->operator);
        $unit = $this->launchUnit($order);
        $this->assertSame('serial', $this->progress($unit)['material_tracking_type']);
        $diagnosis = app(StepMaterials::class)->diagnoseStepShortages($order, $plan, $plan['steps'][0], $unit);
        $this->assertSame('batch', $diagnosis['items'][0]['capture_mode']);
        $this->enterStation();
        $this->scan($lot->lot_number, $this->focus($unit, 'batch'))->assertOk()->assertJsonPath('status', 'material_saved');
        $binding = $unit->components()->sole();
        $this->assertNull($binding->component_serial_unit_id);
        $this->assertSame('batch', $binding->captured_tracking_type);
        $this->assertSame(1, $registry->poolsForLots($lot->tenant_id, collect([$lot]))[$lot->id]['free_serials']);
    }

    public function test_explicit_serial_capture_is_checked_again_on_preflight_and_release(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $design = $this->assemblyDesign();
        $design['bom'][0]['capture_mode'] = 'serial';
        ProcessInspectionFixture::publish($this->fixture, $design);
        $release = app(ReleaseService::class);
        $revision = $this->fixture['revisions']['A'];
        $source = $release->preparationSource($revision);
        $order = (new WorkOrder)->forceFill(['tenant_id' => $this->operator->tenant_id, 'line_id' => $this->station->line_id,
            'product_type_id' => $revision->product_type_id, 'planned_qty' => 1]);
        $this->fixture['material']->update(['tracking_type' => 'batch']);
        $message = '物料 CDU-PUMP 主数据已不是序列号件，请发布新工艺版本或修改物料主数据后再下达。';
        $this->assertThrows(fn () => $release->prepare($order, $revision, $source), ValidationException::class, $message);
        $this->assertThrows(fn () => $release->release($order, $revision, $this->fixture['users']['pmc']), ValidationException::class, $message);
        $this->useFixtureRole('pmc')->postJson('/api/mes/v1/planning/orders', [
            'plan_ref' => 'GUARDED', 'revision_id' => $revision->id, 'line_id' => $this->station->line_id, 'quantity' => 1,
        ])->assertUnprocessable()->assertJsonPath('errors.execution.0', $message);
        $this->assertDatabaseMissing('work_orders', ['order_no' => 'GUARDED']);
        $this->assertDatabaseCount('execution_releases', 0);
        $this->assertDatabaseCount('execution_material_vouchers', 0);
    }

    public function test_serial_voucher_still_checks_and_registers_serials_after_downgrade_and_enforces_scope(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $order = $this->createOrder($this->assemblyDesign());
        $voucher = $this->releaseVoucher($order);
        $path = $this->issuePath($voucher);
        $lot = $this->stockLot('ORIGINAL-SERIAL', stockQuantity: 2);
        $this->fixture['material']->update(['tracking_type' => 'batch']);
        $input = ['lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'ONCE'];
        $issue = $input + ['serials' => ['PART-ORIGINAL']];
        $this->postJson($path, $issue)->assertUnauthorized();
        $this->useFixtureRole('operator')->postJson($path, $issue)->assertForbidden();
        $other = $this->fixture['users']['other'] = $this->userInOtherTenant(InspectionPermissions::RECEIVE);
        $this->useFixtureRole('other');
        app(TenantContext::class)->within($other->tenant_id, fn () => $this->postJson($path, $issue)->assertNotFound());
        $this->useFixtureRole('receiving')->postJson($path, $input)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该核心件批次（ORIGINAL-SERIAL）缺少零件序列号，发料须补录 1 个零件 SN。');
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->postJson($path, $issue)->assertOk()->assertJsonPath('data.lines.0.capture_mode', 'serial')
            ->assertJsonPath('data.lines.0.available_lots.0.tracking_type', 'batch')
            ->assertJsonPath('data.lines.0.available_lots.0.registered_serial_count', 1);
        $this->postJson($path, $issue)->assertOk()->assertJsonCount(1, 'data.execution_transfers');
        $this->postJson($path, $input + ['serials' => ['CHANGED']])->assertUnprocessable();
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'CHANGED']);
        app(MaterialVoucherService::class)->receiveLine($voucher, $voucher->lines->sole(), $input, $this->operator);
        $unit = $this->launchUnit($order);
        $this->enterStation();
        $focus = $this->focus($unit, 'serial');
        $this->scan($lot->lot_number, $focus)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->scan('PART-ORIGINAL', $focus)->assertOk()->assertJsonPath('status', 'material_saved');
        $this->assertSame('serial', $unit->components()->sole()->captured_tracking_type);
    }

    #[TestWith(['batch', 'serial', 'quarantine'])]
    #[TestWith(['batch', 'serial', 'recovery'])]
    #[TestWith(['serial', 'batch', null])]
    public function test_history_and_return_to_stock_follow_the_binding_after_a_master_edit(string $captured, string $live, ?string $path): void
    {
        $this->fixture['material']->update(['tracking_type' => $captured]);
        $order = $this->createOrder($this->assemblyDesign());
        $serials = $captured === 'serial' ? ['HISTORY-SN'] : [];
        $lot = $this->supply($this->releaseVoucher($order), 'HISTORY-LOT', $serials);
        $unit = $this->launchUnit($order);
        $identifier = $serials[0] ?? $lot->lot_number;
        $this->scan($identifier, $this->startUnit($unit))->assertOk()->assertJsonPath('status', 'material_saved');
        $binding = $unit->components()->sole();
        $this->assertSame($captured, $binding->captured_tracking_type);
        $event = $unit->history()->get()->sole(fn ($row) => ($row->parameters['event'] ?? null) === 'component_bound');
        $this->assertSame($captured, $event->parameters['captured_tracking_type']);
        $this->fixture['material']->update(['tracking_type' => $live]);
        $this->operator->givePermissionTo('view work orders');
        $this->useFixtureRole('operator')->getJson(self::TRACE."?type=component_sn&q=$identifier")->assertOk()
            ->assertJsonPath('data.component.tracking_type', $captured)
            ->assertJsonPath('data.component.captured_tracking_type', $captured)
            ->assertJsonPath('data.component.material_tracking_type', $live)
            ->assertJsonPath('data.bindings.0.captured_tracking_type', $captured);
        $this->getJson(self::TRACE."?type=lot&q={$lot->lot_number}")->assertOk()
            ->assertJsonPath('data.lot.tracking_type', $live)->assertJsonPath('data.where_used.0.captured_tracking_type', $captured);
        [$rows, $tree] = app(ShippedUnitTrace::class)->materialsAndTree($unit);
        $this->assertSame($captured, $rows[0]['captured_tracking_type']);
        $this->assertSame($captured, $tree[0]['captured_tracking_type']);
        if ($path === null) {
            return;
        }

        $quality = $this->fixture['users']['quality'];
        $location = ReceivingLocation::create(['warehouse_id' => $lot->warehouse_id, 'code' => 'RETURN-BIN',
            'name' => '复检库位', 'is_active' => true, 'is_quarantine' => $path === 'quarantine']);
        if ($path === 'quarantine') {
            $workflow = app(BadPartWorkflowService::class);
            $case = $workflow->register(['serial_unit_id' => $unit->id, 'component_id' => $binding->id,
                'station_id' => $this->station->id, 'defect_reason' => '复检泵体'], $this->operator);
            $case = $workflow->scanToQuarantine($case, $location->code, $quality);
            $workflow->disposeQuarantined($case, 'reinspected_ok', $quality);
            $this->assertThrows(fn () => $workflow->disposeQuarantined($case, 'reinspected_ok', $quality), ValidationException::class);
            $this->assertEquals(1, $lot->fresh()->quantity_available);
        } else {
            $removed = app(SerialTraceService::class)->unbindComponent($binding, $this->operator, '拆回复检', $this->station->id);
            $recovery = app(ComponentRecoveryService::class);
            DB::transaction(fn () => $recovery->decide($removed, true, $location->code, '复检合格', $quality));
            $this->assertThrows(fn () => $recovery->decide($removed, true, $location->code, '重复判定', $quality), ValidationException::class);
            $this->assertEquals(0, $lot->fresh()->quantity_available);
        }
        $receipt = DB::table('execution_component_recoveries')->where('binding_id', $binding->id)->sole();
        $this->assertSame('released', $receipt->decision);
        $this->assertNotNull($receipt->stock_document_id);
        $this->assertEquals(1, MaterialLot::findOrFail($receipt->recovered_lot_id)->quantity_available);
        $this->assertSame('batch', $binding->fresh()->captured_tracking_type);
    }

    public function test_unboxing_and_reissue_reuse_the_order_mode_after_upgrade(): void
    {
        $order = $this->createOrder($this->assemblyDesign());
        $lot = $this->supply($this->releaseVoucher($order), 'UNBOXING');
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $workflow = app(BadPartWorkflowService::class);
        $case = $workflow->register([
            'work_order_id' => $order->id, 'material_id' => $lot->material_id, 'material_lot_id' => $lot->id,
            'quantity' => 1, 'defect_reason' => '开箱时外观异常',
        ], $this->operator);
        $this->assertSame($lot->lot_number, $case->defective_identifier);
        $bin = ReceivingLocation::create(['warehouse_id' => $lot->warehouse_id, 'code' => 'HOLD',
            'name' => '隔离区', 'is_active' => true, 'is_quarantine' => true]);
        $case = $workflow->scanToQuarantine($case, $bin->code, $this->operator);
        $replacement = $workflow->requestEmergencyReissue($case, $this->operator);
        $this->assertSame('batch', $replacement->lines->sole()->tracking_type);
        $this->assertSame('batch', $replacement->lines->sole()->capture_mode);
        $this->assertSame($replacement->id, $workflow->requestEmergencyReissue($case, $this->operator)->id);
    }

    public function test_cardless_reissue_requires_the_step_when_capture_modes_differ(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $design = $this->assemblyDesign(nextSteps: [
            ['station' => 1, 'actions' => [['second_install', 'material_bind', []], ['second_finish', 'finish_step', []]]],
        ]);
        $design['bom'][0]['capture_mode'] = 'batch';
        $design['bom'][] = [...$design['bom'][0], 'step_id' => 'operation_2', 'capture_mode' => 'serial'];
        $order = $this->createOrder($design);
        $voucher = $this->releaseVoucher($order);
        $lot = $this->stockLot('MIXED-MODES', stockQuantity: 1);
        $input = ['lot' => $lot->lot_number, 'quantity' => 1];
        $materials = app(MaterialVoucherService::class);
        $line = $materials->issueLine($voucher, $voucher->lines->firstWhere('step_no', 1), $input, $this->fixture['users']['receiving']);
        $materials->receiveLine($voucher, $line, $input, $this->operator);
        $workflow = app(BadPartWorkflowService::class);
        $payload = [
            'work_order_id' => $order->id, 'material_id' => $lot->material_id, 'material_lot_id' => $lot->id,
            'quantity' => 1, 'defect_reason' => '开箱破损',
        ];
        $this->useFixtureRole('operator')->postJson('/api/mes/v1/quality/bad-parts', $payload + ['reason' => $payload['defect_reason']])
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', '该物料有多种追溯采集方式，请指定坏件所属工序。');
        $this->assertDatabaseCount('execution_bad_part_cases', 0);
        $case = $workflow->register($payload + ['step_no' => 1], $this->operator);
        $this->assertSame('batch', $case->capture_mode);
        $bin = ReceivingLocation::create(['warehouse_id' => $lot->warehouse_id, 'code' => 'HOLD',
            'name' => '隔离区', 'is_active' => true, 'is_quarantine' => true]);
        $case = $workflow->scanToQuarantine($case, $bin->code, $this->operator);
        // A historical case with no step must still be rejected by the reissue guard.
        $case->update(['step_no' => null]);
        $this->assertThrows(fn () => $workflow->requestEmergencyReissue($case, $this->operator), ValidationException::class,
            '该物料有多种追溯采集方式，请指定坏件所属工序。');
        $this->assertNull($case->fresh()->emergency_voucher_id);
    }

    public function test_direct_bom_is_frozen_separately_and_only_legacy_plans_use_live_tracking(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $order = $this->createOrder($this->assemblyDesign());
        $release = app(ReleaseService::class);
        $revision = $this->fixture['revisions']['A'];
        $source = $release->preparationSource($revision);
        unset($source['frozen']['bom'][0]['tracking_type'], $source['frozen']['bom'][0]['capture_mode']);
        $row = $source['frozen']['bom'][0];
        $source['frozen']['direct_bom'] = [[...$row, 'capture_mode' => 'batch']];
        $plan = $release->prepare($order, $revision, $source);
        $this->assertSame('serial', $plan['bom'][0]['capture_mode']);
        $this->assertSame('serial', $plan['direct_bom'][0]['tracking_type']);
        $this->assertSame('batch', $plan['direct_bom'][0]['capture_mode']);
        $materials = app(StepMaterials::class);
        $this->assertSame('serial', $materials->progress(['bom' => [$row]], 1, null, $materials->forOrder($order))[0]['capture_mode']);
        $this->fixture['material']->update(['tracking_type' => 'none']);
        $inventory = $materials->forOrder($order);
        $this->assertSame('batch', $materials->progress($plan, 1, null, $inventory)[0]['capture_mode']);
        $this->assertSame('none', $materials->progress(['bom' => [$row]], 1, null, $inventory)[0]['capture_mode']);
        $this->assertThrows(fn () => $release->prepare($order, $revision, $source), ValidationException::class,
            '物料 CDU-PUMP 主数据已不是批次件，请发布新工艺版本或修改物料主数据后再下达。');
    }

    public function test_rollback_and_backfill_follow_the_physical_links_without_guessing_voucher_snapshots(): void
    {
        $order = $this->createOrder($this->assemblyDesign());
        $line = $this->releaseVoucher($order)->lines->sole();
        $lot = $this->stockLot('OLD-LOT');
        $part = SerialUnit::factory()->create(['material_id' => $lot->material_id, 'serial_no' => 'OLD-PART',
            'status' => SerialUnit::STATUS_COMPLETED, 'extra_data' => ['received_lot_id' => $lot->id]]);
        $parent = SerialUnit::factory()->create();
        $trace = app(SerialTraceService::class);
        $bindings = [];
        foreach (['serial' => $part->serial_no, 'batch' => $lot->lot_number, 'none' => 'FREE-FORM'] as $type => $identifier) {
            $binding = $trace->bindComponent($parent, $identifier, $this->operator);
            $this->assertSame($type, $binding->captured_tracking_type);
            $bindings[$type] = $binding->id;
        }

        $transfers = require database_path('migrations/2026_12_18_100300_add_tracking_snapshots_to_transfers_and_bad_parts.php');
        $components = require database_path('migrations/2026_12_18_100200_add_captured_tracking_type_to_serial_unit_components.php');
        $vouchers = require database_path('migrations/2026_12_18_100100_add_tracking_snapshot_to_execution_material_voucher_lines.php');
        $transfers->down();
        $components->down();
        $vouchers->down();
        $this->assertFalse(Schema::hasColumn('execution_transfers', 'requires_serial'));
        $this->assertFalse(Schema::hasColumn('execution_bad_part_cases', 'capture_mode'));
        $this->assertFalse(Schema::hasColumn('serial_unit_components', 'captured_tracking_type'));
        $this->assertFalse(Schema::hasColumn('execution_material_voucher_lines', 'tracking_type'));
        $this->assertFalse(Schema::hasColumn('execution_material_voucher_lines', 'capture_mode'));
        $vouchers->up();
        $components->up();
        $transfers->up();
        $this->assertTrue(Schema::hasColumn('execution_transfers', 'requires_serial'));
        $this->assertTrue(Schema::hasColumn('execution_bad_part_cases', 'capture_mode'));
        foreach ($bindings as $type => $id) {
            $this->assertDatabaseHas('serial_unit_components', ['id' => $id, 'captured_tracking_type' => $type]);
        }
        $this->assertDatabaseHas('execution_material_voucher_lines', ['id' => $line->id, 'tracking_type' => null, 'capture_mode' => null]);
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $this->assertTrue(app(LotSerialRegistry::class)->requiresSerialRegistration($line->refresh(), $lot->refresh()));
    }
}
