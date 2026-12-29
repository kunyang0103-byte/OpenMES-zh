<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Line;
use App\Models\LinesideStocktake;
use App\Models\LinesideWarehouse;
use App\Models\Material;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Erp\ErpMaterialDispatchService;
use App\Services\Execution\Execution;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Traceability\SerialTraceService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\ProcessInspectionFixture;
use Tests\TestCase;

class MesLinesideWarehouseTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const API = '/api/mes/v1/lineside';

    private const WAREHOUSE = '/api/mes/v1/warehouse';

    private Line $line;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
        $this->prepareVoucherFixture();
        $this->line = $this->fixture['line'];
        $this->material = $this->fixture['material'];
        $this->material->update(['unit_price' => 625]);
    }

    private function query(string $resource, array $filters = []): TestResponse
    {
        return $this->getJson(self::API.'/'.$resource.'?'.http_build_query(['line_id' => $this->line->id, ...$filters]));
    }

    private function movement(array $changes = []): array
    {
        return [
            'line_id' => $this->line->id, 'material_code' => $this->material->code, 'material_revision' => 'A',
            'category' => 'main_material', 'movement_type' => 'opening_balance', 'quantity' => 5,
            'reason' => '清点期初结存', 'project_ref' => 'LS-01', 'idempotency_key' => (string) Str::uuid(),
            ...$changes,
        ];
    }

    private function record(array $changes = []): array
    {
        return $this->postJson(self::API.'/movements', $this->movement($changes))->assertCreated()->json('data');
    }

    private function draft(array $changes = []): array
    {
        return ['line_id' => $this->line->id, 'scope' => 'full', 'request_id' => (string) Str::uuid(), ...$changes];
    }

    private function createDraft(array $changes = []): array
    {
        return $this->postJson(self::API.'/stocktakes', $this->draft($changes))->assertCreated()
            ->assertJsonPath('data.status', 'draft')->json('data');
    }

    private function physicalStock(): array
    {
        return [
            DB::table('materials')->orderBy('id')->get(['id', 'stock_quantity', 'reserved_quantity'])->toJson(),
            DB::table('material_lots')->orderBy('id')->get(['id', 'quantity_available'])->toJson(),
            DB::table('warehouse_stocks')->orderBy('id')->get(['id', 'quantity'])->toJson(),
            DB::table('stock_documents')->count(), DB::table('stock_movements')->count(),
        ];
    }

    public function test_manual_ledger_replays_original_movement_and_never_changes_physical_inventory(): void
    {
        $this->useFixtureRole('operator');
        $this->stockLot('LS-PHYSICAL');
        $before = $this->physicalStock();
        $url = self::API.'/movements';
        $opening = $this->movement(['quantity' => '5.0001', 'idempotency_key' => str_repeat('a', 100)]);
        $first = $this->postJson($url, $opening)->assertCreated()->assertJsonPath('data.material_code', $this->material->code)
            ->assertJsonPath('data.movement_type', 'opening_balance')->json('data');
        $this->assertEquals(5.0001, $first['quantity_delta']);
        $use = $this->movement([
            'movement_type' => 'manual_consume', 'quantity' => '1.0001', 'material_id' => $this->material->id,
            'project_ref' => 'LS-02', 'reason' => '工位领用',
        ]);
        unset($use['material_code']);
        $consumed = $this->postJson($url, $use)->assertCreated()->json('data');
        $this->assertEquals(-1.0001, $consumed['quantity_delta']);
        $this->assertEquals(4, $consumed['balance_after']);
        $scrap = $this->record(['movement_type' => 'scrap_writeoff', 'quantity' => 1, 'reason' => '破损核销', 'project_ref' => 'LS-02']);
        $this->assertEquals(-1, $scrap['quantity_delta']);
        $replay = $this->postJson($url, $opening)->assertCreated()->assertJsonPath('data.id', $first['id']);
        $this->assertEquals(5.0001, $replay->json('data.balance_after'));
        $this->postJson($url, [...$opening, 'quantity' => 6])->assertConflict();
        $this->postJson($url, [...$opening, 'reason' => '改动原因'])->assertConflict();
        foreach (['manual_consume', 'scrap_writeoff'] as $type) {
            $this->postJson($url, $this->movement(['movement_type' => $type, 'quantity' => '3.0001']))->assertUnprocessable();
        }

        $this->query('movements', ['per_page' => 2, 'page' => 2])->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.page', 2);
        $this->query('movements', ['movement_type' => 'manual_consume', 'project_ref' => 'LS-02'])->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $consumed['id'])
            ->assertJsonPath('data.0.performed_by_name', $this->fixture['users']['operator']->name)
            ->assertJsonPath('data.0.work_order_no', null)->assertJsonPath('data.0.serial_no', null)
            ->assertJsonStructure(['data' => [['material_name', 'category', 'material_revision', 'uom', 'reference',
                'project_ref', 'reason', 'occurred_at', 'performed_by', 'work_order_id', 'serial_unit_id']]]);
        $this->query('movements', ['project_ref' => 'LS-01'])->assertOk()->assertJsonPath('meta.total', 1);
        $row = $this->query('balances', ['project_ref' => 'LS-01', 'q' => '水泵'])->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.per_page', 50)
            ->assertJsonPath('data.0.last_project_ref', 'LS-02')->json('data.0');
        $this->assertEquals(3, $row['on_hand_qty']);
        $this->assertEquals(5.0001, $row['total_received_qty']);
        $this->assertEquals(2.0001, $row['total_consumed_qty']);
        $this->query('summary', ['project_ref' => 'LS-0'])->assertOk()->assertJsonCount(0, 'data.balances');
        $this->assertSame($before, $this->physicalStock());
    }

    public function test_validation_rejects_invalid_filters_precision_and_forged_automatic_movements(): void
    {
        $this->useFixtureRole('supervisor');
        foreach (['balances', 'movements', 'summary', 'summary/export?format=csv', 'stocktakes'] as $resource) {
            $this->getJson(self::API.'/'.$resource)->assertUnprocessable()->assertJsonValidationErrors('line_id');
        }
        $this->query('balances', ['category' => 'other'])->assertUnprocessable();
        $this->query('balances', ['per_page' => 101])->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->query('summary', ['high_value' => 2])->assertUnprocessable();
        $this->query('summary/export', ['format' => 'pdf'])->assertUnprocessable();
        $this->query('movements', ['movement_type' => 'invalid'])->assertUnprocessable();
        $this->query('stocktakes', ['status' => 'invalid'])->assertUnprocessable();
        $this->postJson(self::API.'/movements', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['line_id', 'category', 'movement_type', 'quantity', 'reason', 'idempotency_key']);
        foreach ([
            ['quantity' => 0], ['quantity' => -1], ['quantity' => '1.00001'], ['reason' => '   '],
            ['material_code' => null], ['category' => 'invalid'], ['idempotency_key' => str_repeat('a', 101)],
            ['movement_type' => 'receive_transfer'], ['movement_type' => 'stocktake_adjust'],
        ] as $invalid) {
            $this->postJson(self::API.'/movements', $this->movement($invalid))->assertUnprocessable();
        }
        $this->postJson(self::API.'/stocktakes', $this->draft())->assertUnprocessable();
        $this->assertDatabaseCount('lineside_movements', 0);
        $this->assertDatabaseCount('lineside_balances', 0);
        $this->assertDatabaseCount('lineside_stocktakes', 0);
    }

    public function test_warehouse_initialization_threshold_overrides_and_inactive_state(): void
    {
        $this->useFixtureRole('supervisor');
        $this->assertDatabaseCount('lineside_warehouses', 0);
        $index = self::API.'/warehouses';
        $warehouse = $this->getJson($index)->assertOk()->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.can_record', true)->assertJsonCount(1, 'data.warehouses')
            ->assertJsonPath('data.warehouses.0.line_id', $this->line->id)->json('data.warehouses.0');
        $this->assertEquals(500, $warehouse['high_value_threshold']);
        $id = $warehouse['id'];
        $this->getJson($index)->assertOk()->assertJsonPath('data.warehouses.0.id', $id);
        $this->assertDatabaseCount('lineside_warehouses', 1);
        $this->record();
        $balance = $this->query('summary')->assertOk()->assertJsonPath('data.kpis.high_value_count', 1)
            ->assertJsonPath('data.balances.0.is_high_value', true)->json('data.balances.0.id');
        $flag = self::API."/balances/$balance/high-value";
        $this->patchJson($flag, ['is_high_value_override' => 'invalid'])->assertUnprocessable();
        $this->patchJson($flag, ['is_high_value_override' => false])->assertOk();
        $this->query('balances', ['high_value' => 0])->assertOk()->assertJsonPath('data.0.is_high_value_override', false);
        $this->patchJson("$index/$id", ['high_value_threshold' => -1])->assertUnprocessable();
        $this->patchJson("$index/$id", ['name' => '总装线边仓', 'high_value_threshold' => 700, 'notes' => '交班核对'])
            ->assertOk()->assertJsonPath('data.name', '总装线边仓')->assertJsonPath('data.notes', '交班核对');
        $this->patchJson($flag, ['is_high_value_override' => true])->assertOk();
        $this->query('balances', ['high_value' => 1])->assertOk()->assertJsonPath('data.0.id', $balance);
        $this->patchJson($flag, ['is_high_value_override' => null])->assertOk();
        $this->query('summary')->assertOk()->assertJsonPath('data.balances.0.is_high_value_override', null)
            ->assertJsonPath('data.balances.0.is_high_value', false)->assertJsonPath('data.kpis.high_value_count', 0);
        $this->patchJson("$index/$id", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson(self::API.'/movements', $this->movement())->assertUnprocessable();
        $this->postJson(self::API.'/stocktakes', $this->draft())->assertUnprocessable();
        $this->assertDatabaseCount('lineside_movements', 1);
        $this->assertDatabaseCount('lineside_stocktakes', 0);
    }

    public function test_personal_account_read_record_and_manage_permissions_are_distinct(): void
    {
        $warehouses = self::API.'/warehouses';
        $this->getJson($warehouses)->assertUnauthorized();
        $this->postJson(self::API.'/movements', $this->movement())->assertUnauthorized();
        $this->fixture['users']['terminal'] = User::factory()->create([
            'tenant_id' => $this->line->tenant_id, 'account_type' => 'workstation',
        ]);
        $this->fixture['users']['terminal']->givePermissionTo(Execution::SUPERVISE);
        $this->useFixtureRole('terminal')->getJson($warehouses)->assertForbidden();
        $viewer = $this->fixture['users']['pmc'];
        $viewer->syncRoles([]);
        $viewer->syncPermissions([]);
        $this->useFixtureRole('pmc')->getJson($warehouses)->assertForbidden();
        $this->query('summary/export', ['format' => 'csv'])->assertForbidden();
        foreach ([Execution::OPERATE, 'view work orders', 'create work orders', 'edit work orders'] as $permission) {
            $viewer->syncPermissions([$permission]);
            $this->useFixtureRole('pmc')->getJson($warehouses)->assertOk()
                ->assertJsonPath('data.can_record', false)->assertJsonPath('data.can_manage', false);
        }
        $this->postJson(self::API.'/movements', $this->movement())->assertForbidden();
        $this->postJson(self::API.'/stocktakes', $this->draft())->assertForbidden();

        $recorder = $this->fixture['users']['operator'];
        $recorder->syncRoles([]);
        $recorder->syncPermissions([Execution::MATERIAL_SIGN]);
        $warehouse = $this->useFixtureRole('operator')->getJson($warehouses)->assertOk()
            ->assertJsonPath('data.can_manage', false)->assertJsonPath('data.can_record', true)->json('data.warehouses.0.id');
        $this->record();
        $draft = $this->createDraft();
        $balance = $draft['lines'][0]['balance_id'];
        $url = self::API.'/stocktakes/'.$draft['id'];
        $counts = ['lines' => [['id' => $draft['lines'][0]['id'], 'counted_qty' => 5]]];
        $this->useFixtureRole('pmc')->getJson($url)->assertOk();
        $this->postJson("$url/counts", $counts)->assertForbidden();
        $this->postJson("$url/cancel", ['reason' => '重复建单'])->assertForbidden();
        $this->useFixtureRole('operator')->postJson("$url/counts", $counts)->assertOk();
        $this->postJson("$url/confirm")->assertForbidden();
        $this->patchJson("$warehouses/$warehouse", ['is_active' => false])->assertForbidden();
        $this->patchJson(self::API."/balances/$balance/high-value", ['is_high_value_override' => true])->assertForbidden();
        $viewer->syncPermissions(['manage system settings']);
        $this->useFixtureRole('pmc')->postJson("$url/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
    }

    public function test_unassigned_lines_and_foreign_tenants_cannot_read_export_or_mutate_even_by_known_ids(): void
    {
        $this->useFixtureRole('operator');
        $this->record();
        $draft = $this->createDraft();
        $line = $draft['lines'][0];
        $url = self::API.'/stocktakes/'.$draft['id'];
        $warehouse = LinesideWarehouse::where('line_id', $this->line->id)->sole();
        $denied = function () use ($line, $warehouse, $url) {
            $this->getJson(self::API.'/warehouses')->assertOk()->assertJsonMissing(['line_id' => $this->line->id]);
            foreach (['balances', 'movements', 'summary', 'stocktakes'] as $resource) {
                $this->query($resource)->assertNotFound();
            }
            $this->query('summary/export', ['format' => 'xlsx'])->assertNotFound();
            $this->patchJson(self::API."/warehouses/$warehouse->id", ['is_active' => false])->assertNotFound();
            $this->patchJson(self::API.'/balances/'.$line['balance_id'].'/high-value', ['is_high_value_override' => false])
                ->assertNotFound();
            $this->postJson(self::API.'/movements', $this->movement())->assertNotFound();
            $this->postJson(self::API.'/stocktakes', $this->draft())->assertNotFound();
            $this->getJson($url)->assertNotFound();
            $this->postJson("$url/counts", ['lines' => [['id' => $line['id'], 'counted_qty' => 1]]])->assertNotFound();
            $this->postJson("$url/confirm")->assertNotFound();
            $this->postJson("$url/cancel", ['reason' => '越权取消'])->assertNotFound();
        };

        $other = Line::factory()->create(['tenant_id' => $this->line->tenant_id, 'is_active' => true]);
        $actor = $this->fixture['users']['supervisor'];
        $actor->syncRoles([]);
        $actor->lines()->sync([$other->id]);
        $this->useFixtureRole('supervisor');
        $denied();
        $this->record(['line_id' => $other->id, 'quantity' => 9]);
        $this->assertEquals(9, $this->query('balances', ['line_id' => $other->id])->assertOk()->json('data.0.on_hand_qty'));
        $this->postJson(self::API.'/stocktakes', $this->draft([
            'line_id' => $other->id, 'scope' => 'selected', 'balance_ids' => [$line['balance_id']],
        ]))->assertUnprocessable();
        $actor->assignRole('Supervisor');
        $this->useFixtureRole('supervisor')->getJson($url)->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertEquals(5, $this->query('balances')->assertOk()->json('data.0.on_hand_qty'));

        $foreign = $this->fixture['users']['foreign'] = $this->userInOtherTenant(Execution::SUPERVISE);
        $foreign->assignRole('Admin');
        $this->useFixtureRole('foreign');
        app(TenantContext::class)->within($foreign->tenant_id, $denied);
        $this->assertDatabaseCount('lineside_movements', 2);
        $this->assertDatabaseCount('lineside_stocktakes', 1);
        $this->assertDatabaseHas('lineside_stocktake_lines', ['id' => $line['id'], 'counted_qty' => null]);
    }

    public function test_stocktake_scopes_and_balance_identity_preserve_revision_category_and_high_value_snapshot(): void
    {
        $this->useFixtureRole('supervisor');
        $this->record();
        $this->record(['material_revision' => 'B', 'quantity' => 2]);
        $this->record(['category' => 'consumable', 'quantity' => 3]);
        $this->record(['category' => 'semi_finished', 'quantity' => 4]);
        $this->query('balances', ['per_page' => 2])->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.total', 4);
        $rows = $this->query('summary', ['category' => 'main_material', 'q' => 'CDU-PUMP'])->assertOk()
            ->assertJsonPath('data.kpis.balance_count', 2)->json('data.balances');
        $byRevision = collect($rows)->keyBy('material_revision');
        $this->assertEquals(5, $byRevision['A']['on_hand_qty']);
        $this->assertEquals(2, $byRevision['B']['on_hand_qty']);
        $balance = $byRevision['B']['id'];
        $flag = self::API."/balances/$balance/high-value";
        $this->patchJson($flag, ['is_high_value_override' => false])->assertOk();
        $url = self::API.'/stocktakes';
        foreach ([['scope' => 'selected'], ['scope' => 'invalid'], ['request_id' => str_repeat('r', 101)]] as $invalid) {
            $this->postJson($url, $this->draft($invalid))->assertUnprocessable();
        }
        foreach (['consumable', 'semi_finished'] as $category) {
            $draft = $this->createDraft(['scope' => $category]);
            $this->assertSame([$category], array_column($draft['lines'], 'category'));
            $this->postJson($url.'/'.$draft['id'].'/cancel', ['reason' => '改为分项盘点'])->assertOk();
        }
        $high = $this->createDraft(['scope' => 'high_value']);
        $this->assertCount(3, $high['lines']);
        $this->assertNotContains($balance, array_column($high['lines'], 'balance_id'));
        $this->postJson($url.'/'.$high['id'].'/cancel', ['reason' => '改为指定物料'])->assertOk();
        $selected = $this->createDraft(['scope' => 'selected', 'balance_ids' => [$balance]]);
        $this->assertSame([$balance], array_column($selected['lines'], 'balance_id'));
        $this->patchJson($flag, ['is_high_value_override' => true])->assertOk();
        $this->getJson($url.'/'.$selected['id'])->assertOk()->assertJsonPath('data.lines.0.is_high_value', false);
        $this->query('stocktakes', ['status' => 'cancelled', 'per_page' => 2])->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.lines');
    }

    public function test_partial_counts_confirm_net_variance_then_scrap_and_leave_suggested_returns_on_hand(): void
    {
        $this->useFixtureRole('operator');
        $this->stockLot('LS-COUNT');
        $before = $this->physicalStock();
        $this->record();
        $this->record(['category' => 'consumable', 'quantity' => 3]);
        $this->record(['category' => 'semi_finished', 'quantity' => 2]);
        $request = $this->draft(['request_id' => str_repeat('r', 100), 'project_ref' => 'LS-01', 'notes' => '项目收尾']);
        $base = self::API.'/stocktakes';
        $draft = $this->postJson($base, $request)->assertCreated()->assertJsonCount(3, 'data.lines')
            ->assertJsonPath('data.notes', '项目收尾')->assertJsonPath('data.status', 'draft')->json('data');
        $this->postJson($base, $request)->assertCreated()->assertJsonPath('data.id', $draft['id']);
        $this->postJson($base, [...$request, 'notes' => '另一张盘点单'])->assertConflict();
        $this->assertDatabaseCount('lineside_stocktakes', 1);
        $lines = collect($draft['lines'])->keyBy('category');
        $this->assertEquals(5, $lines['main_material']['book_qty']);
        $url = $base.'/'.$draft['id'];
        $first = ['id' => $lines['main_material']['id'], 'counted_qty' => '4.9999', 'disposition' => 'suggest_return', 'notes' => '待退回'];
        foreach ([['counted_qty' => -1], ['counted_qty' => '0.00001'], ['disposition' => 'invalid']] as $invalid) {
            $this->postJson("$url/counts", ['lines' => [[...$first, ...$invalid]]])->assertUnprocessable();
        }
        $this->postJson("$url/counts", ['lines' => [$first]])->assertOk();
        $this->useFixtureRole('supervisor')->postJson("$url/confirm")->assertUnprocessable();
        $this->assertDatabaseCount('lineside_movements', 3);
        $rest = ['lines' => [
            ['id' => $lines['consumable']['id'], 'counted_qty' => 4, 'disposition' => 'scrap_writeoff'],
            ['id' => $lines['semi_finished']['id'], 'counted_qty' => 0, 'disposition' => 'carry_forward'],
        ]];
        $this->useFixtureRole('operator')->postJson("$url/counts", $rest)->assertOk();
        $confirmed = $this->useFixtureRole('supervisor')->postJson("$url/confirm")->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->json('data.lines');
        $main = collect($confirmed)->firstWhere('category', 'main_material');
        $this->assertSame('待退回', $main['notes']);
        $this->assertEquals(5, $main['book_qty_at_confirm']);
        $this->assertEquals(-0.0001, $main['variance_qty']);
        $this->postJson("$url/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->postJson("$url/counts", $rest)->assertConflict();
        $this->postJson("$url/cancel", ['reason' => '已确认'])->assertConflict();
        $this->assertDatabaseCount('lineside_movements', 7);
        $this->assertDatabaseHas('lineside_movements', [
            'stocktake_id' => $draft['id'], 'balance_id' => $lines['consumable']['balance_id'],
            'movement_type' => 'stocktake_adjust', 'quantity_delta' => 1, 'balance_after' => 4,
        ]);
        $this->assertDatabaseHas('lineside_movements', [
            'stocktake_id' => $draft['id'], 'balance_id' => $lines['consumable']['balance_id'],
            'movement_type' => 'scrap_writeoff', 'quantity_delta' => -4, 'balance_after' => 0,
        ]);
        $this->assertDatabaseMissing('lineside_movements', ['movement_type' => 'return_to_warehouse']);
        $this->assertDatabaseHas('lineside_balances', ['category' => 'main_material', 'on_hand_qty' => '4.9999', 'total_adjusted_qty' => '-0.0001']);
        $this->assertDatabaseHas('lineside_balances', ['category' => 'consumable', 'on_hand_qty' => 0, 'total_consumed_qty' => 4]);
        $this->assertDatabaseHas('lineside_balances', ['category' => 'semi_finished', 'on_hand_qty' => 0, 'total_adjusted_qty' => -2]);
        $this->assertSame($before, $this->physicalStock());
    }

    public function test_count_versions_and_movement_snapshots_reject_stale_confirmation_even_when_stock_recovers(): void
    {
        $this->useFixtureRole('operator');
        $this->record();
        $draft = $this->createDraft();
        $url = self::API.'/stocktakes/'.$draft['id'];
        $counts = ['count_version' => 0, 'lines' => [['id' => $draft['lines'][0]['id'], 'counted_qty' => 4]]];
        $this->postJson("$url/counts", $counts)->assertOk()->assertJsonPath('data.count_version', 1);
        $this->postJson("$url/counts", $counts)->assertConflict();
        $counts['count_version'] = 1;
        $counts['lines'][0]['disposition'] = 'scrap_writeoff';
        $this->postJson("$url/counts", $counts)->assertOk()->assertJsonPath('data.count_version', 2);
        $this->useFixtureRole('supervisor')->postJson("$url/confirm", ['count_version' => 1])->assertConflict();
        $this->record(['movement_type' => 'manual_consume', 'quantity' => 1]);
        $this->record(['quantity' => 1]);
        $this->postJson("$url/confirm", ['count_version' => 2])->assertConflict();
        $this->assertDatabaseHas('lineside_balances', ['on_hand_qty' => 5]);
        $this->assertDatabaseMissing('lineside_movements', ['stocktake_id' => $draft['id']]);
    }

    public function test_stale_confirmation_rolls_back_every_line_and_cancel_replay_preserves_the_original_reason(): void
    {
        $this->useFixtureRole('operator');
        $this->record();
        $this->record(['material_revision' => 'B']);
        $draft = $this->createDraft();
        $url = self::API.'/stocktakes/'.$draft['id'];
        $counts = ['lines' => array_map(fn ($line) => ['id' => $line['id'], 'counted_qty' => 3], $draft['lines'])];
        $this->postJson("$url/counts", $counts)->assertOk();
        $this->record(['material_revision' => 'B', 'movement_type' => 'manual_consume', 'quantity' => 1]);
        $this->useFixtureRole('supervisor')->postJson("$url/confirm")->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertDatabaseMissing('lineside_movements', ['movement_type' => 'stocktake_adjust']);
        $this->assertDatabaseHas('lineside_balances', ['material_revision' => 'A', 'on_hand_qty' => 5]);
        $this->assertDatabaseHas('lineside_balances', ['material_revision' => 'B', 'on_hand_qty' => 4]);
        $this->useFixtureRole('operator')->postJson("$url/cancel", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $cancel = ['reason' => '账面已变化，重新盘点'];
        $this->postJson("$url/cancel", $cancel)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("$url/cancel", $cancel)->assertOk()->assertJsonPath('data.cancel_reason', $cancel['reason']);
        $this->postJson("$url/cancel", ['reason' => '改写原因'])->assertConflict();
        $this->postJson("$url/counts", $counts)->assertConflict();
        $this->useFixtureRole('supervisor')->postJson("$url/confirm")->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.cancel_reason', $cancel['reason']);
        $fresh = $this->createDraft();
        $this->assertEquals(4, collect($fresh['lines'])->firstWhere('material_revision', 'B')['book_qty']);
        $this->postJson(self::API.'/stocktakes/'.$fresh['id'].'/counts', $counts)->assertUnprocessable();
        $this->assertDatabaseCount('lineside_movements', 3);
    }

    public function test_soft_deleting_a_stocktake_cascades_to_its_lines_and_restore_preserves_the_ledger(): void
    {
        $this->useFixtureRole('supervisor');
        $this->record();
        $this->record(['material_revision' => 'B']);
        $draft = $this->createDraft();
        $stocktake = LinesideStocktake::findOrFail($draft['id']);
        $stocktake->delete();
        $this->assertSoftDeleted($stocktake);
        foreach ($draft['lines'] as $line) {
            $this->assertSoftDeleted('lineside_stocktake_lines', ['id' => $line['id'], 'deleted_by_id' => $this->fixture['users']['supervisor']->id]);
        }
        $url = self::API."/stocktakes/$stocktake->id";
        $this->getJson($url)->assertNotFound();
        $this->query('stocktakes')->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertDatabaseCount('lineside_movements', 2);
        $this->query('balances')->assertOk()->assertJsonPath('meta.total', 2);
        $stocktake->restore();
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.lines');
        foreach ($draft['lines'] as $line) {
            $this->assertDatabaseHas('lineside_stocktake_lines', ['id' => $line['id'], 'deleted_at' => null, 'deleted_by_id' => null]);
        }
    }

    public function test_only_signed_quantity_is_credited_then_supplement_and_return_post_once_each(): void
    {
        $order = $this->releaseOrder(4);
        $lot = $this->stockLot('LS-SIGN');
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        $url = self::WAREHOUSE."/vouchers/$voucher->id/lines/$line->id";
        $transfer = $this->useFixtureRole('receiving')->postJson("$url/issue", [
            'lot' => $lot->lot_number, 'quantity' => 4, 'reference' => 'LS-ISSUE',
        ])->assertOk()->json('data.execution_transfers.0.id');
        $this->assertDatabaseCount('lineside_movements', 0);
        $this->assertSame('6.0000', $lot->fresh()->quantity_available);
        $afterIssue = $this->physicalStock();
        $receipt = ['lot' => $lot->lot_number, 'transfer_id' => $transfer, 'quantity' => 3, 'discrepancy_reason' => '少到一件'];
        $this->useFixtureRole('operator')->postJson("$url/receive", $receipt)->assertOk()->assertJsonPath('data.status', 'discrepancy');
        $this->postJson("$url/receive", $receipt)->assertOk();
        $this->postJson("$url/receive", [...$receipt, 'quantity' => 4])->assertUnprocessable();
        $this->assertDatabaseHas('lineside_movements', [
            'movement_type' => 'receive_transfer', 'quantity_delta' => 3, 'balance_after' => 3,
            'work_order_id' => $order->id, 'material_lot_id' => $lot->id,
        ]);
        $supplement = self::WAREHOUSE."/transfers/$transfer/supplement";
        $found = ['lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'LS-SUP', 'reason' => '补收遗漏物料'];
        $this->postJson($supplement, [...$found, 'quantity' => 2])->assertUnprocessable();
        $this->postJson($supplement, $found)->assertOk();
        $this->postJson($supplement, $found)->assertOk();
        $this->assertDatabaseHas('lineside_movements', [
            'movement_type' => 'receive_supplement', 'work_order_id' => $order->id, 'quantity_delta' => 1, 'balance_after' => 4,
        ]);
        $this->assertSame($afterIssue, $this->physicalStock());

        $return = [
            'transfer_id' => $transfer, 'voucher_id' => $voucher->id, 'lot' => $lot->lot_number,
            'quantity' => 1, 'reference' => 'LS-RETURN', 'reason' => '余料退回',
        ];
        $this->useFixtureRole('receiving')->postJson(self::WAREHOUSE.'/returns', $return)->assertCreated();
        $this->postJson(self::WAREHOUSE.'/returns', $return)->assertOk();
        $this->assertSame('7.0000', $lot->fresh()->quantity_available);
        $this->assertDatabaseCount('lineside_movements', 3);
        $this->assertDatabaseHas('lineside_movements', [
            'movement_type' => 'return_to_warehouse', 'quantity_delta' => -1, 'balance_after' => 3, 'material_lot_id' => $lot->id,
        ]);
        $this->assertDatabaseHas('lineside_balances', [
            'line_id' => $order->line_id, 'material_id' => $lot->material_id, 'on_hand_qty' => 3,
            'total_received_qty' => 4, 'total_returned_qty' => 1,
        ]);
    }

    public function test_mixed_batch_failure_rolls_back_auto_receipt_and_shortage_write_off_never_adds_stock(): void
    {
        $this->enableAutoReceipt(secondStep: true);
        $order = $this->releaseOrder(2);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        [$auto, $manual] = $voucher->lines()->get();
        $lot = $this->stockLot('LS-BATCH');
        $before = $this->physicalStock();
        $url = self::WAREHOUSE."/vouchers/$voucher->id";
        $issue = ['reference' => 'LS-BATCH', 'items' => [
            ['line_id' => $auto->id, 'lot' => $lot->lot_number, 'quantity' => 2],
            ['line_id' => $manual->id, 'lot' => $lot->lot_number, 'quantity' => 3],
        ]];
        $this->useFixtureRole('receiving')->postJson("$url/batch-issue", $issue)->assertUnprocessable();
        $this->assertSame($before, $this->physicalStock());
        $this->assertDatabaseCount('lineside_movements', 0);
        $this->assertDatabaseCount('lineside_balances', 0);
        $issue['items'][1]['quantity'] = 2;
        $transfer = $this->postJson("$url/batch-issue", $issue)->assertOk()->json('data.execution_transfers.1.id');
        $this->postJson("$url/batch-issue", $issue)->assertOk();
        $this->assertDatabaseCount('lineside_movements', 1);
        $this->useFixtureRole('operator')->postJson("$url/lines/$manual->id/receive", [
            'transfer_id' => $transfer, 'lot' => $lot->lot_number, 'quantity' => 0, 'discrepancy_reason' => '整行未到',
        ])->assertOk();
        $this->useFixtureRole('receiving')->postJson(self::WAREHOUSE."/transfers/$transfer/write-off", [
            'lot' => $lot->lot_number, 'quantity' => 2, 'reference' => 'LS-SHORT', 'reason' => '确认整行短缺',
        ])->assertOk();
        $this->assertDatabaseCount('lineside_movements', 1);
        $this->assertDatabaseHas('lineside_balances', ['on_hand_qty' => 2, 'total_received_qty' => 2]);
    }

    public function test_erp_split_credits_only_the_exempt_slice_and_skips_replay_and_orders_without_a_line(): void
    {
        $this->enableAutoReceipt(secondStep: true);
        $order = $this->releaseOrder(2);
        $order->forceFill(['customer_order_no' => 'CUSTOMER-1'])->saveQuietly();
        $row = [
            'external_reference' => 'LS-ERP', 'work_order_no' => $order->order_no,
            'material_code' => $this->material->code, 'lot_number' => 'LS-ERP-LOT',
            'quantity' => '4.0000', 'unit_of_measure' => '件', 'issued_at' => now()->subMinute()->toIso8601String(),
        ];
        $report = app(ErpMaterialDispatchService::class)->import([$row, $row]);
        $this->assertSame([], $report['errors']);
        $this->assertSame(1, $report['imported']);
        $this->assertSame(1, $report['skipped']);
        [$auto, $manual] = DB::table('execution_transfers')->orderBy('id')->get();
        $this->assertDatabaseHas('lineside_movements', [
            'idempotency_key' => 'transfer_sign:'.$auto->id, 'movement_type' => 'receive_transfer',
            'quantity_delta' => 2, 'performed_by' => null, 'project_ref' => 'CUSTOMER-1',
        ]);
        $order->line_id = null;
        app(LinesideWarehouseService::class)->transfer($order, $manual->id, 2, null);
        $this->assertDatabaseCount('lineside_movements', 1);
        $this->assertDatabaseCount('lineside_warehouses', 1);
    }

    private function enableAutoReceipt(bool $secondStep = false): void
    {
        $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
        $items = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR);
        if ($secondStep) {
            $items[] = [...$items[0], 'step' => 2];
        }
        $items[0]['requires_line_sign'] = false;
        $bom->update(['materials' => Execution::json($items)]);
    }

    public function test_auto_signature_posts_even_when_inactive_and_only_quota_restoring_unbind_reverses_consumption(): void
    {
        ProcessInspectionFixture::qualify($this->fixture);
        $this->enableAutoReceipt();
        $order = $this->releaseOrder(2);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        $lot = $this->stockLot('LS-AUTO');
        $warehouse = $this->useFixtureRole('supervisor')->getJson(self::API.'/warehouses')->assertOk()->json('data.warehouses.0.id');
        $this->patchJson(self::API."/warehouses/$warehouse", ['is_active' => false])->assertOk();
        $service = app(MaterialVoucherService::class);
        $issuer = $this->fixture['users']['receiving'];
        $issuer->givePermissionTo(Execution::MATERIAL_SIGN);
        $issue = ['lot' => $lot->lot_number, 'quantity' => 2, 'reference' => 'LS-AUTO-ISSUE'];
        $service->issueLine($voucher, $line, $issue, $issuer);
        $service->issueLine($voucher, $line, $issue, $issuer);
        $transfer = DB::table('execution_transfers')->sole();
        $this->assertTrue((bool) $transfer->auto_signed);
        DB::transaction(fn () => app(MaterialHandoffService::class)->autoSign($order, $transfer->id));
        $this->assertSame('8.0000', $lot->fresh()->quantity_available);
        $this->assertDatabaseCount('lineside_movements', 1);
        $this->assertDatabaseHas('lineside_movements', ['movement_type' => 'receive_transfer', 'quantity_delta' => 2]);
        $operator = $this->fixture['users']['operator'];
        $station = $this->fixture['stations'][0]->id;
        $this->useFixtureRole('operator');
        $unit = app(UnitProductionService::class)->launch($order, 'LS-BIND', $operator, $station);
        $before = $this->physicalStock();
        $trace = app(SerialTraceService::class);
        $context = ['step_number' => 1, 'workstation_id' => $station, 'quantity' => 1, 'reject_duplicate' => true];
        $mistake = $trace->bindComponent($unit, $lot->lot_number, $operator, $context);
        $this->assertDatabaseHas('lineside_movements', [
            'movement_type' => 'component_bind', 'quantity_delta' => -1, 'balance_after' => 1, 'serial_unit_id' => $unit->id,
        ]);
        $this->query('movements', ['movement_type' => 'component_bind'])->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.work_order_no', $order->order_no)
            ->assertJsonPath('data.0.serial_no', $unit->serial_no)->assertJsonPath('data.0.performed_by_name', $operator->name);
        $trace->unbindComponent($mistake, $operator, '误扫撤回', $station, restoreQuota: true);
        $this->assertDatabaseHas('lineside_movements', [
            'movement_type' => 'bind_restore', 'quantity_delta' => 1, 'balance_after' => 2, 'serial_unit_id' => $unit->id,
        ]);
        $physical = $trace->bindComponent($unit, $lot->lot_number, $operator, $context);
        $trace->unbindComponent($physical, $operator, '实物拆除', $station);
        $this->assertDatabaseCount('lineside_movements', 4);
        $this->assertDatabaseCount('lineside_balances', 1);
        $this->assertDatabaseHas('lineside_balances', ['on_hand_qty' => 1, 'total_received_qty' => 2, 'total_consumed_qty' => 1]);
        $this->assertSame($before, $this->physicalStock());
    }

    public function test_first_completion_backflush_can_go_negative_but_replay_and_rework_do_not_charge_again(): void
    {
        $material = [
            'id' => $this->material->id, 'code' => $this->material->code, 'revision' => 'A',
            'step' => 1, 'supply_mode' => 'factory_consumable', 'qty' => '1.2500',
        ];
        $unit = $this->productionUnit([
            $material, [...$material, 'qty' => '0.0001'], [...$material, 'step' => 2, 'qty' => 3],
            [...$material, 'supply_mode' => 'supplier_provided', 'qty' => 2],
        ]);
        $station = $this->fixture['stations'][0]->id;
        $operator = $this->fixture['users']['operator'];
        $production = app(UnitProductionService::class);
        $before = $this->physicalStock();
        $production->start($unit, 1, $station, $operator, 'scan');
        $this->assertDatabaseCount('lineside_movements', 0);
        $production->finish($unit, 1, $station, [], $operator);
        $production->finish($unit, 1, $station, [], $operator);
        $this->assertDatabaseHas('lineside_movements', [
            'movement_type' => 'consumable_backflush', 'category' => 'consumable', 'serial_unit_id' => $unit->id,
            'work_order_id' => $unit->work_order_id, 'quantity_delta' => '-1.2501', 'balance_after' => '-1.2501',
        ]);
        $quality = app(UnitQualityService::class);
        $quality->openRework($unit->fresh(), 1, 2, '调整后复测', $this->fixture['users']['quality']);
        $quality->repair($unit->fresh(), 'claim', '', $operator, $station, $unit->serial_no);
        $quality->repair($unit->fresh(), 'repair', '已重新调整', $operator, $station);
        $production->start($unit->fresh(), 1, $station, $operator, 'scan');
        $production->finish($unit->fresh(), 1, $station, [], $operator);
        $this->assertSame(2, DB::table('execution_passes')->where('card_id', Execution::card($unit)->id)
            ->where('step_no', 1)->whereNotNull('finished_at')->count());
        $this->assertDatabaseCount('lineside_movements', 1);
        $this->useFixtureRole('operator');
        $row = $this->query('summary')->assertOk()->assertJsonPath('data.kpis.negative_count', 1)
            ->assertJsonPath('data.kpis.balance_count', 1)->json('data.balances.0');
        $this->assertEquals(-1.2501, $row['on_hand_qty']);
        $this->assertEquals(1.2501, $row['total_consumed_qty']);
        $this->assertSame($before, $this->physicalStock());
    }

    private function productionUnit(array $bom, bool $withRetest = true): SerialUnit
    {
        ProcessInspectionFixture::qualify($this->fixture);
        $revision = $this->fixture['revisions']['A'];
        $station = $this->fixture['stations'][0]->id;
        $step = [
            'id' => 'assembly', 'number' => 1, 'name' => '装配', 'station' => $station, 'stations' => [$station],
            'critical' => false, 'timed' => true, 'test' => false, 'sop' => false, 'checks' => [], 'ipqc_every' => 0, 'actions' => [],
        ];
        $steps = [$step];
        if ($withRetest) {
            $steps[] = [...$step, 'id' => 'retest', 'number' => 2, 'name' => '复测', 'test' => true];
        }
        $order = WorkOrder::factory()->create([
            'line_id' => $this->line->id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => 1, 'planned_start_at' => null,
            'status' => WorkOrder::STATUS_PENDING, 'erp_project_no' => 'LS-01',
        ]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(),
            'plan' => Execution::json(['version' => 1, 'steps' => $steps, 'bom' => $bom, 'fqc' => ['外观']]),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'status' => WorkOrder::STATUS_IN_PROGRESS])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
        foreach ($steps as $operation) {
            BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => $operation['number'], 'workstation_id' => $station]);
        }
        $unit = SerialUnit::create([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => 'LS-UNIT', 'serial_no' => 'LS-UNIT',
            'status' => SerialUnit::STATUS_IN_PRODUCTION,
        ]);
        DB::table('execution_cards')->insert([
            'work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $unit;
    }

    public function test_received_preassemblies_are_listed_separately_and_blocked_units_are_excluded(): void
    {
        $unit = $this->productionUnit([], withRetest: false);
        $order = $unit->workOrder;
        $station = $this->fixture['stations'][0]->id;
        $operator = $this->fixture['users']['operator'];
        $location = ReceivingLocation::where('warehouse_id', $this->line->warehouse_id)->where('code', 'CDU-R01')->sole();
        $batch = DB::table(PreassemblyInventory::BATCHES)->insertGetId([
            'tenant_key' => $order->tenant_id, 'code' => 'PA-LS-01', 'request_id' => (string) Str::uuid(),
            'request_hash' => hash('sha256', 'PA-LS-01'), 'work_order_id' => $order->id,
            'release_id' => $order->execution_release_id, 'product_revision_id' => $order->product_revision_id,
            'workstation_id' => $station, 'location_id' => $location->id, 'planned_qty' => 1, 'requires_quality' => false,
            'created_by' => $this->fixture['users']['pmc']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $production = app(UnitProductionService::class);
        $production->start($unit, 1, $station, $operator, 'scan');
        $production->finish($unit, 1, $station, [], $operator);
        app(PreassemblyInventory::class)->receive($batch, $unit->psn, $operator);
        $this->useFixtureRole('operator');
        $this->query('summary', ['project_ref' => 'LS-01'])->assertOk()->assertJsonPath('data.kpis.balance_count', 0)
            ->assertJsonPath('data.balances', [])->assertJsonPath('data.kpis.preassembly_count', 1)
            ->assertJsonPath('data.preassemblies.0.batch_code', 'PA-LS-01')->assertJsonPath('data.preassemblies.0.psn', $unit->psn)
            ->assertJsonPath('data.preassemblies.0.order_no', $order->order_no)->assertJsonPath('data.preassemblies.0.status', 'released')
            ->assertJsonPath('data.preassemblies.0.part_code', DB::table(PreassemblyInventory::PARTS)->sole()->code);
        $this->query('summary', ['project_ref' => 'LS-02'])->assertOk()->assertJsonPath('data.preassemblies', []);
        $unit->update(['status' => SerialUnit::STATUS_BLOCKED]);
        $this->query('summary')->assertOk()->assertJsonPath('data.kpis.preassembly_count', 0);
        $this->assertDatabaseCount('lineside_movements', 0);
    }

    public function test_csv_and_xlsx_export_filtered_rows_as_private_formula_safe_downloads(): void
    {
        $this->useFixtureRole('operator');
        $this->material->update(['name' => '=1+2']);
        $this->record();
        $this->record(['movement_type' => 'manual_consume', 'quantity' => 1, 'project_ref' => 'LS-02']);
        $this->record(['material_code' => 'CDU-WRONG', 'project_ref' => 'LS-02']);
        $csv = $this->export('csv')->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map(fn ($row) => str_getcsv($row, ',', '"', ''), explode("\n", trim(substr($csv, 3))));
        $this->assertCount(2, $rows);
        $row = array_combine($rows[0], $rows[1]);
        $this->assertSame($this->material->code, $row['物料编码']);
        $this->assertSame("'=1+2", $row['物料名称']);
        $this->assertEquals(4, $row['账面数量']);
        $this->assertSame('LS-02', $row['最近项目']);

        $download = $this->export('xlsx')->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $download);
        $path = $download->getFile()->getPathname();
        try {
            $book = IOFactory::createReader('Xlsx')->load($path);
            $this->assertSame(['余料统计汇总', '在库预装半成品明细', '项目收尾盘点表'], $book->getSheetNames());
            foreach ($book->getWorksheetIterator() as $sheet) {
                foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
                    $this->assertNotSame(DataType::TYPE_FORMULA, $sheet->getCell($coordinate)->getDataType(), $sheet->getTitle().$coordinate);
                }
            }
            foreach ([0, 2] as $index) {
                $rows = $book->getSheet($index)->toArray();
                $this->assertCount(2, $rows);
                $row = array_combine($rows[0], $rows[1]);
                $this->assertSame($this->material->code, $row['物料编码']);
                $this->assertStringContainsString('=1+2', $row['物料名称']);
                $this->assertEquals(4, $row['账面数量']);
            }
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    private function export(string $format): TestResponse
    {
        $response = $this->query('summary/export', ['format' => $format, 'project_ref' => 'LS-01'])
            ->assertOk()->assertDownload();
        $headers = $response->baseResponse->headers;
        $this->assertTrue($headers->hasCacheControlDirective('private'));
        $this->assertTrue($headers->hasCacheControlDirective('no-store'));

        return $response;
    }

    public function test_workshop_shared_warehouse_merges_existing_lines_preserves_history_and_absorbs_new_lines(): void
    {
        $line2 = Line::factory()->create(['tenant_id' => $this->line->tenant_id, 'is_active' => true, 'code' => 'L-02', 'name' => '二线']);
        $this->fixture['users']['supervisor']->assignRole('Supervisor');
        $this->useFixtureRole('supervisor');
        $directory = $this->getJson(self::API.'/warehouses')->assertOk()
            ->assertJsonCount(2, 'data.warehouses')
            ->assertJsonCount(2, 'data.lines')
            ->json('data');
        $wh1 = collect($directory['warehouses'])->firstWhere('line_id', $this->line->id);
        $wh2 = collect($directory['warehouses'])->firstWhere('line_id', $line2->id);
        $this->assertSame('lines', $wh1['scope']);

        // Record opening balance and create a draft stocktake on line 1 BEFORE converting it in place to workshop.
        $this->record(['quantity' => 5]);
        $draft = $this->createDraft();

        $updated = $this->patchJson(self::API.'/warehouses/'.$wh1['id'], [
            'name' => '全车间共用线边仓',
            'scope' => 'workshop',
            'detach_other_lines' => true,
        ])->assertOk()
            ->assertJsonPath('data.scope', 'workshop')
            ->assertJsonPath('data.line_id', null)
            ->assertJsonPath('data.line_ids', [])
            ->assertJsonPath('data.covered_line_count', 2)
            ->json('data');
        $this->assertStringContainsString('全车间共用', $updated['line_name']);
        $this->assertSoftDeleted('lineside_warehouses', ['id' => $wh2['id']]);
        $this->assertDatabaseMissing('lineside_warehouse_lines', ['lineside_warehouse_id' => $wh1['id']]);

        // Confirm the pre-existing draft stocktake seamlessly even though warehouse switched from line_id=line1 to null.
        $this->postJson(self::API."/stocktakes/{$draft['id']}/counts", [
            'lines' => [['id' => $draft['lines'][0]['id'], 'counted_qty' => 6]],
        ])->assertOk();
        $this->postJson(self::API."/stocktakes/{$draft['id']}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');

        // A third line created afterwards automatically routes into the workshop warehouse without creating a new warehouse.
        $line3 = Line::factory()->create(['tenant_id' => $this->line->tenant_id, 'is_active' => true, 'code' => 'L-03', 'name' => '三线']);
        $after = $this->getJson(self::API.'/warehouses')->assertOk()->assertJsonCount(1, 'data.warehouses')->json('data');
        $this->assertSame($wh1['id'], $after['warehouses'][0]['id']);
        $this->assertSame(3, $after['warehouses'][0]['covered_line_count']);
        $this->assertSame([$wh1['id'], $wh1['id'], $wh1['id']], array_column($after['lines'], 'lineside_warehouse_id'));

        // Manual & automatic movements across lines land in the shared workshop warehouse with source line attribution.
        $this->postJson(self::API.'/movements', $this->movement([
            'line_id' => $line3->id, 'movement_type' => 'manual_consume', 'quantity' => 1, 'reason' => '三线领用',
        ]))->assertCreated()->assertJsonPath('data.balance_after', '5.0000');

        $order2 = WorkOrder::factory()->create([
            'tenant_id' => $this->line->tenant_id, 'line_id' => $line2->id,
            'product_type_id' => $this->fixture['revisions']['A']->product_type_id,
            'product_revision_id' => $this->fixture['revisions']['A']->id,
            'planned_qty' => 1, 'status' => WorkOrder::STATUS_PENDING,
        ]);
        $release2Id = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order2->id, 'product_revision_id' => $this->fixture['revisions']['A']->id,
            'version' => 1, 'plan' => '{}', 'released_by' => $this->fixture['users']['engineer']->id,
            'reason' => '共享测试', 'created_at' => now(),
        ]);
        $lot = $this->stockLot('WS-AUTO-LOT');
        $stockService = app(StockDocumentService::class);
        $issueDoc = $stockService->post($stockService->createDraft([
            'tenant_id' => $this->line->tenant_id,
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $lot->warehouse_id,
            'lines' => [['material_id' => $this->material->id, 'material_lot_id' => $lot->id, 'quantity' => 2]],
        ], $this->fixture['users']['receiving']), $this->fixture['users']['receiving']);
        $transferId = DB::table('execution_transfers')->insertGetId([
            'work_order_id' => $order2->id, 'release_id' => $release2Id, 'material_lot_id' => $lot->id,
            'stock_document_id' => $issueDoc->id, 'quantity' => 2, 'reference' => 'WS-SHARED-T1',
            'issued_by' => $this->fixture['users']['receiving']->id, 'created_at' => now(),
            'actual_revision' => 'A', 'signed_at' => now(), 'received_qty' => 2,
        ]);
        app(LinesideWarehouseService::class)->transfer($order2, $transferId, 2, $this->fixture['users']['operator']);

        $summary = $this->getJson(self::API.'/summary?lineside_warehouse_id='.$wh1['id'])
            ->assertOk()
            ->assertJsonPath('data.kpis.balance_count', 1)
            ->json('data');
        $this->assertEquals(7, $summary['balances'][0]['on_hand_qty']);

        $movements = $this->getJson(self::API.'/movements?lineside_warehouse_id='.$wh1['id'])->assertOk()->json('data');
        $this->assertSame($line2->name, $movements[0]['line_name']);
        $this->assertSame($line2->code, $movements[0]['line_code']);

        // Only one active workshop warehouse is allowed per tenant.
        $this->postJson(self::API.'/warehouses', ['name' => '第二个全车间仓', 'scope' => 'workshop'])
            ->assertUnprocessable();
    }

    public function test_multi_line_shared_warehouse_creation_line_migration_and_conflict_checks(): void
    {
        $line2 = Line::factory()->create(['tenant_id' => $this->line->tenant_id, 'is_active' => true, 'code' => 'M-02', 'name' => '装配二线']);
        $line3 = Line::factory()->create(['tenant_id' => $this->line->tenant_id, 'is_active' => true, 'code' => 'M-03', 'name' => '装配三线']);
        $this->fixture['users']['supervisor']->assignRole('Supervisor');
        $this->useFixtureRole('supervisor');
        $this->getJson(self::API.'/warehouses')->assertOk()->assertJsonCount(3, 'data.warehouses');

        // Put history on line1's original warehouse so migrating line1 preserves it as detached history instead of deleting it.
        $this->record(['quantity' => 4]);
        $origWh1 = LinesideWarehouse::where('line_id', $this->line->id)->sole();
        $origWh2 = LinesideWarehouse::where('line_id', $line2->id)->sole();

        $this->postJson(self::API.'/warehouses', ['name' => '缺产线', 'scope' => 'lines', 'line_ids' => []])->assertUnprocessable();
        $this->postJson(self::API.'/warehouses', ['name' => '误传产线', 'scope' => 'workshop', 'line_ids' => [$line2->id]])->assertUnprocessable();
        $this->postJson(self::API.'/warehouses', ['code' => $origWh1->code, 'name' => '重复编码', 'scope' => 'lines', 'line_ids' => [$line3->id]])->assertUnprocessable();

        $this->postJson(self::API.'/warehouses', ['name' => '不可带余额迁仓', 'scope' => 'lines',
            'line_ids' => [$this->line->id, $line2->id]])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseHas('lineside_warehouse_lines', ['line_id' => $this->line->id, 'lineside_warehouse_id' => $origWh1->id]);
        $this->getJson(self::API.'/summary?lineside_warehouse_id='.$origWh1->id)->assertOk()
            ->assertJsonPath('data.balances.0.on_hand_qty', '4.0000');
        $this->record(['quantity' => 4, 'movement_type' => 'manual_consume', 'reason' => '迁仓前结清']);
        $shared = $this->postJson(self::API.'/warehouses', [
            'code' => 'LS-GROUP-A',
            'name' => '一二线共用仓',
            'scope' => 'lines',
            'line_ids' => [$this->line->id, $line2->id],
            'high_value_threshold' => 300,
        ])->assertCreated()
            ->assertJsonPath('data.code', 'LS-GROUP-A')
            ->assertJsonPath('data.scope', 'lines')
            ->assertJsonPath('data.line_id', null)
            ->assertJsonPath('data.line_ids', [$this->line->id, $line2->id])
            ->json('data');

        // Empty origWh2 is soft-deleted; origWh1 with history remains intact with line_id=null.
        $this->assertSoftDeleted('lineside_warehouses', ['id' => $origWh2['id']]);
        $this->assertDatabaseHas('lineside_warehouses', ['id' => $origWh1->id, 'deleted_at' => null, 'line_id' => null]);

        // Historical warehouse remains readable by lineside_warehouse_id.
        $this->getJson(self::API.'/summary?lineside_warehouse_id='.$origWh1->id)->assertOk()
            ->assertJsonPath('data.balances.0.on_hand_qty', '0.0000');
        $this->assertDatabaseHas('lineside_balances', ['lineside_warehouse_id' => $origWh1->id,
            'on_hand_qty' => 0, 'total_received_qty' => 4, 'total_consumed_qty' => 4]);

        // Shared warehouse works via both lineside_warehouse_id and either bound line_id; mismatched pair returns 422.
        $this->postJson(self::API.'/movements', $this->movement([
            'lineside_warehouse_id' => $shared['id'],
            'line_id' => null,
            'quantity' => 9,
        ]))->assertCreated();
        $this->getJson(self::API.'/summary?line_id='.$line2->id)->assertOk()->assertJsonPath('data.balances.0.on_hand_qty', '9.0000');
        $this->getJson(self::API.'/summary?lineside_warehouse_id='.$shared['id'].'&line_id='.$line3->id)->assertUnprocessable();

        // Export works when line_id is null on shared warehouse.
        $this->getJson(self::API.'/summary/export?lineside_warehouse_id='.$shared['id'].'&format=csv')->assertOk();
    }

    public function test_shared_lineside_warehouse_enforces_line_and_role_isolation(): void
    {
        $line2 = Line::factory()->create(['tenant_id' => $this->line->tenant_id, 'is_active' => true, 'code' => 'ISO-2', 'name' => '隔离二线']);
        $line3 = Line::factory()->create(['tenant_id' => $this->line->tenant_id, 'is_active' => true, 'code' => 'ISO-3', 'name' => '隔离三线']);

        $this->postJson(self::API.'/warehouses', ['name' => '未登录', 'scope' => 'workshop'])->assertUnauthorized();

        $operator = $this->fixture['users']['operator'];
        $operator->syncRoles([]);
        $operator->syncPermissions([Execution::MATERIAL_SIGN]);
        $operator->lines()->sync([$this->line->id]);
        $this->useFixtureRole('operator')->postJson(self::API.'/warehouses', ['name' => '操作员建仓', 'scope' => 'lines', 'line_ids' => [$this->line->id]])
            ->assertForbidden();

        // Restricted manager assigned only to line 1 & 2 cannot create a workshop warehouse or claim line 3.
        $restricted = $this->fixture['users']['supervisor'];
        $restricted->syncRoles([]);
        $restricted->syncPermissions([Execution::SUPERVISE]);
        $restricted->lines()->sync([$this->line->id, $line2->id]);
        $this->useFixtureRole('supervisor');
        $this->postJson(self::API.'/warehouses', ['name' => '越权全车间', 'scope' => 'workshop'])->assertForbidden();
        $this->postJson(self::API.'/warehouses', ['name' => '越权三线', 'scope' => 'lines', 'line_ids' => [$this->line->id, $line3->id]])->assertForbidden();

        $shared = $this->postJson(self::API.'/warehouses', [
            'name' => '受限一二线共用', 'scope' => 'lines', 'line_ids' => [$this->line->id, $line2->id],
        ])->assertCreated()->json('data');
        $this->patchJson(self::API.'/warehouses/'.$shared['id'], ['scope' => 'workshop'])->assertForbidden();

        // Prepare movements and a line-1 preassembly on the shared warehouse before restricting manager scope.
        $unit = $this->productionUnit([], withRetest: false);
        $order = $unit->workOrder;
        $station = $this->fixture['stations'][0]->id;
        $location = ReceivingLocation::where('warehouse_id', $this->line->warehouse_id)->where('code', 'CDU-R01')->sole();
        $batch = DB::table(PreassemblyInventory::BATCHES)->insertGetId([
            'tenant_key' => $order->tenant_id, 'code' => 'PA-ISO-01', 'request_id' => (string) Str::uuid(),
            'request_hash' => hash('sha256', 'PA-ISO-01'), 'work_order_id' => $order->id,
            'release_id' => $order->execution_release_id, 'product_revision_id' => $order->product_revision_id,
            'workstation_id' => $station, 'location_id' => $location->id, 'planned_qty' => 1, 'requires_quality' => false,
            'created_by' => $this->fixture['users']['pmc']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $operator->syncPermissions([Execution::OPERATE, Execution::MATERIAL_SIGN]);
        $production = app(UnitProductionService::class);
        $production->start($unit, 1, $station, $operator, 'scan');
        $production->finish($unit, 1, $station, [], $operator);
        app(PreassemblyInventory::class)->receive($batch, $unit->psn, $operator);

        $this->useFixtureRole('supervisor');
        $this->postJson(self::API.'/movements', $this->movement([
            'line_id' => $this->line->id, 'quantity' => 5, 'reason' => '一线来料',
        ]))->assertCreated();
        $this->postJson(self::API.'/movements', $this->movement([
            'line_id' => $line2->id, 'quantity' => 3, 'reason' => '二线来料',
        ]))->assertCreated();

        // A manager restricted ONLY to line 2 sees the shared warehouse without leaking line 1 metadata, movements, or preassemblies,
        // and cannot mutate metadata or strip line 1 out of the shared warehouse.
        $restricted->lines()->sync([$line2->id]);
        $dirForLine2 = $this->getJson(self::API.'/warehouses')->assertOk()->json('data');
        $visibleShared = collect($dirForLine2['warehouses'])->firstWhere('id', $shared['id']);
        $this->assertNotNull($visibleShared);
        $this->assertNull($visibleShared['line_id']);
        $this->assertSame([$line2->id], $visibleShared['line_ids']);
        $this->assertStringNotContainsString($this->line->name, $visibleShared['line_name']);
        $this->assertStringContainsString('等共用', $visibleShared['line_name']);

        $this->patchJson(self::API.'/warehouses/'.$shared['id'], ['name' => '越权改名'])->assertForbidden();
        $this->patchJson(self::API.'/warehouses/'.$shared['id'], ['scope' => 'lines', 'line_ids' => [$line2->id]])->assertForbidden();
        $this->getJson(self::API.'/summary?lineside_warehouse_id='.$shared['id'])->assertOk()
            ->assertJsonPath('data.kpis.preassembly_count', 0);
        $this->getJson(self::API.'/movements?lineside_warehouse_id='.$shared['id'])->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.line_id', $line2->id);

        // Omitting both line_id and lineside_warehouse_id returns the target validation message (not material_code message).
        $this->getJson(self::API.'/summary')->assertUnprocessable()
            ->assertJsonPath('errors.line_id.0', '请选择产线或线边仓。');

        // Restricted user assigned only to line 3 cannot read the shared warehouse of line 1 & 2,
        // nor downgrade a workshop-wide warehouse created by a full Supervisor.
        $restricted->lines()->sync([$line3->id]);
        $this->getJson(self::API.'/summary?lineside_warehouse_id='.$shared['id'])->assertNotFound();

        $restricted->assignRole('Supervisor');
        $workshop = $this->postJson(self::API.'/warehouses', ['name' => '总车间共用', 'scope' => 'workshop'])->assertCreated()->json('data');
        $restricted->syncRoles([]);
        $restricted->syncPermissions([Execution::SUPERVISE]);
        $restricted->lines()->sync([$line3->id]);

        $workshopDir = $this->getJson(self::API.'/warehouses')->assertOk()->json('data.warehouses');
        $this->assertSame(1, collect($workshopDir)->firstWhere('id', $workshop['id'])['covered_line_count']);
        $this->patchJson(self::API.'/warehouses/'.$workshop['id'], ['scope' => 'lines', 'line_ids' => [$line3->id]])->assertForbidden();

        // Scope CHECK constraint remains intact after SQLite / PG17 migrations (wrap in nested savepoint for PG17).
        try {
            DB::transaction(fn () => DB::table('lineside_warehouses')->insert([
                'tenant_id' => $this->line->tenant_id,
                'tenant_key' => $this->line->tenant_id,
                'line_id' => null,
                'scope' => 'invalid_scope',
                'code' => 'BAD-CHK',
                'name' => '非法范围',
                'created_at' => now(),
                'updated_at' => now(),
            ]));
            $this->fail('Expected CHECK constraint violation on invalid lineside warehouse scope.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // Foreign tenant cannot read or mutate even by known ID.
        $foreign = $this->fixture['users']['foreign'] = $this->userInOtherTenant(Execution::SUPERVISE);
        $foreign->assignRole('Admin');
        $this->useFixtureRole('foreign');
        app(TenantContext::class)->within($foreign->tenant_id, function () use ($shared) {
            $this->getJson(self::API.'/summary?lineside_warehouse_id='.$shared['id'])->assertNotFound();
            $this->patchJson(self::API.'/warehouses/'.$shared['id'], ['name' => '跨租户篡改'])->assertNotFound();
        });
    }

    public function test_bad_part_quarantine_and_cancel_post_to_workshop_shared_warehouse_with_line_attribution(): void
    {
        $this->fixture['users']['supervisor']->assignRole('Supervisor');
        $workshop = $this->useFixtureRole('supervisor')->postJson(self::API.'/warehouses', [
            'name' => '全车间坏件测试仓',
            'scope' => 'workshop',
            'detach_other_lines' => true,
        ])->assertCreated()->json('data');

        $order = $this->releaseOrder(2);
        $lot = $this->stockLot('BP-SHARED-LOT');
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $vLine = $voucher->lines()->sole();
        $url = self::WAREHOUSE."/vouchers/$voucher->id/lines/$vLine->id";
        $transferId = $this->useFixtureRole('receiving')->postJson("$url/issue", [
            'lot' => $lot->lot_number, 'quantity' => 2, 'reference' => 'BP-SH-ISS',
        ])->assertOk()->json('data.execution_transfers.0.id');
        $this->useFixtureRole('operator')->postJson("$url/receive", [
            'lot' => $lot->lot_number, 'transfer_id' => $transferId, 'quantity' => 2,
        ])->assertOk();

        $caseId = $this->postJson('/api/mes/v1/quality/bad-parts', [
            'work_order_id' => $order->id,
            'material_id' => $lot->material_id,
            'material_lot_id' => $lot->id,
            'quantity' => 1,
            'step' => 1,
            'reason' => '全车间共享仓开箱坏件',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/mes/v1/quality/bad-parts/{$caseId}/quarantine-scan", [
            'bin_code' => 'QUAR-01',
        ])->assertOk()->assertJsonPath('data.status', 'quarantined');

        $this->assertDatabaseHas('lineside_movements', [
            'lineside_warehouse_id' => $workshop['id'],
            'line_id' => $order->line_id,
            'movement_type' => 'bad_part_quarantine',
            'quantity_delta' => '-1.0000',
            'balance_after' => '1.0000',
        ]);

        $this->postJson("/api/mes/v1/quality/bad-parts/{$caseId}/cancel", [
            'reason' => '复核误报撤回隔离',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('lineside_movements', [
            'lineside_warehouse_id' => $workshop['id'],
            'line_id' => $order->line_id,
            'idempotency_key' => "bad_part_cancel:{$caseId}",
            'movement_type' => 'bind_restore',
            'quantity_delta' => '1.0000',
            'balance_after' => '2.0000',
        ]);
    }

    public function test_expired_transfer_cannot_be_signed_or_supplemented_but_return_unblocks_stock(): void
    {
        $order = $this->releaseOrder(10);
        $lot = $this->stockLot('EXPIRY-HANDOFF');
        $lot->update(['expiry_date' => today()]);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        $url = self::WAREHOUSE."/vouchers/$voucher->id/lines/$line->id";
        $id = $this->useFixtureRole('receiving')->postJson("$url/issue", [
            'lot' => $lot->lot_number, 'quantity' => 10, 'reference' => 'LAST-DAY',
        ])->assertOk()->json('data.execution_transfers.0.id');
        $this->assertSame('consumed', $lot->refresh()->status);
        $receipt = ['lot' => $lot->lot_number, 'transfer_id' => $id, 'quantity' => 9, 'discrepancy_reason' => '少一件'];
        $lot->update(['expiry_date' => today()->subDay()]);
        $this->useFixtureRole('operator')->postJson("$url/receive", $receipt)->assertUnprocessable();
        $this->assertDatabaseCount('lineside_movements', 0);
        $lot->update(['expiry_date' => today()]);
        $this->postJson("$url/receive", $receipt)->assertOk();
        $lot->update(['expiry_date' => today()->subDay()]);
        $this->postJson(self::WAREHOUSE."/transfers/$id/supplement", [
            'lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'EXPIRED', 'reason' => '补签',
        ])->assertUnprocessable();
        $this->useFixtureRole('receiving')->postJson(self::WAREHOUSE.'/returns', [
            'transfer_id' => $id, 'voucher_id' => $voucher->id, 'lot' => $lot->lot_number,
            'quantity' => 1, 'reference' => 'EXPIRED-RETURN', 'reason' => '过期退料',
        ])->assertCreated();
        $this->assertSame('expired', $lot->refresh()->status);
        $this->assertSame('1.0000', $lot->quantity_available);
        $this->assertDatabaseHas('lineside_balances', ['material_id' => $lot->material_id, 'on_hand_qty' => 8]);
    }

    public function test_return_of_erp_booked_issue_only_debits_lineside_once(): void
    {
        $this->enableAutoReceipt();
        $order = $this->releaseOrder(2);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $lot = $this->stockLot('ERP-BOOKED');
        $before = $this->physicalStock();
        $report = app(ErpMaterialDispatchService::class)->import([[
            'external_reference' => 'LS-ERP-RETURN', 'work_order_no' => $order->order_no,
            'material_code' => $this->material->code, 'lot_number' => $lot->lot_number,
            'quantity' => '2.000', 'unit_of_measure' => '件', 'issued_at' => '2026-12-10T01:00:00Z',
        ]]);
        $this->assertSame([], $report['errors']);
        $transfer = DB::table('execution_transfers')->sole();
        $this->assertSame(Carbon::parse('2026-12-10T01:00:00Z')->setTimezone(config('app.timezone'))->toDateTimeString(),
            $transfer->created_at);
        $input = ['transfer_id' => $transfer->id, 'voucher_id' => $voucher->id, 'lot' => $lot->lot_number,
            'quantity' => 1, 'reference' => 'ERP-RETURN', 'reason' => '退回剩余材料'];
        $this->useFixtureRole('receiving')->postJson(self::WAREHOUSE.'/returns', $input)->assertCreated();
        $this->postJson(self::WAREHOUSE.'/returns', $input)->assertOk();
        $return = DB::table('execution_returns')->sole();
        $this->assertDatabaseHas('stock_document_lines', ['stock_document_id' => $return->stock_document_id,
            'material_lot_id' => $lot->id, 'booked_at_source' => true]);
        $this->assertDatabaseHas('lineside_balances', ['material_id' => $lot->material_id, 'on_hand_qty' => 1]);
        // The two trace documents are new. Stock, reservations and physical movements must be identical.
        $before[3] += 2;
        $this->assertSame($before, $this->physicalStock());
        $this->assertSame('10.0000', $lot->refresh()->quantity_available);
    }

    public function test_line_assignment_survives_soft_delete_and_restore_but_is_removed_on_force_delete(): void
    {
        $id = $this->useFixtureRole('supervisor')->getJson(self::API.'/warehouses')->assertOk()->json('data.warehouses.0.id');
        $warehouse = LinesideWarehouse::findOrFail($id);
        $assignment = ['lineside_warehouse_id' => $id, 'line_id' => $this->line->id];
        $warehouse->delete();
        $this->assertDatabaseHas('lineside_warehouse_lines', $assignment);
        $warehouse->restore();
        $this->assertSame([$this->line->id], $warehouse->lines()->get()->modelKeys());
        $warehouse->forceDelete();
        $this->assertDatabaseMissing('lineside_warehouse_lines', $assignment);
    }

    public function test_resolving_line_warehouse_recovers_cleanly_after_soft_delete(): void
    {
        $id = $this->useFixtureRole('supervisor')->getJson(self::API.'/warehouses')->assertOk()->json('data.warehouses.0.id');
        $warehouse = LinesideWarehouse::findOrFail($id);
        $warehouse->delete();

        $replacement = app(LinesideWarehouseService::class)->resolveForLine($this->line);
        $this->assertNotSame($warehouse->id, $replacement->id);
        $this->assertSame([$this->line->id], $replacement->lines()->get()->modelKeys());
        $this->assertNull($warehouse->fresh()->line_id);
    }
}
