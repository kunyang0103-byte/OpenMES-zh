<?php

namespace Tests\Feature\Api;

use App\Enums\ApiScope;
use App\Models\ApiKey;
use App\Models\ExecutionErpSyncRun;
use App\Models\MaterialLot;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Erp\ErpReadSyncService;
use App\Services\Execution\LotSerialRegistry;
use App\Support\TenantContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class ErpDispatchReadSyncAndMissingSnTest extends TestCase
{
    use StationExecutionFixture {
        setUp as private setUpStation;
    }

    private const WAREHOUSE = '/api/mes/v1/warehouse/erp';

    private const SETTINGS = '/api/mes/v1/settings/erp-sync';

    private const IMPORT = '/api/v1/erp/material-dispatches/import';

    private const SOURCE = 'https://erp.example.test/dispatches';

    private const COMMAND = 'execution:push-erp-dispatches';

    protected function setUp(): void
    {
        $this->setUpStation();
        config([
            'execution.erp_snapshot_url' => null, 'execution.erp_dispatch_read_file' => null,
            'execution.erp_read_feeds' => ['material_dispatch' => self::SOURCE],
            'execution.erp_read_allowed_http_hosts' => [], 'execution.erp_read_token' => null,
            'execution.erp_read_tenant' => $this->admin->tenant_id, 'execution.erp_sync_enabled' => true,
            'execution.erp_dispatch_push_url' => null, 'execution.erp_dispatch_push_api_key' => null,
            'execution.erp_dispatch_push_token' => null,
        ]);
        Http::preventStrayRequests();
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $this->fixture['users']['admin'] = $this->admin;
    }

    private function dispatchRow(): array
    {
        $order = $this->createOrder($this->assemblyDesign(), 5);

        return [
            'work_order_no' => $order->order_no, 'external_reference' => 'ISSUE-1', 'lot_number' => 'ISSUED',
            'material_code' => $this->fixture['material']->code, 'material_revision' => 'A', 'quantity' => 3,
        ];
    }

    public function test_only_dispatch_feed_creates_a_consumed_lot_and_both_detail_routes_recompute_the_deficit(): void
    {
        $row = $this->dispatchRow() + ['serials' => ['PART-1']];
        Http::fake([self::SOURCE => Http::response([$row])]);
        $this->useFixtureRole('admin');
        foreach ([self::WAREHOUSE.'/reconciliation' => 'data.erp_sync', self::SETTINGS.'/status' => 'data'] as $url => $root) {
            $this->getJson($url)->assertOk()->assertJsonPath("$root.configured", true)
                ->assertJsonPath("$root.configured_feeds.unified", false)
                ->assertJsonPath("$root.configured_feeds.material_dispatch", true)
                ->assertJsonPath("$root.available_scopes", ['all', 'material_dispatch'])->assertDontSee('erp.example.test');
        }
        $data = $this->postJson(self::WAREHOUSE.'/sync', ['source' => 'material_dispatch'])->assertOk()
            ->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.summary.material_dispatch', [
                'imported' => 1, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'received_rows' => 1,
            ])->assertJsonPath('data.missing_serial_summary', ['lot_count' => 1, 'total_missing' => 2])
            ->assertJsonMissingPath('data.meta')->json('data');
        $lot = MaterialLot::where('lot_number', 'ISSUED')->sole();
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->status);
        $this->assertSame([[
            'lot_id' => $lot->id, 'lot_number' => 'ISSUED', 'material_id' => $lot->material_id,
            'material_code' => $row['material_code'], 'material_name' => $this->fixture['material']->name,
            'registered_count' => 1, 'available_registered' => 1, 'outstanding_binding' => 3, 'quantity_received' => 0,
            'issued_quantity' => 3, 'serial_deficit' => 2, 'supplementable_count' => 2, 'missing_count' => 2, 'can_supplement' => true,
            'sources' => ['material_dispatch'], 'work_order_nos' => [$row['work_order_no']],
        ]], $data['missing_serial_lots']);
        $id = $data['id'];
        $this->assertSame([$lot->id], ExecutionErpSyncRun::findOrFail($id)->meta['synced_lot_ids']);
        $this->postJson(self::SETTINGS.'/trigger')->assertOk()->assertJsonPath('data.summary.material_dispatch.skipped', 1)
            ->assertJsonPath('data.missing_serial_lots', []);
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->getJson(self::SETTINGS.'/status')->assertOk()->assertJsonMissingPath('data.recent_runs.0.missing_serial_lots');
        $path = "/api/mes/v1/warehouse/lots/{$lot->id}/serials";
        $this->postJson($path, ['serials' => ['PART-2']])->assertOk();
        $this->getJson(self::SETTINGS."/jobs/$id")->assertOk()->assertJsonPath('data.missing_serial_lots.0.missing_count', 1);
        $this->postJson($path, ['serials' => ['PART-3']])->assertOk();
        $this->getJson(self::WAREHOUSE."/sync-runs/$id")->assertOk()->assertJsonPath('data.missing_serial_lots', [])
            ->assertJsonPath('data.missing_serial_summary', ['lot_count' => 0, 'total_missing' => 0]);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_unified_inventory_and_receiving_alert_only_for_changed_valid_serial_lots_and_merge_sources(): void
    {
        $dispatch = $this->dispatchRow();
        $payload = [
            'inbound_receipts' => [[
                'erp_receipt_no' => 'IN-1', 'lot_number' => 'ISSUED', 'material_code' => $dispatch['material_code'],
                'material_revision' => 'A', 'warehouse_code' => 'CDU-RAW', 'quantity' => 5, 'serials' => ['IN-SN'],
            ]],
            'material_dispatches' => [$dispatch],
            'material_lots' => [
                ['material_code' => $dispatch['material_code'], 'lot_number' => 'INV', 'quantity_available' => 2],
                ['material_code' => 'CDU-WRONG', 'lot_number' => 'BATCH', 'quantity_available' => 10],
                ['material_code' => $dispatch['material_code'], 'lot_number' => 'HOLD', 'status' => 'quarantine', 'quantity_available' => 1],
                ['material_code' => $dispatch['material_code'], 'lot_number' => 'BAD', 'warehouse_code' => 'UNKNOWN', 'quantity_available' => 9],
            ],
        ];
        $this->stockLot('BAD');
        config(['execution.erp_snapshot_url' => self::SOURCE, 'execution.erp_read_feeds' => []]);
        $changed = $payload;
        $changed['material_lots'][0]['quantity_available'] = 4;
        Http::fakeSequence()->push($payload)->push($payload)->push($changed);
        $data = $this->useFixtureRole('admin')->postJson(self::SETTINGS.'/trigger')->assertOk()
            ->assertJsonPath('data.status', 'partial')->assertJsonPath('data.summary.inventory.errors', 1)
            ->assertJsonPath('data.missing_serial_summary', ['lot_count' => 2, 'total_missing' => 4])->json('data');
        $lots = collect($data['missing_serial_lots'])->keyBy('lot_number');
        $this->assertSame(['receiving', 'material_dispatch'], $lots['ISSUED']['sources']);
        $this->assertSame(2, $lots['ISSUED']['missing_count']);
        $this->assertSame(4, $lots['ISSUED']['supplementable_count']);
        $this->assertSame(['inventory'], $lots['INV']['sources']);
        $this->assertSame(0, $lots['INV']['serial_deficit']);
        $this->assertSame(2, $lots['INV']['missing_count']);
        $this->postJson(self::SETTINGS.'/trigger')->assertOk()->assertJsonPath('data.missing_serial_lots', []);
        $this->postJson(self::SETTINGS.'/trigger')->assertOk()->assertJsonCount(1, 'data.missing_serial_lots')
            ->assertJsonPath('data.missing_serial_lots.0.lot_number', 'INV')->assertJsonPath('data.missing_serial_lots.0.missing_count', 4);
    }

    public function test_invalid_or_unlisted_addresses_are_rejected_and_allowlisted_hosts_and_paths_are_redacted(): void
    {
        Http::fake(['http://erp-bridge/read' => Http::response([['external_reference' => 'erp-bridge']])]);
        $this->useFixtureRole('admin');
        config(['execution.erp_read_allowed_http_hosts' => ['erp-bridge']]);
        foreach (['http://erp.example.test/read', 'http://erp-bridge.example.test/read', 'https://user@erp.example.test/read', 'file:///snapshot'] as $url) {
            config(['execution.erp_read_feeds.material_dispatch' => $url]);
            $this->postJson(self::WAREHOUSE.'/sync')->assertUnprocessable()->assertDontSee($url)->assertDontSee('erp.example.test');
            $this->postJson(self::SETTINGS.'/trigger')->assertUnprocessable()->assertDontSee('erp-bridge');
        }
        Http::assertNothingSent();
        config(['execution.erp_read_feeds.material_dispatch' => 'http://erp-bridge/read']);
        $this->postJson(self::WAREHOUSE.'/sync')->assertOk()->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error_samples.0.ref', '[已隐藏]')->assertDontSee('erp-bridge');
        Http::assertSentCount(1);

        $file = tmpfile();
        try {
            $path = stream_get_meta_data($file)['uri'];
            fwrite($file, json_encode([['external_reference' => $path]], JSON_THROW_ON_ERROR));
            config(['execution.erp_read_feeds' => [], 'execution.erp_dispatch_read_file' => $path]);
            $this->postJson(self::SETTINGS.'/trigger')->assertOk()->assertJsonPath('data.error_samples.0.ref', '[已隐藏]');
            $this->assertStringNotContainsString($path, ExecutionErpSyncRun::latest('id')->firstOrFail()->error_samples[0]['ref']);
        } finally {
            fclose($file);
        }
    }

    public function test_manual_trigger_locks_and_tenant_boundaries_and_live_downgrade_are_enforced(): void
    {
        $row = $this->dispatchRow();
        Http::fake([self::SOURCE => Http::response(['material_dispatches' => [$row]])]);
        $this->postJson(self::WAREHOUSE.'/sync')->assertUnauthorized();
        $this->useFixtureRole('operator')->postJson(self::WAREHOUSE.'/sync')->assertForbidden();
        $this->useFixtureRole('receiving')->postJson(self::SETTINGS.'/trigger')->assertForbidden();
        $this->useFixtureRole('admin');
        $tenantId = $this->admin->tenant_id;
        $lock = Cache::lock("erp-read-sync:$tenantId", 120);
        $this->assertTrue($lock->get());
        try {
            $this->postJson(self::WAREHOUSE.'/sync')->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
        $run = $this->postJson(self::SETTINGS.'/trigger')->assertOk()->assertJsonPath('data.missing_serial_summary.total_missing', 3)->json('data');
        $id = $run['id'];
        $lotId = $run['missing_serial_lots'][0]['lot_id'];
        $this->useFixtureRole('operator')->getJson(self::WAREHOUSE."/sync-runs/$id")->assertForbidden();
        $other = Tenant::factory()->create();
        app(TenantContext::class)->within($other->id, function () use ($other, $id, $lotId) {
            $this->fixture['users']['other'] = User::factory()->admin()->create(['tenant_id' => $other->id]);
            $this->useFixtureRole('other')->getJson(self::WAREHOUSE."/sync-runs/$id")->assertNotFound();
            $this->getJson(self::SETTINGS."/jobs/$id")->assertNotFound();
            $this->getJson(self::SETTINGS.'/status')->assertOk()->assertJsonPath('data.recent_runs', [])
                ->assertJsonPath('data.configured', false)->assertJsonPath('data.available_scopes', []);
            $this->postJson(self::WAREHOUSE.'/sync')->assertForbidden();
            Http::assertSentCount(1);
            $this->assertSame([], app(LotSerialRegistry::class)->missingSerialSummaryForLots($other->id, [$lotId]));
        });

        $this->useFixtureRole('admin');
        $this->fixture['material']->update(['tracking_type' => 'batch']);
        $this->getJson(self::WAREHOUSE."/sync-runs/$id")->assertOk()->assertJsonPath('data.missing_serial_lots', []);
        $this->assertDatabaseHas('execution_transfers', ['material_lot_id' => $lotId, 'requires_serial' => true]);
    }

    public function test_api_import_exposes_lot_id_for_every_success_and_skip_without_repeating_reminders(): void
    {
        $row = $this->dispatchRow();
        [, $key] = ApiKey::issue(['name' => '导入测试', 'tenant_id' => $this->admin->tenant_id, 'scopes' => [ApiScope::StockWrite->value]]);
        $send = fn () => $this->postJson(self::IMPORT, ['dispatches' => [$row]], ['X-Api-Key' => $key]);
        $id = $send()->assertOk()->assertJsonPath('data.missing_serial_lots.0.missing_count', 3)
            ->assertJsonPath('data.missing_serial_lots.0.work_order_nos', [$row['work_order_no']])->json('data.results.0.material_lot_id');
        $this->assertNotNull($id);
        $send()->assertOk()->assertJsonPath('data.results.0.material_lot_id', $id)
            ->assertJsonPath('data.skipped', 1)->assertJsonPath('data.missing_serial_lots', []);
    }

    public function test_file_fallback_and_local_csv_command_import_serials_and_report_only_new_shortages(): void
    {
        $row = $this->dispatchRow();
        $file = tmpfile();
        $csv = tmpfile();
        try {
            fwrite($file, json_encode(['dispatches' => [$row]], JSON_THROW_ON_ERROR));
            config(['execution.erp_read_feeds' => [], 'execution.erp_dispatch_read_file' => stream_get_meta_data($file)['uri']]);
            $this->assertTrue(ErpReadSyncService::isScheduleConfigured());
            $this->useFixtureRole('admin')->postJson(self::WAREHOUSE.'/sync')->assertOk()
                ->assertJsonPath('data.missing_serial_summary.total_missing', 3);
            $exit = Artisan::call(self::COMMAND, ['--local' => true]);
            $output = Artisan::output();
            $this->assertSame(0, $exit, $output);
            $this->assertStringContainsString('跳过 1 行', $output);
            $this->assertStringContainsString('缺 SN 批次 0 个', $output);
            $next = [...$row, 'lot_number' => 'CSV', 'external_reference' => 'ISSUE-2', 'quantity' => 2, 'serials' => 'CSV-SN'];
            fwrite($csv, "\xEF\xBB\xBF");
            fputcsv($csv, array_keys($next), escape: '');
            fputcsv($csv, $next, escape: '');
            $exit = Artisan::call(self::COMMAND, [
                'file' => stream_get_meta_data($csv)['uri'], '--local' => true, '--tenant' => $this->admin->tenant_id,
            ]);
            $output = Artisan::output();
            $this->assertSame(0, $exit, $output);
            $this->assertStringContainsString('导入 1 行', $output);
            $this->assertStringContainsString('缺 SN 批次 1 个，合计缺 1 个', $output);
            $this->assertDatabaseHas('serial_units', ['serial_no' => 'CSV-SN']);
            $this->assertDatabaseCount('execution_transfers', 2);
            Http::assertNothingSent();
        } finally {
            fclose($csv);
            fclose($file);
        }
    }

    public function test_remote_push_uses_distinct_credentials_and_posts_at_most_200_rows_to_openmes(): void
    {
        $token = Str::random(32);
        $key = Str::random(32);
        $target = 'https://openmes.example.test';
        config([
            'execution.erp_read_token' => $token, 'execution.erp_dispatch_push_url' => $target,
            'execution.erp_dispatch_push_api_key' => $key,
        ]);
        $rows = array_map(fn ($id) => ['work_order_no' => 'WO-1', 'external_reference' => 'REF-'.$id,
            'material_code' => 'PUMP', 'lot_number' => 'LOT-1', 'quantity' => 1, 'unrelated' => 'OMIT'], range(1, 201));
        Http::fake([
            self::SOURCE => Http::response(['material_dispatches' => $rows]),
            $target.self::IMPORT => Http::sequence()
                ->push(['data' => ['imported' => 200, 'skipped' => 0, 'errors' => [], 'missing_serial_lots' => [['lot_id' => 3, 'missing_count' => 200]]]])
                ->push(['data' => ['imported' => 1, 'skipped' => 0, 'errors' => [], 'missing_serial_lots' => [['lot_id' => 3, 'missing_count' => 201]]]]),
        ]);
        $exit = Artisan::call(self::COMMAND);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('导入 201 行', $output);
        $this->assertStringContainsString('合计缺 201 个', $output);
        $this->assertStringNotContainsString($key, $output);
        $this->assertStringNotContainsString($token, $output);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === self::SOURCE
            && $r->hasHeader('Authorization', 'Bearer '.$token) && ! $r->hasHeader('X-Api-Key'));
        foreach ([200, 1] as $size) {
            Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === $target.self::IMPORT
                && $r->hasHeader('X-Api-Key', $key) && ! $r->hasHeader('Authorization')
                && count($r['dispatches']) === $size && ! isset($r['dispatches'][0]['unrelated']));
        }
    }

    public function test_authentication_failure_aborts_push_without_retry_or_upstream_details(): void
    {
        $token = Str::random(32);
        $target = 'http://127.0.0.1:8000';
        config(['execution.erp_dispatch_push_token' => $token, 'execution.erp_dispatch_push_url' => $target]);
        Http::fake([
            self::SOURCE => Http::response(array_fill(0, 201, $this->dispatchRow())),
            $target.self::IMPORT => Http::response($token.self::SOURCE, 401),
        ]);
        $this->assertSame(1, Artisan::call(self::COMMAND));
        $output = Artisan::output();
        $this->assertStringContainsString('HTTP 401', $output);
        $this->assertStringNotContainsString($token, $output);
        $this->assertStringNotContainsString(self::SOURCE, $output);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer '.$token));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'GET' && $r->hasHeader('Authorization'));
    }

    public function test_dispatch_only_reserves_issued_units_and_does_not_prompt_for_the_unissued_stock(): void
    {
        $row = $this->dispatchRow();
        $lot = $this->stockLot($row['lot_number'], stockQuantity: 5);
        Http::fake([self::SOURCE => Http::response([$row])]);
        $id = $this->useFixtureRole('admin')->postJson(self::WAREHOUSE.'/sync')->assertOk()
            ->assertJsonPath('data.missing_serial_lots.0.missing_count', 3)
            ->assertJsonPath('data.missing_serial_lots.0.supplementable_count', 5)->json('data.id');
        $this->postJson("/api/mes/v1/warehouse/lots/{$lot->id}/serials", ['serials' => ['SN-1', 'SN-2', 'SN-3']])
            ->assertOk()->assertJsonPath('data.supplementable_count', 2);
        $this->getJson(self::WAREHOUSE."/sync-runs/$id")->assertOk()->assertJsonPath('data.missing_serial_lots', []);
    }

    public function test_read_failure_never_retries_or_falls_back_to_the_file_and_local_import_refuses_stream_urls(): void
    {
        $token = Str::random(32);
        $file = tmpfile();
        try {
            $path = stream_get_meta_data($file)['uri'];
            fwrite($file, json_encode([$this->dispatchRow()], JSON_THROW_ON_ERROR));
            config(['execution.erp_read_token' => $token, 'execution.erp_dispatch_read_file' => $path]);
            Http::fake([self::SOURCE => Http::response($token.$path, 401)]);
            $this->useFixtureRole('admin')->postJson(self::WAREHOUSE.'/sync')->assertOk()
                ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.missing_serial_lots', [])
                ->assertDontSee($token)->assertDontSee($path);
            $this->assertSame(1, Artisan::call(self::COMMAND, ['file' => self::SOURCE, '--local' => true]));
            $this->assertStringNotContainsString(self::SOURCE, Artisan::output());
            $this->assertDatabaseCount('execution_transfers', 0);
            Http::assertSentCount(1);
        } finally {
            fclose($file);
        }
    }
}
