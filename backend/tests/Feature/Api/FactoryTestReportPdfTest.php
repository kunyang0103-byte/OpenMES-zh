<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\Line;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Traceability\FactoryTestReportPdf;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\UnitSerialisation;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class FactoryTestReportPdfTest extends TestCase
{
    use RefreshDatabase;

    private const INTERNAL = '/api/mes/v1/trace/factory-test-report';

    private const SALES = '/api/mes/v1/after-sales/factory-test-report';

    private User $operator;

    private User $inspector;

    private User $sales;

    private WorkOrder $order;

    private SerialUnit $unit;

    private int $card;

    private int $batch;

    private FactoryTestReportPdf $pdf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['app.timezone' => 'Asia/Shanghai']);
        $tenant = Tenant::factory()->create()->id;
        $this->operator = User::factory()->create(['tenant_id' => $tenant, 'name' => '操作员甲'])->givePermissionTo('view work orders');
        $this->inspector = User::factory()->create(['tenant_id' => $tenant, 'name' => '质检员乙']);
        $this->sales = User::factory()->create(['tenant_id' => $tenant])->assignRole(ShippedUnitTrace::ROLE);
        $line = Line::factory()->create(['tenant_id' => $tenant, 'name' => '装配一线']);
        $this->operator->lines()->attach($line->id);
        $product = ProductType::factory()->create(['tenant_id' => $tenant, 'name' => '测试泵', 'code' => 'P-010']);
        $revision = ProductRevision::factory()->released()->create(['product_type_id' => $product->id, 'revision_code' => 'B']);
        $this->order = WorkOrder::factory()->create([
            'tenant_id' => $tenant, 'order_no' => 'WO-001', 'product_type_id' => $product->id, 'line_id' => $line->id,
            'product_revision_id' => $revision->id, 'process_snapshot' => ['steps' => []],
            'customer_name' => '示例客户', 'customer_order_no' => 'SO-001', 'erp_project_no' => 'ERP-001',
        ]);
        $this->unit = SerialUnit::factory()->create([
            'tenant_id' => $tenant, 'work_order_id' => $this->order->id, 'serial_no' => 'SN/001', 'psn' => 'PSN-001',
            'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => '2026-12-15 16:15:00',
        ]);
        $this->batch = Batch::factory()->create(['work_order_id' => $this->order->id])->id;
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $this->order->id, 'product_revision_id' => $revision->id, 'version' => 1,
            'plan' => Execution::json(['revision' => 'A', 'steps' => [
                ['number' => 10, 'name' => '装配检查'],
                ['number' => 20, 'name' => '性能测试', 'test' => true, 'test_report' => ['measurements' => [
                    ['id' => 'current', 'min' => 0, 'max' => 3, 'unit' => 'A'],
                ]]],
            ]]), 'created_at' => now(),
        ]);
        $this->card = DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $this->unit->id, 'batch_id' => $this->batch, 'work_order_id' => $this->order->id,
            'release_id' => $release, 'ordinal' => 1, 'completed_at' => '2026-12-15 13:00:00',
        ]);
        $this->pdf = app(FactoryTestReportPdf::class);
    }

    public function test_both_downloads_use_the_same_unit_and_safe_headers_for_sn_psn_and_unreserved_aliases(): void
    {
        $this->freezeTime();
        $this->recordTest([['name' => '电压', 'value' => 12, 'unit' => 'V']]);
        DB::table('execution_identifiers')->insert([
            ['tenant_key' => $this->unit->tenant_id, 'serial_unit_id' => $this->unit->id, 'identifier' => 'OLD-01', 'reserved_step_no' => null],
            ['tenant_key' => $this->unit->tenant_id, 'serial_unit_id' => $this->unit->id, 'identifier' => 'FUTURE-01', 'reserved_step_no' => 30],
        ]);
        $this->assertSame(self::INTERNAL, route('mes-execution.trace-factory-report', [], false));
        $this->assertSame(self::SALES, route('after-sales.mes.factory-test-report', [], false));
        $this->asUser($this->operator);
        $bytes = $this->assertPdf($this->get(self::INTERNAL.'?q=SN%2F001'));
        $this->assertSame($bytes, $this->assertPdf($this->get(self::INTERNAL.'?serial=psn-001&disposition=inline'), 'inline'));
        $this->assertSame($bytes, $this->assertPdf($this->get(self::INTERNAL.'?q=old-01')));
        $this->get(self::INTERNAL.'?q=FUTURE-01')->assertNotFound();
        $this->get(self::INTERNAL.'?q=SN')->assertNotFound();
        $this->asUser($this->sales);
        $this->assertSame($bytes, $this->assertPdf($this->get(self::SALES.'?serial=SN%2F001&disposition=inline'), 'inline'));
        $this->get(self::SALES.'?serial=OLD-01')->assertNotFound();
    }

    public function test_frozen_specs_latest_measurements_active_inspection_sheets_and_release_signers_are_printed(): void
    {
        $this->recordTest([['name' => '旧数据', 'value' => 99]], verdict: 'fail');
        $history = $this->recordTest([
            ['name' => '电压', 'low' => 11, 'high' => 13, 'value' => 12.5, 'unit' => 'V', 'passed' => true],
            ['id' => '压力', 'min' => 2, 'max' => 4, 'value' => 3, 'unit' => 'MPa'],
            ['name' => '电流', 'id' => 'current', 'value' => 0],
            ['name' => '连通性', 'expected' => '正常', 'value' => '正常', 'verdict' => 'ok'],
            ['id' => '转速', 'spec_min' => 900, 'spec_max' => 1100, 'value' => 1000],
        ], cycle: 2);
        $this->attachReport($history);
        $this->inspection(['cycle' => 1, 'verdict' => 'ng', 'item_label' => '旧轮次']);
        $this->inspection(['cycle' => 3, 'verdict' => 'ng', 'invalidated_at' => now(), 'item_label' => '作废项']);
        $this->inspection();
        $this->inspection(['inspector_role' => 'ipqc', 'recorded_by' => $this->inspector->id]);
        $this->inspection([
            'item_id' => 'visual', 'item_label' => '外观', 'item_type' => 'text', 'standard_text' => '表面无划痕',
            'numeric_value' => null, 'spec_min' => null, 'spec_max' => null, 'unit' => null, 'text_value' => '完好',
        ]);
        foreach (['self' => '自检', 'mutual' => '互检', 'supervisor' => '主管'] as $role => $label) {
            $this->signature($role, $label);
        }
        $this->signature('self', '作废签字', ['invalidated_at' => now()]);
        $this->signature('mutual', '旧签字', ['cycle' => 1]);
        $this->signature('self', '其他检验表', ['action_id' => 'different-sheet']);
        $this->ipqc(false);
        $this->ipqc(true);
        DB::table('execution_cards')->where('id', $this->card)->update([
            'fqc_by' => $this->inspector->id, 'fqc_at' => '2026-12-15 13:30:00', 'fqc_results' => Execution::json(['外观']),
        ]);
        $report = $this->pdf->assemble($this->unit);
        $this->assertSame('合格 PASS', $report['conclusion']);
        $this->assertSame('FTR-SN/001', $report['report_no']);
        $this->assertSame('SN/001', $report['serial']);
        $this->assertSame('PSN-001', $report['psn']);
        $this->assertSame('测试泵', $report['product']);
        $this->assertSame('P-010', $report['product_code']);
        $this->assertSame('A', $report['revision']);
        $this->assertSame('装配一线', $report['line']);
        $this->assertSame('示例客户', $report['customer']);
        $this->assertSame('ERP-001', $report['erp_project_no']);
        $this->assertSame('SO-001', $report['customer_order_no']);
        $this->assertSame('WO-001', $report['order_no']);
        $this->assertSame('2026-12-15 13:00:00', $report['completed_at']);
        $this->assertStringStartsWith('data:image/png;base64,iVBOR', $report['qr']);
        $rows = $report['rows'];
        $this->assertSame(['扭矩', '扭矩', '外观', '电压', '压力', '电流', '连通性', '转速'], array_column($rows, 'item'));
        $this->assertSame(['自检', 'IPQC', '自检', '测试', '测试', '测试', '测试', '测试'], array_column($rows, 'role'));
        $this->assertSame(['>2 ≤4 N·m', '>2 ≤4 N·m', '表面无划痕', '≥11 ≤13 V', '≥2 ≤4 MPa', '≥0 ≤3 A', '正常', '≥900 ≤1100'], array_column($rows, 'standard'));
        $this->assertSame(['3.25 N·m', '3.25 N·m', '完好', '12.5 V', '3 MPa', '0 A', '正常', '1000'], array_column($rows, 'value'));
        $this->assertSame(['合格'], array_unique(array_column($rows, 'verdict')));
        $this->assertSame(['操作员甲'], $rows[0]['people']);
        $this->assertSame(['质检员乙'], $rows[1]['people']);
        $this->assertSame('装配检查', $rows[0]['step_name']);
        $this->assertSame('2026-12-15 09:00:00', $rows[0]['time']);
        $this->assertSame('性能测试', $rows[3]['step_name']);
        $this->assertSame(2, $rows[3]['cycle']);
        $this->assertSame('2026-12-15 11:10:20', $rows[3]['time']);
        $this->assertSame(['测试员丙', '操作员甲', '质检员乙'], $rows[3]['people']);
        $this->assertSame(['自检', '互检', '主管'], array_column($report['signatures'], 'role'));
        $this->assertSame(['操作员甲', '质检员乙', '质检员乙'], array_column($report['signatures'], 'signer'));
        $this->assertSame('2026-12-15 09:30:00', $report['signatures'][0]['signed_at']);
        $this->assertSame([['step_no' => 10, 'verdict' => '合格', 'inspector' => '质检员乙', 'time' => '2026-12-15 10:00:00']], $report['ipqc']);
        $this->assertSame(['verdict' => '合格', 'inspector' => '质检员乙', 'time' => '2026-12-15 13:30:00'], $report['fqc']);
        $html = view('execution.pdf.factory-test-report', $report)->render();
        $this->assertStringContainsString('复测 第2轮', $html);
        $this->assertStringNotContainsString('file://', $html);
        $this->assertStringNotContainsString('作废', $html);
        $this->assertPdf($this->actingAs($this->sales)->get(self::SALES.'?serial=SN%2F001'));
    }

    public function test_both_endpoints_validate_identifiers_and_disposition(): void
    {
        $long = str_repeat('X', UnitSerialisation::IDENTIFIER_MAX_LENGTH + 1);
        $this->asUser($this->operator);
        foreach (['', '?q='.$long, '?serial='.$long, '?q[]=SN', '?q=SN&disposition=raw'] as $query) {
            $this->getJson(self::INTERNAL.$query)->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');
        }
        $this->asUser($this->sales);
        foreach (['', '?q=SN', '?serial='.$long, '?serial=SN&disposition=raw'] as $query) {
            $this->getJson(self::SALES.$query)->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');
        }
    }

    public function test_role_line_tenant_and_shipment_boundaries_are_enforced_before_rendering(): void
    {
        $internal = self::INTERNAL.'?q=SN%2F001';
        $sales = self::SALES.'?serial=SN%2F001';
        $this->getJson($internal)->assertUnauthorized();
        $this->getJson($sales)->assertUnauthorized();
        $this->asUser($this->inspector)->getJson($internal)->assertForbidden();
        $this->asUser($this->operator)->getJson($sales)->assertForbidden();
        $this->sales->givePermissionTo('view work orders');
        $this->sales->lines()->attach($this->order->line_id);
        $this->asUser($this->sales)->getJson($internal)->assertForbidden();
        $this->operator->lines()->detach();
        $this->asUser($this->operator)->getJson($internal)->assertNotFound();
        $this->getJson(self::INTERNAL.'?q=PSN-001')->assertNotFound();
        $other = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])
            ->givePermissionTo(['view work orders', ShippedUnitTrace::PERMISSION]);
        $other->lines()->attach($this->order->line_id);
        $this->asUser($other)->getJson($internal)->assertNotFound();
        $this->getJson($sales)->assertNotFound();
        $this->asUser($this->sales);
        $this->unit->update(['status' => SerialUnit::STATUS_IN_PRODUCTION]);
        $this->getJson($sales)->assertNotFound();
        $this->unit->update(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => null]);
        $this->getJson($sales)->assertNotFound();
    }

    public function test_no_readings_pending_inspection_and_fqc_only_units_have_distinct_conclusions(): void
    {
        $report = $this->pdf->assemble($this->unit);
        $this->assertSame([], $report['rows']);
        $this->assertSame('检验中 IN PROGRESS', $report['conclusion']);
        $this->assertStringContainsString('暂无关键测试或过程检验记录', view('execution.pdf.factory-test-report', $report)->render());
        $this->assertPdf($this->actingAs($this->operator)->get(self::INTERNAL.'?q=PSN-001'));
        $this->inspection(['verdict' => 'pending', 'numeric_value' => null]);
        $report = $this->pdf->assemble($this->unit);
        $this->assertSame('待判', $report['rows'][0]['verdict']);
        $this->assertSame('检验中 IN PROGRESS', $report['conclusion']);
        DB::table('execution_inspection_results')->where('card_id', $this->card)->update(['verdict' => 'ok', 'numeric_value' => 3]);
        $this->assertSame('检验中 IN PROGRESS', $this->pdf->assemble($this->unit)['conclusion']);
        DB::table('execution_inspection_results')->where('card_id', $this->card)->update(['invalidated_at' => now()]);
        DB::table('execution_cards')->where('id', $this->card)->update(['fqc_at' => now(), 'fqc_by' => $this->inspector->id]);
        $this->assertSame('合格 PASS', $this->pdf->assemble($this->unit)['conclusion']);
    }

    public function test_concession_does_not_mask_a_new_failure_or_an_open_hold(): void
    {
        $this->inspection(['verdict' => 'ng', 'numeric_value' => 1]);
        $this->assertSame('不合格 NG', $this->pdf->assemble($this->unit)['conclusion']);
        $hold = DB::table('execution_holds')->insertGetId([
            'card_id' => $this->card, 'batch_id' => $this->batch, 'kind' => 'process_inspection', 'step_no' => 10,
            'inspection_cycle' => 2, 'reason' => '偏差', 'raised_by' => $this->operator->id, 'created_at' => '2026-12-15 09:01:00',
            'inspection_failures' => Execution::json([['item_id' => 'torque', 'action_id' => 'sheet']]),
            'disposition_type' => 'concession', 'concession_ref' => 'DEV-21', 'concession_approved_by' => $this->inspector->id,
        ]);
        $this->assertSame('不合格 NG', $this->pdf->assemble($this->unit)['conclusion']);
        DB::table('execution_holds')->where('id', $hold)->update(['cleared_at' => '2026-12-15 10:00:00']);
        $report = $this->pdf->assemble($this->unit);
        $this->assertSame('让步放行 CONCESSION', $report['conclusion']);
        $this->assertSame('DEV-21', $report['concessions'][0]['reference']);
        $this->assertSame('质检员乙', $report['concessions'][0]['approver']);
        $this->assertStringContainsString('DEV-21', view('execution.pdf.factory-test-report', $report)->render());
        $this->inspection(['item_id' => 'other', 'verdict' => 'ng']);
        $this->assertSame('不合格 NG', $this->pdf->assemble($this->unit)['conclusion']);
        DB::table('execution_inspection_results')->where('item_id', 'other')->update(['invalidated_at' => now()]);
        $this->assertSame('让步放行 CONCESSION', $this->pdf->assemble($this->unit)['conclusion']);
        $this->ipqc(false);
        $this->assertSame('不合格 NG', $this->pdf->assemble($this->unit)['conclusion']);
        $this->ipqc(true);
        $this->recordTest([['name' => '漏电', 'passed' => false, 'value' => 8]]);
        $this->assertSame('不合格 NG', $this->pdf->assemble($this->unit)['conclusion']);
    }

    public function test_multi_sheet_step_with_same_item_id_preserves_both_sheets_and_null_failures_does_not_wildcard_concede(): void
    {
        $this->inspection(['action_id' => 'sheet_a', 'cycle' => 1, 'item_id' => 'visual', 'item_label' => '外观A', 'verdict' => 'ok', 'numeric_value' => null, 'text_value' => '合格']);
        $this->inspection(['action_id' => 'sheet_b', 'cycle' => 2, 'item_id' => 'visual', 'item_label' => '外观B', 'verdict' => 'ng', 'numeric_value' => null, 'text_value' => '划痕']);
        DB::table('execution_holds')->insert([
            'card_id' => $this->card, 'batch_id' => $this->batch, 'kind' => 'process_inspection', 'step_no' => 10,
            'inspection_cycle' => 2, 'reason' => '未指定项目', 'raised_by' => $this->operator->id,
            'created_at' => '2026-12-15 09:01:00', 'cleared_at' => '2026-12-15 10:00:00',
            'inspection_failures' => null, 'disposition_type' => 'concession',
            'concession_ref' => 'DEV-NULL', 'concession_approved_by' => $this->inspector->id,
        ]);
        $report = $this->pdf->assemble($this->unit);
        $this->assertEqualsCanonicalizing(['外观A', '外观B'], array_column($report['rows'], 'item'));
        $this->assertSame('不合格 NG', $report['conclusion']);
    }

    public function test_final_valid_test_only_and_manual_fallback_are_scoped_to_the_recorded_task(): void
    {
        $this->recordTest([['name' => '初测']], cycle: 1, verdict: 'fail');
        $this->recordTest([['name' => '早于最终读数']], cycle: 2, verdict: 'fail', at: '2026-12-15 03:00:00');
        $history = $this->recordTest([], cycle: 2);
        $this->attachReport($history, [['id' => 'current', 'value' => 2]]);
        $this->recordTest([['name' => '无效复测']], cycle: 3, verdict: 'fail');
        DB::table('execution_passes')->insert(['card_id' => $this->card, 'step_no' => 20, 'cycle' => 3, 'invalidated_at' => now()]);
        $report = $this->pdf->assemble($this->unit);
        $this->assertSame(['current'], array_column($report['rows'], 'item'));
        $this->assertSame('2 A', $report['rows'][0]['value']);
        $this->assertSame('合格 PASS', $report['conclusion']);
        DB::table('execution_test_tasks')->where('card_id', $this->card)->update(['active_slot' => null, 'voided_at' => now()]);
        $this->assertSame(['早于最终读数'], array_column($this->pdf->assemble($this->unit)['rows'], 'item'));
    }

    public function test_legacy_history_fallback_escapes_content_and_never_prints_unrelated_history_or_foreign_staff(): void
    {
        $legacy = SerialUnit::factory()->create([
            'tenant_id' => $this->unit->tenant_id, 'work_order_id' => $this->order->id, 'serial_no' => null, 'psn' => 'PSN-LEGACY',
        ]);
        $foreign = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'name' => '外部用户']);
        $legacy->history()->create(['result' => 'fail', 'processed_at' => now(), 'parameters' => ['event' => 'other']]);
        $legacy->history()->create(['result' => 'pass', 'processed_at' => now(), 'operator_id' => $foreign->id, 'parameters' => [
            'event' => 'test', 'measurements' => [['name' => '<b>读数</b>', 'value' => '0']],
        ]]);
        $report = $this->pdf->assemble($legacy);
        $this->assertSame('合格 PASS', $report['conclusion']);
        $this->assertCount(1, $report['rows']);
        $this->assertSame([], $report['rows'][0]['people']);
        $html = view('execution.pdf.factory-test-report', $report)->render();
        $this->assertStringContainsString('&lt;b&gt;读数&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('外部用户', $html);
        $this->actingAs($this->operator)->get(self::INTERNAL.'?q=PSN-LEGACY')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_normal_twenty_two_rows_fit_one_a4_page_and_larger_reports_paginate(): void
    {
        $readings = array_map(fn ($n) => [
            'name' => '测试电压 '.$n, 'value' => 12.5, 'low' => 11, 'high' => 13, 'unit' => 'V', 'passed' => true,
        ], range(1, 80));
        $this->recordTest(array_slice($readings, 0, 22), cycle: 2);
        $this->asUser($this->operator);
        $bytes = $this->assertPdf($this->get(self::INTERNAL.'?q=PSN-001'));
        $this->assertSame(1, preg_match_all('~/Type\s*/Page\b~', $bytes));
        $this->assertMatchesRegularExpression('~/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+595\.\d+\s+841\.\d+~', $bytes);
        $this->recordTest($readings, cycle: 3);
        $this->assertCount(80, $this->pdf->assemble($this->unit)['rows']);
        $this->assertGreaterThan(1, preg_match_all('~/Type\s*/Page\b~', $this->assertPdf($this->get(self::INTERNAL.'?q=PSN-001'))));
    }

    private function asUser(User $user): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    private function assertPdf(TestResponse $response, string $disposition = 'attachment'): string
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $bytes = $response->getContent();
        $this->assertStringStartsWith('%PDF-', $bytes);
        $response->assertHeader('X-Content-SHA256', hash('sha256', $bytes));
        $this->assertStringStartsWith($disposition.';', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('factory-test-report-SN_001.pdf', $response->headers->get('Content-Disposition'));

        return $bytes;
    }

    private function recordTest(array $measurements, int $cycle = 1, string $verdict = 'pass', string $at = '2026-12-15 03:10:20'): int
    {
        $history = $this->unit->history()->create([
            'operator_id' => $this->operator->id, 'processed_at' => $at, 'result' => $verdict,
            'parameters' => ['event' => 'test', 'steps' => [['measurements' => $measurements]]],
        ]);
        DB::table('execution_tests')->insert([
            'card_id' => $this->card, 'step_no' => 20, 'cycle' => $cycle, 'history_id' => $history->id,
            'run_key' => 'RUN-'.$history->id, 'verdict' => $verdict, 'tested_at' => $at, 'source' => 'device',
        ]);

        return $history->id;
    }

    private function attachReport(int $history, array $measurements = []): void
    {
        $taskId = (string) Str::uuid();
        $station = Workstation::factory()->create(['line_id' => $this->order->line_id]);
        $tester = User::factory()->create(['tenant_id' => $this->unit->tenant_id, 'name' => '测试员丙']);
        DB::table('execution_test_tasks')->insert([
            'id' => $taskId, 'card_id' => $this->card, 'step_no' => 20, 'cycle' => 2, 'workstation_id' => $station->id,
            'tester_id' => $tester->id, 'opened_at' => now(),
        ]);
        DB::table('execution_test_reports')->insert([
            'tenant_key' => $this->unit->tenant_id, 'task_id' => $taskId, 'history_id' => $history, 'workstation_id' => $station->id,
            'run_key' => 'RUN-'.$history, 'source' => 'device', 'intake' => 'device', 'filename' => 'test.json',
            'sha256' => hash('sha256', '{}'), 'manual_record' => Execution::json(['measurements' => $measurements]),
            'original_base64' => base64_encode('{}'), 'status' => 'recorded', 'received_by' => $this->operator->id,
            'received_at' => now(), 'reviewed_by' => $this->inspector->id,
        ]);
    }

    private function inspection(array $changes = []): void
    {
        DB::table('execution_inspection_results')->insert($changes + $this->sheet() + [
            'item_id' => 'torque', 'item_type' => 'numeric', 'item_label' => '扭矩', 'required' => true,
            'spec_min' => 2, 'spec_max' => 4, 'spec_min_inclusive' => false, 'numeric_value' => 3.25, 'unit' => 'N·m',
            'verdict' => 'ok', 'recorded_by' => $this->operator->id, 'recorded_at' => '2026-12-15 09:00:00',
        ]);
    }

    private function sheet(): array
    {
        return ['tenant_id' => $this->unit->tenant_id, 'serial_unit_id' => $this->unit->id,
            'card_id' => $this->card, 'step_no' => 10, 'cycle' => 2, 'action_id' => 'sheet'];
    }

    private function signature(string $role, string $label, array $changes = []): void
    {
        DB::table('execution_inspection_signatures')->insert($changes + $this->sheet() + [
            'role_type' => $role, 'role_label' => $label, 'signer_id' => $role === 'self' ? $this->operator->id : $this->inspector->id,
            'method' => 'session', 'payload_digest' => str_repeat('a', 64), 'signed_at' => '2026-12-15 09:30:00',
        ]);
    }

    private function ipqc(bool $passed): void
    {
        DB::table('execution_ipqc')->insert([
            'card_id' => $this->card, 'step_no' => 10, 'cycle' => 2, 'passed' => $passed,
            'inspector_id' => $this->inspector->id, 'observations' => '巡检', 'created_at' => '2026-12-15 10:00:00',
        ]);
    }
}
