<?php

namespace Tests\Feature\Api;

use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionErpVoucherSyncBatch as Batch;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\LinesideBalance;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Services\Erp\ErpMaterialDispatchService;
use App\Services\Execution\Execution;
use App\Services\Execution\LinesideLedger;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialVoucherService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Support\MaterialVoucherFixture;
use Tests\TestCase;

class VoucherErpDispatchSyncTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const BASE = '/api/mes/v1/warehouse/vouchers/';

    private const SOURCE = 'https://dispatch.example.test/read';

    private const SYNC = ['group_key' => 'erp_voucher_no:OUT-1', 'external_references' => ['REF-1']];

    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
        config(['execution.erp_read_feeds' => ['material_dispatch' => self::SOURCE],
            'execution.erp_read_tenant' => $this->fixture['line']->tenant_id,
            'execution.erp_snapshot_url' => null, 'execution.erp_dispatch_read_file' => null]);
        Http::fake([self::SOURCE => fn () => Http::response(['material_dispatches' => $this->rows])]);
        $this->rows = [$this->row()];
    }

    private function row(array $changes = []): array
    {
        return [...[
            'external_reference' => 'REF-1', 'erp_voucher_no' => 'OUT-1', 'lot_number' => 'LOT-1',
            'material_code' => $this->fixture['material']->code, 'material_revision' => 'A', 'quantity' => 2,
        ], ...$changes];
    }

    private function voucher(int $qty = 2, string $number = 'TEST-1'): Voucher
    {
        $this->executionAction('pmc', 'create-order', [
            'order_no' => $number, 'revision_id' => $this->fixture['revisions']['A']->id,
            'line_id' => $this->fixture['line']->id, 'quantity' => $qty,
        ]);
        $this->useFixtureRole('receiving');

        return Voucher::whereHas('workOrder', fn ($q) => $q->where('order_no', $number))->sole();
    }

    private function url(Voucher $voucher): string
    {
        return self::BASE.$voucher->id.'/erp-dispatches';
    }

    private function undo(int $batch): array
    {
        return ['batch_id' => $batch, 'reason' => '挂错工单/发料单'];
    }

    public function test_jobless_preview_is_manual_and_import_is_limited_to_the_requested_voucher_and_authoritative_fields(): void
    {
        $auto = $this->voucher(5);
        $request = app(MaterialVoucherService::class)->createProductionRequest($auto->workOrder, [[
            'material_id' => $this->fixture['material']->id, 'qty_requested' => 2,
        ]], $this->fixture['users']['operator']);
        $path = $this->url($request);
        $this->getJson($path)->assertOk()->assertJsonPath('data.voucher_has_erp_jobs', false)
            ->assertJsonPath('data.auto_sync_candidate_group_key', null)->assertJsonPath('data.candidates.0.match_type', 'suggested')
            ->assertJsonPath('data.candidates.0.rows.0.matched_line_id', $request->lines()->sole()->id)
            ->assertJsonPath('data.candidates.0.rows.0.eligible', true);
        $this->postJson("$path/sync", self::SYNC + ['quantity' => 1])->assertUnprocessable();
        $this->rows[0]['quantity'] = 3;
        $this->postJson("$path/sync", self::SYNC)->assertUnprocessable()->assertJsonPath('errors.execution.0', 'CDU-PUMP：超出本行待发量');
        $this->rows[0]['quantity'] = 2;
        $this->rows[0]['lot_number'] = 'NEW-LOT';
        $this->postJson("$path/sync", self::SYNC)->assertOk()->assertJsonPath('data.status', Voucher::ISSUED)
            ->assertJsonPath('data.execution_transfers.0.lot', 'NEW-LOT')->assertJsonPath('data.sync_batch.mode', 'import')
            ->assertJsonPath('data.sync_batch.can_rollback', true)->assertJsonPath('data.execution_transfers.0.signed_at', null);
        $this->assertSame('0.0000', $auto->lines()->sole()->qty_issued);
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 1);
        $this->getJson($path)->assertJsonCount(0, 'data.candidates');
        $this->postJson("$path/sync", self::SYNC)->assertUnprocessable();
        $this->assertDatabaseCount('execution_transfers', 1);
    }

    public function test_ranking_search_exclusion_of_occupied_jobs_and_exact_auto_match_are_unambiguous(): void
    {
        $voucher = $this->voucher();
        $other = $this->voucher(2, 'OTHER');
        $other->workOrder->erpJobs()->create(['erp_job_no' => 'USED', 'tenant_key' => $other->tenant_id]);
        $voucher->workOrder->forceFill(['erp_project_no' => 'P-1'])->save();
        $this->rows = [
            $this->row(['erp_job_no' => 'USED']),
            $this->row(['erp_voucher_no' => 'OUT-2', 'external_reference' => 'REF-2', 'erp_project_no' => 'P-1']),
            $this->row(['erp_voucher_no' => 'OUT-3', 'external_reference' => 'REF-3', 'work_order_no' => 'TEST-1']),
            $this->row(['erp_voucher_no' => 'OUT-2', 'external_reference' => 'SECOND', 'material_revision' => 'B']),
            $this->row(['erp_voucher_no' => 'OUT-4', 'external_reference' => 'REF-4']),
        ];
        $path = $this->url($voucher);
        $this->getJson($path)->assertOk()->assertJsonPath('data.auto_sync_candidate_group_key', null)
            ->assertJsonPath('data.candidates.0.match_type', 'exact')->assertJsonPath('data.candidates.1.erp_voucher_no', 'OUT-2')
            ->assertJsonPath('data.candidates.1.eligible_row_count', 1)->assertJsonPath('data.candidates.3.other_work_order_no', 'OTHER')
            ->assertJsonPath('data.candidates.3.can_bind_erp_job', false);
        $this->getJson("$path?q=second")->assertJsonCount(1, 'data.candidates')->assertJsonCount(2, 'data.candidates.0.rows');
        $this->postJson("$path/sync", self::SYNC + ['bind_erp_job' => true])->assertUnprocessable();
        $this->rows = [$this->rows[2]];
        $this->getJson($path)->assertJsonPath('data.auto_sync_candidate_group_key', 'erp_voucher_no:OUT-3');
        $this->rows[0]['unit_of_measure'] = '千克';
        $this->getJson($path)->assertJsonPath('data.auto_sync_candidate_group_key', null)->assertJsonPath('data.candidates.0.rows.0.eligible', false);
    }

    public function test_preview_and_post_use_the_same_lot_order_and_refuse_a_stale_release(): void
    {
        $voucher = $this->voucher();
        $path = $this->url($voucher);
        $this->rows = [
            $this->row(['lot_number' => 'LOT-2', 'quantity' => 1]),
            $this->row(['external_reference' => 'REF-2', 'quantity' => 1]),
        ];
        $sync = [...self::SYNC, 'external_references' => ['REF-1', 'REF-2']];
        $release = $voucher->execution_release_id;
        $voucher->update(['execution_release_id' => null]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.candidates.0.eligible_row_count', 0)
            ->assertJsonPath('data.candidates.0.rows.0.ineligible_reason', '发料单与当前工单下达版本不一致');
        $this->postJson("$path/sync", $sync)->assertUnprocessable();
        $voucher->update(['execution_release_id' => $release]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.candidates.0.rows.0.external_reference', 'REF-2')
            ->assertJsonPath('data.candidates.0.rows.1.external_reference', 'REF-1');
        $this->postJson("$path/sync", $sync)->assertOk();
        $this->assertSame(['REF-2', 'REF-1'], DB::table('execution_transfers')->orderBy('id')->pluck('erp_external_key')->all());
    }

    public function test_auto_sign_and_serial_cleanup_restore_stock_job_and_claim_for_the_correct_order(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $voucher = $this->voucher();
        $correct = $this->voucher(2, 'RIGHT');
        $line = $voucher->lines()->sole();
        $line->update(['requires_line_sign' => false]);
        $this->rows[0] += ['erp_job_no' => 'JOB-1', 'serials' => ['PART-1']];
        $path = $this->url($voucher);
        $id = $this->postJson("$path/sync", self::SYNC + ['bind_erp_job' => true])->assertOk()
            ->assertJsonPath('data.status', Voucher::RECEIVED)->assertJsonPath('data.sync_batch.bound_erp_job_no', 'JOB-1')
            ->assertJsonPath('data.missing_serial_summary.total_missing', 1)->assertJsonPath('data.sync_batch.can_rollback', true)
            ->assertJsonPath('data.execution_transfers.0.auto_signed', true)->json('data.sync_batch.id');
        $transfer = DB::table('execution_transfers')->sole();
        $this->assertSame($id, $transfer->erp_sync_batch_id);
        $this->assertDatabaseHas('execution_identifiers', ['identifier' => 'PART-1']);
        $this->assertDatabaseHas('lineside_balances', ['on_hand_qty' => 2]);
        $this->postJson($this->url($correct).'/sync', self::SYNC)->assertUnprocessable()->assertJsonPath('errors.execution.0', 'ERP 发料凭据 REF-1 已被其他工单认领，请刷新后重试。');
        $this->postJson($this->url($correct).'/rollback', $this->undo($id))->assertNotFound();
        $this->postJson("$path/rollback", $this->undo($id))->assertOk()->assertJsonPath('data.status', Voucher::REQUESTED)
            ->assertJsonPath('data.issued_at', null)->assertJsonPath('data.received_at', null)->assertJsonPath('data.erp_voucher_no', null)
            ->assertJsonPath('data.erp_sync_batches.0.can_rollback', false)->assertJsonPath('data.erp_sync_batches.0.rollback_reason', '挂错工单/发料单');
        $this->postJson("$path/rollback", $this->undo($id))->assertUnprocessable();
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 0);
        $this->assertDatabaseMissing('work_order_erp_jobs', ['erp_job_no' => 'JOB-1']);
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'PART-1']);
        $this->assertDatabaseMissing('execution_identifiers', ['identifier' => 'PART-1']);
        $this->assertDatabaseHas('lineside_balances', ['on_hand_qty' => 0]);
        $this->assertDatabaseHas('lineside_movements', ['movement_type' => 'return_to_warehouse', 'quantity_delta' => -2]);
        $this->assertDatabaseHas('stock_documents', ['id' => $transfer->stock_document_id, 'status' => 'cancelled']);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame([], $line->fresh()->linked_transfer_ids);
        $this->assertSame([], $line->fresh()->linked_stock_document_ids);
        $this->assertEmpty(MaterialLot::findOrFail($transfer->material_lot_id)->extra_data['erp_serial_digests']);
        foreach (['voucher_erp_dispatch_sync', 'voucher_erp_dispatch_rollback'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'entity_id' => $voucher->id]);
        }
        $this->getJson($this->url($correct))->assertJsonCount(1, 'data.candidates');
        $this->postJson($this->url($correct).'/sync', self::SYNC)->assertOk();
    }

    public function test_reconcile_and_reversal_preserve_manual_issue_and_do_not_overwrite_a_later_acknowledgement(): void
    {
        $voucher = $this->voucher();
        $voucher->update(['erp_notes' => '原备注']);
        $path = $this->url($voucher);
        $this->postJson("$path/sync", self::SYNC + ['mode' => 'reconcile'])->assertUnprocessable();
        app(MaterialVoucherService::class)->issueLine($voucher, $voucher->lines()->sole(), [
            'lot' => $this->stockLot('LOT-1')->lot_number, 'quantity' => 2,
        ], $this->fixture['users']['receiving']);
        $doc = StockDocument::findOrFail(DB::table('execution_transfers')->sole()->stock_document_id);
        $this->getJson($path)->assertJsonPath('data.recommended_mode', 'reconcile')->assertJsonPath('data.has_pending_issue', false);
        $this->postJson("$path/sync", self::SYNC + ['mode' => 'import'])->assertUnprocessable();
        foreach ([false, true] as $acknowledge) {
            $id = $this->postJson("$path/sync", self::SYNC + ['notes' => '新备注'])->assertOk()
                ->assertJsonPath('data.erp_sync_status', 'posted')->assertJsonPath('data.sync_batch.mode', 'reconcile')
                ->assertJsonCount(1, 'data.execution_transfers')->json('data.sync_batch.id');
            $this->assertSame($id, $doc->refresh()->voucher_erp_stamp['batch_id']);
            $global = app(ErpMaterialDispatchService::class);
            $this->assertSame(1, $global->import([$this->row(['work_order_no' => 'TEST-1'])])['skipped']);
            $this->assertSame('同一 ERP 发料凭据与已关联的发料明细不一致。',
                $global->import([$this->row(['work_order_no' => 'TEST-1', 'quantity' => 1])])['errors'][0]['message']);
            if ($acknowledge) {
                $doc->update(['erp_reference' => 'NEW']);
            }
            $this->postJson("$path/rollback", $this->undo($id))->assertOk()->assertJsonPath('data.erp_notes', '原备注')
                ->assertJsonPath('data.erp_voucher_no', null)->assertJsonCount(1, 'data.execution_transfers');
            $this->assertSame($acknowledge ? 'NEW' : null, $doc->refresh()->erp_reference);
            $this->assertNull($doc->voucher_erp_stamp);
            $this->assertTrue($doc->isPosted());
            $this->assertDatabaseCount('execution_erp_dispatch_claims', 0);
        }
    }

    public function test_reconcile_rejects_a_document_already_acknowledged_or_independently_referenced_without_claiming(): void
    {
        $voucher = $this->voucher();
        $path = $this->url($voucher);
        app(MaterialVoucherService::class)->issueLine($voucher, $voucher->lines()->sole(), [
            'lot' => $this->stockLot('LOT-1')->lot_number, 'quantity' => 2,
        ], $this->fixture['users']['receiving']);
        $doc = StockDocument::findOrFail(DB::table('execution_transfers')->sole()->stock_document_id);
        foreach ([['erp_reference' => 'OTHER'], ['erp_reference' => null, 'erp_synced_at' => now()]] as $state) {
            $doc->forceFill($state)->save();
            $this->getJson($path)->assertOk()->assertJsonPath('data.candidates.0.eligible_row_count', 0)
                ->assertJsonPath('data.candidates.0.rows.0.eligible', false)
                ->assertJsonPath('data.candidates.0.rows.0.ineligible_reason', '本行发料单据已同步 ERP 或已关联独立 ERP 凭证');
            $this->postJson("$path/sync", self::SYNC)->assertUnprocessable()
                ->assertJsonPath('errors.execution.0', '所选物料的发料单据均已完成 ERP 同步或已关联独立 ERP 凭证，无需重复关联。');
            $this->assertNull($voucher->refresh()->erp_voucher_no);
            $this->assertDatabaseCount('execution_erp_dispatch_claims', 0);
            $this->assertDatabaseCount('execution_erp_voucher_sync_batches', 0);
        }
    }

    public function test_partial_reconciliation_stays_pending_until_all_issues_are_acknowledged_and_reverts_to_pending(): void
    {
        $voucher = $this->voucher();
        $path = $this->url($voucher);
        $plan = Execution::plan($voucher->execution_release_id);
        $plan['direct_bom'] = array_values(Execution::directBom($plan));
        $plan['direct_bom'][] = [...$plan['direct_bom'][0], 'revision' => 'B'];
        DB::table('execution_releases')->where('id', $voucher->execution_release_id)->update(['plan' => Execution::json($plan)]);
        $first = $voucher->lines()->sole();
        $second = $first->replicate()->fill(['line_no' => 2, 'material_revision' => 'B']);
        $second->save();
        foreach ([$first, $second] as $line) {
            app(MaterialVoucherService::class)->issueLine($voucher, $line, [
                'lot' => $this->stockLot('LOT-'.$line->line_no, null, $line->material_revision)->lot_number, 'quantity' => 2,
            ], $this->fixture['users']['receiving']);
        }
        $this->postJson("$path/sync", self::SYNC)->assertOk()->assertJsonPath('data.erp_sync_status', 'pending')
            ->assertJsonPath('data.erp_synced_at', null)->assertJsonPath('data.erp_voucher_no', 'OUT-1');
        $this->rows = [$this->row(['external_reference' => 'REF-2', 'lot_number' => 'LOT-2', 'material_revision' => 'B', 'erp_voucher_no' => 'OUT-2'])];
        $id = $this->postJson("$path/sync", ['group_key' => 'erp_voucher_no:OUT-2', 'external_references' => ['REF-2']])
            ->assertOk()->assertJsonPath('data.erp_sync_status', 'posted')->json('data.sync_batch_id');
        $this->assertNotNull($voucher->refresh()->erp_synced_at);
        $this->postJson("$path/rollback", $this->undo($id))->assertOk()->assertJsonPath('data.erp_sync_status', 'pending')
            ->assertJsonPath('data.erp_synced_at', null)->assertJsonPath('data.erp_voucher_no', 'OUT-1');
        $this->getJson($path)->assertOk()->assertJsonPath('data.candidates.0.rows.0.eligible', true);
        $this->assertDatabaseCount('execution_transfers', 2);
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 1);
    }

    public function test_global_import_replays_but_another_order_cannot_claim_and_global_batches_can_be_reversed(): void
    {
        $voucher = $this->voucher();
        $other = $this->voucher(2, 'OTHER');
        $service = app(ErpMaterialDispatchService::class);
        $row = $this->row(['work_order_no' => 'TEST-1', 'erp_voucher_no' => '', 'erp_transaction_id' => '  ']);
        $this->assertSame(1, $service->import([$row])['imported']);
        $this->assertSame(1, $service->import([$row])['skipped']);
        $this->assertSame('该 ERP 发料凭据已被其他工单认领。', $service->import([array_replace($row, ['work_order_no' => 'OTHER'])])['errors'][0]['message']);
        $this->assertDatabaseCount('execution_erp_voucher_sync_batches', 1);
        $path = $this->url($voucher);
        $batch = $this->getJson($path)->assertOk()->assertJsonPath('data.sync_batches.0.match_type', 'global')
            ->assertJsonPath('data.sync_batches.0.erp_voucher_no', 'REF-1')
            ->assertJsonPath('data.sync_batches.0.can_rollback', true)->json('data.sync_batches.0.id');
        $this->postJson("$path/rollback", $this->undo($batch))->assertOk();
        $this->assertArrayNotHasKey('revision', MaterialLot::where('lot_number', 'LOT-1')->sole()->extra_data);
        $this->postJson($this->url($other).'/sync', self::SYNC)->assertOk();
    }

    public function test_global_split_reference_is_reversed_as_one_indivisible_claim(): void
    {
        $voucher = $this->voucher();
        $voucher->lines()->sole()->update(['qty_requested' => 1]);
        $other = app(MaterialVoucherService::class)->createProductionRequest($voucher->workOrder, [[
            'material_id' => $this->fixture['material']->id, 'qty_requested' => 1,
        ]], $this->fixture['users']['operator']);
        $result = app(ErpMaterialDispatchService::class)->import([$this->row(['work_order_no' => 'TEST-1'])]);
        $this->assertSame(1, $result['imported']);
        $this->assertDatabaseCount('execution_erp_voucher_sync_batches', 2);
        $batch = Batch::where('voucher_id', $other->id)->sole();
        $this->postJson($this->url($other).'/rollback', $this->undo($batch->id))->assertOk();
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 0);
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->assertSame(2, Batch::whereNotNull('rolled_back_at')->count());
        $this->assertSame('0.0000', $voucher->lines()->sole()->qty_issued);
    }

    public function test_already_signed_batch_is_rechecked_for_consumption_cases_discrepancies_and_returns(): void
    {
        $voucher = $this->voucher();
        $voucher->lines()->sole()->update(['requires_line_sign' => false]);
        $path = $this->url($voucher);
        $id = $this->postJson("$path/sync", self::SYNC)->assertOk()->json('data.sync_batch.id');
        $transfer = DB::table('execution_transfers')->sole();
        DB::table('lineside_balances')->update(['on_hand_qty' => 1]);
        $this->getJson($path)->assertJsonPath('data.sync_batches.0.can_rollback', false);
        $this->postJson("$path/rollback", $this->undo($id))->assertUnprocessable()->assertJsonPath('errors.execution.0', '线边仓余额不足，物料可能已被消耗，无法一键回退。');
        DB::table('lineside_balances')->update(['on_hand_qty' => 2]);
        foreach (['returned_qty', 'supplemented_qty', 'written_off_qty'] as $field) {
            DB::table('execution_transfers')->update([$field => 1]);
            $this->postJson("$path/rollback", $this->undo($id))->assertUnprocessable();
            DB::table('execution_transfers')->update([$field => 0]);
        }
        ExecutionBadPartCase::create([
            'tenant_id' => $voucher->tenant_id, 'case_no' => 'BP-1', 'work_order_id' => $voucher->work_order_id,
            'material_lot_id' => $transfer->material_lot_id, 'material_id' => $this->fixture['material']->id,
            'step_no' => 1, 'quantity' => 1, 'defect_reason' => '开箱破损',
            'reported_by' => $this->fixture['users']['operator']->id, 'reported_at' => now(), 'status' => 'registered',
        ]);
        $this->postJson("$path/rollback", $this->undo($id))->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '本批物料已被在制整机投用或进入坏件流程，无法一键回退，请先撤销误绑或走退料流程。');
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 1);
        $this->assertDatabaseHas('stock_documents', ['id' => $transfer->stock_document_id, 'status' => 'posted']);
    }

    public function test_late_ledger_failure_rolls_back_all_compensations_including_serial_cleanup(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $voucher = $this->voucher();
        $voucher->lines()->sole()->update(['requires_line_sign' => false]);
        $this->rows[0]['serials'] = ['PART-1'];
        $path = $this->url($voucher);
        $id = $this->postJson("$path/sync", self::SYNC)->assertOk()->json('data.sync_batch.id');
        $this->app->forgetInstance(LinesideWarehouseService::class);
        $this->mock(LinesideLedger::class)->shouldReceive('post')->once()
            ->andThrow(ValidationException::withMessages(['execution' => '线边冲销失败']));
        $this->postJson("$path/rollback", $this->undo($id))->assertUnprocessable()->assertJsonPath('errors.execution.0', '线边冲销失败');
        $this->assertNull(Batch::findOrFail($id)->rolled_back_at);
        $this->assertDatabaseHas('execution_identifiers', ['identifier' => 'PART-1']);
        $this->assertDatabaseHas('stock_documents', ['erp_reference' => 'OUT-1', 'status' => 'posted']);
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 1);
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'voucher_erp_dispatch_rollback']);
    }

    public function test_competing_claim_between_preview_and_insert_rolls_back_every_reference_and_job(): void
    {
        $voucher = $this->voucher(4);
        $other = $this->voucher(4, 'OTHER');
        $this->rows = [$this->row(['erp_job_no' => 'JOB-1']), $this->row([
            'erp_job_no' => 'JOB-1', 'external_reference' => 'REF-2', 'lot_number' => 'LOT-2',
        ])];
        $raced = false;
        // Simulate a winner after the last availability check but before the unique insert.
        Batch::created(function () use ($other, &$raced) {
            $raced = true;
            DB::table('execution_erp_dispatch_claims')->insert([
                'tenant_key' => $other->tenant_id, 'tenant_id' => $other->tenant_id, 'erp_external_key' => 'REF-2',
                'work_order_id' => $other->work_order_id, 'voucher_id' => $other->id,
            ]);
        });
        $this->postJson($this->url($voucher).'/sync', [
            ...self::SYNC, 'external_references' => ['REF-2', 'REF-1'], 'bind_erp_job' => true,
        ])->assertUnprocessable()->assertJsonPath('errors.execution.0', 'ERP 发料凭据 REF-2 已被其他工单认领，请刷新后重试。');
        $this->assertTrue($raced);
        $this->assertDatabaseMissing('execution_erp_dispatch_claims', ['erp_external_key' => 'REF-1']);
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->assertDatabaseCount('execution_erp_voucher_sync_batches', 0);
        $this->assertDatabaseMissing('work_order_erp_jobs', ['erp_job_no' => 'JOB-1']);
    }

    public function test_out_of_order_rollback_preserves_the_remaining_batch_and_releases_only_its_own_binding(): void
    {
        $voucher = $this->voucher(4);
        $path = $this->url($voucher);
        $voucher->update(['erp_notes' => '起始状态', 'erp_voucher_no' => 'OLD']);
        $this->rows[0]['erp_job_no'] = 'JOB-1';
        $first = $this->postJson("$path/sync", self::SYNC + ['bind_erp_job' => true, 'notes' => '第一笔'])
            ->assertOk()->json('data.sync_batch.id');
        $this->rows = [$this->row(['erp_job_no' => 'JOB-1', 'erp_voucher_no' => 'OUT-2', 'external_reference' => 'REF-2'])];
        $second = $this->postJson("$path/sync", ['group_key' => 'erp_voucher_no:OUT-2', 'external_references' => ['REF-2'], 'notes' => '第二笔'])
            ->assertOk()->json('data.sync_batch.id');
        $this->postJson("$path/rollback", $this->undo($first))->assertOk()
            ->assertJsonPath('data.erp_voucher_no', 'OUT-2')->assertJsonPath('data.erp_notes', '第二笔')
            ->assertJsonPath('data.lines.0.qty_issued', '2.0000')->assertJsonPath('data.work_order.erp_job_nos', ['JOB-1']);
        $this->assertSame('A', MaterialLot::where('lot_number', 'LOT-1')->sole()->extra_data['revision']);
        $this->postJson("$path/rollback", $this->undo($second))->assertOk()
            ->assertJsonPath('data.erp_voucher_no', 'OLD')->assertJsonPath('data.erp_notes', '起始状态')
            ->assertJsonPath('data.work_order.erp_job_nos', []);
    }

    public function test_mounted_erp_serial_and_consumed_non_serial_lot_each_block_reversal(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $voucher = $this->voucher(4);
        $voucher->lines()->sole()->update(['requires_line_sign' => false]);
        $this->rows[0]['serials'] = ['PART-1'];
        $path = $this->url($voucher);
        $id = $this->postJson("$path/sync", self::SYNC)->assertOk()->json('data.sync_batch.id');
        $part = SerialUnit::where('serial_no', 'PART-1')->sole();
        $unit = SerialUnit::factory()->create(['work_order_id' => $voucher->work_order_id, 'tenant_id' => $voucher->tenant_id]);
        $binding = ['tenant_id' => $voucher->tenant_id, 'serial_unit_id' => $unit->id, 'bound_at' => now(), 'quantity' => 1];
        DB::table('serial_unit_components')->insert($binding + [
            'identifier' => 'PART-1', 'material_lot_id' => $part->extra_data['received_lot_id'], 'component_serial_unit_id' => $part->id,
        ]);
        $this->postJson("$path/rollback", $this->undo($id))->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '本批同步的零件 SN 已被整机绑定或占用，请先撤销误绑后再回退。');
        $this->assertDatabaseHas('execution_identifiers', ['identifier' => 'PART-1']);
        $this->rows = [$this->row(['lot_number' => 'LOT-2', 'external_reference' => 'REF-2'])];
        $next = $this->postJson("$path/sync", [...self::SYNC, 'external_references' => ['REF-2']])->assertOk()->json('data.sync_batch.id');
        DB::table('serial_unit_components')->insert($binding + [
            'identifier' => 'LOT-2', 'material_lot_id' => MaterialLot::where('lot_number', 'LOT-2')->sole()->id,
        ]);
        $this->postJson("$path/rollback", $this->undo($next))->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '本批物料已被在制整机投用或进入坏件流程，无法一键回退，请先撤销误绑或走退料流程。');
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 2);
    }

    private function makeConsumable(Voucher $voucher): void
    {
        $plan = Execution::plan($voucher->execution_release_id);
        $plan['direct_bom'] = array_values(Execution::directBom($plan));
        $plan['direct_bom'][0]['supply_mode'] = 'factory_consumable';
        DB::table('execution_releases')->where('id', $voucher->execution_release_id)->update(['plan' => Execution::json($plan)]);
        $voucher->lines()->sole()->update(['is_consumable' => true, 'supply_mode' => 'factory_consumable', 'requires_line_sign' => false]);
    }

    public function test_consumable_lots_share_one_balance_and_must_be_checked_in_aggregate(): void
    {
        $voucher = $this->voucher(4);
        $this->makeConsumable($voucher);
        $this->rows[] = $this->row(['lot_number' => 'LOT-2', 'external_reference' => 'REF-2']);
        $path = $this->url($voucher);
        $id = $this->postJson("$path/sync", [...self::SYNC, 'external_references' => ['REF-1', 'REF-2']])
            ->assertOk()->assertJsonPath('data.sync_batch.transfer_count', 2)->json('data.sync_batch.id');
        DB::table('lineside_balances')->where('category', 'consumable')->update(['on_hand_qty' => 3]);
        $this->postJson("$path/rollback", $this->undo($id))->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '线边仓余额不足，物料可能已被消耗，无法一键回退。');
        $this->assertDatabaseCount('execution_transfers', 2);
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 2);
    }

    public function test_consumable_backflush_cannot_draw_on_the_remaining_balance_of_another_order_during_rollback(): void
    {
        $first = $this->voucher();
        $second = $this->voucher(2, 'TEST-2');
        $this->makeConsumable($first);
        $this->makeConsumable($second);
        $path = $this->url($first);
        $id = $this->postJson("$path/sync", self::SYNC)->assertOk()->json('data.sync_batch_id');
        $this->rows = [$this->row(['external_reference' => 'REF-2', 'lot_number' => 'LOT-2'])];
        $other = $this->postJson($this->url($second).'/sync', [...self::SYNC, 'external_references' => ['REF-2']])
            ->assertOk()->json('data.sync_batch_id');
        $balance = LinesideBalance::where('category', 'consumable')->sole();
        $this->assertSame('4.0000', $balance->on_hand_qty);
        app(LinesideLedger::class)->append($balance, [
            'work_order_id' => $first->work_order_id, 'movement_type' => 'consumable_backflush',
            'quantity_delta' => '-2', 'idempotency_key' => 'consumable_backflush:TEST-1',
        ]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.sync_batches.0.can_rollback', false);
        $this->postJson("$path/rollback", $this->undo($id))->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '本批物料已被在制整机投用或进入坏件流程，无法一键回退，请先撤销误绑或走退料流程。');
        $this->assertSame('2.0000', $balance->refresh()->on_hand_qty);
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 2);
        $this->postJson($this->url($second).'/rollback', $this->undo($other))->assertOk();
        $this->assertSame('0.0000', $balance->refresh()->on_hand_qty);
    }

    public function test_revisionless_erp_lot_can_move_to_a_different_revision_after_rollback(): void
    {
        $first = $this->voucher();
        $second = $this->voucher(2, 'TEST-B');
        unset($this->rows[0]['material_revision']);
        $path = $this->url($first);
        $id = $this->postJson("$path/sync", self::SYNC)->assertOk()->json('data.sync_batch_id');
        $lot = MaterialLot::where('lot_number', 'LOT-1')->sole();
        $this->assertSame('A', $lot->extra_data['revision']);
        $this->postJson("$path/rollback", $this->undo($id))->assertOk();
        $this->assertArrayNotHasKey('revision', $lot->refresh()->extra_data);
        $this->assertSame('erp_dispatch', $lot->extra_data['source']);
        $plan = Execution::plan($second->execution_release_id);
        $plan['direct_bom'] = array_values(Execution::directBom($plan));
        $plan['direct_bom'][0]['revision'] = 'B';
        DB::table('execution_releases')->where('id', $second->execution_release_id)->update(['plan' => Execution::json($plan)]);
        $second->lines()->update(['material_revision' => 'B']);
        $path = $this->url($second);
        $this->getJson($path)->assertOk()->assertJsonPath('data.candidates.0.rows.0.eligible', true);
        $id = $this->postJson("$path/sync", self::SYNC)->assertOk()->json('data.sync_batch_id');
        $this->assertSame('B', $lot->refresh()->extra_data['revision']);
        $this->assertDatabaseHas('execution_transfers', ['material_lot_id' => $lot->id, 'work_order_id' => $second->work_order_id, 'actual_revision' => 'B']);
        $this->postJson("$path/rollback", $this->undo($id))->assertOk();
        $this->assertArrayNotHasKey('revision', $lot->refresh()->extra_data);
    }

    public function test_duplicate_feed_references_compare_decimal_values_but_preserve_identifier_leading_zeroes(): void
    {
        $path = $this->url($this->voucher());
        $this->rows = [$this->row(['lot_number' => '001']), array_reverse($this->row(['lot_number' => '001', 'quantity' => '2.000']))];
        $this->getJson($path)->assertOk()->assertJsonPath('data.candidates.0.total_row_count', 1);
        $this->rows[1]['lot_number'] = '1';
        $this->getJson($path)->assertUnprocessable()->assertJsonPath('errors.execution.0', 'ERP 发料凭据 REF-1 存在多条不一致的记录，请核对只读源。');
        $this->postJson("$path/sync", self::SYNC)->assertUnprocessable();
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 0);
    }

    public function test_rollback_clears_a_resolved_short_receipt_reason(): void
    {
        $voucher = $this->voucher();
        $path = $this->url($voucher);
        $id = $this->postJson("$path/sync", self::SYNC)->assertOk()->json('data.sync_batch_id');
        $line = app(MaterialVoucherService::class)->receiveLine($voucher, $voucher->lines()->sole(), [
            'lot' => 'LOT-1', 'quantity' => 1, 'discrepancy_reason' => '短收一件',
        ], $this->fixture['users']['operator']);
        $this->assertSame('1.0000', $line->qty_discrepancy);
        $this->postJson("$path/rollback", $this->undo($id))->assertOk();
        $this->assertSame('0.0000', $line->refresh()->qty_discrepancy);
        $this->assertNull($line->discrepancy_reason);
    }

    public function test_rollback_keeps_serials_registered_before_or_after_the_import_and_respects_closed_status(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $voucher = $this->voucher();
        $path = $this->url($voucher);
        $lot = $this->stockLot('LOT-1');
        $registry = app(LotSerialRegistry::class);
        $registry->supplementLotSerials($lot, ['RECEIVED']);
        $this->rows[0]['serials'] = ['RECEIVED', 'DISPATCHED'];
        $id = $this->postJson("$path/sync", self::SYNC)->assertOk()->json('data.sync_batch.id');
        $registry->supplementLotSerials($lot, ['LATER']);
        foreach ([Voucher::CLOSED, Voucher::CANCELLED] as $status) {
            $voucher->update(['status' => $status]);
            $this->getJson($path)->assertOk()->assertJsonPath('data.sync_batches.0.can_rollback', false);
            $this->postJson("$path/rollback", $this->undo($id))->assertUnprocessable();
            $this->postJson("$path/sync", self::SYNC)->assertUnprocessable();
        }
        $voucher->update(['status' => Voucher::ISSUED]);
        $this->postJson("$path/rollback", $this->undo($id))->assertOk();
        $this->assertDatabaseMissing('execution_identifiers', ['identifier' => 'DISPATCHED']);
        foreach (['RECEIVED', 'LATER'] as $sn) {
            $this->assertDatabaseHas('execution_identifiers', ['identifier' => $sn]);
            $this->assertDatabaseHas('serial_units', ['serial_no' => $sn]);
        }
        $this->assertSame('10.0000', $lot->fresh()->quantity_available);
        $this->assertSame('A', $lot->fresh()->extra_data['revision']);
    }

    public function test_read_file_has_priority_over_unified_snapshot_and_emergency_orders_cannot_import(): void
    {
        $voucher = $this->voucher();
        $path = $this->url($voucher);
        $file = tmpfile();
        try {
            $row = $this->row(['external_reference' => 'FILE-1', 'erp_voucher_no' => '', 'erp_job_no' => '', 'work_order_no' => '']);
            fwrite($file, Execution::json([$row]));
            config(['execution.erp_read_feeds' => [], 'execution.erp_dispatch_read_file' => stream_get_meta_data($file)['uri'],
                'execution.erp_snapshot_url' => self::SOURCE]);
            $this->getJson($path)->assertOk()->assertJsonPath('data.candidates.0.group_key', 'external_reference:FILE-1')
                ->assertJsonPath('data.auto_sync_candidate_group_key', null);
        } finally {
            fclose($file);
        }
        config(['execution.erp_dispatch_read_file' => null]);
        $voucher->update(['voucher_type' => Voucher::EMERGENCY_REISSUE]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.recommended_mode', 'reconcile')
            ->assertJsonPath('data.candidates.0.erp_voucher_no', 'OUT-1')->assertJsonPath('data.candidates.0.rows.0.eligible', false);
        $this->postJson("$path/sync", self::SYNC + ['mode' => 'import'])->assertUnprocessable();
        $this->postJson("$path/sync", self::SYNC)->assertUnprocessable();
        $this->assertDatabaseCount('execution_transfers', 0);
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 0);
    }

    public function test_migration_backfills_existing_transfers_once_per_tenant_and_reference(): void
    {
        $voucher = $this->voucher();
        $line = $voucher->lines()->sole();
        $line->update(['qty_requested' => 1]);
        $voucher->lines()->save($line->replicate()->fill(['line_no' => 2]));
        $this->postJson($this->url($voucher).'/sync', self::SYNC)->assertOk()->assertJsonPath('data.sync_batch.transfer_count', 2);
        $migration = require database_path('migrations/2026_12_22_100000_add_voucher_erp_dispatch_sync_batches.php');
        $migration->down();
        $migration->up();
        $this->assertDatabaseCount('execution_transfers', 2);
        $this->assertDatabaseCount('execution_erp_dispatch_claims', 1);
        $this->assertDatabaseHas('execution_erp_dispatch_claims', [
            'tenant_key' => $voucher->tenant_id, 'erp_external_key' => 'REF-1', 'voucher_id' => $voucher->id,
            'work_order_id' => $voucher->work_order_id, 'sync_batch_id' => null,
        ]);
    }

    public function test_missing_feed_auth_line_scope_tenant_and_strict_payload_boundaries(): void
    {
        $voucher = $this->voucher();
        $path = $this->url($voucher);
        config(['execution.erp_read_feeds' => []]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.message', '尚未配置 ERP 发料只读数据源。')->assertJsonCount(0, 'data.candidates');
        $this->getJson($path.'?q='.str_repeat('a', 101))->assertUnprocessable();
        $this->postJson("$path/sync", ['group_key' => 'x', 'external_references' => ['a', 'a']])->assertUnprocessable();
        $this->postJson("$path/rollback", ['batch_id' => 1, 'reason' => '  '])->assertUnprocessable();
        $this->useFixtureRole('operator')->getJson($path)->assertForbidden();
        $this->postJson("$path/sync", self::SYNC)->assertForbidden();
        $this->postJson("$path/rollback", $this->undo(1))->assertForbidden();
        config(['execution.erp_read_tenant' => $voucher->tenant_id + 1]);
        $this->useFixtureRole('receiving')->getJson($path)->assertForbidden();
        $this->postJson("$path/sync", self::SYNC)->assertForbidden();
        $this->postJson("$path/rollback", $this->undo(1))->assertForbidden();
        config(['execution.erp_read_tenant' => $voucher->tenant_id]);
        $this->fixture['users']['outside'] = User::factory()->create(['tenant_id' => $voucher->tenant_id])->givePermissionTo('receiving.receive');
        $this->useFixtureRole('outside')->getJson($path)->assertNotFound();
        $this->postJson("$path/sync", self::SYNC)->assertNotFound();
        $other = $this->fixture['users']['other'] = $this->userInOtherTenant('receiving.receive');
        $this->useFixtureRole('other');
        app(TenantContext::class)->within($other->tenant_id, function () use ($path) {
            $this->getJson($path)->assertNotFound();
            $this->postJson("$path/rollback", $this->undo(1))->assertNotFound();
        });
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->getJson($path)->assertUnauthorized();
    }

    public function test_invalid_dispatch_rows_are_reported_and_missing_unified_section_is_safe(): void
    {
        $voucher = $this->voucher();
        $this->rows[] = ['quantity' => -1];
        $this->rows[] = 'invalid';
        $path = $this->url($voucher);
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.candidates')
            ->assertJsonPath('data.auto_sync_candidate_group_key', null)
            ->assertJsonPath('data.warnings.0', '已过滤 2 条无效发料记录，请核对源文件行号 2、3。');
        $url = 'https://unified.example.test/erp';
        config(['execution.erp_read_feeds' => [], 'execution.erp_snapshot_url' => $url]);
        Http::fake([$url => Http::response(['sales' => []])]);
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.candidates')
            ->assertJsonPath('data.message', '统一快照未提供发料记录，请核对 ERP 只读数据源。');
        config(['execution.erp_read_feeds.material_dispatch' => $url]);
        $this->getJson($path)->assertUnprocessable();
        $this->assertDatabaseCount('execution_transfers', 0);
    }
}
