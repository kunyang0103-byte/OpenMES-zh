<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Line;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuditLogExportAndReportCsvTest extends TestCase
{
    use RefreshDatabase;

    private const AUDIT = '/api/v1/audit-logs';

    private const REPORT = '/api/v1/reports/export-csv?report_type=production_summary';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('zh-CN');
        $this->admin = User::factory()->create()->assignRole(Role::findOrCreate('Admin', 'web'));
    }

    public function test_web_and_api_exports_preserve_structured_changes_and_escape_formulas(): void
    {
        $entry = ['entity_type' => WorkOrder::class, 'action' => 'updated', 'user_id' => $this->admin->id];
        AuditLog::create($entry + [
            'entity_id' => 1,
            'before_state' => ['工序' => ['组装/一', true], '启用' => false, '备注' => null],
            'after_state' => ['工序' => (object) ['名称' => ['装配,二', '复检/三']], '启用' => true,
                '备注' => "第一行\n第二行", '批号' => null, '数量' => 0],
        ]);
        AuditLog::create($entry + ['entity_id' => 2, 'after_state' => ['=1+1' => false]]);
        AuditLog::create($entry + ['entity_id' => 3, 'tenant_id' => Tenant::factory()->create()->id,
            'after_state' => ['工序' => '其他租户']]);

        foreach (['web' => '/admin/audit-logs/export', 'sanctum' => self::AUDIT.'/export'] as $guard => $url) {
            $response = $this->actingAs($this->admin, $guard)->get($url.'?entity_type=WorkOrder&action=updated');
            $rows = $this->csvRows($response);
            $this->assertSame(['Timestamp', 'User', 'Entity', 'Action', 'IP Address', 'Changes'], array_shift($rows));
            $this->assertCount(2, $rows);
            $changes = array_column($rows, 5, 2);
            $this->assertStringContainsString('工序: ["组装/一",true] -> {"名称":["装配,二","复检/三"]}', $changes['WorkOrder #1']);
            $this->assertStringContainsString('启用: false -> true', $changes['WorkOrder #1']);
            $this->assertStringContainsString("备注: 空 -> 第一行\n第二行", $changes['WorkOrder #1']);
            $this->assertStringContainsString('批号: 空 -> 空', $changes['WorkOrder #1']);
            $this->assertStringContainsString('数量: 空 -> 0', $changes['WorkOrder #1']);
            $this->assertSame("'=1+1: 空 -> false", $changes['WorkOrder #2']);
        }
    }

    public function test_action_filter_matches_non_crud_events_with_no_entity_in_both_api_endpoints(): void
    {
        $actions = ['ad_config_updated', 'login', 'terminal_bound', 'badge_assigned', 'station.A-1'];
        foreach ($actions as $action) {
            AuditLog::create(['user_id' => $this->admin->id, 'action' => $action]);
        }
        AuditLog::create(['tenant_id' => Tenant::factory()->create()->id, 'action' => 'login']);

        $this->actingAs($this->admin, 'sanctum');
        foreach ($actions as $action) {
            $this->getJson(self::AUDIT.'?action='.$action)->assertOk()
                ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.action', $action);
            $rows = $this->csvRows($this->get(self::AUDIT.'/export?action='.$action));
            $this->assertCount(2, $rows);
            $this->assertSame(['—', $action], array_slice($rows[1], 2, 2));
        }
    }

    public function test_invalid_actions_and_missing_report_dates_remain_validation_errors(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        foreach ([self::AUDIT, self::AUDIT.'/export'] as $url) {
            foreach (['login|created', str_repeat('a', 65), ['login']] as $action) {
                $this->getJson($url.'?'.http_build_query(['action' => $action]))
                    ->assertUnprocessable()->assertJsonValidationErrors('action');
            }
        }
        $this->getJson(self::REPORT)->assertUnprocessable()->assertJsonValidationErrors(['start_date', 'end_date']);
    }

    public function test_exports_require_an_authorized_actor(): void
    {
        $this->get('/admin/audit-logs/export')->assertRedirect('/login');
        $this->getJson(self::AUDIT.'/export')->assertUnauthorized();
        $this->getJson(self::REPORT)->assertUnauthorized();

        $operator = User::factory()->create()->assignRole(Role::findOrCreate('Operator', 'web'));
        $this->actingAs($operator)->get('/admin/audit-logs/export')->assertForbidden();
        $this->actingAs($operator, 'sanctum')->getJson(self::AUDIT.'/export')->assertForbidden();
        $this->getJson(self::REPORT)->assertForbidden();
    }

    public function test_production_summary_exports_filtered_totals_and_product_breakdown_as_safe_utf8_csv(): void
    {
        $line = Line::factory()->create(['name' => '@装配线']);
        $cabinet = ProductType::factory()->create(['name' => '=控制柜,"甲"']);
        $pump = ProductType::factory()->create(['name' => '冷却泵']);
        $common = ['line_id' => $line->id, 'planned_qty' => 100, 'created_at' => '2026-06-12 12:00:00'];
        WorkOrder::factory()->count(2)->create($common + [
            'product_type_id' => $cabinet->id, 'status' => WorkOrder::STATUS_DONE, 'produced_qty' => 75,
        ]);
        WorkOrder::factory()->create($common + ['product_type_id' => $pump->id]);
        WorkOrder::factory()->create(['created_at' => '2026-06-11 12:00:00'] + $common);
        WorkOrder::factory()->create(['line_id' => Line::factory()] + $common);

        $url = self::REPORT.'&start_date=2026-06-12&end_date=2026-06-12&line_id='.$line->id;
        $response = $this->actingAs($this->admin, 'sanctum')->get($url);
        $rows = $this->csvRows($response);
        $this->assertCount(4, $rows);
        $this->assertSame(['开始日期', '结束日期', '产线', '类型', '产品型号', '工单总数', '计划数量', '已产数量',
            '完成率 (%)', '已完成', '生产中', '待处理', '已冻结', '已取消'], $rows[0]);
        $this->assertSame(['2026-06-12', '2026-06-12', "'@装配线", '合计', '', '3', '300', '150', '50', '2', '0', '1', '0', '0'], $rows[1]);
        $products = collect(array_slice($rows, 2))->keyBy(4);
        $this->assertSame(['2', '200', '150'], array_slice($products["'".$cabinet->name], 5, 3));
        $this->assertSame(['1', '100', '0'], array_slice($products[$pump->name], 5, 3));
    }

    public function test_empty_production_period_still_has_a_header_and_zero_totals(): void
    {
        $foreign = Tenant::factory()->create()->id;
        WorkOrder::factory()->create([
            'tenant_id' => $foreign,
            'line_id' => Line::factory()->create(['tenant_id' => $foreign])->id,
            'product_type_id' => ProductType::factory()->create(['tenant_id' => $foreign])->id,
            'created_at' => '2026-06-12 12:00:00',
        ]);
        $this->actingAs($this->admin, 'sanctum');
        $rows = $this->csvRows($this->get(self::REPORT.'&start_date=2026-06-01&end_date=2026-06-30'));
        $this->assertCount(2, $rows);
        $this->assertSame(['所有产线', '合计', ''], array_slice($rows[1], 2, 3));
        $this->assertSame(array_fill(0, 9, '0'), array_slice($rows[1], 5));
    }

    private function csvRows(TestResponse $response): array
    {
        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertTrue(mb_check_encoding($csv, 'UTF-8'));
        $stream = fopen('php://memory', 'r+');
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        fwrite($stream, substr($csv, 3));
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertCount(count($rows[0]), $row);
        }

        return $rows;
    }
}
