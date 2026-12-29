<?php

namespace Tests\Feature\Api;

use App\Console\Commands\ImportPurchaseReceivingSnapshot;
use App\Models\Batch;
use App\Models\ExecutionErpSyncRun;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Erp\ErpFinishedOutboundSyncService;
use App\Services\Erp\ErpInboundReceiptSyncService;
use App\Services\Erp\ErpReadSyncService;
use App\Services\Execution\ErpSnapshotStatus;
use App\Services\Execution\Execution;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesBatch3ScheduledErpReadSyncTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const SETTINGS = '/api/mes/v1/settings/erp-sync';

    private const WAREHOUSE = '/api/mes/v1/warehouse/erp';

    private const URL = 'https://feed.example.test/read';

    private int $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 0));
        config(['execution.erp_read_feeds' => [], 'execution.erp_read_tenant' => null, 'execution.erp_read_token' => null]);
        $this->prepareVoucherFixture();
        $this->tenant = $this->fixture['material']->tenant_id;
        config(['execution.erp_snapshot_url' => self::URL, 'execution.erp_sync_enabled' => true]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function cli(array $options = [], int $exit = 0): ExecutionErpSyncRun
    {
        $code = Artisan::call('execution:sync-erp', ['--tenant' => (string) $this->tenant, ...$options]);
        $this->assertSame($exit, $code, Artisan::output());

        return ExecutionErpSyncRun::where('tenant_key', $this->tenant)->latest('id')->firstOrFail();
    }

    private function receipt(string $number = 'IN-1'): array
    {
        return [
            'erp_receipt_no' => $number, 'material_code' => 'CDU-PUMP', 'lot_number' => 'RECEIVED',
            'warehouse_code' => 'CDU-RAW', 'location_code' => 'CDU-R01', 'quantity' => '3.125',
            'material_revision' => 'A', 'unit_of_measure' => '件', 'received_at' => now()->subMinute()->toIso8601String(),
        ];
    }

    private function issueDocument(): StockDocument
    {
        return StockDocument::factory()->posted()->create([
            'type' => StockDocument::TYPE_PRODUCT_ISSUE,
            'warehouse_id' => Warehouse::where('code', 'CDU-FG')->sole()->id,
        ]);
    }

    public function test_unified_get_books_receipts_once_syncs_bins_auto_signs_issues_and_acknowledges_outbound(): void
    {
        $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
        $items = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR);
        $items[0]['requires_line_sign'] = false;
        $bom->update(['materials' => Execution::json($items)]);
        $order = $this->releaseOrder(2);
        $shipment = Shipment::factory()->create(['erp_reference' => 'CDU-SO', 'carrier' => '已录入', 'vehicle_no' => null]);
        $issue = $this->issueDocument();
        $payload = [
            'snapshot_at' => now()->toIso8601String(),
            'sales' => SerialExecutionFixture::snapshot()['sales'],
            'inbound_receipts' => [$this->receipt()],
            'material_lots' => [[
                'material_code' => 'CDU-PUMP', 'lot_number' => 'BALANCE', 'quantity_available' => 5,
                'location_code' => 'CDU-R01', 'revision' => 'A',
            ]],
            'stock_balances' => [['warehouse_code' => 'CDU-RAW', 'material_code' => 'CDU-WRONG', 'quantity' => 7]],
            'material_dispatches' => [[
                'external_reference' => 'ISSUE-1', 'work_order_no' => $order->order_no, 'material_code' => 'CDU-PUMP',
                'lot_number' => 'RECEIVED', 'material_revision' => 'A', 'quantity' => 2, 'unit_of_measure' => '件',
            ]],
            'finished_outbounds' => [[
                'erp_outbound_no' => 'OUT-1', 'shipment_no' => $shipment->shipment_no, 'sales_order_no' => 'CDU-SO',
                'stock_document_no' => $issue->document_no, 'carrier' => '其他物流', 'vehicle_no' => 'V1', 'transport_mode' => 'ltl',
            ]],
        ];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $token = Str::random();
        config(['execution.erp_read_token' => $token]);
        Http::fake([self::URL => Http::response($raw)]);
        $run = $this->cli(['--trigger' => 'schedule', '--sha256' => hash('sha256', $raw), '--strict' => true]);
        $this->assertSame('succeeded', $run->status);
        $this->assertSame('schedule', $run->trigger);
        $this->assertSame(2, $run->summary['inventory']['imported']);
        $this->assertSame(1, $run->summary['receiving']['imported']);
        $this->assertSame(1, $run->summary['finished_outbound']['imported']);
        $this->assertSame(1, $run->summary['material_dispatch']['imported']);
        $this->assertNotNull($run->finished_at);
        $this->assertGreaterThanOrEqual(0, $run->duration_ms);
        $this->assertSame('OUT-1', $shipment->refresh()->erp_outbound_no);
        $this->assertSame('已录入', $shipment->carrier);
        $this->assertSame('V1', $shipment->vehicle_no);
        $this->assertSame('ltl', $shipment->transport_mode);
        $this->assertSame('OUT-1', $issue->refresh()->erp_reference);
        $this->assertNotNull($issue->erp_synced_at);
        $this->assertDatabaseHas('stock_documents', ['erp_reference' => 'IN-1', 'status' => StockDocument::STATUS_POSTED]);
        $this->assertDatabaseHas('execution_transfers', ['erp_external_key' => 'ISSUE-1', 'auto_signed' => true, 'received_qty' => 2]);
        $lot = MaterialLot::where('lot_number', 'BALANCE')->sole();
        $location = ReceivingLocation::where('code', 'CDU-R01')->sole();
        $this->assertSame($location->id, $lot->extra_data['receiving_location_id']);
        $this->assertSame('A', $lot->extra_data['revision']);
        $this->assertSame($location->warehouse_id, $lot->warehouse_id);
        $this->assertDatabaseHas('warehouse_stocks', ['material_lot_id' => null, 'quantity' => 7]);
        $movements = DB::table('stock_movements')->count();

        $replay = $this->cli(['--strict' => true]);
        foreach (['receiving', 'material_dispatch', 'finished_outbound'] as $kind) {
            $this->assertSame(1, $replay->summary[$kind]['skipped']);
        }
        $this->assertSame(2, $replay->summary['inventory']['updated']);
        $this->assertDatabaseCount('execution_erp_inbound_links', 1);
        $this->assertDatabaseCount('execution_erp_outbound_links', 2);
        $this->assertDatabaseCount('stock_documents', 3);
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertDatabaseCount('stock_movements', $movements);
        $this->assertSame(8.125, (float) $this->fixture['material']->refresh()->stock_quantity);
        $this->assertSame(3.125, (float) MaterialLot::where('lot_number', 'RECEIVED')->sole()->quantity_available);
        $this->assertSame(0, Artisan::call('mes:reconcile-inventory', ['--tenant' => $this->tenant]), Artisan::output());
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET' || ! $r->hasHeader('Authorization', 'Bearer '.$token));
    }

    public function test_split_feeds_deduplicate_urls_filter_scopes_and_advance_empty_sources(): void
    {
        $stock = self::URL.'/inventory';
        $out = self::URL.'/out';
        $shared = self::URL.'/shared';
        config(['execution.erp_snapshot_url' => null, 'execution.erp_read_feeds' => [
            'inventory' => $stock, 'finished_outbound' => $out, 'material_dispatch' => $shared, 'receiving' => $shared,
        ]]);
        Http::fake([
            $stock => Http::response(['stock_balances' => [], 'finished_outbounds' => [['invalid' => true]]]),
            $out => Http::response(['snapshot_at' => '2026-12-13T22:00:00Z', 'finished_outbounds' => []]),
            $shared => Http::response(['inbound_receipts' => [$this->receipt()], 'material_dispatches' => []]),
        ]);
        $this->assertTrue(ErpReadSyncService::isScheduleConfigured());
        $this->assertSame(['inventory'], array_keys($this->cli(['--source' => 'inventory'])->summary));
        $this->assertSame('inventory', $this->cli(['--source' => 'stock'])->source_scope);
        $this->assertSame(['finished_outbound'], array_keys($this->cli(['--source' => 'finished_outbound'])->summary));
        $this->assertDatabaseCount('execution_erp_inbound_links', 0);
        $this->assertDatabaseHas('execution_erp_sync_states', ['tenant_key' => $this->tenant,
            'inventory_at' => now()->toDateTimeString(), 'finished_outbound_at' => Carbon::parse('2026-12-13T22:00:00Z')
                ->setTimezone(config('app.timezone'))->toDateTimeString(), 'receiving_at' => null]);
        $run = $this->cli();
        $this->assertSame('succeeded', $run->status);
        $this->assertSame(1, $run->summary['receiving']['imported']);
        $this->assertSame(0, $run->summary['material_dispatch']['received_rows']);
        Http::assertSentCount(6);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === $shared));
        $this->assertCount(3, Http::recorded(fn (Request $r) => $r->url() === $stock));
    }

    public function test_receipt_identity_booked_balances_and_quality_protections_survive_replay(): void
    {
        $service = app(ErpInboundReceiptSyncService::class);
        $row = $this->receipt();
        $trace = [...$this->receipt('TRACE'), 'lot_number' => 'TRACE', 'booked_at_source' => true];
        $report = $service->import([$row, $row, $trace, [...$this->receipt('IN-2'), 'quantity' => 1, 'supplier_lot_no' => 'S'],
            [...$this->receipt('IN-3'), 'booked_at_source' => true]]);
        $this->assertSame([], $report['errors']);
        $this->assertSame(4, $report['imported']);
        $this->assertSame(1, $report['skipped']);
        $this->assertSame($report['results'][0]['stock_document_id'], $report['results'][1]['stock_document_id']);
        $this->assertSame(0.0, (float) MaterialLot::where('lot_number', 'TRACE')->sole()->quantity_available);
        $lot = MaterialLot::where('lot_number', 'RECEIVED')->sole();
        $this->assertSame(7.25, (float) $lot->quantity_received);
        $this->assertSame(4.125, (float) $lot->quantity_available);
        $this->assertSame('S', $lot->supplier_lot_no);
        $bad = $service->import([
            [...$row, 'quantity' => 5], [...$row, 'lot_number' => 'OTHER'],
            [...$this->receipt('BAD'), 'material_revision' => 'B'], [...$this->receipt('BAD'), 'unit_of_measure' => 'kg'],
            [...$this->receipt('BAD'), 'location_code' => 'CDU-F01'], [...$this->receipt('BAD'), 'quantity' => '0.0001'],
        ]);
        $this->assertCount(6, $bad['errors']);
        $this->assertStringContainsString('历史记录不一致', $bad['errors'][0]['message']);
        $this->assertDatabaseCount('stock_documents', 4);
        $this->assertSame(4.125, (float) $this->fixture['material']->refresh()->stock_quantity);
        $this->assertSame(0, Artisan::call('mes:reconcile-inventory'), Artisan::output());
    }

    public function test_inventory_reconciles_valid_lots_once_and_reports_the_original_failed_row(): void
    {
        $lot = ['material_code' => 'CDU-PUMP', 'bin_code' => 'CDU-R01', 'quantity_available' => 3];
        Http::fake([self::URL => Http::response([
            'warehouse_code' => 'CDU-RAW',
            'material_lots' => [
                [...$lot, 'lot_number' => 'BATCH-LOT-1'],
                [...$lot, 'lot_number' => 'BAD-INVALID', 'bin_code' => 'UNKNOWN'],
                [...$lot, 'lot_number' => 'BATCH-LOT-2', 'quantity_available' => 5],
            ],
        ])]);

        $run = $this->cli(['--source' => 'inventory']);
        $counts = $run->summary['inventory'];
        $this->assertSame('partial', $run->status);
        $this->assertSame(3, $counts['received_rows']);
        $this->assertSame(2, $counts['imported'] + $counts['updated']);
        $this->assertSame(1, $counts['errors']);
        $this->assertSame(2, $run->error_samples[0]['row']);
        $this->assertSame('BAD-INVALID', $run->error_samples[0]['ref']);
        $this->assertDatabaseMissing('material_lots', ['lot_number' => 'BAD-INVALID']);
        $material = $this->fixture['material']->refresh();
        $this->assertSame(8.0, (float) $material->stock_quantity);
        $this->assertSame(1, StockMovement::where('material_id', $material->id)
            ->where('source_type', StockMovement::SOURCE_ERP_SYNC)->count());
        $this->assertSame(0, Artisan::call('mes:reconcile-inventory', ['--tenant' => $this->tenant]), Artisan::output());
    }

    public function test_balance_import_errors_keep_source_positions_after_validation_filters_rows(): void
    {
        Http::fake([self::URL => Http::response([
            'warehouse_code' => 'CDU-RAW',
            'stock_balances' => [
                ['material_code' => 'INVALID', 'quantity' => -1],
                ['material_code' => 'UNKNOWN', 'quantity' => 2],
                ['material_code' => 'CDU-PUMP', 'quantity' => 3],
            ],
        ])]);

        $run = $this->cli(['--source' => 'inventory']);
        $this->assertSame('partial', $run->status);
        $this->assertSame(2, $run->summary['inventory']['errors']);
        $this->assertSame([1, 2], array_column($run->error_samples, 'row'));
        $this->assertSame(['INVALID', 'UNKNOWN'], array_column($run->error_samples, 'ref'));
        $this->assertSame(3.0, (float) $this->fixture['material']->refresh()->stock_quantity);
    }

    public function test_partial_run_preserves_protected_lots_limits_samples_and_supports_strict_cli(): void
    {
        $held = $this->stockLot('HELD');
        $quarantine = $this->stockLot('QUARANTINE');
        $quarantine->update(['status' => MaterialLot::STATUS_QUARANTINE]);
        app(MaterialLotStopService::class)->stop($held, '质量复核', $this->fixture['users']['quality']);
        $row = ['material_code' => 'CDU-PUMP', 'warehouse_code' => 'CDU-RAW', 'quantity_available' => 6, 'status' => 'released'];
        $bad = [...$row, 'lot_number' => self::URL, 'location_code' => self::URL];
        Http::fake([self::URL => Http::response([
            'material_lots' => [
                [...$row, 'lot_number' => 'HELD', 'status' => MaterialLot::STATUS_CONSUMED],
                [...$row, 'lot_number' => 'QUARANTINE', 'bin_code' => 'CDU-R01'],
                [...$row, 'lot_number' => 'WRONG-BIN', 'location_code' => 'CDU-F01'],
                ...array_fill(0, 51, $bad),
            ],
            'inbound_receipts' => [[...$this->receipt(), 'lot_number' => 'HELD'], [...$this->receipt(), 'lot_number' => 'QUARANTINE']],
        ])]);
        $admin = User::factory()->admin()->create(['tenant_id' => $this->tenant]);
        $this->actingAs($admin)->postJson(self::SETTINGS.'/trigger')->assertOk()
            ->assertJsonPath('data.status', 'partial')->assertJsonPath('data.summary.inventory.updated', 2)
            ->assertJsonPath('data.summary.inventory.errors', 52)->assertJsonPath('data.summary.receiving.errors', 2)
            ->assertJsonCount(50, 'data.error_samples')->assertDontSee('feed.example.test');
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $held->refresh()->status);
        $this->assertTrue(MaterialLotStopService::isStopped($held->id));
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $quarantine->refresh()->status);
        $this->assertSame('A', $quarantine->extra_data['revision']);
        $this->assertSame(ReceivingLocation::where('code', 'CDU-R01')->value('id'), $quarantine->extra_data['receiving_location_id']);
        $this->assertDatabaseMissing('material_lots', ['lot_number' => 'WRONG-BIN']);
        $this->assertDatabaseCount('execution_erp_inbound_links', 0);
        $this->assertSame('partial', $this->cli()->status);
        $run = $this->cli(['--strict' => true], 1);
        $this->assertSame('partial', $run->status);
        $this->assertStringNotContainsString('feed.example.test', $run->toJson());
        $this->assertSame('failed', $this->cli(['--source' => 'receiving'], 1)->status);
    }

    public function test_outbound_by_serial_locks_all_targets_and_refuses_conflicts_and_ambiguous_orders(): void
    {
        $order = $this->releaseOrder(2);
        $one = Shipment::factory()->create(['erp_reference' => 'CDU-SO']);
        $two = Shipment::factory()->create(['erp_reference' => 'CDU-SO']);
        $doc = $this->issueDocument();
        $twoIssue = $this->issueDocument();
        $this->dispatchUnit($order, $one, $doc, 1);
        $this->dispatchUnit($order, $two, $twoIssue, 2);
        $service = app(ErpFinishedOutboundSyncService::class);
        $row = ['erp_outbound_no' => 'OUT-1', 'serials' => ['SN-1', 'SN-1']];
        $report = $service->import([
            [...$row, 'serials' => ['SN-1', 'SN-2']], [...$row, 'serials' => ['SN-1', 'UNKNOWN']],
            ['erp_outbound_no' => 'OUT-1', 'sales_order_no' => 'CDU-SO'],
            [...$row, 'shipment_no' => $one->shipment_no, 'sales_order_no' => 'MISMATCH'],
            [...$row, 'stock_document_no' => 'UNKNOWN'], ['erp_outbound_no' => 'OUT-1'],
        ]);
        $this->assertCount(6, $report['errors']);
        $this->assertStringContainsString('跨越多张', $report['errors'][0]['message']);

        $mismatch = ['erp_outbound_no' => 'OUT-MISMATCH', 'shipment_no' => $one->shipment_no, 'stock_document_no' => $twoIssue->document_no];
        $report = $service->import([
            $mismatch,
            [...$mismatch, 'shipment_no' => Shipment::factory()->create()->shipment_no],
            [...$mismatch, 'stock_document_no' => $this->issueDocument()->document_no],
        ]);
        $this->assertSame(array_fill(0, 3, '指定的成品出库单不属于该发运单。'), array_column($report['errors'], 'message'));
        $this->assertNull($one->refresh()->erp_outbound_no);
        $this->assertNull($doc->refresh()->erp_reference);
        $this->assertNull($twoIssue->refresh()->erp_reference);
        $this->assertNull($twoIssue->erp_synced_at);
        $this->assertDatabaseCount('execution_erp_outbound_links', 0);

        $doc->update(['erp_synced_at' => now(), 'erp_reference' => 'OTHER']);
        $this->assertCount(1, $service->import([$row])['errors']);
        $this->assertNull($one->refresh()->erp_outbound_no);
        $doc->update(['erp_synced_at' => null]);
        $report = $service->import([$row, [...$row, 'stock_document_no' => $doc->document_no], [...$row, 'erp_outbound_no' => 'OUT-2']]);
        $this->assertSame(1, $report['imported']);
        $this->assertSame(1, $report['skipped']);
        $this->assertCount(1, $report['errors']);
        $this->assertSame([$doc->id], $report['results'][0]['stock_document_ids']);
        $this->assertSame('OUT-1', $doc->refresh()->erp_reference);
        $this->assertSame('OUT-1', $one->refresh()->erp_outbound_no);
        $this->assertNull($two->refresh()->erp_outbound_no);
        $this->assertDatabaseCount('execution_erp_outbound_links', 2);
        $doc->update(['erp_synced_at' => null, 'erp_reference' => null]);
        $conflict = ['erp_outbound_no' => 'OUT-3', 'stock_document_no' => $doc->document_no];
        $this->assertCount(1, $service->import([$conflict])['errors']);
        $this->assertNull($doc->refresh()->erp_reference);
    }

    private function dispatchUnit(WorkOrder $order, Shipment $shipment, StockDocument $issue, int $ordinal): void
    {
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id,
            'psn' => "PSN-$ordinal", 'serial_no' => "SN-$ordinal", 'status' => SerialUnit::STATUS_SHIPPED]);
        $card = DB::table('execution_cards')->insertGetId([
            'work_order_id' => $order->id, 'release_id' => $order->execution_release_id, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => $ordinal, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('execution_dispatch_units')->insert([
            'shipment_id' => $shipment->id, 'card_id' => $card, 'issue_document_id' => $issue->id,
            'sales_line_id' => DB::table('execution_sales_lines')->where('tenant_key', $this->tenant)
                ->where('order_no', 'CDU-SO')->where('line_no', '10')->value('id'),
        ]);
    }

    public function test_snapshot_failure_rolls_back_all_master_data_and_prevents_operational_writes(): void
    {
        $before = DB::table('execution_erp_sync_states')->sole();
        $payload = SerialExecutionFixture::snapshot();
        $payload['snapshot_at'] = now()->toIso8601String();
        $payload['lines'][0]['ordered_qty'] = 123;
        $payload['boms'][0]['materials'][0]['qty'] = 9;
        $payload['inbound_receipts'] = [$this->receipt()];
        Http::fakeSequence()->push($payload)
            ->push(['snapshot_at' => '2025-01-01T00:00:00Z', 'sales' => $payload['sales']])
            ->push(['snapshot_at' => now()->toIso8601String(), 'locations' => $payload['locations']])
            ->push(['sales' => $payload['sales']])
            ->push(['inbound_receipts' => [$this->receipt()]]);
        $this->assertSame('failed', $this->cli([], 1)->status);
        $this->assertDatabaseHas('purchase_order_lines', ['ordered_qty' => 100]);
        $this->assertStringContainsString('早于', $this->cli([], 1)->error_message);
        $this->assertSame('快照没有业务记录。', $this->cli([], 1)->error_message);
        $this->assertSame('failed', $this->cli([], 1)->status);
        $this->assertSame('快照摘要不符。', $this->cli(['--sha256' => str_repeat('0', 64)], 1)->error_message);
        $this->assertDatabaseCount('execution_erp_inbound_links', 0);
        $after = DB::table('execution_erp_sync_states')->sole();
        $this->assertSame($before->sha256, $after->sha256);
        $this->assertSame($before->purchase_at, $after->purchase_at);
        $this->assertSame($before->last_success_at, $after->last_success_at);
        $this->assertNotNull($after->failed_at);
    }

    public function test_scheduler_respects_configured_interval_tenant_trigger_and_overlap_guard(): void
    {
        foreach ([-5 => '* * * * *', 1 => '* * * * *', 5 => '*/5 * * * *', 15 => '*/15 * * * *', 60 => '0 * * * *', 90 => '0 * * * *'] as $minutes => $expected) {
            $this->assertSame($expected, ErpReadSyncService::cronExpression($minutes));
        }
        config(['execution.erp_read_tenant' => $this->tenant, 'execution.erp_sync_interval_minutes' => 15]);
        require base_path('routes/console.php');
        $event = collect(Schedule::events())->last(fn ($event) => str_contains((string) $event->command, 'execution:sync-erp'));
        $this->assertNotNull($event);
        $this->assertStringContainsString('--trigger=schedule', str_replace(["'", '"'], '', $event->command));
        $this->assertStringContainsString('--tenant='.$this->tenant, str_replace(["'", '"'], '', $event->command));
        $this->assertSame('*/15 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
        config(['execution.erp_sync_enabled' => false]);
        $this->assertFalse(ErpReadSyncService::isScheduleConfigured());
        $this->assertTrue(ErpReadSyncService::isConfigured());
        config(['execution.erp_sync_enabled' => true, 'execution.erp_snapshot_url' => null]);
        $this->assertFalse(ErpReadSyncService::isScheduleConfigured());
    }

    public function test_manual_trigger_permissions_validation_busy_lock_and_tenant_scoped_reads(): void
    {
        $paths = [self::SETTINGS.'/trigger', self::WAREHOUSE.'/sync'];
        Http::fake([self::URL => Http::response(['inbound_receipts' => [$this->receipt()]])]);
        foreach ($paths as $path) {
            $this->postJson($path)->assertUnauthorized();
        }
        foreach (['operator', 'receiving'] as $role) {
            foreach ($paths as $path) {
                $this->useFixtureRole($role)->postJson($path)->assertForbidden();
            }
        }
        $admin = User::factory()->admin()->create(['tenant_id' => $this->tenant]);
        Role::findOrCreate('Warehouse Manager', 'web');
        $manager = User::factory()->create(['tenant_id' => $this->tenant])->assignRole('Warehouse Manager');
        $this->fixture['users'] += ['admin' => $admin, 'manager' => $manager];
        $this->useFixtureRole('admin');
        $lock = Cache::lock("erp-read-sync:{$this->tenant}", 120);
        $this->assertTrue($lock->get());
        try {
            foreach ($paths as $path) {
                $this->postJson($path, ['source' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('source');
                $this->postJson($path, ['tenant_id' => $this->tenant + 1])->assertUnprocessable();
                $this->postJson($path)->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
            }
        } finally {
            $lock->release();
        }
        $this->assertDatabaseCount('execution_erp_sync_runs', 1);
        Http::assertNothingSent();
        $id = $this->postJson($paths[0], ['source' => 'receiving'])->assertOk()
            ->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.trigger', 'manual')
            ->assertJsonPath('data.triggered_by', $admin->id)->json('data.id');
        $this->getJson(self::SETTINGS."/jobs/$id")->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonCount(7, 'data.sources')
            ->assertJsonPath('data.sources.receiving.condition', 'fresh')->assertJsonPath('data.latest_job.id', $id);
        $this->useFixtureRole('manager')->postJson($paths[0])->assertForbidden();
        $second = $this->postJson($paths[1])->assertOk()->assertJsonPath('data.summary.receiving.skipped', 1)->json('data.id');
        $this->getJson(self::WAREHOUSE."/sync-runs/$second")->assertOk()->assertJsonPath('data.triggered_by', $manager->id);
        $this->getJson(self::WAREHOUSE.'/reconciliation')->assertOk()->assertJsonCount(7, 'data.erp_sync.sources')
            ->assertJsonPath('data.erp_sync.sources.4.condition', 'current')->assertJsonPath('data.erp_sync.latest_job.id', $second);
        $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE."/sync-runs/$id")->assertOk();
        $this->useFixtureRole('operator')->getJson(self::WAREHOUSE."/sync-runs/$id")->assertForbidden();

        $other = Tenant::factory()->create();
        app(TenantContext::class)->set($other->id);
        $this->fixture['users']['other'] = User::factory()->admin()->create(['tenant_id' => $other->id]);
        $this->useFixtureRole('other')->getJson(self::SETTINGS."/jobs/$id")->assertNotFound();
        $this->getJson(self::WAREHOUSE."/sync-runs/$second")->assertNotFound();
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('data.latest_job', null)->assertJsonCount(0, 'data.recent_runs');
        $this->postJson($paths[0])->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertDatabaseCount('execution_erp_inbound_links', 1);
    }

    public function test_http_outage_preserves_active_sources_and_never_exposes_configuration_or_upstream_errors(): void
    {
        $before = DB::table('execution_erp_sync_states')->sole();
        $secret = Str::random(32);
        $tenantLabel = Str::random(24);
        config(['execution.erp_read_token' => $secret, 'execution.erp_read_tenant' => $tenantLabel]);
        Http::fake([self::URL => Http::response(self::URL.$secret.$tenantLabel, 503)]);
        $failed = $this->cli([], 1);
        $this->assertStringContainsString('HTTP 503', $failed->error_message);
        $after = DB::table('execution_erp_sync_states')->sole();
        $this->assertSame($before->sha256, $after->sha256);
        foreach (['purchase_at', 'bom_at', 'sales_at', 'last_success_at'] as $key) {
            $this->assertSame($before->$key, $after->$key);
        }
        $this->assertSame($failed->id, $after->last_run_id);
        $this->assertNotNull($after->failed_at);
        $this->assertSame('unavailable', app(ErpSnapshotStatus::class)->warning($this->tenant, 'purchase')['condition']);
        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant]));
        $manual = $this->postJson(self::SETTINGS.'/trigger')->assertOk()->assertJsonPath('data.status', 'failed');
        $id = $manual->json('data.id');
        $responses = [
            $manual, $this->getJson(self::SETTINGS."/jobs/$id"), $this->getJson(self::WAREHOUSE."/sync-runs/$id"),
            $this->getJson(self::SETTINGS)->assertJsonPath('data.configured', true),
            $this->getJson(self::WAREHOUSE.'/reconciliation')->assertJsonPath('data.erp_sync.configured', true),
        ];
        foreach ($responses as $response) {
            $response->assertOk()->assertDontSee('feed.example.test')->assertDontSee($secret)->assertDontSee($tenantLabel);
        }
        $stored = ExecutionErpSyncRun::all()->toJson().json_encode($after).Artisan::output();
        foreach (['feed.example.test', $secret, $tenantLabel] as $private) {
            $this->assertStringNotContainsString($private, $stored);
        }
    }

    public function test_invalid_sources_rejected_before_get_and_unconfigured_manual_trigger_returns_validation_error(): void
    {
        Http::fake();
        foreach (['http://feed.example.test/read', 'https://user@feed.example.test/read', 'file:///snapshot'] as $url) {
            config(['execution.erp_snapshot_url' => $url]);
            $this->assertSame('failed', $this->cli([], 1)->status);
        }
        Http::assertNothingSent();
        config(['execution.erp_snapshot_url' => null]);
        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant]));
        $this->postJson(self::SETTINGS.'/trigger')->assertUnprocessable();
        $this->postJson(self::WAREHOUSE.'/sync')->assertUnprocessable();
        $this->assertDatabaseCount('execution_erp_sync_runs', 4);
    }

    public function test_local_export_digest_and_scope_and_invalid_arguments_do_not_contact_upstream(): void
    {
        Http::fake();
        config(['execution.erp_snapshot_url' => null]);
        $raw = json_encode([
            'inbound_receipts' => [$this->receipt()],
            'finished_outbounds' => [['erp_outbound_no' => 'INVALID']],
        ], JSON_THROW_ON_ERROR);
        $stream = tmpfile();
        try {
            fwrite($stream, $raw);
            $file = stream_get_meta_data($stream)['uri'];
            $run = $this->cli(['file' => $file, '--source' => 'receiving', '--sha256' => strtoupper(hash('sha256', $raw))]);
            $this->assertSame('succeeded', $run->status);
            $this->assertSame(['receiving'], array_keys($run->summary));
            $this->assertSame(hash('sha256', $raw), $run->sha256);
            $this->assertSame('failed', $this->cli(['file' => $file, '--sha256' => str_repeat('0', 64)], 1)->status);
            foreach ([['--source' => 'other'], ['--tenant' => '999999999'], ['--trigger' => 'other']] as $invalid) {
                $this->assertSame(1, Artisan::call('execution:sync-erp', ['file' => $file, ...$invalid]));
            }
        } finally {
            fclose($stream);
        }
        $this->assertDatabaseCount('execution_erp_sync_runs', 3);
        Http::assertNothingSent();
    }

    public function test_redirects_and_transport_exceptions_do_not_expose_addresses_or_commit_prior_feeds(): void
    {
        $split = self::URL.'/dispatch';
        config(['execution.erp_read_feeds' => ['material_dispatch' => $split]]);
        Http::fake([
            self::URL => Http::response(['inbound_receipts' => [$this->receipt()]]),
            $split => Http::response('', 302, ['Location' => self::URL.'/redirected']),
        ]);
        $this->assertStringContainsString('HTTP 302', $this->cli([], 1)->error_message);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('execution_erp_inbound_links', 0);
        Http::swap(new Factory);
        Http::fake([self::URL => Http::failedConnection()]);
        $run = $this->cli([], 1);
        $this->assertStringContainsString('连接失败或超时', $run->error_message);
        $this->assertStringNotContainsString('feed.example.test', $run->toJson().Artisan::output());
        $this->assertDatabaseCount('execution_erp_inbound_links', 0);
    }

    public function test_equal_urls_across_unified_and_split_feeds_run_once_and_recent_history_is_bounded(): void
    {
        config(['execution.erp_read_feeds' => ['inventory' => self::URL, 'finished_outbound' => self::URL]]);
        Http::fake([self::URL => Http::response(['material_lots' => [], 'finished_outbounds' => []])]);
        for ($index = 0; $index < 11; $index++) {
            $latest = $this->cli();
        }
        Http::assertSentCount(11);
        $this->assertSame('succeeded', $latest->status);
        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant]));
        foreach ([self::SETTINGS => 'data', self::WAREHOUSE.'/reconciliation' => 'data.erp_sync'] as $path => $root) {
            $this->getJson($path)->assertOk()->assertJsonCount(10, "$root.recent_runs")
                ->assertJsonPath("$root.latest_job.id", $latest->id)->assertJsonPath("$root.recent_runs.0.id", $latest->id)
                ->assertJsonMissingPath("$root.recent_runs.0.error_samples");
        }
    }

    public function test_operational_importers_require_explicit_tenant_context(): void
    {
        app(TenantContext::class)->clear();
        foreach ([ErpInboundReceiptSyncService::class, ErpFinishedOutboundSyncService::class] as $class) {
            try {
                app($class)->import([]);
                $this->fail('缺少租户上下文时不能导入。');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_shanghai_plant_time_is_monotonic_for_purchase_inventory_and_operational_events(): void
    {
        $original = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Shanghai']);
        date_default_timezone_set('Asia/Shanghai');
        try {
            $snapshot = SerialExecutionFixture::snapshot();
            $snapshot['snapshot_at'] = '2026-12-14T02:00:00Z';
            $snapshot['stock_balances'] = [['warehouse_code' => 'CDU-RAW', 'material_code' => 'CDU-WRONG', 'quantity' => 12]];
            $snapshot['inbound_receipts'] = [[...$this->receipt(), 'received_at' => '2026-12-14T01:55:00Z']];
            $doc = $this->issueDocument();
            $snapshot['finished_outbounds'] = [['erp_outbound_no' => 'OUT-SH', 'stock_document_no' => $doc->document_no,
                'outbound_at' => '2026-12-14T01:56:00Z']];
            Http::fake([self::URL => Http::sequence()->push($snapshot)
                ->push(['snapshot_at' => '2026-12-14 09:59:59', 'stock_balances' => [[...$snapshot['stock_balances'][0], 'quantity' => 999]]])]);
            $run = $this->cli();
            $this->assertSame('succeeded', $run->status, $run->error_message ?? '');
            $this->assertSame('2026-12-14 10:00:00', $run->snapshot_at->toDateTimeString());
            $this->assertDatabaseHas('purchase_order_lines', ['order_no' => 'CDU-PO', 'snapshot_at' => '2026-12-14 10:00:00']);
            $this->assertDatabaseHas('execution_erp_inbound_links', ['erp_receipt_no' => 'IN-1', 'received_at' => '2026-12-14 09:55:00']);
            $this->assertSame('2026-12-14 09:56:00', $doc->refresh()->erp_synced_at->toDateTimeString());
            $state = DB::table('execution_erp_sync_states')->where('tenant_key', $this->tenant)->sole();
            $this->assertSame('2026-12-14 10:00:00', $state->sales_at);
            $this->assertSame('2026-12-14T10:00:00+08:00', app(ErpSnapshotStatus::class)->source($this->tenant, 'purchase', $state)['snapshotAt']);
            $purchase = app(ImportPurchaseReceivingSnapshot::class);
            $purchase->importData(['snapshot_at' => '2026-12-14 10:00:00', 'lines' => $snapshot['lines']], $this->tenant);
            $this->assertThrows(fn () => $purchase->importData(['snapshot_at' => '2026-12-14T09:59:59+08:00',
                'lines' => $snapshot['lines']], $this->tenant), \DomainException::class);
            $this->assertSame('failed', $this->cli([], 1)->status);
            $this->assertDatabaseMissing('warehouse_stocks', ['quantity' => 999]);
        } finally {
            date_default_timezone_set($original);
        }
    }

    public function test_receiving_rejects_cross_warehouse_splits_quarantine_and_expired_lots_atomically(): void
    {
        $other = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $this->tenant]);
        $service = app(ErpInboundReceiptSyncService::class);
        $good = [...$this->receipt(), 'expiry_date' => today()->toDateString()];
        $report = $service->import([$good, $good,
            [...$this->receipt('SPLIT'), 'warehouse_code' => $other->code, 'location_code' => null],
            [...$this->receipt('QUAR'), 'location_code' => 'QUAR-01', 'lot_number' => 'QUAR'],
            [...$this->receipt('FG'), 'warehouse_code' => 'CDU-FG', 'location_code' => null],
            [...$this->receipt('OLD'), 'expiry_date' => today()->subDay()->toDateString(), 'lot_number' => 'OLD'],
        ]);
        $this->assertSame(1, $report['imported']);
        $this->assertSame(1, $report['skipped']);
        $this->assertCount(4, $report['errors']);
        $lot = MaterialLot::where('lot_number', 'RECEIVED')->sole();
        $lot->update(['expiry_date' => today()->subDay()]);
        $this->assertCount(1, $service->import([$this->receipt('EXPIRED')])['errors']);
        $this->assertSame('3.1250', $lot->refresh()->quantity_available);
        $this->assertDatabaseCount('execution_erp_inbound_links', 1);
        $this->assertDatabaseCount('stock_documents', 1);
        $doc = StockDocument::sole();
        $this->assertThrows(fn () => app(StockDocumentService::class)->cancel($doc), ValidationException::class);
        $this->assertTrue($doc->refresh()->isPosted());
        $this->assertDatabaseMissing('warehouse_stocks', ['warehouse_id' => $other->id, 'material_lot_id' => $lot->id]);
    }

    public function test_planned_shipment_with_reserved_cards_must_be_cancelled_before_deletion(): void
    {
        $order = $this->releaseOrder(1);
        $shipment = Shipment::factory()->create();
        $this->dispatchUnit($order, $shipment, $this->issueDocument(), 1);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant]), 'web')
            ->delete('/admin/shipments/'.$shipment->id)->assertSessionHas('error');
        $this->assertNotSoftDeleted($shipment);
        $this->assertDatabaseHas('execution_dispatch_units', ['shipment_id' => $shipment->id]);

        $dispatch = DB::table('execution_dispatch_units')->where('shipment_id', $shipment->id)->sole();
        DB::table('execution_dispatch_units')->where('id', $dispatch->id)->update(['issue_document_id' => null]);
        SerialUnit::where('serial_no', 'SN-1')->update(['status' => SerialUnit::STATUS_COMPLETED]);
        $receipt = StockDocument::factory()->posted()->create([
            'type' => StockDocument::TYPE_PRODUCT_RECEIPT,
            'warehouse_id' => Warehouse::where('code', 'CDU-FG')->sole()->id,
        ]);
        DB::table('execution_stock_units')->insert([
            'card_id' => $dispatch->card_id, 'stock_document_id' => $receipt->id,
            'location_id' => ReceivingLocation::where('code', 'CDU-F01')->sole()->id,
        ]);
        $this->assertThrows(fn () => app(StockDocumentService::class)->cancel($receipt),
            fn (ValidationException $e) => str_contains($e->getMessage(), '关联发运单'));
        $this->assertTrue($receipt->refresh()->isPosted());
        $this->assertDatabaseHas('execution_stock_units', ['card_id' => $dispatch->card_id]);
    }
}
