<?php

namespace Tests\Feature\Production;

use App\Models\LabelTemplate;
use App\Models\Line;
use App\Models\LotSequence;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationTerminalWork;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\WorkOrderPreparation;
use App\Services\Quality\MaterialLotStopService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class BatchSnLabelAndScanFirstTerminalTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private User $operator;

    private User $admin;

    private Workstation $stationA;

    private Workstation $stationB;

    private Workstation $stationC;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(9, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install('synthetic-batch-label-test');
        $this->admin = User::factory()->admin()->create(['account_type' => 'user']);
        $this->operator = $this->fixture['users']['operator'];
        [$this->stationA, $this->stationB, $this->stationC] = collect(['贴标工位甲', '贴标工位乙', '后道工位'])->map(
            fn (string $name) => Workstation::factory()->create(['line_id' => $this->fixture['line']->id, 'name' => $name, 'is_active' => true]),
        )->all();
        foreach ([$this->stationA, $this->stationB, $this->stationC] as $station) {
            DB::table('execution_qualifications')->insert([
                'user_id' => $this->operator->id, 'workstation_id' => $station->id,
                'assigned_by' => $this->admin->id, 'approved_by' => $this->admin->id, 'valid_until' => today()->addDay(),
            ]);
        }
        app(StationBadgeAccess::class)->assign($this->admin, $this->operator->id, '70000101');
    }

    public function test_batch_launch_print_preparation_and_scan_at_the_second_candidate_station(): void
    {
        $order = $this->order(quantity: 3, label: true, preparation: true);
        $path = $this->path($order);
        $this->personal($this->fixture['users']['pmc']);
        $created = $this->postJson($path.'/units/batch-launch', ['quantity' => 1])
            ->assertCreated()->assertJsonPath('data.launch_capacity', 2)->assertJsonPath('data.units.0.sn', 'CS-00001');
        $id = $created->json('data.unit_ids.0');
        $card = Execution::card(SerialUnit::findOrFail($id));
        $this->assertDatabaseHas('execution_unit_labels', ['card_id' => $card->id, 'workstation_id' => null, 'confirmed_at' => null]);

        $this->get($created->json('data.label_pdf_url'))->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get($created->json('data.label_zpl_url'))->assertOk()->assertHeader('Content-Type', 'application/zpl')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('CS-00001', false);
        $this->getJson('/api/mes/v1/planning/orders')->assertOk()->assertJsonPath('data.0.launch_capacity', 2)
            ->assertJsonPath('data.0.can_batch_launch', true)->assertJsonPath('data.0.can_print_labels', true);

        $this->personal($this->fixture['users']['supervisor']);
        $this->postJson($path.'/units/batch-launch', ['quantity' => 1, 'serials' => [' label-02 ']])
            ->assertCreated()->assertJsonPath('data.units.0.sn', 'LABEL-02');
        $this->personal($this->operator);
        $this->postJson($path.'/units/batch-launch', ['quantity' => 1, 'serials' => ['LABEL-03']])
            ->assertCreated()->assertJsonPath('data.launch_capacity', 0);
        $this->getJson($path.'/traveler')->assertOk()
            ->assertJsonPath('data.units.0.label_confirmed', false)->assertJsonPath('data.launch_capacity', 0)
            ->assertJsonPath('data.requires_label', true)->assertJsonPath('data.has_label_template', true)
            ->assertJsonPath('data.preparations.0.current', true);

        $headers = $this->terminal($this->stationB);
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job', null)->assertJsonPath('queue', []);
        $preparation = $this->scan('CS-00001', $headers)->assertOk()->assertJsonPath('status', 'preparation_required')
            ->assertJsonPath('job', null)->assertJsonPath('preparation.id', 'check-tools');
        $this->assertNotEmpty($preparation->json('continuation_token'));
        $this->personal($this->operator);
        $this->postJson($path.'/preparations', [
            'release_id' => $order->execution_release_id, 'action_id' => 'check-tools', 'station_id' => $this->stationB->id,
        ])->assertOk()->assertJsonPath('data.preparations.0.current', false);

        $this->app['auth']->forgetGuards();
        $this->app['session']->flush();
        $this->scan('CS-00001', $headers)->assertOk()->assertJsonPath('status', 'started')->assertJsonPath('job.mine', true);
        $this->assertDatabaseHas('execution_unit_labels', ['card_id' => $card->id, 'workstation_id' => $this->stationB->id, 'confirmed_by' => $this->operator->id]);
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job.unit', $id)->assertJsonPath('job.mine', true);
        $this->travel(2)->seconds();
        $this->scan('CS-00001', $headers)->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('job', null)->assertJsonPath('queue', []);
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job', null);
        $this->personal($this->operator);
        $this->getJson($path.'/traveler?unit_id='.$id)->assertOk()
            ->assertJsonPath('data.unit.label_confirmed', true)->assertJsonPath('data.units.0.label_confirmed', true);
        $this->get($path.'/labels/zpl?scope=unconfirmed')->assertOk()->assertSee('LABEL-02', false)->assertDontSee('CS-00001', false);
    }

    public function test_material_shortage_allows_backend_launch_but_blocks_the_label_confirmation(): void
    {
        $order = $this->order(label: true, materialQty: 1);
        $this->personal($this->fixture['users']['pmc']);
        $this->postJson($this->path($order).'/units/batch-launch', ['quantity' => 1, 'serials' => ['SHORT-SN']])->assertCreated();
        $headers = $this->terminal($this->stationB);
        $this->failedScan('SHORT-SN', $headers, '缺少');
        $this->assertDatabaseHas('execution_unit_labels', ['serial_no' => 'SHORT-SN', 'workstation_id' => null, 'confirmed_at' => null]);
        $this->assertDatabaseCount('execution_time_runs', 0);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_only_the_scanned_batch_unit_reserves_signed_entry_material(bool $label): void
    {
        $order = $this->order(quantity: 3, label: $label, materialQty: 2);
        $units = app(UnitProductionService::class)->batchLaunch($order, 3, $this->operator, serials: ['SN-1', 'SN-2', 'SN-3']);
        $third = $units->last();
        $this->assertSame('SN-3', $third->psn);
        $this->assertSame(3, DB::table('execution_cards')->where('work_order_id', $order->id)->where('pre_launched', true)->count());
        [$lot, $path] = $this->signEntryMaterial($order, 2);
        $this->personal($this->fixture['users']['receiving']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.lines.0.qty_requested', '6.0000')
            ->assertJsonPath('data.execution_transfers.0.returnable_qty', 2);

        $headers = $this->terminal($this->stationA);
        $cookie = $this->defaultCookies[StationBadgeAccess::COOKIE];
        $this->scan('SN-3', $headers)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.unit', $third->id)->assertJsonPath('job.next.kind', 'material');
        $card = Execution::card($third);
        $this->assertNotNull(DB::table('execution_passes')->where('card_id', $card->id)->value('started_at'));
        if ($label) {
            $this->assertNotNull(DB::table('execution_unit_labels')->where('card_id', $card->id)->value('confirmed_at'));
        }

        // A different operator at the other eligible bench can scan without interrupting SN-3.
        $other = $this->fixture['users']['tester'];
        $other->givePermissionTo(Execution::OPERATE);
        app(StationBadgeAccess::class)->assign($this->admin, $other->id, '70000102');
        $otherHeaders = $this->terminal($this->stationB, $other, '70000102');
        $this->assertSame('工单 '.$order->order_no.' 当前工序缺少已签收物料：'.$this->fixture['material']->code
            .'（版本 A） 缺 2（只需签收本工序当前台所需数量即可开工）。', $this->failedScan('SN-1', $otherHeaders, '缺 2'));
        $this->assertDatabaseMissing('execution_passes', ['card_id' => Execution::card($units->first())->id]);

        $this->withCookie(StationBadgeAccess::COOKIE, $cookie)->postJson('/station-terminal/action', [
            'operation' => (string) Str::uuid(), 'unit' => $third->id, 'step' => 1, 'cycle' => 1, 'release' => $card->release_id,
            'kind' => 'material', 'code' => $lot->lot_number, 'quantity' => 2,
        ], $headers)->assertOk()->assertJsonPath('status', 'material_saved')->assertJsonPath('job.materials.0.installed', 2);
        $this->assertSame('2.0000', $third->components()->installed()->sole()->quantity);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function test_immediate_launch_or_label_claim_reserves_entry_material_before_the_first_pass(bool $label, bool $batch): void
    {
        $order = $this->order(label: $label, materialQty: 1);
        [, $path] = $this->signEntryMaterial($order, 1);
        $unit = $batch ? $this->launch($order, 'SINGLE-1')
            : app(UnitProductionService::class)->launch($order, $label ? '' : 'SINGLE-1', $this->operator,
                $this->stationA->id, $label ? 'SINGLE-1' : null, (string) Str::uuid());
        $card = Execution::card($unit);
        $this->assertSame($batch, (bool) $card->pre_launched);
        $this->personal($this->fixture['users']['receiving']);
        if ($label) {
            $this->getJson($path)->assertOk()->assertJsonPath('data.execution_transfers.0.returnable_qty', 1);
            app(UnitLabelService::class)->confirm($unit, $this->stationA->id, 'SINGLE-1', $this->operator);
            $this->assertDatabaseHas('execution_station_claims', ['card_id' => $card->id, 'released_at' => null, 'finished_at' => null]);
        }
        $this->assertDatabaseMissing('execution_passes', ['card_id' => $card->id]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.execution_transfers.0.returnable_qty', 0);
    }

    public function test_floating_labels_preserve_the_station_foreign_key_and_request_uniqueness(): void
    {
        $columns = collect(Schema::getColumns('execution_unit_labels'))->keyBy('name');
        $indexes = collect(Schema::getIndexes('execution_unit_labels'))->keyBy('name');
        $stationKey = collect(Schema::getForeignKeys('execution_unit_labels'))->firstWhere('columns', ['workstation_id']);
        $this->assertTrue($columns['workstation_id']['nullable']);
        $this->assertTrue($indexes['execution_label_request']['unique']);
        $this->assertSame(['work_order_id', 'request_key'], $indexes['execution_label_request']['columns']);
        $this->assertSame('workstations', $stationKey['foreign_table']);
        $this->assertSame(['id'], $stationKey['foreign_columns']);
    }

    public function test_route_diagnostics_identify_the_ready_step_and_workstation(): void
    {
        $order = $this->order();
        $unit = $this->launch($order, 'FLOW-01');
        $headersC = $this->terminal($this->stationC);
        $message = $this->failedScan($unit->psn, $headersC, '尚未流转到本工位');
        $this->assertStringContainsString('首道装配（贴标工位甲、贴标工位乙）', $message);

        $headersB = $this->terminal($this->stationB);
        $this->scan($unit->psn, $headersB)->assertOk()->assertJsonPath('status', 'started');
        $claimed = app(StationTerminalWork::class)->diagnoseUnitUnavailable($unit, $this->stationA, $this->operator);
        $this->assertStringContainsString('已由工位「贴标工位乙」认领', $claimed);
        $this->travel(2)->seconds();
        $this->scan($unit->psn, $headersB)->assertOk()->assertJsonPath('status', 'completed');
        $this->travel(2)->seconds();
        $message = $this->failedScan($unit->psn, $headersB, '在本工位的工序已完成');
        $this->assertStringContainsString('后道检查（后道工位）', $message);
        $this->failedScan($unit->psn, $this->terminal($this->stationA), '在本工位所属工序已完成');
        $unused = Workstation::factory()->create(['line_id' => $order->line_id, 'is_active' => true]);
        $this->failedScan($unit->psn, $this->terminal($unused), '工艺路线不包含本工位');
        $headersC = $this->terminal($this->stationC);
        $this->scan($unit->psn, $headersC)->assertOk()->assertJsonPath('status', 'started');
        $this->travel(2)->seconds();
        $this->scan($unit->psn, $headersC)->assertOk()->assertJsonPath('status', 'completed');
        $this->travel(2)->seconds();
        $this->assertStringContainsString('后道工位', $this->failedScan($unit->psn, $headersC, '等待 FQC'));
        DB::table('execution_cards')->where('serial_unit_id', $unit->id)->update(['fqc_at' => now()]);
        $this->failedScan($unit->psn, $headersC, '全部工序均已完成');
    }

    public function test_scan_diagnostics_scope_orders_and_hide_foreign_tenant_details(): void
    {
        $line = Line::factory()->create(['name' => '另一条装配线', 'is_active' => true]);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'is_active' => true]);
        $order = $this->order(first: $station, line: $line);
        $this->operator->lines()->attach($line);
        $other = $this->launch($order, 'OTHER-LINE');
        $this->operator->lines()->detach($line);

        $tenant = Tenant::factory()->create();
        $foreignLine = Line::factory()->create(['name' => '租户隔离产线', 'tenant_id' => $tenant->id]);
        $foreignOrder = WorkOrder::factory()->create(['line_id' => $foreignLine->id, 'tenant_id' => $tenant->id, 'order_no' => 'FOREIGN-ORDER']);
        $foreign = SerialUnit::factory()->create(['serial_no' => 'FOREIGN-SN', 'tenant_id' => $tenant->id, 'work_order_id' => $foreignOrder->id]);
        $headers = $this->terminal($this->stationA);
        $this->failedScan('UNKNOWN', $headers, '未找到编号「UNKNOWN」');
        $message = $this->failedScan($other->psn, $headers, $line->name);
        $this->assertStringContainsString($order->order_no, $message);
        $this->assertStringContainsString($this->fixture['line']->name, $message);
        $message = $this->failedScan($foreign->serial_no, $headers, '未找到编号「FOREIGN-SN」');
        $this->assertStringNotContainsString($foreignLine->name, $message);
        $this->assertStringNotContainsString($foreignOrder->order_no, $message);

        $diagnostics = app(StationTerminalWork::class);
        $this->assertStringContainsString('没有产线', $diagnostics->diagnoseUnitUnavailable($other, $station, $this->operator));
        $this->assertSame('未找到匹配的设备。', $diagnostics->diagnoseUnitUnavailable($foreign, $this->stationA, $this->operator));
    }

    #[TestWith([SerialUnit::STATUS_COMPLETED, '已完工'])]
    #[TestWith([SerialUnit::STATUS_SHIPPED, '已发运出库'])]
    #[TestWith([SerialUnit::STATUS_SCRAPPED, '已报废'])]
    #[TestWith([SerialUnit::STATUS_BLOCKED, '质量冻结'])]
    public function test_blocked_and_terminal_status_diagnostics(string $status, string $message): void
    {
        $unit = $this->launch($this->order(), 'STATUS-SN');
        $unit->update(['status' => $status]);
        $this->failedScan($unit->psn, $this->terminal($this->stationA), $message);
    }

    public function test_release_card_order_hold_lot_stop_and_rework_diagnostics(): void
    {
        $order = $this->order();
        $unit = $this->launch($order, 'REWORK-SN');
        $card = Execution::card($unit);
        $withoutCard = SerialUnit::factory()->create(['work_order_id' => $order->id, 'serial_no' => 'NO-CARD']);
        $unreleased = WorkOrder::factory()->create(['line_id' => $order->line_id]);
        $withoutRelease = SerialUnit::factory()->create(['work_order_id' => $unreleased->id, 'serial_no' => 'NO-RELEASE']);
        $headers = $this->terminal($this->stationA);
        $this->failedScan($withoutRelease->serial_no, $headers, '尚未下达生效');
        $this->failedScan($withoutCard->serial_no, $headers, '尚未生成生产流转卡');
        $order->update(['status' => WorkOrder::STATUS_PAUSED]);
        $this->failedScan($unit->psn, $headers, '工单当前暂停作业');
        $order->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $lot = MaterialLot::factory()->create(['material_id' => $this->fixture['material']->id]);
        $stop = DB::table('execution_lot_stops')->insertGetId([
            'material_lot_id' => $lot->id, 'previous_status' => MaterialLot::STATUS_RELEASED,
            'reason' => '质量复核', 'stopped_by' => $this->admin->id, 'stopped_at' => now(),
        ]);
        DB::table('execution_lot_stop_units')->insert([
            'stop_id' => $stop, 'serial_unit_id' => $unit->id, 'status_at_stop' => $unit->status, 'held' => true,
        ]);
        $this->failedScan($unit->psn, $headers, MaterialLotStopService::MESSAGE);
        DB::table('execution_lot_stops')->where('id', $stop)->update(['released_at' => now()]);
        DB::table('execution_reworks')->insert([
            'card_id' => $card->id, 'target_step' => 1, 'test_step' => 2, 'status' => 'open',
            'reason' => '需要复核', 'opened_by' => $this->admin->id, 'created_at' => now(),
        ]);
        $this->scan($unit->psn, $headers)->assertOk()->assertJsonPath('status', 'rework_open');
        $other = $this->terminal($this->stationC);
        $this->failedScan($unit->psn, $other, '返工工序「首道装配」尚未签收');
        DB::table('execution_reworks')->where('card_id', $card->id)->update([
            'status' => 'awaiting_retest', 'claimed_by' => $this->operator->id, 'claimed_at' => now(), 'repaired_at' => now(),
        ]);
        $this->failedScan($unit->psn, $other, '当前处于返工流程（目标工序：首道装配）');
    }

    public function test_unconfirmed_label_and_craft_diagnostics(): void
    {
        $order = $this->order(quantity: 2, label: true);
        $floating = $this->launch($order, 'ANY-BENCH');
        $locked = app(UnitProductionService::class)->batchLaunch($order, 1, $this->operator, $this->stationA->id, ['LOCKED-BENCH'])->sole();
        $this->failedScan($floating->serial_no, $this->terminal($this->stationC), '首道装配（贴标工位甲、贴标工位乙）');
        $headers = $this->terminal($this->stationB);
        $this->failedScan($locked->serial_no, $headers, '已在工位「贴标工位甲」登记贴码');
        $plan = Execution::plan($order->execution_release_id);
        $craft = DB::table('execution_crafts')->insertGetId([
            'tenant_key' => 0, 'name' => '贴标工种', 'created_by' => $this->admin->id, 'created_at' => now(),
        ]);
        $plan['steps'][0]['craft_id'] = $craft;
        DB::table('execution_releases')->where('id', $order->execution_release_id)->update(['plan' => Execution::json($plan)]);
        $this->failedScan($floating->serial_no, $headers, '当前操作员缺少本工位有效资质或工种授权');

        $process = $this->order();
        $noCraft = $this->launch($process, 'PROCESS-CRAFT');
        $plan = Execution::plan($process->execution_release_id);
        $plan['steps'][0]['craft_id'] = $craft;
        DB::table('execution_releases')->where('id', $process->execution_release_id)->update(['plan' => Execution::json($plan)]);
        $this->failedScan($noCraft->psn, $headers, '当前操作员缺少本工位有效资质或工种授权');
    }

    public function test_batch_errors_are_atomic_and_idempotent_replays_return_the_original_result(): void
    {
        $order = $this->order(quantity: 3, label: true);
        $path = $this->path($order).'/units/batch-launch';
        $this->personal($this->operator);
        $this->postJson($path, ['quantity' => 4])->assertUnprocessable()->assertJsonPath(
            'errors.execution.0', '剩余可生成台数不足（当前还可生成 3 台，请求 4 台）。',
        );
        $this->postJson($path, ['quantity' => 2, 'serials' => ['DUPE', 'du pe']])->assertUnprocessable();
        $this->postJson($path, ['quantity' => 2, 'serials' => ['ONE']])->assertUnprocessable();
        $this->postJson($path, ['quantity' => 1, 'station_id' => $this->stationC->id])->assertUnprocessable();

        LotSequence::where('purpose', LotSequence::PURPOSE_UNIT_SERIAL)->delete();
        $this->postJson($path, ['quantity' => 1])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '请配置成品 SN 发号规则，或填写指定的 SN 清单。');
        $this->assertDatabaseCount('execution_cards', 0);

        $header = ['Idempotency-Key' => (string) Str::uuid()];
        $input = ['quantity' => 1, 'serials' => ['FIRST']];
        $issued = $this->postJson($path, $input, $header)->assertCreated()->json();
        $this->postJson($path, $input, $header)->assertCreated()->assertExactJson($issued);
        $this->postJson($path, ['quantity' => 2, 'serials' => ['ROLLBACK', 'FIRST']])->assertUnprocessable();
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'ROLLBACK']);
        $this->assertDatabaseCount('execution_cards', 1);

        $body = ['quantity' => 1, 'request_key' => (string) Str::uuid(), 'serials' => ['SECOND']];
        $next = $this->postJson($path, $body)->assertCreated()->json();
        $this->postJson($path, ['quantity' => 1, 'serials' => ['THIRD']])->assertCreated();
        $unit = SerialUnit::findOrFail($next['data']['unit_ids'][0]);
        $unit->update(['status' => SerialUnit::STATUS_COMPLETED]);
        $this->postJson($path, $body)->assertCreated()->assertExactJson($next);
        $this->getJson($next['data']['label_zpl_url'])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '包含已完工、已发运或已报废的设备，无法批量打印生产标签。');
        $this->assertDatabaseCount('execution_cards', 3);
    }

    public function test_process_serials_print_and_single_launch_retains_the_registered_station(): void
    {
        $this->personal($this->operator);
        $process = $this->order(quantity: 2);
        $path = $this->path($process);
        $issued = $this->postJson($path.'/units/batch-launch', ['quantity' => 1])->assertCreated()
            ->assertJsonPath('data.units.0.psn', 'CP-00001')->assertJsonPath('data.units.0.sn', null);
        $this->get($issued->json('data.label_zpl_url'))->assertOk()->assertSee('CP-00001', false);
        $this->getJson($path.'/traveler')->assertOk()->assertJsonPath('data.units.0.label_confirmed', null);
        $this->getJson($path.'/labels/zpl?scope=unconfirmed')->assertUnprocessable();
        LotSequence::where('purpose', LotSequence::PURPOSE_PROCESS_SERIAL)->delete();
        $this->postJson($path.'/units/batch-launch', ['quantity' => 1])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '请配置过程码发号规则，或填写指定的过程码清单。');

        $order = $this->order(label: true);
        $legacy = $this->postJson($this->path($order).'/units/launch', [
            'station_id' => $this->stationA->id, 'sn' => 'ORIGINAL-LABEL', 'request_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->postJson('/api/mes/v1/orders/units/'.$legacy->json('data.id').'/label-confirm', [
            'station_id' => $this->stationB->id, 'scan' => 'ORIGINAL-LABEL',
        ])->assertUnprocessable()->assertJsonPath('errors.execution.0', '请在登记本台 SN 的贴标工位回扫。');
    }

    public function test_batch_launch_links_an_authorized_scrap_replacement(): void
    {
        $order = $this->order(label: true);
        $scrapped = $this->launch($order, 'SCRAP-ORIGINAL');
        $scrapped->update(['status' => SerialUnit::STATUS_SCRAPPED]);
        $card = Execution::card($scrapped);
        DB::table('execution_scrap_decisions')->insert([
            'original_card_id' => $card->id, 'approval_reference' => 'SCRAP-APPROVAL-01',
            'approved_by_name' => '质量主管', 'approved_on' => today(), 'reason' => '授权补投',
            'created_at' => now(), 'replacement_requested_at' => now(), 'replacement_requested_by' => $this->admin->id,
        ]);

        $this->personal($this->fixture['users']['pmc']);
        $path = $this->path($order);
        $this->getJson($path.'/traveler')->assertOk()->assertJsonPath('data.launch_capacity', 1);
        $issued = $this->postJson($path.'/units/batch-launch', ['quantity' => 1, 'serials' => ['SCRAP-REPLACEMENT']])
            ->assertCreated()->assertJsonPath('data.launch_capacity', 0);
        $replacement = Execution::card(SerialUnit::findOrFail($issued->json('data.unit_ids.0')));
        $this->assertDatabaseHas('execution_scrap_decisions', ['original_card_id' => $card->id, 'replacement_card_id' => $replacement->id]);
        $this->get($path.'/labels/zpl')->assertOk()->assertSee('SCRAP-REPLACEMENT', false)->assertDontSee('SCRAP-ORIGINAL', false);
    }

    public function test_batch_endpoints_require_manage_permission_and_respect_line_tenant_and_unit_scope(): void
    {
        $order = $this->order(label: true);
        $unit = $this->launch($order, 'ORDER-SCOPE');
        $path = $this->path($order);
        $payload = ['quantity' => 1, 'serials' => ['NEW']];
        $this->personal(User::factory()->create(['account_type' => 'user', 'force_password_change' => false]));
        $this->postJson($path.'/units/batch-launch', $payload)->assertForbidden();
        $this->getJson($path.'/labels/zpl')->assertForbidden();
        $this->postJson($path.'/preparations', [
            'release_id' => $order->execution_release_id, 'station_id' => $this->stationA->id, 'action_id' => 'no-access',
        ])->assertNotFound();

        $operatorWithoutLine = User::factory()->operator()->create(['force_password_change' => false]);
        $operatorWithoutLine->givePermissionTo(Execution::OPERATE);
        $foreignActor = User::factory()->operator()->create(['tenant_id' => Tenant::factory()->create()->id, 'force_password_change' => false]);
        $foreignActor->givePermissionTo(Execution::OPERATE);
        foreach ([$operatorWithoutLine, $foreignActor] as $actor) {
            $this->personal($actor);
            $this->postJson($path.'/units/batch-launch', $payload)->assertNotFound();
            $this->getJson($path.'/labels/zpl?unit_ids='.$unit->id)->assertNotFound();
        }

        $this->personal($this->operator);
        $other = $this->launch($this->order(), 'OTHER-ORDER-SCOPE');
        $this->getJson($path.'/labels/zpl?unit_ids='.$unit->id.','.$other->id)->assertNotFound();
        $this->getJson($path.'/labels/zpl?unit_ids=0')->assertUnprocessable();
        $this->getJson($path.'/labels/zpl?unit_ids='.$unit->id.','.$unit->id)->assertOk();
        $template = LabelTemplate::defaultFor(LabelTemplate::TYPE_SERIAL_UNIT);
        $template->update(['fields_config' => ['serial' => true]]);
        $fallback = $this->getJson($path.'/labels/zpl')->assertOk()->getContent();
        $this->assertTrue(str_contains($fallback, '^BQN') || str_contains($fallback, '^BCN'));
        $this->assertSame(['serial' => true], $template->fresh()->fields_config);
    }

    private function signEntryMaterial(WorkOrder $order, int $quantity): array
    {
        $vouchers = app(MaterialVoucherService::class);
        $voucher = $vouchers->ensureReleaseVoucher($order, $this->fixture['users']['pmc']);
        $lot = $this->stockLot('ENTRY-LOT');
        $payload = ['lot' => $lot->lot_number, 'quantity' => $quantity];
        $line = $vouchers->issueLine($voucher, $voucher->lines()->sole(), $payload, $this->fixture['users']['receiving']);
        $vouchers->receiveLine($voucher, $line, $payload, $this->operator);

        return [$lot, '/api/mes/v1/warehouse/vouchers/'.$voucher->id];
    }

    private function order(int $quantity = 1, bool $label = false, bool $preparation = false, int $materialQty = 0, ?Workstation $first = null, ?Line $line = null): WorkOrder
    {
        $firstStations = $first === null ? [$this->stationA->id, $this->stationB->id] : [$first->id];
        $nextStation = $first ?? $this->stationC;
        $firstNumber = $preparation ? 2 : 1;
        $steps = [];
        if ($preparation) {
            $steps[] = $this->step(1, 'preparation', '工单准备', $firstStations, [], [
                ['id' => 'check-tools', 'kind' => WorkOrderPreparation::KIND, 'name' => '检查工装', 'parameters' => ['text' => '检查工装齐套。']],
            ]);
        }
        $actions = $label ? [
            ['id' => 'label', 'kind' => UnitLabelService::KIND, 'name' => '实物回扫', 'parameters' => []],
            ['id' => 'timed', 'kind' => 'timed_operation', 'name' => '登记计时', 'parameters' => []],
            ...($materialQty > 0 ? [['id' => 'material', 'kind' => 'material_bind', 'name' => '绑定物料', 'parameters' => []]] : []),
            ['id' => 'finish', 'kind' => 'finish_step', 'name' => '完工', 'parameters' => []],
        ] : [];
        $steps[] = $this->step($firstNumber, 'first', '首道装配', $firstStations, $preparation ? ['preparation'] : [], $actions);
        $steps[] = $this->step($firstNumber + 1, 'next', '后道检查', [$nextStation->id], ['first']);
        $bom = $materialQty > 0 ? [[
            'id' => $this->fixture['material']->id, 'code' => $this->fixture['material']->code,
            'revision' => 'A', 'qty' => $materialQty, 'step' => $firstNumber,
        ]] : [];
        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->create([
            'line_id' => ($line ?? $this->fixture['line'])->id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => $quantity,
            'process_snapshot' => ['steps' => array_map(fn (array $step) => [
                'step_number' => $step['number'], 'name' => $step['name'], 'workstation_id' => $step['station'],
            ], $steps)],
        ]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(),
            'plan' => Execution::json(['steps' => $steps, 'bom' => $bom, 'fqc' => [], 'version' => 1, 'graph' => ['version' => 1]]),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'status' => WorkOrder::STATUS_ACCEPTED])->saveQuietly();

        return $order;
    }

    private function step(int $number, string $id, string $name, array $stations, array $dependencies, array $actions = []): array
    {
        return [
            'number' => $number, 'id' => $id, 'name' => $name, 'station' => $stations[0], 'stations' => $stations,
            'depends_on' => $dependencies, 'actions' => $actions, 'critical' => false, 'timed' => true,
            'test' => false, 'sop' => false, 'ipqc_every' => 0, 'checks' => [],
        ];
    }

    private function launch(WorkOrder $order, string $identifier): SerialUnit
    {
        return app(UnitProductionService::class)->batchLaunch($order, 1, $this->operator, serials: [$identifier])->sole();
    }

    private function path(WorkOrder $order): string
    {
        return '/api/mes/v1/orders/'.$order->id;
    }

    private function personal(User $actor): void
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'web');
    }

    private function terminal(Workstation $station, ?User $operator = null, string $badge = '70000101'): array
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        DB::table('execution_qualifications')->insertOrIgnore([
            'user_id' => ($operator ?? $this->operator)->id, 'workstation_id' => $station->id,
            'assigned_by' => $this->admin->id, 'approved_by' => $this->admin->id, 'valid_until' => today()->addDay(),
        ]);
        $token = bin2hex(random_bytes(32));
        StationTerminal::create(['workstation_id' => $station->id, 'token_hash' => hash('sha256', $token), 'bound_at' => now()]);
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);
        $session = $this->postJson('/station-terminal/badge', ['revision' => 0, 'intent' => 'auto', 'code' => $badge])
            ->assertOk()->assertJsonPath('status', 'entered')->json('worker.session_id');

        return ['X-Station-Session' => $session];
    }

    private function scan(string $code, array $headers): TestResponse
    {
        return $this->postJson('/station-terminal/scan', ['operation' => (string) Str::uuid(), 'code' => $code], $headers);
    }

    private function failedScan(string $code, array $headers, string $expected): string
    {
        $message = $this->scan($code, $headers)->assertUnprocessable()->json('errors.execution.0');
        $this->assertIsString($message);
        $this->assertStringContainsString($expected, $message);

        return $message;
    }
}
