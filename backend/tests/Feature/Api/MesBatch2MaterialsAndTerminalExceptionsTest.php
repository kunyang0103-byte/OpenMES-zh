<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionStationException as StationException;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Erp\ErpMaterialDispatchService;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignInput;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationExceptionService;
use App\Services\Execution\TerminalMaterialSignService;
use App\Services\Execution\UnitProductionService;
use App\Support\InspectionPermissions;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\ProcessInspectionFixture;
use Tests\TestCase;

class MesBatch2MaterialsAndTerminalExceptionsTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const VOUCHERS = '/api/mes/v1/warehouse/vouchers';

    private const EXCEPTIONS = '/station-terminal/exceptions';

    private const LIST_URL = '/api/mes/v1/execution/station-exceptions';

    private Workstation $station;

    private User $operator;

    private User $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
        $this->prepareVoucherFixture();
        ProcessInspectionFixture::qualify($this->fixture);
        $this->station = $this->fixture['stations'][0];
        $this->operator = $this->fixture['users']['operator'];
        $this->issuer = $this->fixture['users']['receiving'];
    }

    public function test_published_bom_omits_default_flags_and_freezes_only_explicit_opt_outs(): void
    {
        $revision = $this->fixture['revisions']['A'];
        $engineer = $this->fixture['users']['engineer'];
        $this->setBom(twoSteps: true, auto: false);
        [, $rows] = RouteCompiler::erpRows($revision);
        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []], ['finish', 'finish_step', []]]],
            ['station' => 1, 'actions' => [['install_next', 'material_bind', []], ['finish_next', 'finish_step', []]]],
        ]);
        $design['source'] = 'erp';
        $design['fqc'] = ['外观合格'];
        $design['bom'] = [
            ['key' => $rows[0]['key'], 'supply_mode' => 'factory_bind', 'step_id' => 'operation_1'],
            ['key' => $rows[1]['key'], 'supply_mode' => 'factory_bind', 'step_id' => 'operation_2'],
        ];
        $compiler = app(RouteCompiler::class);
        $original = $compiler->compile($revision, $design, $engineer);
        $design['bom'][0]['requires_line_sign'] = null;
        $design['bom'][1]['requires_line_sign'] = true;
        $defaults = $compiler->compile($revision, $design, $engineer);
        $this->assertSame($original, $defaults);
        $this->assertSame(RouteCompiler::qualityFingerprint($original), RouteCompiler::qualityFingerprint($defaults));

        $supplier = $design;
        array_shift($supplier['steps'][1]['actions']);
        $supplier['bom'][1]['supply_mode'] = 'supplier_provided';
        $supplier['bom'][1]['requires_line_sign'] = false;
        $this->assertArrayNotHasKey('requires_line_sign', $compiler->compile($revision, $supplier, $engineer)['bom'][1]);

        $design['bom'][0]['requires_line_sign'] = false;
        ProcessInspectionFixture::publish($this->fixture, $design);
        $published = RouteDesignService::frozen(RouteDesignService::latest($revision->id));
        $this->assertFalse($published['bom'][0]['requires_line_sign']);
        $this->assertArrayNotHasKey('requires_line_sign', $published['bom'][1]);
        $order = $this->releaseOrder(2);
        $this->assertFalse(Execution::directBom(Execution::plan($order->execution_release_id))[0]['requires_line_sign']);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $this->assertSame([false, true], $voucher->lines()->get()->pluck('requires_line_sign')->all());
        $request = app(MaterialVoucherService::class)->createProductionRequest($order, [
            ['material_id' => $this->fixture['material']->id, 'step_no' => 1, 'quantity' => 1],
        ], $this->operator);
        $this->assertFalse($request->lines()->sole()->requires_line_sign);

        $design['bom'][0]['requires_line_sign'] = 'invalid';
        $this->expectException(ValidationException::class);
        RouteDesignInput::route($design, $engineer->tenant_id);
    }

    public function test_auto_receipt_is_posted_once_can_be_bound_at_the_terminal_and_only_unused_stock_can_return(): void
    {
        $voucher = $this->voucher();
        $line = $voucher->lines()->sole();
        $lot = $this->stockLot('B2-AUTO');
        $this->issuer->givePermissionTo(Execution::MATERIAL_SIGN);
        $service = app(MaterialVoucherService::class);
        $payload = ['lot' => $lot->lot_number, 'quantity' => 2, 'reference' => 'AUTO-1'];
        $issued = $service->issueLine($voucher, $line, $payload, $this->issuer);
        $transfer = DB::table('execution_transfers')->sole();
        $this->assertTrue((bool) $transfer->auto_signed);
        $this->assertNotNull($transfer->signed_at);
        $this->assertSame($this->issuer->id, $transfer->signed_by);
        $this->assertSame((float) $transfer->quantity, (float) $transfer->received_qty);
        $this->assertSame('2.0000', $issued->qty_received);
        $this->assertSame(Voucher::RECEIVED, $voucher->refresh()->status);
        $this->assertSame($this->issuer->id, $voucher->received_by);
        $this->assertNotNull($voucher->received_at);
        $this->travel(2)->seconds();
        $service->issueLine($voucher, $line, $payload, $this->issuer);
        DB::transaction(fn () => app(MaterialHandoffService::class)->autoSign($voucher->workOrder, $transfer->id));
        $this->assertSame($transfer->signed_at, DB::table('execution_transfers')->sole()->signed_at);
        $this->assertSame('8.0000', $lot->fresh()->quantity_available);
        $sign = app(TerminalMaterialSignService::class);
        $this->assertSame([], $sign->queue($this->station, $this->issuer)['recent_signed']);
        $result = $sign->scan($this->station, $this->operator, ['code' => $lot->lot_number]);
        $this->assertSame('already_signed', $result['status']);
        $this->assertStringContainsString('已于发料时自动签收', $result['message']);
        $this->assertSame(0, $result['queue']['pending_count']);

        $unit = app(UnitProductionService::class)->launch($voucher->workOrder, 'B2-PSN', $this->operator, $this->station->id);
        $headers = $this->terminal();
        $this->scan($unit->psn, $headers)->assertOk()->assertJsonPath('job.next.kind', 'material');
        $this->scan($lot->lot_number, $headers, $this->focus($unit))->assertOk()->assertJsonPath('status', 'material_saved');
        $binding = $unit->components()->sole();
        $this->assertSame($lot->id, $binding->material_lot_id);
        $return = ['transfer_id' => $transfer->id, 'lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'RETURN-1', 'reason' => '退回未用料'];
        $this->useFixtureRole('receiving')->postJson('/api/mes/v1/warehouse/returns', $return)->assertCreated();
        $this->assertSame('9.0000', $lot->fresh()->quantity_available);
        $this->postJson('/api/mes/v1/warehouse/returns', [...$return, 'reference' => 'RETURN-2'])->assertUnprocessable();

        $workflow = app(BadPartWorkflowService::class);
        $case = $workflow->register([
            'serial_unit_id' => $unit->id, 'component_id' => $binding->id, 'defect_reason' => '水泵损坏',
            'step_no' => 1, 'station_id' => $this->station->id,
        ], $this->operator);
        $workflow->scanToQuarantine($case, 'QUAR-01', $this->operator);
        $replacement = $workflow->requestEmergencyReissue($case, $this->operator);
        $this->assertFalse($replacement->lines()->sole()->requires_line_sign);
    }

    public function test_default_line_still_requires_an_independent_signature_before_use(): void
    {
        $voucher = $this->voucher(auto: false);
        $line = $voucher->lines()->sole();
        $this->assertTrue($line->requires_line_sign);
        $lot = $this->stockLot('B2-MANUAL');
        $this->issuer->givePermissionTo(Execution::MATERIAL_SIGN);
        $payload = ['lot' => $lot->lot_number, 'quantity' => 2];
        $url = self::VOUCHERS."/$voucher->id/lines/$line->id";
        $this->useFixtureRole('receiving')->postJson("$url/issue", $payload)->assertOk()
            ->assertJsonPath('data.status', Voucher::ISSUED)->assertJsonPath('data.execution_transfers.0.auto_signed', false)
            ->assertJsonPath('data.execution_transfers.0.signed_at', null);
        $this->postJson("$url/receive", $payload)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $transferId = DB::table('execution_transfers')->sole()->id;
        try {
            DB::transaction(fn () => app(MaterialHandoffService::class)->autoSign($voucher->workOrder, $transferId, $this->issuer));
            $this->fail('默认签收规则不得自动签收。');
        } catch (ValidationException $error) {
            $this->assertSame('该物料须由产线人员签收。', $error->errors()['execution'][0]);
        }
        $production = app(UnitProductionService::class);
        $this->assertNotEmpty($production->launchShortages($voucher->workOrder, Execution::plan($voucher->execution_release_id)));
        $this->assertNull(DB::table('execution_transfers')->sole()->signed_at);
        $this->useFixtureRole('operator')->postJson("$url/receive", $payload)->assertOk()->assertJsonPath('data.status', Voucher::RECEIVED);
        $this->assertSame($this->operator->id, DB::table('execution_transfers')->sole()->signed_by);
        $this->assertSame([], $production->launchShortages($voucher->workOrder, Execution::plan($voucher->execution_release_id)));
        $this->assertCount(1, app(TerminalMaterialSignService::class)->queue($this->station, $this->operator)['recent_signed']);
    }

    public function test_batch_rolls_back_all_stock_and_receipts_then_replays_mixed_lines_without_double_debit(): void
    {
        $voucher = $this->voucher(twoSteps: true);
        [$first, $second] = $voucher->lines()->get();
        $lot = $this->stockLot('B2-SET');
        $before = DB::table('stock_movements')->count();
        $url = self::VOUCHERS."/$voucher->id/batch-issue";
        $items = [
            ['line_id' => $first->id, 'lot' => $lot->lot_number, 'quantity' => 2],
            ['line_id' => $second->id, 'lot' => $lot->lot_number, 'quantity' => 3],
        ];
        $this->useFixtureRole('receiving')->postJson($url, ['reference' => 'B2', 'items' => $items])
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', "第 2 行（{$second->material_code}）：发料数量超过该行待发数量。");
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->assertDatabaseCount('stock_movements', $before);
        $this->assertDatabaseMissing('stock_documents', ['type' => StockDocument::TYPE_MATERIAL_ISSUE]);
        $this->assertSame('10.0000', $lot->fresh()->quantity_available);
        $this->assertSame('0.0000', $first->fresh()->qty_issued);
        $this->assertSame(Voucher::REQUESTED, $voucher->refresh()->status);
        $this->assertNull($voucher->received_at);

        $items[1]['quantity'] = 2;
        $payload = ['reference' => 'B2', 'items' => $items];
        $result = $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.status', Voucher::PARTIAL_RECEIVED)
            ->assertJsonPath('data.lines.0.requires_line_sign', false)->assertJsonPath('data.lines.1.requires_line_sign', true)
            ->assertJsonPath('data.lines.0.qty_received', '2.0000')->assertJsonPath('data.lines.1.qty_received', '0.0000')
            ->assertJsonPath('data.execution_transfers.0.auto_signed', true)->assertJsonPath('data.execution_transfers.1.auto_signed', false);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.execution_transfers', $result->json('data.execution_transfers'));
        $this->assertDatabaseCount('execution_transfers', 2);
        $this->assertSame('6.0000', $lot->fresh()->quantity_available);
        $items[0]['quantity'] = 1;
        $this->postJson($url, ['reference' => 'B2', 'items' => $items])->assertUnprocessable();
        $this->assertSame('6.0000', $lot->fresh()->quantity_available);
        $this->assertSame(1, app(TerminalMaterialSignService::class)->pendingCount($this->station, $this->operator));
        $voucher->update(['status' => Voucher::CLOSED]);
        $this->postJson($url, $payload)->assertUnprocessable();
    }

    public function test_batch_validates_items_and_scopes_vouchers_approvals_and_warehouse_access(): void
    {
        $voucher = $this->voucher();
        $base = self::VOUCHERS."/$voucher->id";
        $url = "$base/batch-issue";
        $item = ['line_id' => $voucher->lines()->sole()->id, 'lot' => 'B2-ACCESS', 'quantity' => 1];
        $payload = ['items' => [$item]];
        $this->actingAsGuest('web')->postJson($url, $payload)->assertUnauthorized();
        $this->useFixtureRole('operator')->postJson($url, $payload)->assertForbidden();
        $this->useFixtureRole('receiving')->postJson($url, ['items' => []])->assertUnprocessable();
        $this->postJson($url, ['items' => array_fill(0, 101, $item)])->assertUnprocessable();
        $this->postJson($url, ['items' => [[...$item, 'quantity' => 0]], 'reference' => str_repeat('x', 49)])
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.quantity', 'reference']);
        $this->postJson($url, ['items' => [[...$item, 'requires_line_sign' => false]]])->assertUnprocessable();
        $this->postJson($url, ['items' => [[...$item, 'line_id' => $item['line_id'] + 1]]])->assertUnprocessable();
        $this->postJson($url, ['items' => [[...$item, 'substitute_approval_id' => 999999]]])->assertNotFound();
        $this->issuer->lines()->detach();
        $this->postJson($url, $payload)->assertNotFound();
        $this->getJson("$base/prep-list?mode=by_workstation")->assertNotFound();
        $other = $this->fixture['users']['other'] = $this->userInOtherTenant(InspectionPermissions::RECEIVE);
        $this->useFixtureRole('other');
        app(TenantContext::class)->within($other->tenant_id, function () use ($url, $payload, $base) {
            $this->postJson($url, $payload)->assertNotFound();
            $this->get("$base/prep-list/export?mode=by_workstation")->assertNotFound();
        });
        $this->assertDatabaseCount('execution_transfers', 0);
    }

    public function test_workstation_groups_preserve_lines_and_export_safe_cells_while_summary_merges_sign_modes(): void
    {
        $voucher = $this->voucher(twoSteps: true);
        [$first, $second] = $voucher->lines()->get();
        $first->update(['line_no' => 3]);
        $this->stockLot('B2-AVAILABLE', stockQuantity: 6);
        $this->stockLot('B2-WRONG-REV', revision: 'B');
        $base = self::VOUCHERS."/$voucher->id/prep-list";
        $this->useFixtureRole('receiving')->getJson($base)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.requires_line_sign', true)->assertJsonPath('data.items.0.step_nos', [1, 2]);
        $this->getJson("$base?mode=by_job")->assertOk()->assertJsonPath('data.summary.total_items', 1);
        $voucher->lines()->save($second->replicate()->fill(['line_no' => 1, 'step_no' => null, 'material_name' => '=1+1']));
        $list = $this->getJson("$base?mode=by_workstation")->assertOk()->assertJsonCount(3, 'data.groups')
            ->assertJsonPath('data.groups.0.step_no', 1)->assertJsonPath('data.groups.1.step_no', 2)
            ->assertJsonPath('data.groups.2.step_no', null)->assertJsonPath('data.groups.2.workstation_label', '未指定工序/工位')
            ->assertJsonPath('data.groups.0.workstations.0.id', $this->station->id)
            ->assertJsonPath('data.groups.0.workstations.0.line.id', $this->station->line_id)
            ->assertJsonPath('data.groups.0.items.0.line_id', $first->id)->assertJsonPath('data.items.0.per_unit_qty', '1.0000')
            ->assertJsonPath('data.items.0.requires_line_sign', false)->assertJsonPath('data.items.1.requires_line_sign', true)
            ->assertJsonPath('data.items.0.suggested_lots.0.lot_number', 'B2-AVAILABLE')
            ->assertJsonPath('data.items.0.warehouse_available_qty', '6.0000')
            ->assertJsonPath('data.summary.total_items', 3)->assertJsonPath('data.summary.total_pending_issue', '6.0000')->json('data');
        $this->assertStringContainsString($this->station->name, $list['groups'][0]['workstation_label']);
        $this->assertSame($list['items'], array_merge(...array_column($list['groups'], 'items')));
        $csv = $this->get("$base/export?mode=by_workstation&format=csv")->assertOk()->assertDownload()->streamedContent();
        foreach (['工位/工序', '签收方式', '需产线签收', '发料自动签收', '单台用量', 'B2-AVAILABLE', "'=1+1"] as $text) {
            $this->assertStringContainsString($text, $csv);
        }
        $this->get("$base/export?mode=by_workstation&format=xlsx")->assertOk()->assertDownload("erp-prep-list-$voucher->id.xlsx");
    }

    public function test_erp_split_auto_receives_only_exempt_slice_and_replay_does_not_change_the_receipt(): void
    {
        $voucher = $this->voucher(twoSteps: true);
        $row = [
            'external_reference' => 'B2-ERP', 'work_order_no' => $voucher->workOrder->order_no,
            'material_code' => $this->fixture['material']->code, 'lot_number' => 'B2-ERP-LOT',
            'quantity' => '4.0000', 'unit_of_measure' => '件', 'issued_at' => now()->subMinute()->toIso8601String(),
        ];
        $service = app(ErpMaterialDispatchService::class);
        $result = $service->import([$row, $row]);
        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['imported']);
        $this->assertSame(1, $result['skipped']);
        [$auto, $manual] = DB::table('execution_transfers')->orderBy('id')->get();
        $this->assertTrue((bool) $auto->auto_signed);
        $this->assertNull($auto->signed_by);
        $this->assertSame($auto->created_at, $auto->signed_at);
        $this->assertSame(2.0, (float) $auto->received_qty);
        $this->assertFalse((bool) $manual->auto_signed);
        $this->assertNull($manual->signed_at);
        $this->assertSame(Voucher::PARTIAL_RECEIVED, $voucher->refresh()->status);
        $this->assertTrue($voucher->received_at->equalTo($voucher->issued_at));
        $this->assertDatabaseCount('execution_transfers', 2);
    }

    public function test_exception_pauses_the_run_survives_refresh_and_resolves_once_before_finishing(): void
    {
        $unit = $this->unit();
        $headers = $this->terminal();
        $run = $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('job.time_clock.state', 'active')
            ->json('job.time_clock.id');
        $payload = $this->report($unit);
        $opened = $this->postJson(self::EXCEPTIONS, $payload, $headers)->assertOk()
            ->assertJsonPath('status', 'exception_opened')->assertJsonPath('clock_paused', true)
            ->assertJsonPath('exception.paused_clock', true)->assertJsonPath('exception.time_run_id', $run)
            ->assertJsonPath('exception.reported_by_name', $this->operator->name)->assertJsonPath('job.time_clock.state', 'paused');
        $id = $opened->json('exception.id');
        $this->assertDatabaseHas('execution_station_exceptions', [
            'id' => $id, 'workstation_id' => $this->station->id, 'serial_unit_id' => $unit->id,
            'status' => StationException::STATUS_OPEN, 'reported_by' => $this->operator->id, 'paused_clock' => true,
        ]);
        $this->assertDatabaseHas('execution_time_runs', ['id' => $run, 'state' => 'paused']);
        $this->assertDatabaseMissing('execution_time_segments', ['run_id' => $run, 'ended_at' => null]);
        $this->postJson(self::EXCEPTIONS, $payload, $headers)->assertOk()->assertJsonPath('replayed', true)
            ->assertJsonPath('exception.id', $id);
        $this->postJson(self::EXCEPTIONS, [...$payload, 'description' => '不同操作内容'], $headers)->assertConflict();
        $this->postJson(self::EXCEPTIONS, $this->report($unit), $headers)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_station_exceptions', 1);
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job.unit', $unit->id)
            ->assertJsonPath('job.mine', false)->assertJsonPath('job.time_clock.state', 'paused')
            ->assertJsonPath('job.active_exception.id', $id)->assertJsonPath('station_exceptions.0.id', $id);

        try {
            app(UnitProductionService::class)->finish($unit, 1, $this->station->id, [], $this->operator, shiftSupport: true);
            $this->fail('暂停计时期间不应允许完工。');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('计时已暂停', $error->errors()['execution'][0]);
        }
        $this->assertDatabaseHas('execution_passes', ['card_id' => Execution::card($unit)->id, 'finished_at' => null]);
        $this->travel(12)->seconds();
        $url = self::EXCEPTIONS."/$id/resolve";
        $resolution = ['operation' => (string) Str::uuid(), 'resolution_note' => '  已更换工装  '];
        $this->postJson($url, $resolution, $headers)->assertOk()->assertJsonPath('status', 'exception_resolved')
            ->assertJsonPath('clock_resumed', true)->assertJsonPath('job.time_clock.state', 'active')->assertJsonPath('job.mine', true)
            ->assertJsonPath('exception.status', StationException::STATUS_RESOLVED)->assertJsonPath('exception.duration_seconds', 12)
            ->assertJsonPath('exception.resolution_note', '已更换工装')->assertJsonPath('exception.resolved_by', $this->operator->id)
            ->assertJsonPath('job.active_exception', null)->assertJsonPath('station_exceptions', []);
        $this->postJson($url, $resolution, $headers)->assertOk()->assertJsonPath('replayed', true);
        $this->postJson($url, ['operation' => (string) Str::uuid()], $headers)->assertOk()->assertJsonPath('clock_resumed', false)
            ->assertJsonPath('exception.resolution_note', '已更换工装');
        $this->assertDatabaseHas('execution_time_runs', ['id' => $run, 'state' => 'active']);
        $this->assertSame(1, DB::table('execution_time_segments')->where(['run_id' => $run, 'user_id' => $this->operator->id])
            ->whereNull('ended_at')->count());
        $events = $unit->history()->get()->pluck('parameters')->where('exception_id', $id);
        $this->assertSame(['terminal_exception_opened', 'terminal_exception_resolved'], $events->pluck('event')->all());
        $this->assertTrue($events->last()['clock_resumed']);
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'completed');
        $this->assertDatabaseHas('execution_time_runs', ['id' => $run, 'state' => 'completed']);
    }

    public function test_station_only_exception_validates_context_is_unique_per_category_and_cannot_be_resolved_at_another_station(): void
    {
        $payload = [
            'operation' => (string) Str::uuid(), 'category' => 'barcode_unreadable', 'unit' => null,
            'unit_code_input' => 'B2-???', 'description' => '标签污损',
        ];
        $this->postJson(self::EXCEPTIONS, $payload)->assertForbidden();
        $headers = $this->terminal();
        $this->postJson(self::EXCEPTIONS, [...$payload, 'category' => 'invalid', 'description' => ''], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['category', 'description']);
        $this->postJson(self::EXCEPTIONS, [...$payload, 'step' => 1], $headers)->assertUnprocessable()
            ->assertJsonValidationErrors(['unit', 'cycle', 'release']);
        $id = $this->postJson(self::EXCEPTIONS, $payload, $headers)->assertOk()->assertJsonPath('clock_paused', false)
            ->assertJsonPath('exception.serial_unit_id', null)->assertJsonPath('exception.unit_code_input', 'B2-???')
            ->assertJsonPath('exception.category_label', '条码无法识别/污损')->assertJsonPath('job', null)->json('exception.id');
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('station_exceptions.0.id', $id);
        $this->postJson(self::EXCEPTIONS, [...$payload, 'operation' => (string) Str::uuid()], $headers)->assertUnprocessable();
        $other = app(StationExceptionService::class)->open($this->fixture['stations'][1], $this->operator, $payload);
        $otherId = $other['exception']['id'];
        $this->postJson(self::EXCEPTIONS."/$otherId/resolve", ['operation' => (string) Str::uuid()], $headers)->assertNotFound();
        $this->postJson(self::EXCEPTIONS."/$id/resolve", ['operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('clock_resumed', false)->assertJsonPath('exception.status', 'resolved')
            ->assertJsonPath('station_exceptions', []);
        $this->assertDatabaseHas('execution_station_exceptions', ['id' => $otherId, 'status' => 'open']);
        $this->assertDatabaseCount('execution_time_runs', 0);
    }

    public function test_material_signing_badge_alone_cannot_read_open_or_resolve_station_reports(): void
    {
        $report = ['category' => 'other_stop', 'description' => '现场清理'];
        $id = app(StationExceptionService::class)->open($this->station, $this->operator, $report)['exception']['id'];
        $this->operator->syncRoles([]);
        $this->operator->syncPermissions([Execution::MATERIAL_SIGN]);
        $headers = $this->terminal();
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('station_exceptions', []);
        $this->postJson(self::EXCEPTIONS, ['operation' => (string) Str::uuid(), ...$report], $headers)->assertForbidden();
        $this->postJson(self::EXCEPTIONS."/$id/resolve", ['operation' => (string) Str::uuid()], $headers)->assertForbidden();
        $this->assertDatabaseHas('execution_station_exceptions', ['id' => $id, 'status' => 'open']);
    }

    public function test_rescan_resumes_only_the_current_unit_exception_and_leaves_station_reports_open(): void
    {
        $unit = $this->unit();
        $headers = $this->terminal();
        $this->scan($unit->serial_no, $headers)->assertOk();
        $this->postJson(self::EXCEPTIONS, [...$this->report($unit), 'cycle' => 2], $headers)->assertUnprocessable();
        $this->postJson(self::EXCEPTIONS, [...$this->report($unit), 'step' => 999], $headers)->assertUnprocessable();
        $this->postJson(self::EXCEPTIONS, [...$this->report($unit), 'release' => 999999], $headers)->assertUnprocessable();
        $this->postJson(self::EXCEPTIONS, [
            'operation' => (string) Str::uuid(), 'category' => 'material_shortage', 'description' => '下一批待料',
        ], $headers)->assertOk()->assertJsonPath('clock_paused', false);
        $id = $this->postJson(self::EXCEPTIONS, $this->report($unit), $headers)->assertOk()->assertJsonPath('clock_paused', true)
            ->json('exception.id');
        $this->travel(4)->seconds();
        $this->scan($unit->serial_no, $headers, $this->focus($unit))->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.time_clock.state', 'active')->assertJsonPath('job.active_exception', null)
            ->assertJsonCount(1, 'station_exceptions')->assertJsonPath('station_exceptions.0.category', 'material_shortage');
        $this->assertDatabaseHas('execution_station_exceptions', [
            'id' => $id, 'status' => 'resolved', 'duration_seconds' => 4, 'resolution_note' => '现场重新扫码恢复作业',
        ]);
        $this->assertSame(1, $unit->history()->get()->pluck('parameters')->where('event', 'terminal_exception_resolved')->count());
        $this->assertDatabaseCount('execution_time_runs', 1);
    }

    public function test_optional_pause_and_resume_are_respected_and_a_hold_does_not_rollback_resolution(): void
    {
        $unit = $this->unit();
        $headers = $this->terminal();
        $this->scan($unit->serial_no, $headers)->assertOk();
        $id = $this->postJson(self::EXCEPTIONS, [...$this->report($unit), 'pause_clock' => false], $headers)
            ->assertOk()->assertJsonPath('clock_paused', false)->assertJsonPath('job.time_clock.state', 'active')->json('exception.id');
        $this->postJson(self::EXCEPTIONS."/$id/resolve", ['operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('clock_resumed', false)->assertJsonPath('job.time_clock.state', 'active');
        $id = $this->postJson(self::EXCEPTIONS, $this->report($unit), $headers)->assertOk()->json('exception.id');
        $this->postJson(self::EXCEPTIONS."/$id/resolve", ['operation' => (string) Str::uuid(), 'resume_clock' => false], $headers)
            ->assertOk()->assertJsonPath('clock_resumed', false)->assertJsonPath('job.time_clock.state', 'paused');
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('job.time_clock.state', 'active');
        $id = $this->postJson(self::EXCEPTIONS, $this->report($unit), $headers)->assertOk()->json('exception.id');
        $unit->update(['status' => SerialUnit::STATUS_BLOCKED]);
        $this->postJson(self::EXCEPTIONS."/$id/resolve", ['operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('clock_resumed', false)->assertJsonPath('exception.status', 'resolved')
            ->assertJsonPath('station_exceptions', []);
        $this->assertDatabaseHas('execution_time_runs', ['state' => 'paused']);
        $this->assertDatabaseMissing('execution_time_segments', ['ended_at' => null]);
    }

    public function test_exception_list_and_traveler_scope_by_tenant_line_unit_filters_and_permission(): void
    {
        $unit = $this->unit();
        $service = app(StationExceptionService::class);
        $open = $service->open($this->station, $this->operator, $this->report($unit))['exception'];
        $resolved = $service->open($this->station, $this->operator, ['category' => 'other_stop', 'description' => '清理场地'])['exception'];
        $service->resolve($this->station, $resolved['id'], $this->operator);
        $otherLine = Line::factory()->create(['tenant_id' => $this->operator->tenant_id, 'is_active' => true]);
        $remote = Workstation::factory()->create(['line_id' => $otherLine->id, 'is_active' => true]);
        $admin = User::factory()->admin()->create(['tenant_id' => $this->operator->tenant_id, 'account_type' => 'user']);
        $admin->givePermissionTo(Execution::OPERATE);
        $service->open($remote, $admin, ['category' => 'process_quality', 'description' => '其他产线异常']);
        $this->getJson(self::LIST_URL)->assertUnauthorized();
        $this->operator->givePermissionTo('view work orders');
        $this->useFixtureRole('operator')->getJson(self::LIST_URL.'?per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)->assertJsonPath('data.0.id', $open['id']);
        $this->getJson(self::LIST_URL.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $resolved['id']);
        $filters = http_build_query([
            'line_id' => $unit->workOrder->line_id, 'workstation_id' => $this->station->id, 'work_order_id' => $unit->work_order_id,
            'serial_unit_id' => $unit->id, 'category' => 'equipment_fault', 'status' => 'open',
        ]);
        $this->getJson(self::LIST_URL.'?'.$filters)->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.serial_no', $unit->serial_no)->assertJsonPath('data.0.order_no', $unit->workOrder->order_no)
            ->assertJsonPath('data.0.workstation_code', $this->station->code)->assertJsonPath('data.0.reported_by_name', $this->operator->name);
        $this->getJson(self::LIST_URL.'?status=resolved')->assertOk()->assertJsonPath('data.0.resolved_by_name', $this->operator->name);
        $this->getJson(self::LIST_URL.'?line_id='.$otherLine->id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::LIST_URL.'?status=invalid&category=unknown&line_id=0')->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'category', 'line_id']);
        $traveler = "/api/mes/v1/orders/$unit->work_order_id/traveler";
        $this->getJson($traveler)->assertOk()->assertJsonPath('data.station_exceptions', []);
        $this->getJson("$traveler?unit_id=$unit->id")->assertOk()->assertJsonCount(1, 'data.station_exceptions')
            ->assertJsonPath('data.station_exceptions.0.id', $open['id']);
        $this->operator->lines()->detach();
        $this->getJson(self::LIST_URL)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$traveler?unit_id=$unit->id")->assertNotFound();
        $denied = $this->fixture['users']['denied'] = User::factory()->create(['tenant_id' => $this->operator->tenant_id]);
        $denied->syncRoles([]);
        $denied->syncPermissions([]);
        $this->useFixtureRole('denied')->getJson(self::LIST_URL)->assertForbidden();
        $foreign = $this->fixture['users']['foreign'] = $this->userInOtherTenant('view work orders');
        $this->useFixtureRole('foreign');
        app(TenantContext::class)->within($foreign->tenant_id, function () use ($traveler, $unit) {
            $this->getJson(self::LIST_URL)->assertOk()->assertJsonCount(0, 'data');
            $this->getJson("$traveler?unit_id=$unit->id")->assertNotFound();
        });
    }

    private function unit(): SerialUnit
    {
        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->create([
            'status' => WorkOrder::STATUS_PENDING,
            'line_id' => $this->station->line_id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => 1, 'planned_start_at' => null,
            'process_snapshot' => ['steps' => [['step_number' => 1, 'name' => '工装检查', 'workstation_id' => $this->station->id]]],
        ]);
        $step = [
            'id' => 'fixture', 'number' => 1, 'name' => '工装检查', 'station' => $this->station->id, 'stations' => [$this->station->id],
            'critical' => false, 'timed' => true, 'test' => false, 'sop' => false, 'ipqc_every' => 0, 'checks' => [], 'actions' => [],
        ];
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(),
            'plan' => Execution::json(['version' => 1, 'revision' => 'A', 'steps' => [$step], 'bom' => [], 'fqc' => []]),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'status' => WorkOrder::STATUS_IN_PROGRESS])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
        BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 1, 'workstation_id' => $this->station->id]);
        $unit = SerialUnit::create([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => 'B2-UNIT', 'serial_no' => 'B2-UNIT',
            'status' => SerialUnit::STATUS_IN_PRODUCTION,
        ]);
        DB::table('execution_cards')->insert([
            'work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $unit;
    }

    private function terminal(): array
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest('web');
        $admin = User::factory()->admin()->create(['tenant_id' => $this->operator->tenant_id, 'account_type' => 'user']);
        $badge = '70000201';
        app(StationBadgeAccess::class)->assign($admin, $this->operator->id, $badge);
        $this->operator->refresh();
        $token = bin2hex(random_bytes(32));
        StationTerminal::create([
            'workstation_id' => $this->station->id, 'tenant_id' => $this->operator->tenant_id,
            'token_hash' => hash('sha256', $token), 'bound_at' => now(),
        ]);
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);
        $session = $this->postJson('/station-terminal/badge', ['code' => $badge, 'revision' => 0, 'intent' => 'auto'])
            ->assertOk()->assertJsonPath('status', 'entered')->json('worker.session_id');

        return ['X-Station-Session' => $session];
    }

    private function scan(string $code, array $headers, array $focus = []): TestResponse
    {
        return $this->postJson('/station-terminal/scan', [
            'code' => $code, 'operation' => (string) Str::uuid(), ...$focus,
        ], $headers);
    }

    private function focus(SerialUnit $unit): array
    {
        return ['unit' => $unit->id, 'step' => 1, 'cycle' => 1, 'release' => Execution::card($unit)->release_id];
    }

    private function report(SerialUnit $unit): array
    {
        return [
            'operation' => (string) Str::uuid(), 'category' => 'equipment_fault', 'description' => '定位工装损坏',
            ...$this->focus($unit),
        ];
    }

    private function setBom(bool $twoSteps, bool $auto): void
    {
        $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
        $rows = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR);
        if ($twoSteps) {
            $rows[] = [...$rows[0], 'step' => 2];
        }
        if ($auto) {
            $rows[0]['requires_line_sign'] = false;
        }
        $bom->update(['materials' => Execution::json($rows)]);
    }

    private function voucher(bool $twoSteps = false, bool $auto = true): Voucher
    {
        $this->setBom($twoSteps, $auto);
        $order = $this->releaseOrder(2);

        return Voucher::where('work_order_id', $order->id)->sole();
    }
}
