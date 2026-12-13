<?php

namespace Tests\Feature\Api;

use App\Enums\ApiScope;
use App\Exports\ErpMaterialPrepListExport;
use App\Models\ApiKey;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialPrepListService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\TerminalMaterialSignService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\MaterialVoucherFixture;
use Tests\TestCase;

class MesErpMaterialHandoffTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const ORDERS = '/api/mes/v1/planning/orders';

    private const VOUCHERS = '/api/mes/v1/warehouse/vouchers';

    private const IMPORT = '/api/v1/erp/material-dispatches/import';

    private const JOBS = ['JOB-DEMO-001', 'JOB-DEMO-002'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
        $this->fixture['users']['pmc']->givePermissionTo('edit work orders');
    }

    private function plan(array $changes = []): array
    {
        return [
            'plan_ref' => 'WO-DEMO-01', 'revision_id' => $this->fixture['revisions']['A']->id,
            'line_id' => $this->fixture['line']->id, 'quantity' => 2,
            'erp_project_no' => 'PRJ-DEMO-01', 'erp_job_nos' => self::JOBS, ...$changes,
        ];
    }

    private function release(): Voucher
    {
        $id = $this->useFixtureRole('pmc')->postJson(self::ORDERS, $this->plan())
            ->assertCreated()->assertJsonPath('data.orders.0.erp_job_nos', self::JOBS)->json('data.voucher_ids.0');

        return Voucher::findOrFail($id);
    }

    private function row(array $changes = []): array
    {
        return [
            'external_reference' => 'REF-DEMO-01', 'erp_transaction_id' => 'TX-DEMO-01',
            'erp_voucher_no' => 'VOUCHER-DEMO-01', 'erp_job_no' => self::JOBS[0],
            'material_code' => $this->fixture['material']->code, 'lot_number' => 'LOT-DEMO-01',
            'quantity' => '2.000', 'unit_of_measure' => '件', ...$changes,
        ];
    }

    private function headersFor(ApiScope $scope = ApiScope::StockWrite, ?int $tenant = null): array
    {
        [, $key] = ApiKey::issue([
            'name' => 'ERP 测试', 'tenant_id' => $tenant ?? $this->fixture['line']->tenant_id,
            'scopes' => [$scope->value],
        ]);

        return ['X-Api-Key' => $key];
    }

    private function sendDispatches(array $rows): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson(self::IMPORT, ['dispatches' => $rows], $this->headersFor());
    }

    public function test_erp_dispatch_posts_once_without_debit_and_is_signable_at_the_line(): void
    {
        $voucher = $this->release();
        $station = $this->fixture['stations'][0];
        $signer = $this->fixture['users']['operator'];
        $this->sendDispatches([$this->row()])->assertOk()->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.results.0.idempotent_replay', false);
        $lot = MaterialLot::where('lot_number', 'LOT-DEMO-01')->sole();
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->status);
        $this->assertSame('0.0000', $lot->quantity_available);
        $this->assertSame('0.0000', $lot->quantity_received);
        $this->assertSame('A', $lot->extra_data['revision']);
        $transfer = DB::table('execution_transfers')->sole();
        $this->assertNull($transfer->issued_by);
        $this->assertNull($transfer->signed_at);
        $this->assertSame('erp', $transfer->issued_source);
        $this->assertSame('PRJ-DEMO-01', $transfer->erp_project_no);
        $this->assertSame('execution_handoff', $voucher->workOrder->consumption_mode);
        $posted = StockDocument::findOrFail($transfer->stock_document_id);
        $this->assertTrue($posted->isPosted());
        $this->assertTrue((bool) $posted->lines()->sole()->booked_at_source);
        $this->assertSame('VOUCHER-DEMO-01', $posted->erp_reference);
        $this->assertNotNull($posted->erp_synced_at);
        $this->getJson('/api/v1/erp/stock-documents?unsynced_only=1', $this->headersFor(ApiScope::StockRead))
            ->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(Voucher::ISSUED, $voucher->refresh()->status);
        $this->assertSame('posted', $voucher->erp_sync_status);
        $line = $voucher->lines()->sole();
        $this->assertSame([$transfer->id], $line->linked_transfer_ids);
        $this->assertSame([$posted->id], $line->linked_stock_document_ids);
        $this->assertSame('2.0000', $line->qty_issued);
        $this->useFixtureRole('operator')->getJson(self::VOUCHERS."/$voucher->id")->assertOk()
            ->assertJsonPath('data.execution_transfers.0.issued_by', null)
            ->assertJsonPath('data.execution_transfers.0.issued_source', 'erp')
            ->assertJsonPath('data.execution_transfers.0.erp_job_no', self::JOBS[0])
            ->assertJsonPath('data.execution_transfers.0.erp_transaction_id', 'TX-DEMO-01');
        $this->get("/operator/work-order/$voucher->work_order_id/traveler")->assertOk()
            ->assertInertia(fn ($page) => $page->where('materials.0.warehouse', 'ERP 自动发料'));

        $terminal = app(TerminalMaterialSignService::class);
        $this->assertSame(1, $terminal->pendingCount($station, $signer));
        $item = $terminal->queue($station, $signer)['vouchers'][0]['items'][0];
        $this->assertNull($item['issued_by']);
        $this->assertSame('ERP 自动发料', $item['issued_by_name']);
        $this->assertTrue($item['can_sign']);
        $scan = ['code' => $lot->lot_number, 'mode' => 'verify'];
        $this->assertSame('TX-DEMO-01', $terminal->scan($station, $signer, $scan)['transfer']['erp_transaction_id']);
        $signed = $terminal->scan($station, $signer, $scan + ['transfer_id' => $transfer->id, 'quantity' => 2]);
        $this->assertSame('signed', $signed['status']);
        $this->assertSame(0, $terminal->pendingCount($station, $signer));
        $this->assertSame(Voucher::RECEIVED, $voucher->refresh()->status);
        $this->assertSame('2.0000', $line->fresh()->qty_received);
        $this->sendDispatches([$this->row(['quantity' => 2])])->assertOk()->assertJsonPath('data.skipped', 1);
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->artisan('mes:reconcile-inventory', ['--tenant' => $voucher->tenant_id])
            ->expectsOutputToContain('剩余不一致数：0')->assertExitCode(0);
    }

    public function test_plan_fingerprint_partial_edits_search_and_cancellation_release_the_binding(): void
    {
        $input = $this->plan(['erp_project_no' => ' PRJ-DEMO-01 ', 'erp_job_nos' => [' JOB-DEMO-001 ', ...self::JOBS]]);
        $id = $this->useFixtureRole('pmc')->postJson(self::ORDERS, $input)->assertCreated()
            ->assertJsonPath('data.orders.0.erp_job_nos', self::JOBS)->json('data.orders.0.id');
        $this->postJson(self::ORDERS, $this->plan())->assertOk()->assertJsonPath('data.orders.0.id', $id);
        foreach ([['erp_job_nos' => array_reverse(self::JOBS)], ['erp_project_no' => 'PRJ-DEMO-02']] as $change) {
            $this->postJson(self::ORDERS, $this->plan($change))->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        }
        $next = $this->plan(['plan_ref' => 'WO-DEMO-02']);
        $this->postJson(self::ORDERS, $next)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->postJson(self::ORDERS, $this->plan(['erp_job_nos' => [str_repeat('a', 101)]]))->assertUnprocessable();
        $this->assertDatabaseCount('work_order_erp_jobs', 2);
        $url = self::ORDERS."/$id/erp-binding";
        $this->patchJson($url, ['erp_project_no' => 'PRJ-DEMO-02'])->assertOk()->assertJsonPath('data.erp_job_nos', self::JOBS);
        $this->patchJson($url, ['erp_job_nos' => ['JOB-DEMO-003']])->assertOk()->assertJsonPath('data.erp_project_no', 'PRJ-DEMO-02');
        $this->assertDatabaseHas('audit_logs', ['action' => 'work_order.erp_binding_updated', 'entity_id' => $id]);
        $this->getJson(self::ORDERS.'?q=JOB-DEMO-003')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson(self::ORDERS.'?q=PRJ-DEMO-02')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->postJson(self::ORDERS, $next)->assertCreated();
        $this->patchJson($url, ['erp_job_nos' => self::JOBS])->assertUnprocessable();
        $this->useFixtureRole('receiving')->getJson(self::VOUCHERS.'?q=JOB-DEMO-003')->assertOk()
            ->assertJsonPath('data.vouchers.0.work_order.erp_job_nos', ['JOB-DEMO-003'])
            ->assertJsonPath('data.vouchers.0.work_order.planned_qty', 2);
        $this->useFixtureRole('operator')->getJson("/api/mes/v1/orders/$id/traveler")->assertOk()
            ->assertJsonPath('data.order.erp_project_no', 'PRJ-DEMO-02')->assertJsonPath('data.order.erp_job_nos', ['JOB-DEMO-003']);
        $this->getJson('/api/mes/v1/orders?q=WO-DEMO-01')->assertOk()->assertJsonPath('data.0.erp_job_nos', ['JOB-DEMO-003']);
        $this->useFixtureRole('pmc')->postJson(self::ORDERS."/$id/cancel", ['request_key' => 'cancel-demo', 'reason' => '取消计划'])->assertOk();
        $this->patchJson($url, ['erp_job_nos' => null])->assertUnprocessable();
        $this->postJson(self::ORDERS, $this->plan(['plan_ref' => 'WO-DEMO-03', 'erp_job_nos' => ['JOB-DEMO-003']]))->assertCreated();
    }

    public function test_deleted_orders_release_jobs_and_ambiguous_historical_data_requires_an_order_number(): void
    {
        $voucher = $this->release();
        $order = WorkOrder::findOrFail($voucher->work_order_id);
        $order->delete();
        $this->assertSoftDeleted($order);
        $this->postJson(self::ORDERS, $this->plan(['plan_ref' => 'WO-DEMO-02']))->assertCreated();
        try {
            $order->restore();
            $this->fail('恢复时必须重新检查 ERP 任务号占用情况。');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('execution', $error->errors());
        }
        $this->assertSoftDeleted($order);

        // Simulate historical duplicate bindings that predate the restore guard.
        DB::table('work_orders')->where('id', $order->id)->update(['deleted_at' => null]);
        $this->sendDispatches([$this->row()])->assertStatus(207)
            ->assertJsonPath('data.errors.0.error_code', 'UNMATCHED_WORK_ORDER')->assertJsonPath('data.errors.0.work_order_id', null)
            ->assertJsonPath('data.errors.0.message', 'ERP 任务号匹配到多张在制工单，请指定 work_order_no');
        $this->sendDispatches([$this->row(['work_order_no' => $order->order_no])])->assertOk()
            ->assertJsonPath('data.results.0.work_order_id', $order->id);
    }

    public function test_split_jobs_are_normalized_and_duplicates_across_lines_rollback_the_plan(): void
    {
        $first = $this->fixture['line'];
        $other = Line::factory()->create(['tenant_id' => $first->tenant_id, 'is_active' => true]);
        $this->fixture['users']['pmc']->lines()->attach($other);
        $split = ['line_id' => $first->id, 'quantity' => 1, 'erp_job_nos' => ['JOB-DEMO-001']];
        $input = ['plan_ref' => 'WO-DEMO-SPLIT', 'revision_id' => $this->fixture['revisions']['A']->id,
            'splits' => [$split, ['line_id' => $other->id, 'quantity' => 1, 'erp_job_nos' => [' JOB-DEMO-001 ']]]];
        $this->useFixtureRole('pmc')->postJson(self::ORDERS, $input)->assertUnprocessable()
            ->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('work_order_erp_jobs', 0);
        array_pop($input['splits']);
        $this->postJson(self::ORDERS, $input + ['erp_job_nos' => self::JOBS])->assertUnprocessable()
            ->assertJsonValidationErrors('erp_job_nos');
        $this->postJson(self::ORDERS, $input)->assertCreated()->assertJsonPath('data.orders.0.erp_job_nos', ['JOB-DEMO-001']);
        $input['splits'][0]['erp_job_nos'] = ['JOB-DEMO-002'];
        $this->postJson(self::ORDERS, $input)->assertConflict();
    }

    public function test_other_tenant_can_reuse_job_numbers_but_cannot_import_into_our_warehouse_or_export_our_voucher(): void
    {
        $voucher = $this->release();
        $warehouse = $this->fixture['line']->warehouse;
        $warehouse->update(['erp_code' => 'ERP-RAW-A']);
        $other = $this->fixture['users']['other'] = $this->userInOtherTenant('edit work orders');
        $this->useFixtureRole('other');
        app(TenantContext::class)->within($other->tenant_id, function () use ($other, $voucher, $warehouse) {
            $order = WorkOrder::factory()->create(['tenant_id' => $other->tenant_id]);
            $other->lines()->attach($order->line_id);
            $this->patchJson(self::ORDERS."/$order->id/erp-binding", ['erp_job_nos' => self::JOBS])
                ->assertOk()->assertJsonPath('data.erp_job_nos', self::JOBS);
            $this->getJson(self::VOUCHERS."/$voucher->id/prep-list/export")->assertNotFound();

            $material = Material::factory()->create(['tenant_id' => $other->tenant_id, 'unit_of_measure' => '件']);
            $this->app['auth']->forgetGuards();
            $row = ['material_code' => $material->code, 'quantity_available' => 5];
            $this->postJson('/api/v1/erp/material-lots/import', ['lots' => [
                $row + ['lot_number' => 'LOT-B-CODE', 'warehouse_code' => $warehouse->code],
                $row + ['lot_number' => 'LOT-B-ERP', 'warehouse_code' => $warehouse->erp_code],
            ]], $this->headersFor(ApiScope::MasterDataWrite, $other->tenant_id))
                ->assertStatus(207)->assertJsonPath('data.imported', 0)
                ->assertJsonPath('data.errors.0.field', 'warehouse_code')->assertJsonPath('data.errors.1.field', 'warehouse_code');
            $this->assertDatabaseMissing('material_lots', ['lot_number' => 'LOT-B-CODE']);
            $this->assertDatabaseMissing('material_lots', ['lot_number' => 'LOT-B-ERP']);
            $this->assertDatabaseMissing('warehouse_stocks', ['warehouse_id' => $warehouse->id, 'material_id' => $material->id]);
        });
        $this->assertDatabaseCount('work_order_erp_jobs', 4);
    }

    public function test_pmc_can_read_and_export_vouchers_without_warehouse_write_permissions(): void
    {
        $voucher = $this->release();
        $pmc = $this->fixture['users']['pmc'];
        $pmc->syncRoles([]);
        $pmc->syncPermissions(['create work orders', 'edit work orders']);
        $url = self::VOUCHERS."/$voucher->id";
        $this->useFixtureRole('pmc')->getJson(self::VOUCHERS)->assertOk()->assertJsonPath('data.vouchers.0.id', $voucher->id);
        $this->getJson($url)->assertOk()->assertJsonPath('data.id', $voucher->id);
        $this->getJson("$url/prep-list")->assertOk();
        $this->get("$url/prep-list/export")->assertOk()->assertDownload("erp-prep-list-$voucher->id.xlsx");
        $line = $voucher->lines()->sole();
        foreach ([self::VOUCHERS, "$url/lines/$line->id/issue", "$url/lines/$line->id/receive", "$url/erp-voucher", "$url/close", "$url/cancel"] as $path) {
            $this->postJson($path, [])->assertForbidden();
        }
        try {
            app(MaterialPrepListService::class)->build($voucher, $this->fixture['users']['tester']);
            $this->fail('服务层应独立检查备料清单权限。');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }

    public function test_prep_groups_steps_filters_stock_and_exports_safe_cells_with_exact_split_fallback(): void
    {
        $voucher = $this->release();
        $line = $voucher->lines()->sole();
        $line->update(['qty_requested' => '1.001', 'material_name' => '=DEMO']);
        $copy = $line->replicate()->fill(['line_no' => 2, 'step_no' => 3, 'qty_requested' => '0.999']);
        $voucher->lines()->save($copy);
        $this->stockLot('LOT-DEMO-A', stockQuantity: 7);
        $this->stockLot('LOT-DEMO-B', revision: 'B');
        $stopped = $this->stockLot('LOT-DEMO-STOP');
        app(MaterialLotStopService::class)->stop($stopped, '批次复核', $this->fixture['users']['quality']);
        $url = self::VOUCHERS."/$voucher->id/prep-list";
        $this->getJson($url)->assertOk()->assertJsonPath('data.mode', 'summary')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.step_nos', [1, 3])->assertJsonPath('data.items.0.warehouse_available_qty', '7.0000')
            ->assertJsonCount(1, 'data.items.0.suggested_lots')->assertJsonPath('data.items.0.suggested_lots.0.lot_number', 'LOT-DEMO-A')
            ->assertJsonPath('data.summary.total_pending_issue', '2.0000');
        $this->getJson("$url?mode=by_job")->assertOk()->assertJsonPath('data.split_applied', true)
            ->assertJsonPath('data.summary.total_items', 1)->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.1.erp_job_no', self::JOBS[1])->assertJsonPath('data.items.1.per_job_qty', '1.000');
        $csv = $this->get("$url/export?format=csv&mode=by_job")->assertOk()->assertDownload();
        $this->assertStringContainsString('no-store', $csv->headers->get('Cache-Control'));
        $contents = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFERP项目号,ERP任务号", $contents);
        $this->assertStringContainsString('每任务应备数,整单已发数量,整单待备数量', $contents);
        $this->assertStringContainsString('主材扫码绑定', $contents);
        $this->assertStringNotContainsString('factory_bind', $contents);
        $this->assertStringContainsString("'=DEMO", $contents);
        $this->assertStringContainsString(self::JOBS[1], $contents);
        $xlsx = $this->get("$url/export")->assertOk()->assertDownload("erp-prep-list-$voucher->id.xlsx");
        $this->assertStringContainsString('private', $xlsx->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $xlsx->headers->get('Cache-Control'));
        foreach (['=', '+', '-', '@', "\r", "\t"] as $prefix) {
            $this->assertSame("'".$prefix.'DEMO', MaterialPrepListService::sanitizeSpreadsheetCell($prefix.'DEMO'));
        }
        $summary = $this->getJson($url)->assertOk()->json('data');
        $item = $summary['items'][0];
        $summary['items'] = [
            [...$item, 'supply_mode' => 'factory_consumable', 'material_name' => "\n=cmd()"],
            [...$item, 'supply_mode' => 'supplier_provided', 'material_name' => ' =1+1'],
            [...$item, 'supply_mode' => 'unknown'],
        ];
        $export = new ErpMaterialPrepListExport($summary);
        $this->assertSame(['应备总数', '已发数量', '待备数量'], array_slice($export->headings(), 9, 3));
        $this->assertSame(['工厂领料辅料', '供应商随件', '—'], array_column($export->array(), 7));
        $this->assertSame("'\n=cmd()", $export->array()[0][5]);
        $this->assertSame("' =1+1", $export->array()[1][5]);
        $copy->update(['qty_requested' => '1.000']);
        $this->getJson("$url?mode=by_job")->assertOk()->assertJsonPath('data.split_applied', false)
            ->assertJsonCount(1, 'data.items')->assertJsonMissingPath('data.items.0.per_job_qty')
            ->assertJsonPath('data.split_notice', '当前绑定 ERP 任务数与工单计划台数不一致或部分物料用量不可均分，已按整单汇总输出。');
        $copy->update(['qty_requested' => '0.999']);
        $this->patchJson(self::ORDERS."/$voucher->work_order_id/erp-binding", ['erp_job_nos' => []])->assertOk();
        $this->getJson("$url?mode=by_job")->assertOk()->assertJsonPath('data.split_applied', false);
        $this->getJson("$url?mode=invalid")->assertUnprocessable();
        $this->getJson("$url/export?format=invalid")->assertUnprocessable();
        $voucher->update(['status' => Voucher::CANCELLED]);
        foreach ([$url, "$url/export"] as $path) {
            $this->getJson($path)->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT')
                ->assertJsonPath('message', '已取消的发料单不可导出备料清单。');
        }
    }

    public function test_dispatch_slices_exactly_across_lines_replays_and_isolates_row_failures(): void
    {
        $voucher = $this->release();
        $line = $voucher->lines()->sole();
        $line->update(['qty_requested' => '0.875']);
        $voucher->lines()->save($line->replicate()->fill(['line_no' => 2, 'step_no' => 2, 'qty_requested' => '1.125']));
        $lot = $this->stockLot('LOT-DEMO-01');
        $before = DB::table('stock_movements')->count();
        $this->sendDispatches([
            $this->row(['quantity' => '2.001', 'lot_number' => 'LOT-DEMO-OVER']),
            $this->row(), $this->row(['quantity' => 2]),
            $this->row(['quantity' => '1.999']), $this->row(['lot_number' => 'LOT-DEMO-OTHER']),
        ])->assertStatus(207)->assertJsonPath('data.imported', 1)->assertJsonPath('data.skipped', 1)
            ->assertJsonCount(3, 'data.errors')->assertJsonPath('data.errors.0.row', 1)
            ->assertJsonPath('data.results.2.idempotent_replay', true)->assertJsonCount(2, 'data.results.2.transfer_ids');
        $this->assertDatabaseCount('execution_transfers', 2);
        $this->assertDatabaseHas('execution_transfers', ['reference' => 'REF-DEMO-01#L1', 'quantity' => '0.875']);
        $this->assertDatabaseHas('execution_transfers', ['reference' => 'REF-DEMO-01#L2', 'quantity' => '1.125']);
        $this->assertDatabaseMissing('material_lots', ['lot_number' => 'LOT-DEMO-OVER']);
        $this->assertSame($lot->quantity_available, $lot->fresh()->quantity_available);
        $this->assertDatabaseCount('stock_movements', $before);
        $this->assertSame(Voucher::ISSUED, $voucher->refresh()->status);
        $this->artisan('mes:reconcile-inventory', ['--tenant' => $voucher->tenant_id])->assertExitCode(0);

        $extra = $this->row(['external_reference' => 'REF-DEMO-EXTRA', 'quantity' => '0.001']);
        $this->sendDispatches([$extra])->assertStatus(207)->assertJsonPath('data.imported', 0);
        $handoff = app(MaterialHandoffService::class);
        $order = $voucher->workOrder;
        $handoff->extra($order, $lot->material_id, 0.001, '追加用料', $this->fixture['users']['operator'], 'A');
        $id = DB::table('execution_extra_requests')->where('work_order_id', $order->id)->sole()->id;
        $handoff->approve($order, $id, 'engineering', $this->fixture['users']['engineer']);
        $handoff->approve($order, $id, 'quality', $this->fixture['users']['quality']);
        $this->sendDispatches([$extra])->assertOk()->assertJsonPath('data.imported', 1);
        $this->assertSame('1.1260', $voucher->lines()->where('line_no', 2)->sole()->qty_issued);
    }

    public function test_second_slice_conflict_rolls_back_the_first_document_lot_and_links(): void
    {
        $voucher = $this->release();
        $line = $voucher->lines()->sole();
        $line->update(['qty_requested' => '0.750']);
        $voucher->lines()->save($line->replicate()->fill(['line_no' => 2, 'step_no' => 2, 'qty_requested' => '1.250']));
        $this->sendDispatches([$this->row(['external_reference' => 'REF-DEMO-01#L2', 'quantity' => '0.250'])])
            ->assertOk()->assertJsonPath('data.imported', 1);
        $this->sendDispatches([$this->row(['lot_number' => 'LOT-DEMO-ROLLBACK', 'quantity' => '1.750'])])
            ->assertStatus(207)->assertJsonPath('data.imported', 0)
            ->assertJsonPath('data.errors.0.message', '发料凭据编号已占用，请核对外部凭据。');
        $this->assertDatabaseMissing('material_lots', ['lot_number' => 'LOT-DEMO-ROLLBACK']);
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertDatabaseCount('stock_documents', 1);
        $this->assertCount(1, $line->fresh()->linked_transfer_ids);
        $this->assertSame('0.2500', $line->fresh()->qty_issued);
    }

    public function test_import_validation_api_scope_and_cross_tenant_and_line_isolation(): void
    {
        $this->postJson(self::IMPORT, [])->assertUnauthorized();
        $this->getJson(self::VOUCHERS.'/1/prep-list')->assertUnauthorized();
        $voucher = $this->release();
        $payload = ['dispatches' => [$this->row()]];
        $this->postJson(self::IMPORT, $payload, $this->headersFor(ApiScope::StockRead))->assertForbidden();
        $this->postJson(self::IMPORT, $payload, $this->headersFor(tenant: Tenant::factory()->create()->id))
            ->assertJsonPath('data.errors.0.error_code', 'UNMATCHED_WORK_ORDER')->assertJsonPath('data.errors.0.work_order_id', null)
            ->assertJsonPath('data.results.0.error_code', 'UNMATCHED_WORK_ORDER')->assertJsonPath('data.results.0.work_order_id', null)
            ->assertStatus(207)->assertJsonPath('data.imported', 0)->assertJsonPath('data.errors.0.message', '未找到已下达的匹配工单');
        $this->sendDispatches([])->assertUnprocessable();
        $this->sendDispatches([['external_reference' => 'REF-DEMO-01', 'quantity' => '0.0001']])
            ->assertUnprocessable()->assertJsonValidationErrors(['dispatches.0.work_order_no', 'dispatches.0.quantity',
                'dispatches.0.material_code', 'dispatches.0.lot_number']);
        $this->assertDatabaseCount('execution_transfers', 0);
        $path = self::VOUCHERS."/$voucher->id/prep-list";
        $binding = self::ORDERS."/$voucher->work_order_id/erp-binding";
        $this->useFixtureRole('tester')->getJson($path)->assertForbidden();
        $this->patchJson($binding, ['erp_job_nos' => []])->assertForbidden();
        $this->fixture['users']['pmc']->lines()->detach();
        $this->useFixtureRole('pmc')->getJson("$path/export")->assertNotFound();
        $this->patchJson($binding, ['erp_project_no' => null])->assertNotFound();
        $this->fixture['users']['other'] = $this->userInOtherTenant('edit work orders');
        $this->useFixtureRole('other')->getJson($path)->assertNotFound();
        $this->patchJson($binding, ['erp_job_nos' => []])->assertNotFound();
        $this->assertDatabaseCount('work_order_erp_jobs', 2);
    }

    public function test_dispatch_rejects_wrong_identifiers_versions_units_and_stopped_lots_before_a_valid_fallback(): void
    {
        $voucher = $this->release();
        $lot = $this->stockLot('LOT-DEMO-STOP');
        app(MaterialLotStopService::class)->stop($lot, '暂停使用', $this->fixture['users']['quality']);
        $this->stockLot('LOT-DEMO-B', revision: 'B');
        $order = $voucher->workOrder;
        $this->sendDispatches([
            $this->row(['work_order_no' => $order->order_no, 'erp_job_no' => 'JOB-DEMO-999']),
            $this->row(['material_revision' => 'B']),
            $this->row(['unit_of_measure' => 'kg']),
            $this->row(['lot_number' => 'LOT-DEMO-STOP']),
            $this->row(['lot_number' => 'LOT-DEMO-B']),
            $this->row(['material_code' => 'MAT-DEMO-UNKNOWN']),
        ])->assertStatus(207)->assertJsonCount(6, 'data.errors')->assertJsonPath('data.imported', 0)
            ->assertJsonPath('data.errors.0.error_code', 'UNMATCHED_WORK_ORDER')->assertJsonPath('data.errors.0.work_order_id', null)
            ->assertJsonPath('data.results.1.work_order_id', $order->id);
        $this->assertNull($order->fresh()->consumption_mode);
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->assertDatabaseMissing('material_lots', ['lot_number' => 'LOT-DEMO-01']);

        $this->sendDispatches([$this->row(['erp_job_no' => $order->order_no, 'quantity' => '1.001'])])
            ->assertOk()->assertJsonPath('data.imported', 1);
        $this->sendDispatches([$this->row(['work_order_no' => $order->order_no, 'erp_job_no' => null,
            'external_reference' => 'REF-DEMO-02', 'quantity' => '0.999'])])->assertOk();
        $this->assertSame(Voucher::ISSUED, $voucher->fresh()->status);
    }

    public function test_dispatch_prefers_release_lines_and_excludes_emergency_reissues_even_for_split_jobs(): void
    {
        $auto = $this->release();
        $line = $auto->lines()->sole();
        $line->update(['step_no' => 3]);
        foreach ([Voucher::EMERGENCY_REISSUE, Voucher::PRODUCTION_REQUEST] as $type) {
            $copy = $auto->replicate()->fill(['voucher_type' => $type, 'voucher_no' => 'TEST-'.$type, 'source_key' => null]);
            $copy->save();
            $copy->lines()->save($line->replicate()->fill(['step_no' => 1]));
            if ($type === Voucher::EMERGENCY_REISSUE) {
                $this->getJson(self::VOUCHERS."/$copy->id/prep-list?mode=by_job")->assertOk()
                    ->assertJsonPath('data.split_applied', false)->assertJsonCount(1, 'data.items');
            }
        }
        $this->sendDispatches([$this->row()])->assertOk()->assertJsonPath('data.results.0.voucher_ids', [$auto->id]);
        $this->assertSame($line->id, DB::table('execution_transfers')->sole()->voucher_line_id);

        $auto->update(['status' => Voucher::CLOSED]);
        $copy->update(['status' => Voucher::CLOSED]);
        $this->sendDispatches([$this->row(['external_reference' => 'EMERGENCY-ONLY'])])->assertStatus(207)
            ->assertJsonPath('data.errors.0.message', '物料或版本不在工单锁定 BOM 的有效发料单中。');
    }

    public function test_dispatch_validates_explicit_warehouse_and_falls_back_for_unlocated_or_inactive_lots(): void
    {
        $voucher = $this->release();
        $warehouse = Warehouse::factory()->rawMaterial()->create(['erp_code' => 'ERP-ALT']);
        $inactive = Warehouse::factory()->create(['is_active' => false]);
        $lot = MaterialLot::factory()->create([
            'material_id' => $this->fixture['material']->id, 'warehouse_id' => null,
            'lot_number' => 'LOT-DEMO-01', 'extra_data' => ['source' => 'demo'],
        ]);
        $this->sendDispatches([
            $this->row(['warehouse_code' => 'UNKNOWN']),
            $this->row(['warehouse_code' => $inactive->code]),
            $this->row(['warehouse_code' => 'CDU-FG', 'lot_number' => 'LOT-FG']),
            $this->row(['warehouse_code' => 'ERP-ALT', 'quantity' => 1]),
        ])->assertStatus(207)->assertJsonCount(3, 'data.errors')->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.errors.0.message', '指定的原料仓不存在或未启用。');
        $this->assertDatabaseMissing('material_lots', ['lot_number' => 'LOT-FG']);
        $this->assertSame($warehouse->id, StockDocument::where('status', StockDocument::STATUS_POSTED)->sole()->warehouse_id);
        $this->assertSame('A', $lot->refresh()->extra_data['revision']);
        $this->assertSame('demo', $lot->extra_data['source']);
        $this->assertNull($lot->warehouse_id);
        $lot->update(['warehouse_id' => $inactive->id]);
        $this->sendDispatches([$this->row(['external_reference' => 'FALLBACK', 'quantity' => 1])])->assertOk();
        $this->assertSame($voucher->warehouse_id, StockDocument::where('status', StockDocument::STATUS_POSTED)->latest('id')->firstOrFail()->warehouse_id);
    }

    public function test_competing_lot_insert_is_reloaded_and_checked_inside_the_dispatch_transaction(): void
    {
        $voucher = $this->release();
        $raced = false;
        // Insert after the initial lookup has returned no rows, before the create savepoint.
        DB::listen(function ($query) use ($voucher, &$raced) {
            if (! $raced && str_starts_with(strtolower($query->sql), 'select')
                && str_contains($query->sql, 'material_lots') && in_array('LOT-RACE', $query->bindings, true)) {
                $raced = true;
                MaterialLot::factory()->create([
                    'material_id' => $this->fixture['material']->id, 'warehouse_id' => $voucher->warehouse_id,
                    'lot_number' => 'LOT-RACE', 'extra_data' => ['source' => 'existing'],
                ]);
            }
        });
        $this->sendDispatches([$this->row(['lot_number' => 'LOT-RACE'])])->assertOk()->assertJsonPath('data.imported', 1);
        $this->assertTrue($raced);
        $winner = MaterialLot::where('lot_number', 'LOT-RACE')->sole();
        $this->assertSame($winner->id, DB::table('execution_transfers')->sole()->material_lot_id);
        $this->assertSame('existing', $winner->extra_data['source']);
        $this->assertSame('A', $winner->extra_data['revision']);
    }

    public function test_versioned_dispatch_cannot_relabel_a_lot_used_by_an_unversioned_order(): void
    {
        $original = $this->release();
        $plan = Execution::plan($original->execution_release_id);
        $plan['direct_bom'] = array_values(Execution::directBom($plan));
        $plan['direct_bom'][0]['revision'] = null;
        DB::table('execution_releases')->where('id', $original->execution_release_id)->update(['plan' => Execution::json($plan)]);
        $original->lines()->update(['material_revision' => null]);
        $this->sendDispatches([$this->row(['material_revision' => null])])->assertOk();
        $lot = MaterialLot::where('lot_number', 'LOT-DEMO-01')->sole();
        $this->assertNull(DB::table('execution_transfers')->sole()->actual_revision);

        $next = $this->plan(['plan_ref' => 'WO-VERSIONED', 'erp_job_nos' => ['JOB-VERSIONED']]);
        $this->useFixtureRole('pmc')->postJson(self::ORDERS, $next)->assertCreated();
        $this->sendDispatches([$this->row(['erp_job_no' => 'JOB-VERSIONED', 'material_revision' => 'A'])])
            ->assertStatus(207)->assertJsonPath('data.errors.0.message', '批次已有无版本或不同版本的发料或绑定记录，不能回填版本。');
        $this->assertNull($lot->fresh()->extra_data['revision']);
        $this->assertDatabaseCount('execution_transfers', 1);
    }

    public function test_existing_component_revision_prevents_incompatible_lot_backfill(): void
    {
        $voucher = $this->release();
        $unit = SerialUnit::factory()->create(['work_order_id' => $voucher->work_order_id]);
        $lot = MaterialLot::factory()->create([
            'material_id' => $this->fixture['material']->id, 'warehouse_id' => $voucher->warehouse_id,
            'lot_number' => 'LOT-DEMO-01', 'extra_data' => ['revision' => null],
        ]);
        $unit->components()->create([
            'material_lot_id' => $lot->id, 'material_id' => $lot->material_id, 'identifier' => $lot->lot_number,
            'actual_revision' => 'B', 'quantity' => 1, 'bound_at' => now(),
        ]);
        $this->sendDispatches([$this->row()])->assertStatus(207)
            ->assertJsonPath('data.errors.0.message', '批次已有无版本或不同版本的发料或绑定记录，不能回填版本。');
        $this->assertNull($lot->fresh()->extra_data['revision']);
        $this->assertDatabaseCount('execution_transfers', 0);
    }

    public function test_manual_issue_keeps_voucher_pending_when_erp_posts_the_next_line(): void
    {
        $voucher = $this->release();
        $line = $voucher->lines()->sole();
        $line->update(['qty_requested' => 1]);
        $second = $voucher->lines()->save($line->replicate()->fill(['line_no' => 2, 'step_no' => 2]));
        $lot = $this->stockLot('LOT-MANUAL');
        app(MaterialVoucherService::class)->issueLine($voucher, $line, [
            'lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'MANUAL',
        ], $this->fixture['users']['receiving']);
        $manual = StockDocument::findOrFail(DB::table('execution_transfers')->sole()->stock_document_id);
        $this->assertTrue($manual->isPosted());
        $this->assertNull($manual->erp_synced_at);
        $this->sendDispatches([$this->row(['quantity' => 1])])->assertOk()->assertJsonPath('data.imported', 1);
        $this->assertSame('1.0000', $second->fresh()->qty_issued);
        $this->assertSame('pending', $voucher->refresh()->erp_sync_status);
        $this->assertNull($voucher->erp_synced_at);

        $manual->forceFill(['erp_synced_at' => now()])->save();
        $transfer = DB::table('execution_transfers')->where('stock_document_id', $manual->id)->sole();
        app(MaterialVoucherService::class)->receiveLine($voucher, $line, [
            'lot' => $lot->lot_number, 'quantity' => 1, 'transfer_id' => $transfer->id,
        ], $this->fixture['users']['operator']);
        $this->useFixtureRole('receiving')->postJson('/api/mes/v1/warehouse/returns', [
            'transfer_id' => $transfer->id, 'lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'RETURN', 'reason' => '退回未用料',
        ])->assertCreated();
        $return = StockDocument::findOrFail(DB::table('execution_returns')->sole()->stock_document_id);
        $this->assertTrue($return->isPosted());
        $this->assertNull($return->erp_synced_at);
        $this->sendDispatches([$this->row(['quantity' => 1, 'external_reference' => 'AFTER-RETURN'])])->assertOk();
        $this->assertSame('pending', $voucher->refresh()->erp_sync_status);
        $this->assertNull($voucher->erp_synced_at);
    }

    public function test_completed_order_replays_only_matching_revision_and_unit_and_rejects_new_issues(): void
    {
        $voucher = $this->release();
        $this->sendDispatches([$this->row(['material_revision' => null])])->assertStatus(207)->assertJsonPath('data.imported', 0);
        $this->sendDispatches([$this->row()])->assertOk()->assertJsonPath('data.imported', 1);
        DB::table('work_orders')->where('id', $voucher->work_order_id)->update(['status' => WorkOrder::STATUS_DONE]);
        $this->sendDispatches([$this->row(['material_revision' => 'A'])])->assertOk()
            ->assertJsonPath('data.skipped', 1)->assertJsonPath('data.results.0.status', 'skipped')
            ->assertJsonPath('data.results.0.idempotent_replay', true)->assertJsonPath('data.results.0.work_order_id', $voucher->work_order_id);
        $this->sendDispatches([
            $this->row(['material_revision' => null]), $this->row(['material_revision' => 'B']),
            $this->row(['unit_of_measure' => 'kg']), $this->row(['external_reference' => 'AFTER-DONE']),
        ])->assertStatus(207)->assertJsonCount(4, 'data.errors')
            ->assertJsonPath('data.errors.0.message', '同一 ERP 发料凭据的物料版本不一致。')
            ->assertJsonPath('data.errors.2.message', '同一 ERP 发料凭据的计量单位不一致。')
            ->assertJsonPath('data.errors.3.message', '工单当前不能发料。');
        $this->assertDatabaseCount('execution_transfers', 1);
    }

    public function test_long_split_references_with_identical_prefixes_remain_distinct(): void
    {
        $voucher = $this->release();
        $line = $voucher->lines()->sole();
        $line->update(['qty_requested' => '0.500']);
        $voucher->lines()->save($line->replicate()->fill(['line_no' => 2, 'qty_requested' => 1]));
        $voucher->lines()->save($line->replicate()->fill(['line_no' => 3]));
        $prefix = str_repeat('单', 99);
        foreach (['A', 'B'] as $suffix) {
            $key = $prefix.$suffix;
            $this->sendDispatches([$this->row(['external_reference' => $key, 'quantity' => 1])])->assertOk()
                ->assertJsonCount(2, 'data.results.0.transfer_ids');
            $this->assertDatabaseHas('execution_transfers', [
                'erp_external_key' => $key, 'reference' => mb_substr($key, 0, 72).'-'.substr(hash('sha256', $key), 0, 8).'#L2',
            ]);
        }
    }

    public function test_one_extra_approval_is_shared_by_binding_and_consumable_lines_across_and_within_dispatches(): void
    {
        $voucher = $this->release();
        $order = $voucher->workOrder;
        $line = $voucher->lines()->sole();
        $plan = Execution::plan($voucher->execution_release_id);
        $plan['direct_bom'] = array_values(Execution::directBom($plan));
        $plan['direct_bom'][] = [...$plan['direct_bom'][0], 'supply_mode' => 'factory_consumable', 'step' => 2];
        DB::table('execution_releases')->where('id', $voucher->execution_release_id)->update(['plan' => Execution::json($plan)]);
        $line->update(['qty_requested' => 3]);
        $consumable = $voucher->lines()->save($line->replicate()->fill([
            'line_no' => 2, 'step_no' => 2, 'supply_mode' => 'factory_consumable', 'is_consumable' => true,
        ]));
        $handoff = app(MaterialHandoffService::class);
        $handoff->extra($order, $line->material_id, 1, '追加用料', $this->fixture['users']['operator'], 'A');
        $id = DB::table('execution_extra_requests')->where('work_order_id', $order->id)->sole()->id;
        $handoff->approve($order, $id, 'engineering', $this->fixture['users']['engineer']);
        $handoff->approve($order, $id, 'quality', $this->fixture['users']['quality']);

        $this->sendDispatches([$this->row(['quantity' => 6])])->assertStatus(207)->assertJsonPath('data.imported', 0);
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->sendDispatches([$this->row(['quantity' => 5])])->assertOk()->assertJsonPath('data.imported', 1);
        $this->assertSame('3.0000', $line->fresh()->qty_issued);
        $this->assertSame('2.0000', $consumable->fresh()->qty_issued);
        $this->sendDispatches([$this->row(['external_reference' => 'DOUBLE-EXTRA', 'quantity' => 1])])
            ->assertStatus(207)->assertJsonPath('data.errors.0.message', '主材和辅料合计超过该版本的 BOM 应领量与已批准超领数量。');
        $lot = $this->stockLot('LOT-EXTRA');
        $this->useFixtureRole('receiving')->postJson(self::VOUCHERS."/$voucher->id/lines/$consumable->id/issue", [
            'lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'MANUAL-EXTRA',
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_transfers', 2);
    }

    public function test_automatic_issue_and_other_consumption_modes_prevent_double_booking(): void
    {
        $order = $this->release()->workOrder;
        $order->forceFill(['consumption_mode' => 'allocation'])->save();
        $this->sendDispatches([$this->row()])->assertStatus(207)->assertJsonPath('data.imported', 0);
        $order->forceFill(['consumption_mode' => null])->save();
        app(StockDocumentService::class)->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE, 'work_order_id' => $order->id,
            'warehouse_id' => $this->fixture['line']->warehouse_id, 'source_key' => 'auto-demo',
            'lines' => [['material_id' => $this->fixture['material']->id, 'quantity' => 1]],
        ]);
        $this->sendDispatches([$this->row()])->assertStatus(207)->assertJsonPath('data.imported', 0);
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->assertNull($order->fresh()->consumption_mode);
    }

    public function test_lot_snapshot_revision_is_used_by_prep_and_preserves_other_metadata(): void
    {
        $voucher = $this->release();
        $material = $this->fixture['material'];
        $headers = $this->headersFor(ApiScope::MasterDataWrite);
        $url = '/api/v1/erp/material-lots/import';
        $row = [
            'material_code' => $material->code, 'warehouse_code' => $this->fixture['line']->warehouse->code,
            'lot_number' => 'LOT-DEMO-SNAPSHOT', 'revision' => 'B', 'quantity_available' => 5,
        ];
        $this->postJson($url, ['lots' => [$row]], $headers)->assertOk();
        $lot = MaterialLot::where('lot_number', $row['lot_number'])->sole();
        $this->assertSame('B', $lot->extra_data['revision']);
        $this->getJson(self::VOUCHERS."/$voucher->id/prep-list")->assertOk()->assertJsonCount(0, 'data.items.0.suggested_lots');
        $lot->update(['extra_data' => ['revision' => 'B', 'source' => 'demo']]);
        $this->postJson($url, ['lots' => [[...$row, 'revision' => 'A']]], $headers)->assertOk();
        $this->assertSame('demo', $lot->fresh()->extra_data['source']);
        $this->getJson(self::VOUCHERS."/$voucher->id/prep-list")->assertOk()
            ->assertJsonPath('data.items.0.warehouse_available_qty', '5.0000');
        $this->fixture['line']->warehouse->update(['kind' => Warehouse::KIND_FINISHED_GOODS]);
        $this->getJson(self::VOUCHERS."/$voucher->id/prep-list")->assertOk()
            ->assertJsonPath('data.items.0.warehouse_available_qty', '0.0000')->assertJsonCount(0, 'data.items.0.suggested_lots');
        $this->fixture['line']->warehouse->update(['kind' => Warehouse::KIND_RAW_MATERIAL]);
        $this->postJson($url, ['lots' => [[...$row, 'revision' => '   ']]], $headers)->assertOk();
        $this->assertNull($lot->fresh()->extra_data['revision']);
    }
}
