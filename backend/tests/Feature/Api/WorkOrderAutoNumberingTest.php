<?php

namespace Tests\Feature\Api;

use App\Models\Line;
use App\Models\LotSequence;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\RouteCompiler;
use App\Services\Lot\LotService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\ProcessInspectionFixture;
use Tests\TestCase;

class WorkOrderAutoNumberingTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const RULES = '/api/mes/v1/settings/lot-sequences';

    private const PREVIEW = '/api/mes/v1/planning/order-no-preview';

    private const ORDERS = '/api/mes/v1/planning/orders';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
    }

    private function plan(array $fields = []): array
    {
        return [
            'revision_id' => $this->fixture['revisions']['A']->id,
            'line_id' => $this->fixture['line']->id, 'quantity' => 2, ...$fields,
        ];
    }

    private function rule(string $pattern = 'WO-[seq]', array $fields = []): LotSequence
    {
        $id = $this->useFixtureRole('engineer')->postJson(self::RULES, [
            'purpose' => 'work_order', 'name' => '工单规则', 'pattern' => $pattern, ...$fields,
        ])->assertCreated()->assertJsonPath('data.purpose', 'work_order')->json('data.id');
        $this->useFixtureRole('pmc');

        return LotSequence::findOrFail($id);
    }

    public function test_global_fallback_uses_the_selected_product_and_previews_period_reset_without_writing(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 21, 10));
        $sequence = $this->rule('WO-[product]-[date:Ym]-[seq]', ['next_number' => 7, 'reset_period' => 'monthly']);
        $this->assertSame('生产工单号（WO）', LotService::purposeLabel(LotSequence::PURPOSE_WORK_ORDER));
        $url = self::PREVIEW.'?revision_id='.$this->plan()['revision_id'];
        $this->getJson($url)->assertOk()->assertJsonPath('data', [
            'configured' => true, 'preview' => 'WO-CDU-SERIAL-202612-0007', 'rule_id' => $sequence->id, 'rule_name' => '工单规则',
            'scope' => 'global', 'requires_project' => false, 'project_error' => null,
        ]);
        $this->assertSame(7, $sequence->fresh()->next_number);
        $this->postJson(self::ORDERS, $this->plan())->assertCreated()->assertJsonPath('data.orders.0.order_no', 'WO-CDU-SERIAL-202612-0007');
        $this->travelTo(Carbon::create(2027, 1, 1, 10));
        $this->getJson($url)->assertOk()->assertJsonPath('data.preview', 'WO-CDU-SERIAL-202701-0001');
        $this->assertDatabaseHas('lot_sequences', ['id' => $sequence->id, 'next_number' => 8, 'last_reset_key' => '2026-12']);
        $this->postJson(self::ORDERS, $this->plan())->assertCreated()->assertJsonPath('data.orders.0.order_no', 'WO-CDU-SERIAL-202701-0001');
        $this->assertDatabaseHas('lot_sequences', ['id' => $sequence->id, 'next_number' => 2, 'last_reset_key' => '2027-01']);
    }

    public function test_product_rule_wins_and_requires_a_valid_project_only_for_automatic_numbering(): void
    {
        $global = $this->rule();
        $specific = $this->rule('[product]-[project]-[seq]', ['product_type_id' => $this->fixture['product']->id]);
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.rule_id', $global->id)->assertJsonPath('data.preview', 'WO-0001');
        $url = self::PREVIEW.'?revision_id='.$this->plan()['revision_id'];
        foreach ([null, 'A/B'] as $project) {
            $this->getJson($url.'&'.http_build_query(['erp_project_no' => $project]))->assertOk()
                ->assertJsonPath('data.configured', true)->assertJsonPath('data.scope', 'product')->assertJsonPath('data.rule_id', $specific->id)
                ->assertJsonPath('data.preview', null)->assertJsonPath('data.requires_project', true)
                ->assertJsonPath('data.project_error', '该工单编码规则包含项目号变量 [project]，请先填写 ERP 项目号。');
            $this->postJson(self::ORDERS, $this->plan(['erp_project_no' => $project]))->assertUnprocessable()->assertJsonValidationErrors('erp_project_no');
        }
        $manual = $this->plan(['plan_ref' => 'MY-PLAN', 'auto_generate_order_no' => false, 'request_key' => 'ignored']);
        $group = $this->postJson(self::ORDERS, $manual)->assertCreated()->assertJsonPath('data.orders.0.order_no', 'MY-PLAN')->json('data.group_id');
        $this->assertDatabaseHas('execution_order_groups', ['id' => $group, 'reference' => 'MY-PLAN', 'request_key' => null]);
        $this->postJson(self::ORDERS, $this->plan(['order_no' => 'MY-PLAN']))->assertOk()->assertJsonPath('data.group_id', $group);
        $this->postJson(self::ORDERS, [...$manual, 'quantity' => 3])->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->getJson($url.'&erp_project_no=prj_1.2')->assertOk()->assertJsonPath('data.preview', 'CDU-SERIAL-PRJ_1.2-0001')
            ->assertJsonPath('data.requires_project', true)->assertJsonPath('data.project_error', null);
        $this->assertSame(1, $specific->fresh()->next_number);
        $this->postJson(self::ORDERS, $this->plan(['erp_project_no' => ' prj_1.2 ']))->assertCreated()
            ->assertJsonPath('data.orders.0.order_no', 'CDU-SERIAL-PRJ_1.2-0001')->assertJsonPath('data.orders.0.erp_project_no', 'prj_1.2');
        $this->assertSame(2, $specific->fresh()->next_number);
        $this->assertSame(1, $global->fresh()->next_number);
    }

    public function test_all_thirteen_tokens_match_between_preview_and_issue(): void
    {
        $this->travelTo(Carbon::create(2026, 1, 1, 8));
        $this->rule('[seq]-[year]-[year2]-[year1]-[month]-[day]-[doy]-[week]-[weekday]-[hour]-[product]-[date]-[project]');
        $expected = '0001-2026-26-6-01-01-001-01-4-08-CDU-SERIAL-20260101-P1';
        $this->getJson(self::PREVIEW.'?revision_id='.$this->plan()['revision_id'].'&erp_project_no=p1')
            ->assertOk()->assertJsonPath('data.preview', $expected);
        $this->postJson(self::ORDERS, $this->plan(['erp_project_no' => 'p1']))->assertCreated()->assertJsonPath('data.orders.0.order_no', $expected);
    }

    public function test_missing_rule_and_invalid_request_fields_are_actionable_and_manual_numbers_still_work(): void
    {
        $this->useFixtureRole('pmc')->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.configured', false)->assertJsonPath('data.preview', null);
        $this->getJson(self::PREVIEW.'?revision_id=bad')->assertUnprocessable()->assertJsonValidationErrors('revision_id');
        $this->postJson(self::ORDERS, $this->plan(['order_no' => null, 'plan_ref' => ' ']))->assertUnprocessable()
            ->assertJsonPath('errors.order_no.0', '未配置生产工单发号规则，请手工填写工单号或前往「系统设置 → 发号规则」配置。');
        $this->postJson(self::ORDERS, $this->plan([
            'auto_generate_order_no' => 'yes', 'request_key' => str_repeat('a', 81), 'order_no' => str_repeat('A', 101), 'unknown' => 1,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['auto_generate_order_no', 'request_key', 'order_no', 'unknown']);
        $this->postJson(self::ORDERS, $this->plan(['order_no' => 'A', 'plan_ref' => 'B']))->assertUnprocessable()->assertJsonValidationErrors('plan_ref');
        $this->postJson(self::ORDERS, $this->plan(['order_no' => 'MANUAL']))->assertCreated()->assertJsonPath('data.orders.0.order_no', 'MANUAL');
        $this->useFixtureRole('engineer');
        $rule = ['name' => '工单号', 'purpose' => 'work_order', 'prefix' => 'M'];
        $this->postJson(self::RULES, [...$rule, 'material_id' => $this->fixture['material']->id])->assertUnprocessable()->assertJsonValidationErrors('material_id');
        $id = $this->postJson(self::RULES, $rule)->assertCreated()->json('data.id');
        $this->patchJson(self::RULES.'/'.$id, ['material_id' => $this->fixture['material']->id])->assertUnprocessable()->assertJsonValidationErrors('material_id');
        $this->postJson(self::RULES, $rule)->assertUnprocessable()->assertJsonValidationErrors('product_type_id');
        $specific = [...$rule, 'product_type_id' => $this->fixture['product']->id];
        $this->postJson(self::RULES, $specific)->assertCreated();
        $this->postJson(self::RULES, $specific)->assertUnprocessable()->assertJsonValidationErrors('product_type_id');
    }

    public function test_retries_replay_the_original_group_before_consulting_rules_and_reject_changed_payloads(): void
    {
        $sequence = $this->rule();
        $key = (string) Str::uuid();
        $input = $this->plan(['auto_generate_order_no' => true, 'request_key' => $key,
            'planned_start_at' => '2027-04-01T08:00', 'erp_project_no' => 'P1', 'erp_job_nos' => ['J1', 'J2']]);
        $created = $this->postJson(self::ORDERS, $input)->assertCreated()->json('data');
        $this->assertDatabaseHas('execution_order_groups', ['tenant_key' => $this->fixture['line']->tenant_id,
            'reference' => 'WO-0001', 'request_key' => $key, 'id' => $created['group_id']]);
        $this->postJson(self::ORDERS, $input)->assertOk()->assertJsonPath('data.group_id', $created['group_id'])
            ->assertJsonPath('data.orders.0.id', $created['orders'][0]['id'])->assertJsonPath('data.voucher_ids', $created['voucher_ids']);
        foreach ([['quantity' => 3], ['erp_project_no' => 'P2'], ['erp_job_nos' => ['J2', 'J1']], ['planned_start_at' => null]] as $change) {
            $this->postJson(self::ORDERS, [...$input, ...$change])->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        }
        $this->assertSame(2, $sequence->fresh()->next_number);
        $sequence->delete();
        $this->postJson(self::ORDERS, $input)->assertOk()->assertJsonPath('data.group_id', $created['group_id']);
        $this->assertDatabaseCount('execution_order_groups', 1);
        $this->assertDatabaseCount('work_orders', 1);
    }

    public function test_competing_submissions_with_the_same_preview_skip_manual_and_soft_deleted_orders(): void
    {
        $sequence = $this->rule();
        $this->postJson(self::ORDERS, $this->plan(['plan_ref' => 'WO-0001']))->assertCreated();
        $history = WorkOrder::factory()->create(['order_no' => 'WO-0002', 'line_id' => $this->fixture['line']->id]);
        $history->delete();
        $this->assertSoftDeleted($history);
        $first = $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.preview', 'WO-0003')->json('data.preview');
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.preview', $first);
        $this->assertSame(1, $sequence->fresh()->next_number);
        foreach (['first' => 'WO-0003', 'second' => 'WO-0004'] as $key => $expected) {
            $this->postJson(self::ORDERS, $this->plan(['plan_ref' => $first, 'auto_generate_order_no' => true, 'request_key' => $key]))
                ->assertCreated()->assertJsonPath('data.orders.0.order_no', $expected);
        }
        $this->assertSame(5, $sequence->fresh()->next_number);
    }

    public function test_split_orders_skip_occupied_children_and_reserved_group_references_and_replay_in_line_order(): void
    {
        $line = $this->fixture['line'];
        $other = Line::factory()->create(['warehouse_id' => $line->warehouse_id]);
        $this->fixture['users']['pmc']->lines()->attach($other);
        $type = WorkstationType::factory()->create();
        foreach ($this->fixture['stations'] as $station) {
            $station->update(['workstation_type_id' => $type->id]);
        }
        Workstation::factory()->create(['line_id' => $other->id, 'workstation_type_id' => $type->id]);
        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['finish', 'finish_step', []]]],
        ]);
        [, $rows] = RouteCompiler::erpRows($this->fixture['revisions']['A']);
        $design['source'] = 'erp';
        $design['fqc'] = ['外观合格'];
        $design['bom'] = [['key' => $rows[0]['key'], 'supply_mode' => 'factory_bind', 'step_id' => 'operation_1']];
        foreach (array_keys($design['steps']) as $index) {
            $design['steps'][$index]['capability_id'] = $type->id;
        }
        ProcessInspectionFixture::publish($this->fixture, $design);
        $sequence = $this->rule();
        $input = ['revision_id' => $this->plan()['revision_id'], 'splits' => [
            ['line_id' => $other->id, 'quantity' => 3], ['line_id' => $line->id, 'quantity' => 1],
        ]];
        $this->postJson(self::ORDERS, [...$input, 'plan_ref' => 'WO-0001'])->assertCreated()
            ->assertJsonPath('data.orders.0.order_no', 'WO-0001-01')->assertJsonPath('data.orders.1.order_no', 'WO-0001-02');
        $this->postJson(self::ORDERS, $this->plan(['order_no' => 'WO-0002-02']))->assertCreated();
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.preview', 'WO-0002');
        $this->assertSame(1, $sequence->fresh()->next_number);
        $input['request_key'] = (string) Str::uuid();
        $groupId = $this->postJson(self::ORDERS, $input)->assertCreated()->assertJsonCount(2, 'data.orders')
            ->assertJsonPath('data.orders.0.line_id', $line->id)->assertJsonPath('data.orders.0.order_no', 'WO-0003-01')
            ->assertJsonPath('data.orders.1.line_id', $other->id)->assertJsonPath('data.orders.1.order_no', 'WO-0003-02')->json('data.group_id');
        $this->assertDatabaseHas('execution_order_groups', ['id' => $groupId, 'reference' => 'WO-0003', 'request_key' => $input['request_key']]);
        $this->postJson(self::ORDERS, [...$input, 'splits' => array_reverse($input['splits'])])->assertOk()->assertJsonPath('data.group_id', $groupId);
        $this->assertSame(4, $sequence->fresh()->next_number);
    }

    public function test_order_and_suffix_length_limits_and_late_validation_roll_back_the_counter_and_request_key(): void
    {
        $sequence = $this->rule('[project][seq]');
        $line = $this->fixture['line'];
        $other = Line::factory()->create();
        $this->fixture['users']['pmc']->lines()->attach($other);
        $key = (string) Str::uuid();
        $this->postJson(self::ORDERS, $this->plan(['request_key' => $key, 'erp_project_no' => str_repeat('a', 97)]))
            ->assertUnprocessable()->assertJsonValidationErrors('pattern');
        $splits = [['line_id' => $line->id, 'quantity' => 1], ['line_id' => $other->id, 'quantity' => 1]];
        $this->postJson(self::ORDERS, ['request_key' => $key, 'revision_id' => $this->plan()['revision_id'], 'erp_project_no' => str_repeat('a', 94), 'splits' => $splits])
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', '计划编号加分线序号后最多 100 个字符。');
        $this->postJson(self::ORDERS, ['request_key' => $key, 'revision_id' => $this->plan()['revision_id'], 'erp_project_no' => 'A', 'splits' => $splits])
            ->assertUnprocessable();
        $this->assertDatabaseCount('execution_order_groups', 0);
        $this->assertDatabaseCount('work_orders', 0);
        $this->assertSame(1, $sequence->fresh()->next_number);
        $this->postJson(self::ORDERS, $this->plan(['request_key' => $key, 'erp_project_no' => str_repeat('a', 96)]))
            ->assertCreated()->assertJsonPath('data.orders.0.order_no', str_repeat('A', 96).'0001');
        $this->assertSame(2, $sequence->fresh()->next_number);
    }

    public function test_at_most_one_hundred_occupied_groups_are_tried_without_consuming_on_exhaustion(): void
    {
        $sequence = $this->rule();
        DB::table('execution_order_groups')->insert(array_map(fn ($number) => [
            'tenant_key' => $this->fixture['line']->tenant_id, 'reference' => sprintf('WO-%04d', $number),
            'fingerprint' => str_repeat('a', 64), 'created_at' => now(),
        ], range(1, 100)));
        $this->getJson(self::PREVIEW)->assertUnprocessable()->assertJsonValidationErrors('order_no');
        $this->postJson(self::ORDERS, $this->plan())->assertUnprocessable()->assertJsonValidationErrors('order_no');
        $this->assertSame(1, $sequence->fresh()->next_number);
        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_permissions_line_access_and_tenant_boundaries_apply_to_preview_and_issue(): void
    {
        $this->getJson(self::PREVIEW)->assertUnauthorized();
        $this->postJson(self::ORDERS, $this->plan())->assertUnauthorized();
        $this->useFixtureRole('operator')->getJson(self::PREVIEW)->assertForbidden();
        $this->postJson(self::ORDERS, $this->plan())->assertForbidden();
        $sequence = $this->rule();
        $otherLine = Line::factory()->create();
        $this->postJson(self::ORDERS, $this->plan(['line_id' => $otherLine->id]))->assertForbidden();
        $foreign = $this->userInOtherTenant('create work orders');
        $product = ProductType::factory()->create(['tenant_id' => $foreign->tenant_id]);
        $revision = ProductRevision::factory()->released()->create(['product_type_id' => $product->id]);
        $this->getJson(self::PREVIEW.'?revision_id='.$revision->id)->assertNotFound();
        $this->postJson(self::ORDERS, $this->plan(['revision_id' => $revision->id]))->assertNotFound();
        app(TenantContext::class)->within($foreign->tenant_id, function () use ($foreign, $revision) {
            $this->app['session']->flush();
            $this->app['auth']->forgetGuards();
            $this->actingAs($foreign)->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.configured', false);
            $this->getJson(self::PREVIEW.'?revision_id='.$revision->id)->assertOk()->assertJsonPath('data.configured', false);
            $this->getJson(self::PREVIEW.'?revision_id='.$this->plan()['revision_id'])->assertNotFound();
        });
        $this->useFixtureRole('pmc')->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.rule_id', $sequence->id);
        $this->assertSame(1, $sequence->fresh()->next_number);
    }

    public function test_explicit_manual_mode_with_empty_order_no_is_rejected_without_incrementing_sequence(): void
    {
        $sequence = $this->rule();
        $this->postJson(self::ORDERS, $this->plan([
            'auto_generate_order_no' => false,
            'order_no' => '',
        ]))->assertUnprocessable()->assertJsonValidationErrors('order_no');
        $this->assertSame(1, $sequence->fresh()->next_number);
        $this->assertDatabaseCount('work_orders', 0);
    }
}
