<?php

namespace Tests\Feature\Api;

use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\LinesideLedger;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Quality\MaterialLotStopService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\MaterialVoucherFixture;
use Tests\TestCase;

class MaterialVoucherBatchSignAndPdfTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const BASE = '/api/mes/v1/warehouse/vouchers';

    private const TERMINAL = '/station-terminal/material-sign/batch-sign';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
    }

    private function voucher(int $qty): Voucher
    {
        return Voucher::where('work_order_id', $this->releaseOrder($qty)->id)->sole();
    }

    private function issue(Voucher $voucher, string $code, int $qty = 1): int
    {
        $line = app(MaterialVoucherService::class)->issueLine($voucher, $voucher->lines()->sole(), [
            'lot' => $this->stockLot($code)->lot_number, 'quantity' => $qty,
        ], $this->fixture['users']['receiving']);

        return collect($line->linked_transfer_ids)->last();
    }

    public function test_selected_and_whole_receipts_preserve_shortages_and_auto_receipts(): void
    {
        $voucher = $this->voucher(6);
        $line = $voucher->lines()->sole();
        $base = self::BASE."/$voucher->id";
        $short = $this->issue($voucher, 'LOT-SHORT', 2);
        $first = $this->issue($voucher, 'LOT-FIRST');
        $second = $this->issue($voucher, 'LOT-SECOND');
        $erp = $this->issue($voucher, 'LOT-ERP');
        DB::table('execution_transfers')->where('id', $erp)->update(['issued_by' => null, 'issued_source' => 'erp']);
        $line->update(['requires_line_sign' => false]);
        $auto = $this->issue($voucher, 'LOT-AUTO');
        $line->update(['requires_line_sign' => true]);
        $this->useFixtureRole('operator')->postJson("$base/lines/$line->id/receive", [
            'lot' => 'LOT-SHORT', 'transfer_id' => $short, 'quantity' => 1, 'discrepancy_reason' => '少一件',
        ])->assertOk()->assertJsonPath('data.status', Voucher::DISCREPANCY);
        $this->postJson("$base/batch-receive", ['transfer_ids' => [$second, $first]])->assertOk()
            ->assertJsonPath('data.batch_result.signed_transfer_ids', [$first, $second])
            ->assertJsonPath('data.lines.0.qty_received', '4.0000');
        $this->postJson("$base/batch-receive", ['mode' => 'all'])->assertOk()
            ->assertJsonPath('data.batch_result.signed_count', 1)
            ->assertJsonPath('data.batch_result.signed_transfer_ids', [$erp])
            ->assertJsonCount(4, 'data.batch_result.skipped')
            ->assertJsonPath('data.lines.0.qty_received', '5.0000')
            ->assertJsonPath('data.lines.0.qty_discrepancy', '1.0000')
            ->assertJsonPath('data.lines.0.discrepancy_reason', '少一件')
            ->assertJsonPath('data.status', Voucher::DISCREPANCY);
        $this->postJson("$base/batch-receive")->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseHas('execution_transfers', ['id' => $auto, 'auto_signed' => true, 'signed_by' => $this->fixture['users']['receiving']->id]);
        $this->assertDatabaseHas('execution_transfers', ['id' => $short, 'received_qty' => 1]);
        $this->assertDatabaseCount('lineside_movements', 5);
    }

    public function test_lineside_post_failure_reverts_all_signatures_and_voucher_totals(): void
    {
        $voucher = $this->voucher(2);
        $this->issue($voucher, 'ROLLBACK-A');
        $this->issue($voucher, 'ROLLBACK-B');
        $this->app->forgetInstance(LinesideWarehouseService::class);
        $this->mock(LinesideLedger::class)->shouldReceive('post')->once()
            ->andThrow(ValidationException::withMessages(['execution' => '线边入账失败']));
        $this->useFixtureRole('operator')->postJson(self::BASE."/$voucher->id/batch-receive", ['mode' => 'all'])
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', '线边入账失败');
        $this->assertSame(2, DB::table('execution_transfers')->whereNull('signed_at')->count());
        $this->assertSame('0.0000', $voucher->lines()->sole()->qty_received);
        $this->assertSame(Voucher::ISSUED, $voucher->fresh()->status);
        $this->assertDatabaseCount('lineside_movements', 0);
    }

    public function test_emergency_batch_receipt_closes_a_disposed_unboxing_case(): void
    {
        $order = $this->releaseOrder(1);
        $operator = $this->fixture['users']['operator'];
        $lot = $this->stockLot('UNBOX-OLD');
        $case = ExecutionBadPartCase::create([
            'tenant_id' => $order->tenant_id, 'case_no' => 'BP-UNBOX', 'work_order_id' => $order->id,
            'material_lot_id' => $lot->id, 'material_id' => $lot->material_id, 'material_code' => $lot->material->code,
            'material_revision' => 'A', 'step_no' => 1, 'quantity' => 1, 'defect_reason' => '开箱破损',
            'quarantine_scanned_at' => now(), 'quarantine_disposition' => 'scrapped', 'quarantine_disposed_at' => now(),
            'quarantine_disposed_by' => $this->fixture['users']['quality']->id, 'reported_by' => $operator->id,
            'reported_at' => now(), 'status' => ExecutionBadPartCase::CLOSED, 'closed_at' => now(),
        ]);
        $voucher = app(MaterialVoucherService::class)->createEmergencyReissue($case, $operator);
        $this->issue($voucher, 'UNBOX-NEW');
        $this->assertSame(ExecutionBadPartCase::REISSUE_REQUESTED, $case->fresh()->status);
        $this->useFixtureRole('operator')->postJson(self::BASE."/$voucher->id/batch-receive")
            ->assertOk()->assertJsonPath('data.bad_part_case.status', ExecutionBadPartCase::CLOSED)
            ->assertJsonPath('data.status', Voucher::RECEIVED);
        $this->assertSame($case->quarantine_disposed_by, $case->fresh()->closed_by);
    }

    public function test_substitute_revision_is_rechecked_and_quantity_uses_the_approved_ratio(): void
    {
        $voucher = $this->voucher(1);
        $line = $voucher->lines()->sole();
        $material = Material::where('code', 'CDU-WRONG')->sole();
        $lot = $this->stockLot('SUBSTITUTE', $material, 'R2');
        $substitutes = app(SubstituteApprovals::class);
        $substitutes->register($voucher->workOrder, [
            'step_no' => 1, 'primary_material_id' => $line->material_id, 'primary_revision' => 'A',
            'actual_material_code' => $material->code, 'actual_revision' => 'R2', 'scope' => 'order',
            'primary_quantity' => 1, 'actual_quantity' => 2, 'valid_from' => today()->toDateString(),
            'valid_until' => today()->toDateString(), 'requires_quality' => true, 'reason' => '替代验证', 'engineering_reference' => 'TEST-ALT',
        ], $this->fixture['users']['engineer']);
        $approval = DB::table('execution_substitute_approvals')->sole();
        $substitutes->confirmQuality($voucher->workOrder, $approval->id, 'TEST-QA', $this->fixture['users']['quality']);
        app(MaterialVoucherService::class)->issueLine($voucher, $line, [
            'lot' => $lot->lot_number, 'quantity' => 2, 'substitute_approval_id' => $approval->id,
        ], $this->fixture['users']['receiving']);
        $path = self::BASE."/$voucher->id/batch-receive";
        $lot->update(['extra_data' => ['revision' => 'R3']]);
        $this->useFixtureRole('operator')->postJson($path)->assertUnprocessable();
        $this->assertDatabaseCount('lineside_movements', 0);
        $lot->update(['extra_data' => ['revision' => 'R2']]);
        $this->postJson($path)->assertOk()->assertJsonPath('data.status', Voucher::RECEIVED)
            ->assertJsonPath('data.lines.0.qty_received', '1.0000');
        $this->assertDatabaseHas('execution_transfers', ['voucher_line_id' => $line->id, 'received_qty' => 2]);
    }

    public function test_line_and_item_selection_and_posted_document_guard(): void
    {
        $voucher = $this->voucher(3);
        $base = self::BASE."/$voucher->id/batch-receive";
        $id = $this->issue($voucher, 'LOT-ITEM');
        $next = $this->issue($voucher, 'LOT-LINE');
        $invalid = $this->issue($voucher, 'LOT-DRAFT');
        $document = DB::table('execution_transfers')->where('id', $invalid)->value('stock_document_id');
        DB::table('stock_documents')->where('id', $document)->update(['status' => StockDocument::STATUS_CANCELLED]);
        $this->useFixtureRole('operator')->postJson($base, ['items' => [['transfer_id' => $id]]])
            ->assertOk()->assertJsonPath('data.batch_result.signed_transfer_ids', [$id]);
        $this->postJson($base, ['transfer_ids' => [$next, $invalid]])->assertUnprocessable();
        $this->assertDatabaseHas('execution_transfers', ['id' => $next, 'signed_at' => null]);
        DB::table('stock_documents')->where('id', $document)->update(['status' => StockDocument::STATUS_POSTED]);
        $this->postJson($base, ['line_ids' => [$voucher->lines()->sole()->id]])->assertOk()
            ->assertJsonPath('data.batch_result.signed_transfer_ids', [$next, $invalid])
            ->assertJsonPath('data.status', Voucher::RECEIVED);
    }

    public function test_stopped_lots_and_self_issue_never_sign_and_explicit_selection_is_atomic(): void
    {
        $voucher = $this->voucher(3);
        $base = self::BASE."/$voucher->id";
        $ok = $this->issue($voucher, 'LOT-OK');
        $stopped = $this->issue($voucher, 'LOT-STOP');
        $self = $this->issue($voucher, 'LOT-SELF');
        $actor = $this->fixture['users']['operator'];
        DB::table('execution_transfers')->where('id', $self)->update(['issued_by' => $actor->id]);
        $lot = MaterialLot::where('lot_number', 'LOT-STOP')->sole();
        app(MaterialLotStopService::class)->stop($lot, '来料复验', $this->fixture['users']['quality']);
        $this->useFixtureRole('operator')->getJson($base)->assertOk()
            ->assertJsonPath('data.execution_transfers.0.can_sign', true)
            ->assertJsonPath('data.execution_transfers.1.can_sign', false)
            ->assertJsonPath('data.execution_transfers.2.can_sign', false);
        foreach ([$self, $stopped, 999999] as $invalid) {
            $this->postJson("$base/batch-receive", ['transfer_ids' => [$ok, $invalid]])->assertUnprocessable();
            $this->assertDatabaseCount('lineside_movements', 0);
            $this->assertDatabaseHas('execution_transfers', ['id' => $ok, 'signed_at' => null]);
        }
        $this->postJson("$base/batch-receive", [])->assertOk()
            ->assertJsonPath('data.batch_result.signed_transfer_ids', [$ok])
            ->assertJsonPath('data.batch_result.skipped.0.transfer_id', $stopped)
            ->assertJsonPath('data.batch_result.skipped.1.transfer_id', $self)
            ->assertJsonPath('data.status', Voucher::PARTIAL_RECEIVED);
        $this->assertDatabaseCount('lineside_movements', 1);
        $this->postJson("$base/batch-receive")->assertUnprocessable();
    }

    public function test_invalid_selections_cannot_turn_into_whole_voucher_receipts_and_cancelled_documents_conflict(): void
    {
        $voucher = $this->voucher(1);
        $base = self::BASE."/$voucher->id";
        $this->useFixtureRole('operator')->getJson("$base/outbound-pdf")->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->getJson("$base/outbound-pdf?transfer_ids=1,,2")->assertUnprocessable();
        $this->getJson("$base/outbound-pdf?disposition=invalid")->assertUnprocessable();
        $this->getJson("$base/prep-list/export?format=html")->assertUnprocessable()
            ->assertJsonPath('errors.format.0', '请选择 XLSX、CSV 或 PDF 格式。');
        foreach ([
            ['line_ids' => []], ['transfer_ids' => []], ['transfer_ids' => [1, 1]], ['transfer_ids' => ['bad']],
            ['mode' => 'all', 'transfer_ids' => [1]], ['line_ids' => [1], 'items' => [['transfer_id' => 1]]],
            ['items' => []], ['items' => [['transfer_id' => 1, 'quantity' => 0]]], ['quantity' => 1],
            ['transfer_ids.*' => 1],
        ] as $input) {
            $errors = $this->postJson("$base/batch-receive", $input)->assertUnprocessable()->json('errors');
            $this->assertStringStartsWith(array_key_first($input), array_key_first($errors));
        }
        $this->postJson("$base/batch-receive", [])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $voucher->update(['status' => Voucher::CANCELLED]);
        $this->getJson("$base/outbound-pdf")->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
        $this->getJson("$base/prep-list/export?format=pdf")->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
        $this->postJson("$base/batch-receive")->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
    }

    public function test_auth_permission_tenant_and_line_scope_apply_to_both_documents_and_receipts(): void
    {
        $this->postJson(self::BASE.'/1/batch-receive')->assertUnauthorized();
        $this->getJson(self::BASE.'/1/outbound-pdf')->assertUnauthorized();
        $voucher = $this->voucher(1);
        $base = self::BASE."/$voucher->id";
        $this->useFixtureRole('receiving')->postJson("$base/batch-receive")->assertForbidden();
        $this->fixture['users']['other'] = $this->userInOtherTenant(Execution::MATERIAL_SIGN);
        $this->fixture['users']['operator']->lines()->detach();
        foreach (['outbound-pdf', 'prep-list/export?format=pdf'] as $path) {
            $this->useFixtureRole('tester')->getJson("$base/$path")->assertForbidden();
            $this->useFixtureRole('other')->getJson("$base/$path")->assertNotFound();
            $this->useFixtureRole('operator')->getJson("$base/$path")->assertNotFound();
        }
        $this->useFixtureRole('other')->postJson("$base/batch-receive")->assertNotFound();
        $this->useFixtureRole('operator')->postJson("$base/batch-receive")->assertNotFound();
    }

    public function test_terminal_operation_replays_with_fresh_queue_and_conflicts_on_another_payload(): void
    {
        $voucher = $this->voucher(2);
        $this->executionAction('pmc', 'create-order', [
            'order_no' => 'OTHER-WO', 'line_id' => $this->fixture['line']->id, 'quantity' => 1,
            'revision_id' => $this->fixture['revisions']['A']->id,
        ]);
        $otherOrder = WorkOrder::where('order_no', 'OTHER-WO')->sole();
        $otherVoucher = Voucher::where('work_order_id', $otherOrder->id)->sole();
        $first = $this->issue($voucher, 'TERM-A');
        $second = $this->issue($otherVoucher, 'TERM-B');
        $third = $this->issue($voucher, 'TERM-C');
        $badges = app(StationBadgeAccess::class);
        $admin = User::factory()->admin()->create(['tenant_id' => $voucher->tenant_id]);
        $badges->assign($admin, $this->fixture['users']['operator']->id, 'TEST-SIGN');
        $token = $badges->bind($admin, $this->fixture['stations'][0]->id, null);
        $this->actingAsGuest()->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);
        $revision = $this->getJson('/station-terminal/session')->assertOk()->json('revision');
        $session = $this->postJson('/station-terminal/badge', ['code' => 'TEST-SIGN', 'revision' => $revision, 'intent' => 'auto'])
            ->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $input = ['operation' => (string) Str::uuid(), 'transfer_ids' => [$first, $second]];
        $this->postJson(self::TERMINAL, ['operation' => 'invalid', 'voucher_id' => $voucher->id], $headers)->assertUnprocessable();
        $this->postJson(self::TERMINAL, [...$input, 'transfer_ids' => [], 'voucher_id' => $voucher->id], $headers)->assertUnprocessable();
        $this->postJson(self::TERMINAL, [...$input, 'voucher_id' => $voucher->id], $headers)->assertUnprocessable();
        $this->assertDatabaseCount('lineside_movements', 0);
        $this->postJson(self::TERMINAL, $input, $headers)->assertOk()->assertJsonPath('replayed', false)
            ->assertJsonPath('batch_result.signed_transfer_ids', [$first, $second])->assertJsonPath('queue.pending_count', 1);
        $this->assertSame(Voucher::RECEIVED, $otherVoucher->fresh()->status);
        $this->postJson(self::TERMINAL, [...$input, 'transfer_ids' => [$third]], $headers)->assertConflict();
        $this->postJson(self::TERMINAL, ['operation' => (string) Str::uuid(), 'voucher_id' => $voucher->id], $headers)
            ->assertOk()->assertJsonPath('batch_result.signed_transfer_ids', [$third])->assertJsonPath('queue.pending_count', 0);
        $this->postJson(self::TERMINAL, $input, $headers)->assertOk()->assertJsonPath('replayed', true)
            ->assertJsonPath('batch_result.signed_count', 2)->assertJsonPath('queue.pending_count', 0);
        $this->assertDatabaseCount('lineside_movements', 3);
        $this->assertSame(Voucher::RECEIVED, $voucher->fresh()->status);
    }

    public function test_issue_ids_are_request_scoped_and_pdf_contains_only_selected_lots_and_serials(): void
    {
        $voucher = $this->voucher(3);
        $line = $voucher->lines()->sole();
        $line->update(['capture_mode' => 'serial', 'tracking_type' => 'serial']);
        $base = self::BASE."/$voucher->id";
        $path = "$base/lines/$line->id/issue";
        $single = ['lot' => $this->stockLot('PDF-A')->lot_number, 'quantity' => 1, 'reference' => 'PDF-1', 'serials' => ['PART-A']];
        $batch = ['reference' => 'PDF-BATCH', 'items' => [
            ['line_id' => $line->id, 'lot' => 'PDF-A', 'quantity' => 1, 'serials' => ['PART-B']],
            ['line_id' => $line->id, 'lot' => $this->stockLot('PDF-C')->lot_number, 'quantity' => 1, 'serials' => ['PART-C']],
        ]];
        $first = $this->useFixtureRole('receiving')->postJson($path, $single)->assertOk()->json('data.last_issued_transfer_ids.0');
        $this->postJson($path, $single)->assertOk()->assertJsonPath('data.last_issued_transfer_ids', []);
        $result = $this->postJson("$base/batch-issue", $batch)->assertOk()->assertJsonCount(2, 'data.last_issued_transfer_ids')
            ->assertJsonCount(3, 'data.execution_transfers')->json('data');
        $this->assertNotContains($first, $result['last_issued_transfer_ids']);
        $this->postJson("$base/batch-issue", $batch)->assertOk()->assertJsonPath('data.last_issued_transfer_ids', []);
        $this->getJson("$base/outbound-pdf?transfer_ids=$first,999999")->assertUnprocessable();
        $selected = $this->get($result['outbound_pdf_url'])->assertOk()
            ->assertHeader('Content-Disposition', 'inline; filename="material-outbound-'.$voucher->id.'.pdf"');
        $text = $this->pdfText($selected, '仓库生产出库单');
        $this->assertStringContainsString('PART-B', $text);
        $this->assertStringContainsString('PART-C', $text);
        $this->assertStringNotContainsString('PART-A', $text);
        $download = $this->get("$base/outbound-pdf?transfer_ids[]=$first&disposition=attachment")->assertOk()
            ->assertDownload("material-outbound-$voucher->id.pdf");
        $this->assertStringContainsString('PART-A', $this->pdfText($download, '发料人签名'));
        $all = $this->pdfText($this->get("$base/outbound-pdf")->assertOk(), '产线领料签收人签名');
        $this->assertStringContainsString('PDF-A', $all);
        $this->assertStringContainsString('PDF-C', $all);
    }

    public function test_prep_pdf_exports_all_grouping_modes_with_chinese_and_recommended_lots(): void
    {
        $voucher = $this->voucher(1);
        $voucher->workOrder->erpJobs()->create([
            'tenant_id' => $voucher->tenant_id, 'tenant_key' => $voucher->tenant_id, 'erp_job_no' => 'DEMO-JOB', 'sort_order' => 1,
        ]);
        $this->stockLot('PREP-A');
        $this->useFixtureRole('operator');
        foreach (['summary' => '整单汇总', 'by_job' => '任务需求', 'by_workstation' => '按工位配送'] as $mode => $label) {
            $response = $this->get(self::BASE."/$voucher->id/prep-list/export?format=pdf&mode=$mode")->assertOk()
                ->assertDownload("erp-prep-list-$voucher->id.pdf");
            $text = $this->pdfText($response, '生产备料单');
            $this->assertStringContainsString($label, $text);
            $this->assertStringContainsString('PREP-A', $text);
            $this->assertStringContainsString('DEMO-JOB', $text);
        }
    }

    /** Read Dompdf's actual UTF-16BE page text, not the title metadata or Blade source. */
    private function pdfText(TestResponse $response, string $expected): string
    {
        $response->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $pdf = $response->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('OpenMESLabelSans-Regular', $pdf);
        preg_match_all('/\/Length\s+(\d+)\s*>>\nstream\n/', $pdf, $streams, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $text = '';
        foreach ($streams as [$header, $length]) {
            $stream = substr($pdf, $header[1] + strlen($header[0]), (int) $length[0]);
            $page = str_starts_with($stream, "\x78") ? gzuncompress($stream) : $stream;
            if (! str_contains($page, ' TJ')) {
                continue;
            }
            preg_match_all('/\[\((.*?)\)\] TJ/s', $page, $runs);
            foreach ($runs[1] as $run) {
                $text .= mb_convert_encoding(strtr($run, ['\\(' => '(', '\\)' => ')', '\\\\' => '\\', '\\r' => "\r"]), 'UTF-8', 'UTF-16BE');
            }
        }
        $this->assertStringContainsString($expected, $text);

        return $text;
    }
}
