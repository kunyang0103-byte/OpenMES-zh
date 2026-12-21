<?php

namespace Tests\Feature;

use App\Enums\PalletStatus;
use App\Models\Batch;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Pallet;
use App\Models\ProductRevision;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EnrichedAfterSalesTraceTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private WorkOrder $order;

    private ProductRevision $revision;

    private int $release;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'force_password_change' => false]);
        $this->actor->assignRole(ShippedUnitTrace::ROLE);
        $this->order = WorkOrder::factory()->create(['tenant_id' => $this->actor->tenant_id]);
        $this->revision = ProductRevision::factory()->create();
        $this->release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $this->order->id, 'product_revision_id' => $this->revision->id, 'version' => 1,
            'plan' => Execution::json(['steps' => []]), 'created_at' => now(),
        ]);
    }

    private function card(SerialUnit $unit): int
    {
        $batch = Batch::factory()->create(['work_order_id' => $this->order->id]);

        return DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $unit->id, 'batch_id' => $batch->id, 'work_order_id' => $this->order->id,
            'release_id' => $this->release, 'ordinal' => $unit->id,
        ]);
    }

    public function test_shipped_unit_trace_contains_the_component_tree_and_execution_evidence(): void
    {
        $tenant = $this->actor->tenant_id;
        $this->actingAs($this->actor);
        $pallet = Pallet::factory()->closed()->create([
            'work_order_id' => $this->order->id,
            'pallet_no' => 'PAL-TRACE',
            'quality_status' => Pallet::QUALITY_PASS,
        ]);
        $pallet->update(['status' => PalletStatus::Shipped->value]);
        $carton = UnitCarton::factory()->closed()->create(['pallet_id' => $pallet->id, 'carton_no' => 'CARTON-TRACE']);
        $shipped = SerialUnit::factory()->create([
            'work_order_id' => $this->order->id, 'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now(),
            'pallet_id' => $pallet->id, 'carton_id' => $carton->id,
        ]);
        $card = $this->card($shipped);
        DB::table('execution_cards')->where('id', $card)->update([
            'fqc_at' => now(), 'fqc_by' => $this->actor->id, 'fqc_results' => Execution::json(['appearance' => true]),
        ]);
        $module = SerialUnit::factory()->create();
        $sourceCard = $this->card($module);
        SerialUnitComponent::create(['serial_unit_id' => $module->id, 'identifier' => 'PAST-PART', 'bound_at' => now()->subDay(), 'unbound_at' => now()]);

        $receipt = StockDocument::factory()->productReceipt()->posted()->create();
        $issue = StockDocument::factory()->posted()->create(['type' => StockDocument::TYPE_PRODUCT_ISSUE, 'warehouse_id' => $receipt->warehouse_id]);
        $bin = ReceivingLocation::create(['warehouse_id' => $receipt->warehouse_id, 'code' => 'FG-TRACE', 'name' => 'Finished stock', 'is_active' => true]);
        $station = Workstation::factory()->create(['line_id' => Line::factory()->create()->id]);
        $preassembly = DB::table('execution_preassembly_batches')->insertGetId([
            'tenant_key' => $tenant, 'request_id' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64), 'code' => 'PREASSEMBLY',
            'work_order_id' => $this->order->id, 'release_id' => $this->release, 'product_revision_id' => $this->revision->id,
            'workstation_id' => $station->id, 'location_id' => $bin->id, 'planned_qty' => 1, 'requires_quality' => false, 'created_by' => $this->actor->id,
        ]);
        $part = DB::table('execution_preassembly_parts')->insertGetId([
            'preassembly_batch_id' => $preassembly, 'source_card_id' => $sourceCard, 'code' => 'MODULE-TRACE',
            'recorded_by' => $this->actor->id, 'recorded_at' => now(),
        ]);
        $reservation = DB::table('execution_preassembly_reservations')->insertGetId([
            'preassembly_batch_id' => $preassembly, 'release_id' => $this->release, 'step_no' => 1, 'feeder_key' => 'module', 'remaining_qty' => 0,
        ]);
        DB::table('execution_preassembly_bindings')->insert([
            'preassembly_part_id' => $part, 'reservation_id' => $reservation, 'card_id' => $card, 'step_no' => 1, 'feeder_key' => 'module',
            'bound_by' => $this->actor->id, 'workstation_id' => $station->id, 'bound_at' => now(),
        ]);
        Customer::factory()->create(['code' => 'CUSTOMER-TRACE', 'name' => 'Archived customer'])->delete();
        $customer = Customer::factory()->create(['code' => 'CUSTOMER-TRACE', 'name' => 'Current customer']);
        $this->order->update(['customer_id' => $customer->id]);
        $sales = DB::table('execution_sales_lines')->insertGetId([
            'tenant_key' => $tenant, 'order_no' => 'SO-TRACE', 'line_no' => '1', 'customer_code' => $customer->code,
            'product_type_id' => $this->revision->product_type_id, 'revision' => $this->revision->revision_code,
            'quantity' => 1, 'active' => true, 'snapshot_at' => now(),
        ]);
        $shipment = Shipment::factory()->confirmed()->create();
        DB::table('execution_stock_units')->insert(['card_id' => $card, 'stock_document_id' => $receipt->id, 'location_id' => $bin->id]);
        DB::table('execution_dispatch_units')->insert(['card_id' => $card, 'shipment_id' => $shipment->id, 'sales_line_id' => $sales, 'issue_document_id' => $issue->id]);
        DB::table('execution_passes')->insert([
            'card_id' => $card, 'step_no' => 1, 'cycle' => 2, 'finished_at' => now(), 'finished_by' => $this->actor->id,
            'checks' => Execution::json(['torque_ok' => true]), 'production_record' => Execution::json(['fields' => ['torque' => '10']]),
        ]);
        DB::table('execution_ipqc')->insert([
            'card_id' => $card, 'step_no' => 1, 'cycle' => 2, 'passed' => true, 'observations' => 'Torque verified',
            'inspector_id' => $this->actor->id, 'created_at' => now(),
        ]);
        DB::table('execution_reworks')->insert([
            'card_id' => $card, 'target_step' => 1, 'test_step' => 2, 'reason' => 'Initial failure', 'status' => 'closed',
            'repair_notes' => 'Adjusted the connector', 'opened_by' => $this->actor->id, 'claimed_by' => $this->actor->id,
            'repaired_at' => now()->subHour(), 'closed_at' => now(), 'created_at' => now()->subHours(2),
        ]);
        $history = $shipped->history()->create([
            'result' => 'pass', 'processed_at' => now(), 'parameters' => [
                'event' => 'test', 'steps' => [['measurements' => [['name' => 'Voltage', 'value' => 12, 'unit' => 'V']]]],
            ],
        ]);
        Storage::fake('local');
        $bytes = 'original test evidence';
        $sha = hash('sha256', $bytes);
        Storage::disk('local')->put('tests/original.txt', $bytes);
        $test = DB::table('execution_tests')->insertGetId([
            'card_id' => $card, 'history_id' => $history->id, 'step_no' => 2, 'cycle' => 2, 'source' => 'file',
            'run_key' => 'RUN-TRACE', 'verdict' => 'pass', 'tested_at' => now(), 'evidence_path' => 'tests/original.txt', 'evidence_sha256' => $sha,
        ]);

        $serial = $shipped->serial_no;
        $this->get('/after-sales?serial='.$serial)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('trace/AfterSales')
                ->where('trace.serial', $serial)
                ->has('trace.materials', 2)
                ->where('trace.materials.0.component_sn', $module->serial_no)
                ->where('trace.material_tree.0.identifier', 'MODULE-TRACE')
                ->where('trace.material_tree.0.children.0.identifier', 'PAST-PART')
                ->where('trace.material_tree.0.children.0.removed', true)
                ->where('trace.process_inspections.passes.0.checks.torque_ok', true)
                ->where('trace.process_inspections.passes.0.action_fields.torque', '10')
                ->where('trace.process_inspections.ipqc.0.observations', 'Torque verified')
                ->where('trace.process_inspections.fqc_by_name', $this->actor->name)
                ->where('trace.process_inspections.fqc_results.appearance', true)
                ->has('trace.process_inspections.inspection_results')
                ->where('trace.tests.0.cycle', 2)
                ->where('trace.tests.0.source', 'file')
                ->where('trace.tests.0.sha256', $sha)
                ->where('trace.tests.0.measurements.0.value', 12)
                ->has('trace.tests.0.evidence')
                ->where('trace.reworks.0.actor_name', $this->actor->name)
                ->has('trace.reworks.0.repaired_at')
                ->has('trace.reworks.0.closed_at')
                ->where('trace.shipment.customer_name', $customer->name)
                ->where('trace.shipment.sales_order_ref', 'SO-TRACE')
                ->where('trace.shipment.receipt_document_no', $receipt->document_no)
                ->where('trace.shipment.issue_document_no', $issue->document_no)
                ->where('trace.shipment.fg_bin_code', $bin->code)
                ->where('trace.shipment.carton_code', $carton->carton_no)
                ->where('trace.shipment.pallet_code', $pallet->pallet_no)
                ->where('trace.shipment.packing_list_available', true)
                ->has('trace.shipment.confirmed_at'));
        $this->get('/after-sales/evidence/'.$test.'?serial='.$serial)->assertOk()->assertContent($bytes);
        $this->get('/after-sales/packing-list?serial='.$serial)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->order->update(['customer_id' => null]);
        $this->get('/after-sales?serial='.$serial)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('trace.shipment.customer_name', $customer->code));
    }

    public function test_test_report_metadata_and_download_require_matching_history_task_and_tenant(): void
    {
        $this->actingAs($this->actor);
        $tenant = $this->actor->tenant_id;
        $foreignTenant = Tenant::factory()->create()->id;
        $unit = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $sibling = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $foreign = SerialUnit::factory()->create(['tenant_id' => $foreignTenant, 'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $card = $this->card($unit);
        $siblingCard = $this->card($sibling);
        $foreignCard = $this->card($foreign);
        $station = Workstation::factory()->create(['line_id' => Line::factory()->create()->id]);
        $tests = [];
        foreach ([
            [$unit, $card, $tenant],
            [$sibling, $card, $tenant],
            [$unit, $siblingCard, $tenant],
            [$unit, $foreignCard, $tenant],
            [$unit, $card, $foreignTenant],
        ] as $index => [$historyUnit, $taskCard, $reportTenant]) {
            $step = $index + 1;
            $task = (string) Str::uuid();
            $runKey = 'RUN-'.$step;
            $bytes = 'Evidence for '.$runKey;
            $history = $historyUnit->history()->create(['result' => 'pass', 'processed_at' => now(), 'parameters' => ['event' => 'test']]);
            DB::table('execution_test_tasks')->insert([
                'id' => $task, 'card_id' => $taskCard, 'step_no' => $step, 'cycle' => 1,
                'workstation_id' => $station->id, 'tester_id' => $this->actor->id, 'opened_at' => now(),
            ]);
            DB::table('execution_test_reports')->insert([
                'tenant_key' => $reportTenant, 'task_id' => $task, 'history_id' => $history->id, 'workstation_id' => $station->id,
                'run_key' => $runKey, 'source' => 'device', 'intake' => 'device', 'filename' => $runKey.'.json', 'sha256' => hash('sha256', $bytes),
                'original_base64' => base64_encode($bytes), 'status' => 'recorded', 'received_by' => $this->actor->id, 'received_at' => now(),
            ]);
            $tests[] = DB::table('execution_tests')->insertGetId([
                'card_id' => $card, 'history_id' => $history->id, 'step_no' => $step, 'cycle' => 1,
                'run_key' => $runKey, 'source' => 'device', 'verdict' => 'pass', 'tested_at' => now()->addSeconds($step), 'evidence_sha256' => hash('sha256', $bytes),
            ]);
        }

        $this->get('/after-sales?serial='.$unit->serial_no)->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('trace.tests', 4)
                ->where('trace.tests.0.filename', 'RUN-1.json')
                ->where('trace.tests.0.sha256', hash('sha256', 'Evidence for RUN-1'))
                ->missing('trace.tests.0.evidence_path')
                ->where('trace.tests.1.filename', null)->where('trace.tests.1.evidence', null)
                ->where('trace.tests.1.sha256', null)
                ->where('trace.tests.2.filename', null)->where('trace.tests.2.evidence', null)
                ->where('trace.tests.2.sha256', null)
                ->where('trace.tests.3.filename', null)->where('trace.tests.3.evidence', null)
                ->where('trace.tests.3.sha256', null));
        $url = '/after-sales/evidence/'.$tests[0].'?serial='.$unit->serial_no;
        $this->get($url)->assertOk()->assertContent('Evidence for RUN-1')->assertHeader('Content-Disposition', 'attachment; filename=RUN-1.json');
        $report = DB::table('execution_test_reports')->where('run_key', 'RUN-1');
        $report->update(['filename' => '../压力测试.txt']);
        $this->get($url)->assertOk()->assertContent('Evidence for RUN-1')
            ->assertHeader('Content-Disposition', 'attachment; filename=test-evidence-'.$tests[0].".txt; filename*=utf-8''".rawurlencode('压力测试.txt'));
        $report->update(['filename' => 'original-without-extension']);
        $this->get($url)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=test-evidence-'.$tests[0].'.bin');
        foreach (array_slice($tests, 1) as $test) {
            $this->get('/after-sales/evidence/'.$test.'?serial='.$unit->serial_no)->assertNotFound();
        }
        foreach ([$sibling, $foreign] as $other) {
            $this->get('/after-sales/evidence/'.$tests[0].'?serial='.$other->serial_no)->assertNotFound();
        }
    }

    public function test_rework_lists_all_live_bad_part_cases_for_the_same_tenant_unit_and_card(): void
    {
        $this->actingAs($this->actor);
        $unit = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $other = SerialUnit::factory()->create();
        $card = $this->card($unit);
        $otherCard = $this->card($other);
        $rework = DB::table('execution_reworks')->insertGetId([
            'card_id' => $card, 'target_step' => 1, 'test_step' => 2, 'reason' => 'Initial failure', 'status' => 'closed', 'opened_by' => $this->actor->id,
        ]);
        $case = ['rework_id' => $rework, 'serial_unit_id' => $unit->id, 'tenant_id' => $unit->tenant_id, 'card_id' => $card,
            'work_order_id' => $this->order->id, 'reported_by' => $this->actor->id, 'reported_at' => now()];
        $first = DB::table('execution_bad_part_cases')->insertGetId([
            ...$case, 'case_no' => 'BP-TRACE-1', 'status' => 'closed', 'defect_reason' => 'Bent pin', 'closed_at' => now(),
            'quarantine_bin_code' => 'QUAR-01',
        ]);
        $second = DB::table('execution_bad_part_cases')->insertGetId([
            ...$case, 'case_no' => 'BP-TRACE-2', 'status' => 'quarantined', 'defect_reason' => 'Split housing',
        ]);
        foreach ([
            ['tenant_id' => Tenant::factory()->create()->id],
            ['serial_unit_id' => $other->id],
            ['card_id' => $otherCard],
            ['deleted_at' => now()],
        ] as $index => $mismatch) {
            DB::table('execution_bad_part_cases')->insert([...$case, ...$mismatch, 'case_no' => 'BP-HIDDEN-'.$index, 'defect_reason' => 'Hidden']);
        }

        $this->get('/after-sales?serial='.$unit->serial_no)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('trace.reworks.0.bad_part_cases', 2)
            ->has('trace.bad_part_cases', 2)
            ->where('trace.reworks.0.bad_part_case.case_no', 'BP-TRACE-1')
            ->where('trace.reworks.0.bad_part_cases.0.id', $first)
            ->where('trace.reworks.0.bad_part_cases.0.status', 'closed')
            ->where('trace.reworks.0.bad_part_cases.0.defect_reason', 'Bent pin')
            ->where('trace.reworks.0.bad_part_cases.0.disposition', '隔离区 QUAR-01 · 换件复检关闭')
            ->where('trace.reworks.0.bad_part_cases.1.id', $second)
            ->where('trace.reworks.0.bad_part_cases.1.status', 'quarantined')
            ->where('trace.reworks.0.bad_part_cases.1.defect_reason', 'Split housing')
            ->where('trace.reworks.0.bad_part_cases.1.disposition', '已入待处理隔离区'));

        Schema::table('execution_bad_part_cases', fn (Blueprint $table) => $table->string('disposition')->nullable());
        DB::table('execution_bad_part_cases')->where('id', $first)->update(['disposition' => '退回供应商']);
        DB::table('execution_bad_part_cases')->where('id', $second)->update(['disposition' => '   ']);
        $this->getJson('/api/mes/v1/after-sales/unit?serial='.$unit->serial_no)->assertOk()
            ->assertJsonPath('data.reworks.0.bad_part_case.disposition', '退回供应商')
            ->assertJsonPath('data.reworks.0.bad_part_cases.1.disposition', '已入待处理隔离区')
            ->assertJsonPath('data.bad_part_cases.0.disposition', '退回供应商')
            ->assertJsonPath('data.bad_part_cases.1.disposition', '已入待处理隔离区');
    }

    public function test_shipped_trace_includes_closed_bad_parts_without_a_rework(): void
    {
        $this->actingAs($this->actor);
        $unit = SerialUnit::factory()->for($this->order)->create(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $card = $this->card($unit);
        $case = ['serial_unit_id' => $unit->id, 'tenant_id' => $unit->tenant_id, 'card_id' => $card,
            'work_order_id' => $this->order->id, 'reported_by' => $this->actor->id, 'reported_at' => now(),
            'status' => 'closed', 'closed_at' => now()->toDateTimeString(), 'defect_reason' => 'Broken connector',
            'replacement_identifier' => 'PRIVATE-REPLACEMENT-SN'];
        $id = DB::table('execution_bad_part_cases')->insertGetId($case + ['case_no' => 'BAD-PART-STANDALONE']);
        DB::table('execution_bad_part_cases')->insert($case + ['case_no' => 'BAD-PART-DELETED', 'deleted_at' => now()]);
        $url = '/api/mes/v1/after-sales/unit?serial='.$unit->serial_no;

        $this->getJson($url)->assertOk()->assertJsonPath('data.reworks', [])->assertJsonCount(1, 'data.bad_part_cases')
            ->assertJsonPath('data.bad_part_cases.0', [
                'id' => $id, 'case_no' => 'BAD-PART-STANDALONE', 'status' => 'closed', 'rework_id' => null,
                'defect_reason' => 'Broken connector', 'quarantine_disposition' => null,
                'closed_at' => \Carbon\CarbonImmutable::parse($case['closed_at'], config('app.timezone'))->toIso8601String(),
                'disposition' => '换件复检关闭', 'reason' => null,
            ]);
    }

    public function test_material_tree_terminates_ancestry_cycles_and_preserves_the_cycle_edge(): void
    {
        $this->actingAs($this->actor);
        $unit = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $child = SerialUnit::factory()->for($this->order)->create();
        SerialUnitComponent::create([
            'serial_unit_id' => $unit->id, 'component_serial_unit_id' => $child->id, 'identifier' => $child->serial_no, 'bound_at' => now(),
        ]);
        $backEdge = [
            'serial_unit_id' => $child->id, 'component_serial_unit_id' => $unit->id, 'identifier' => $unit->serial_no, 'bound_at' => now()->subMinutes(2),
        ];
        // SQLite can represent a legacy active cycle. PostgreSQL permits only the historical reverse binding.
        $postgres = DB::getDriverName() === 'pgsql';
        if ($postgres) {
            $this->assertThrows(fn () => DB::transaction(fn () => SerialUnitComponent::create($backEdge)),
                fn (QueryException $e) => $e->getCode() === '23514' && str_contains($e->getMessage(), 'containment cycle'));
            $backEdge['unbound_at'] = now()->subMinute();
        }
        SerialUnitComponent::create($backEdge);

        $this->get('/after-sales?serial='.$unit->serial_no)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('trace.materials', 2)->has('trace.material_tree', 1)
            ->where('trace.material_tree.0.component_sn', $child->serial_no)
            ->where('trace.material_tree.0.is_subassembly', true)
            ->where('trace.material_tree.0.child_order_no', $this->order->order_no)
            ->where('trace.material_tree.0.children.0.component_sn', $unit->serial_no)
            ->where('trace.material_tree.0.children.0.removed', $postgres)
            ->where('trace.material_tree.0.children.0.children', []));
    }

    public function test_after_sales_pdf_quantity_counts_only_the_authorized_shipped_unit(): void
    {
        $this->actingAs($this->actor);
        $pallet = Pallet::factory()->closed()->create([
            'work_order_id' => $this->order->id,
            'pallet_no' => 'PAL-MIXED',
            'qty' => 3,
            'quality_status' => Pallet::QUALITY_PASS,
        ]);
        $pallet->update(['status' => PalletStatus::Shipped->value]);
        $unit = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now(), 'pallet_id' => $pallet->id]);
        SerialUnit::factory()->create(['pallet_id' => $pallet->id, 'status' => SerialUnit::STATUS_COMPLETED]);
        SerialUnit::factory()->create(['pallet_id' => $pallet->id, 'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $list = null;
        View::composer('packaging.pdf.packing-list', function ($view) use (&$list): void {
            $list = $view->getData()['list'];
        });

        $this->get('/after-sales/packing-list?serial='.$unit->serial_no)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(1, $list['pallet']['qty']);
        $this->assertSame(1, $list['totals']['units']);
        $this->assertSame([$unit->serial_no], array_column($list['loose_units'], 'serial_no'));
    }

    public function test_trace_and_downloads_require_a_shipped_unit_in_the_actors_tenant(): void
    {
        $ours = SerialUnit::factory()->create(['tenant_id' => $this->actor->tenant_id]);
        $theirs = SerialUnit::factory()->create(['tenant_id' => Tenant::factory()->create()->id,
            'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $url = '/api/mes/v1/after-sales/inspection-evidence/1';
        $this->getJson($url.'?serial='.$ours->serial_no)->assertUnauthorized();
        $wrongRole = User::factory()->create(['tenant_id' => $this->actor->tenant_id, 'force_password_change' => false]);
        $this->actingAs($wrongRole)->getJson($url.'?serial='.$ours->serial_no)->assertForbidden();
        $this->actingAs($this->actor)->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('serial');
        foreach ([$ours, $theirs] as $unit) {
            $this->get('/after-sales?serial='.$unit->serial_no)->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('trace', null));
            $this->getJson($url.'?serial='.$unit->serial_no)->assertNotFound();
        }
    }

    public function test_migrated_inspection_rows_are_traced_and_photos_are_guarded(): void
    {
        $this->actingAs($this->actor);
        $unit = SerialUnit::factory()->create([
            'work_order_id' => $this->order->id, 'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now(),
        ]);
        $card = $this->card($unit);
        $url = '/api/mes/v1/after-sales/inspection-evidence/';
        Storage::fake('local');
        $bytes = 'inspection photo';
        $location = ['tenant_id' => $unit->tenant_id, 'serial_unit_id' => $unit->id, 'card_id' => $card, 'step_no' => 1, 'cycle' => 1, 'action_id' => 'appearance'];
        $id = DB::table('execution_inspection_evidences')->insertGetId([
            ...$location, 'item_id' => 'surface', 'disk' => 'local', 'path' => 'inspection/photo.jpg', 'original_name' => 'photo.jpg',
            'mime_type' => 'image/jpeg', 'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'uploaded_at' => now(), 'source' => 'web',
        ]);
        DB::table('execution_inspection_results')->insert([
            ...$location, 'item_id' => 'surface', 'item_label' => 'Surface', 'item_type' => 'text',
            'text_value' => 'Clean', 'required' => true, 'verdict' => 'ok', 'recorded_by' => $this->actor->id, 'recorded_at' => now(),
        ]);
        DB::table('execution_inspection_signatures')->insert([
            ...$location, 'role_type' => 'self', 'role_label' => 'Inspector', 'signer_id' => $this->actor->id, 'method' => 'session',
            'payload_digest' => str_repeat('a', 64), 'signed_at' => now(),
        ]);
        Storage::disk('local')->put('inspection/photo.jpg', $bytes);
        $download = $url.$id.'?serial='.$unit->serial_no;
        $this->get('/after-sales?serial='.$unit->serial_no)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('trace.process_inspections.inspection_results.0.verdict', 'ok')
            ->where('trace.process_inspections.inspection_results.0.text_value', 'Clean')
            ->where('trace.process_inspections.inspection_evidences.0.download_url', $download)
            ->missing('trace.process_inspections.inspection_evidences.0.path')
            ->where('trace.process_inspections.inspection_signatures.0.role_type', 'self')
            ->where('trace.process_inspections.inspection_signatures.0.signer_name', $this->actor->name));
        $another = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $this->get($url.$id.'?serial='.$another->serial_no)->assertNotFound();
        $this->get($download)->assertOk()->assertContent($bytes);
        Storage::disk('local')->put('inspection/photo.jpg', 'changed');
        $this->get($download)->assertConflict();
    }
}
