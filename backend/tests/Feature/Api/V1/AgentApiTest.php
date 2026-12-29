<?php

namespace Tests\Feature\Api\V1;

use App\Enums\ApiTokenScope;
use App\Models\ExecutionUnitShortage;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\Tool;
use App\Models\User;
use App\Models\WorkstationType;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitShortageService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\TenantContext;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class AgentApiTest extends TestCase
{
    use StationExecutionFixture;

    private const API = '/api/v1/agent';

    private function bearer(User $actor, ApiTokenScope $scope = ApiTokenScope::ReadOnly): void
    {
        // The authenticated token owner must supply the tenant, even when switching users in a test.
        app(TenantContext::class)->clear();
        $this->app['auth']->forgetGuards();
        $this->withToken($actor->createToken('agent-test', $scope->abilities())->plainTextToken);
    }

    private function pending(SerialUnit $unit): ExecutionUnitShortage
    {
        return app(UnitShortageService::class)->request($unit, 1, $this->fixture['material']->id,
            'A', 0.5, ExecutionUnitShortage::KIND_MISSING_MATERIAL, '等待补料', $this->operator);
    }

    public function test_throttle_buckets_separate_reads_from_mutations_and_exports(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route) => $route->named('api.agent.*'));
        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $slow = in_array('POST', $route->methods(), true) || str_ends_with($route->uri(), '/export')
                || str_ends_with($route->uri(), '/outbound-pdf');
            $this->assertContains($slow ? 'throttle:30,1,agent-write' : 'throttle:120,1,agent-read',
                $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_guests_and_invalid_tokens_get_json_even_on_downloads(): void
    {
        $this->get(self::API.'/shortages/pending')->assertUnauthorized()->assertHeaderMissing('Location')
            ->assertJsonPath('code', 'UNAUTHENTICATED')->assertJsonPath('message', '请先登录后再继续操作。');
        $this->postJson(self::API.'/shortages/1/approve')->assertUnauthorized();
        $this->withToken(Str::random(50))->get(self::API.'/warehouse/vouchers/1/outbound-pdf')
            ->assertUnauthorized()->assertHeaderMissing('Location')->assertJsonPath('ok', false);
    }

    public function test_read_only_token_lists_pending_requests_and_diagnoses_readiness_but_cannot_decide(): void
    {
        [$unit, , $order] = $this->signedAssembly();
        $first = $this->pending($unit);
        $this->pending($unit);
        $this->bearer($this->fixture['users']['supervisor']);
        $this->getJson(self::API.'/shortages/pending?page=2&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.page', 2)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $first->id)->assertJsonPath('data.0.sn', $unit->serial_no);
        $this->getJson(self::API.'/shortages/pending?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson(self::API."/orders/$order->id/readiness")->assertOk()
            ->assertJsonPath('data.items.0.material_id', $first->material_id)->assertJsonPath('data.steps.0.step_no', 1);
        foreach (['approve', 'reject'] as $action) {
            $this->postJson(self::API."/shortages/$first->id/$action", ['reason' => '重新核对'])
                ->assertForbidden()->assertJsonPath('message', '此令牌仅有读取权限。');
        }
        $this->assertSame('pending', $first->refresh()->status);
        $this->assertDatabaseCount('station_operations', 0);
    }

    public function test_shortage_approval_and_rejection_validate_and_record_each_transition_once(): void
    {
        [$unit] = $this->signedAssembly();
        $approve = $this->pending($unit);
        $reject = $this->pending($unit);
        $reviewer = $this->fixture['users']['quality'];
        $this->bearer($reviewer, ApiTokenScope::Full);
        $approveUrl = self::API."/shortages/$approve->id/approve";
        $rejectUrl = self::API."/shortages/$reject->id/reject";
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson($approveUrl, [], ['Idempotency-Key' => 'invalid'])->assertUnprocessable()
            ->assertJsonPath('errors.operation.0', '请求编号无效，请刷新后重试。');
        $approved = $this->postJson($approveUrl, [], $key)->assertOk()->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.authorized_by', $reviewer->id)->json();
        $this->postJson($approveUrl, [], $key)->assertOk()->assertExactJson($approved);
        $this->postJson($approveUrl)->assertUnprocessable()->assertJsonValidationErrors('execution');

        foreach ([[], ['reason' => '  '], ['reason' => str_repeat('料', 1501)]] as $input) {
            $this->postJson($rejectUrl, $input)->assertUnprocessable()
                ->assertJsonPath('errors.reason.0', '请填写原因，最多 1500 字。');
        }
        $this->assertSame('pending', $reject->refresh()->status);
        $input = ['reason' => str_repeat('料', 1500), 'operation' => (string) Str::uuid()];
        $rejected = $this->postJson($rejectUrl, $input)->assertOk()->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejected_by', $reviewer->id)->assertJsonPath('data.reject_reason', $input['reason'])->json();
        $this->postJson($rejectUrl, $input)->assertOk()->assertExactJson($rejected);
        $this->postJson($rejectUrl, ['reason' => '更改原因'] + $input)->assertConflict()
            ->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH')->assertJsonPath('message', '该请求编号已用于其他操作内容，请核对后重新提交。');
        $this->postJson($rejectUrl, ['reason' => '重复驳回'])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->postJson(self::API."/shortages/$reject->id/approve")->assertUnprocessable();
        $this->getJson(self::API.'/shortages/pending')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame('open', $approve->refresh()->status);
        $this->assertSame($input['reason'], $reject->refresh()->reject_reason);
        $events = $unit->history()->get()->pluck('parameters.event')->countBy();
        $this->assertSame(1, $events['unit_shortage_approved']);
        $this->assertSame(1, $events['unit_shortage_rejected']);
    }

    public function test_operator_and_restricted_accounts_cannot_use_privileged_endpoints(): void
    {
        $this->bearer(User::factory()->operator()->create(), ApiTokenScope::Full);
        foreach (['shortages/pending', 'quality/summary', 'quality/analytics/overview', 'quality/ipqc-queue',
            'quality/holds', 'quality/holds/impact?q=lot', 'quality/bad-parts', 'maintenance/calibration-alerts',
            'warehouse/vouchers', 'warehouse/vouchers/1/prep-list/export', 'warehouse/vouchers/1/outbound-pdf'] as $path) {
            $this->getJson(self::API."/$path")->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        }
        $this->postJson(self::API.'/shortages/1/approve')->assertForbidden();
        $this->postJson(self::API.'/shortages/1/reject', ['reason' => '无审批权限'])->assertForbidden();

        $this->bearer($this->admin, ApiTokenScope::MachineGateway);
        $this->getJson(self::API.'/quality/summary')->assertForbidden();
        $this->bearer($this->admin->assignRole(ShippedUnitTrace::ROLE));
        $this->getJson(self::API.'/trace/search?q=unit')->assertForbidden();
        $this->bearer(User::factory()->admin()->create(['account_type' => 'workstation']));
        $this->getJson(self::API.'/lineside/warehouses')->assertForbidden();
        $this->bearer(User::factory()->admin()->forcePasswordChange()->create());
        $this->getJson(self::API.'/shortages/pending')->assertForbidden();
    }

    public function test_other_tenant_and_unassigned_line_cannot_read_or_change_the_order(): void
    {
        [$unit, $lot, $order] = $this->signedAssembly();
        $shortage = $this->pending($unit);
        $warehouse = app(LinesideWarehouseService::class)->forLine($this->admin, $order->line_id);
        $voucher = $this->releaseVoucher($order);
        $other = User::factory()->admin()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $quality = $this->fixture['users']['quality'];
        $quality->lines()->detach();
        foreach ([$other, $quality] as $actor) {
            $this->bearer($actor, ApiTokenScope::Full);
            $this->getJson(self::API.'/shortages/pending')->assertOk()->assertJsonCount(0, 'data');
            $this->getJson(self::API."/orders/$order->id/readiness")->assertNotFound();
            $this->postJson(self::API."/shortages/$shortage->id/approve")->assertNotFound();
            $this->postJson(self::API."/shortages/$shortage->id/reject", ['reason' => '无权操作'])->assertNotFound();
            $this->getJson(self::API."/lineside/summary?warehouse_id=$warehouse->id")->assertNotFound();
            $this->getJson(self::API."/warehouse/vouchers/$voucher->id")->assertNotFound();
            $this->getJson(self::API."/trace/search?q=$unit->serial_no&type=serial")->assertNotFound();
            $this->get(self::API."/trace/factory-test-report?serial=$unit->serial_no")->assertNotFound();
        }
        $this->bearer($other);
        $this->getJson(self::API."/quality/holds/impact?lot_id=$lot->id")->assertNotFound();
        $this->getJson(self::API."/quality/analytics/overview?line_id=$order->line_id")->assertUnprocessable()->assertJsonValidationErrors('line_id');
        $this->get(self::API."/warehouse/vouchers/$voucher->id/outbound-pdf")->assertNotFound();
        $this->assertDatabaseHas('execution_unit_shortages', ['id' => $shortage->id, 'status' => 'pending']);
    }

    public function test_lineside_filters_and_summary_use_the_scoped_warehouse(): void
    {
        $material = $this->fixture['material'];
        $material->update(['unit_price' => 10000]);
        app(LinesideWarehouseService::class)->manual($this->operator, [
            'line_id' => $this->fixture['line']->id, 'material_id' => $material->id, 'material_revision' => 'A',
            'category' => 'main_material', 'movement_type' => 'opening_balance', 'quantity' => 3,
            'reason' => '测试期初余额', 'project_ref' => 'TEST-PROJECT', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $this->bearer($this->operator);
        $id = $this->getJson(self::API.'/lineside/warehouses')->assertOk()->assertJsonCount(1, 'data.warehouses')
            ->json('data.warehouses.0.id');
        $this->getJson(self::API."/lineside/summary?warehouse_id=$id")->assertOk()
            ->assertJsonPath('data.kpis.balance_count', 1)->assertJsonPath('data.kpis.high_value_count', 1);
        $balances = self::API."/lineside/balances?warehouse_id=$id";
        $this->getJson($balances."&q=$material->code&project_ref=TEST-PROJECT&high_value=true")
            ->assertOk()->assertJsonPath('data.0.material_id', $material->id);
        foreach (['q=ABSENT', 'project_ref=OTHER', 'high_value=0'] as $filter) {
            $this->getJson($balances.'&'.$filter)->assertOk()->assertJsonCount(0, 'data');
        }
        $this->getJson($balances.'&lineside_warehouse_id=999999')->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
        $this->getJson(self::API.'/lineside/summary')->assertUnprocessable()->assertJsonValidationErrors('line_id');
    }

    public function test_quality_dashboard_queue_and_lot_impact_keep_the_web_filters(): void
    {
        $design = $this->assemblyDesign();
        $design['steps'][0]['ipqc_daily_first'] = true;
        [$unit, $lot, $order] = $this->signedAssembly($design);
        app(UnitLabelService::class)->confirm($unit, $this->station->id, $unit->serial_no, $this->operator);
        $this->bearer($this->fixture['users']['quality']);
        $base = self::API.'/quality';
        $this->getJson("$base/summary")->assertOk()->assertJsonPath('data.pending_ipqc', 1);
        $this->getJson("$base/ipqc-queue?status=ready&per_page=1")->assertOk()->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.unit_id', $unit->id)->assertJsonPath('data.0.ipqc_reason', '每日首件必检');
        $this->getJson("$base/ipqc-queue?status=invalid")->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson("$base/holds?active=1")->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson("$base/holds/impact?lot_id=$lot->id")->assertOk()->assertJsonPath('data.lot.id', $lot->id)
            ->assertJsonStructure(['data' => ['affected_units', 'active_stop']]);
        $this->getJson("$base/holds/impact")->assertUnprocessable()->assertJsonValidationErrors('lot_id');
        $this->getJson("$base/bad-parts?work_order_id=$order->id")->assertOk()->assertJsonPath('meta.total', 0);
        $overview = "$base/analytics/overview";
        $this->getJson($overview)->assertOk()->assertJsonPath('data.from', today()->subDays(29)->toDateString())
            ->assertJsonPath('data.to', today()->toDateString())->assertJsonStructure(['data' => ['fpy', 'ncr' => ['issues_pareto']]]);
        $this->getJson("$overview?from=2026-12-02&to=2026-12-01")->assertUnprocessable()
            ->assertJsonPath('errors.to.0', '结束日期不能早于开始日期。');
    }

    public function test_calibration_alerts_include_overdue_and_seventh_day_only_for_the_current_tenant(): void
    {
        $type = WorkstationType::factory()->create(['tenant_key' => $this->admin->tenant_id]);
        $other = WorkstationType::factory()->create(['tenant_key' => Tenant::factory()->create()->id]);
        foreach ([[$type, -1], [$type, 7], [$type, 8], [$other, -2]] as [$owner, $days]) {
            Tool::create(['code' => 'TEST-TOOL-'.$days, 'name' => '测试量具', 'workstation_type_id' => $owner->id,
                'status' => Tool::STATUS_AVAILABLE, 'next_service_at' => today()->addDays($days)->toDateString()]);
        }
        $this->bearer($this->fixture['users']['quality']);
        $this->getJson(self::API.'/maintenance/calibration-alerts')->assertOk()
            ->assertJsonPath('data.overdue_count', 1)->assertJsonPath('data.due_soon_count', 1)
            ->assertJsonCount(2, 'data.alerts')->assertJsonPath('data.alerts.1.code', 'TEST-TOOL-7');
    }

    public function test_voucher_list_detail_and_all_export_formats_work_with_a_warehouse_token(): void
    {
        $voucher = $this->releaseVoucher($this->createOrder($this->assemblyDesign()));
        $this->supply($voucher, 'TEST-LOT');
        $this->bearer($this->fixture['users']['receiving']);
        $base = self::API.'/warehouse/vouchers';
        $this->getJson($base)->assertOk()->assertJsonPath('data.vouchers.0.id', $voucher->id);
        $this->getJson("$base/$voucher->id")->assertOk()->assertJsonPath('data.id', $voucher->id)->assertJsonCount(1, 'data.lines');
        $export = "$base/$voucher->id/prep-list/export";
        $this->assertPdf($this->get("$export?format=pdf"), 'attachment', "erp-prep-list-$voucher->id.pdf");
        $this->assertPdf($this->get("$base/$voucher->id/outbound-pdf"), 'inline', "material-outbound-$voucher->id.pdf");
        $this->get("$export?format=xlsx")->assertOk()->assertDownload("erp-prep-list-$voucher->id.xlsx");
        $this->get("$export?format=csv")->assertOk()->assertDownload("erp-prep-list-$voucher->id.csv")->assertStreamed();
        $this->get("$export?format=html")->assertUnprocessable()->assertJsonValidationErrors('format');
    }

    public function test_trace_search_and_factory_report_accept_serial_aliases_and_preserve_pdf_headers(): void
    {
        [$unit] = $this->signedAssembly();
        $this->bearer($this->operator);
        $base = self::API.'/trace';
        $this->getJson("$base/search?q=$unit->serial_no&type=serial")->assertOk()
            ->assertJsonPath('data.type', 'serial')->assertJsonPath('data.unit.id', $unit->id)
            ->assertJsonStructure(['data' => ['material_tree', 'history', 'process_inspections']]);
        $this->getJson("$base/search?q=test&type=invalid")->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->get("$base/factory-test-report")->assertUnprocessable()->assertJsonValidationErrors(['q', 'serial']);
        foreach (['q' => 'attachment', 'serial' => 'inline'] as $field => $disposition) {
            $pdf = $this->get("$base/factory-test-report?$field=$unit->serial_no&disposition=$disposition");
            $this->assertPdf($pdf, $disposition, "factory-test-report-$unit->serial_no.pdf");
            $pdf->assertHeader('X-Content-SHA256', hash('sha256', $pdf->getContent()));
        }
    }

    public function test_missing_and_malformed_ids_never_reach_another_resource(): void
    {
        $this->bearer($this->admin, ApiTokenScope::Full);
        foreach (['0', '-1', '01', 'bad', '99999999999999999', '999999'] as $id) {
            $this->getJson(self::API."/orders/$id/readiness")->assertNotFound();
            $this->getJson(self::API."/warehouse/vouchers/$id")->assertNotFound();
            $this->postJson(self::API."/shortages/$id/approve")->assertNotFound();
        }
        $this->getJson(self::API.'/trace/factory-test-report?q=TEST-MISSING')->assertNotFound();
        $this->postJson(self::API.'/shortages/1/cancel')->assertNotFound();
        $this->getJson(self::API.'/station-terminal/inline/shortages')->assertNotFound();
    }

    private function assertPdf(TestResponse $response, string $disposition, string $filename): void
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringStartsWith($disposition.';', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString($filename, $response->headers->get('Content-Disposition'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }
}
