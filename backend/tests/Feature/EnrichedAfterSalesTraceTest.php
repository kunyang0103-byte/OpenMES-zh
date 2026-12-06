<?php

namespace Tests\Feature;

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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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
        $pallet = Pallet::factory()->shipped()->create(['work_order_id' => $this->order->id, 'pallet_no' => 'PAL-TRACE']);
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
        $customer = Customer::factory()->create(['code' => 'CUSTOMER-TRACE']);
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

    public function test_inspection_photos_are_guarded_with_and_without_the_optional_inspection_schema(): void
    {
        $this->actingAs($this->actor);
        $unit = SerialUnit::factory()->create([
            'work_order_id' => $this->order->id, 'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now(),
        ]);
        $card = $this->card($unit);
        $url = '/api/mes/v1/after-sales/inspection-evidence/';
        if (! Schema::hasTable('execution_inspection_evidences')) {
            $this->getJson($url.'1?serial='.$unit->serial_no)->assertNotFound();
            $this->get('/after-sales?serial='.$unit->serial_no)->assertOk()
                ->assertInertia(fn (Assert $page) => $page->has('trace.process_inspections.inspection_evidences', 0));

            return;
        }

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
            ->where('trace.process_inspections.inspection_evidences.0.download_url', $download)
            ->missing('trace.process_inspections.inspection_evidences.0.path')
            ->where('trace.process_inspections.inspection_signatures.0.signer_name', $this->actor->name));
        $another = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $this->get($url.$id.'?serial='.$another->serial_no)->assertNotFound();
        $this->get($download)->assertOk()->assertContent($bytes);
        Storage::disk('local')->put('inspection/photo.jpg', 'changed');
        $this->get($download)->assertConflict();
    }
}
