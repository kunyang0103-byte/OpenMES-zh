<?php

namespace Tests\Feature\Api;

use App\Console\Commands\ImportPurchaseReceivingSnapshot;
use App\Enums\ApiScope;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\InspectionPlan;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\OpeningStockCount;
use App\Models\PurchaseDeliveryLine;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialReadiness;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Traceability\ShippedUnitTrace;
use App\Services\Warehouse\PurchaseReceivingService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\InspectionPermissions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesWarehouseBffTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const PLANNING = '/api/mes/v1/planning';

    private const WAREHOUSE = '/api/mes/v1/warehouse';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
    }

    public function test_guest_and_policy_errors_are_json_even_with_html_accept(): void
    {
        $this->get(self::PLANNING.'/options', ['Accept' => 'text/html'])->assertUnauthorized()
            ->assertJsonPath('ok', false)->assertJsonPath('code', 'UNAUTHENTICATED')->assertHeaderMissing('Location');
        $this->post(self::WAREHOUSE.'/vouchers', [], ['Accept' => 'text/html'])->assertUnauthorized()->assertHeaderMissing('Location');
        $this->useFixtureRole('tester')->get(self::WAREHOUSE.'/vouchers')->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN')->assertHeaderMissing('Location');
        $this->useFixtureRole('operator')->post(self::PLANNING.'/orders')->assertForbidden()->assertHeaderMissing('Location');
        $this->useFixtureRole('pmc')->post(self::PLANNING.'/orders', [], ['Accept' => 'text/html'])
            ->assertUnprocessable()->assertJsonValidationErrors(['revision_id', 'line_id'], 'errors')->assertHeaderMissing('Location');
        $this->get(self::WAREHOUSE.'/vouchers/not-an-id')->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND')->assertHeaderMissing('Location');
    }

    public function test_after_sales_role_is_denied_even_with_warehouse_permissions(): void
    {
        $this->fixture['users']['receiving']->assignRole(ShippedUnitTrace::ROLE);
        $this->useFixtureRole('receiving')->get(self::WAREHOUSE.'/vouchers', ['Accept' => 'text/html'])
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN')->assertHeaderMissing('Location');
        $this->post(self::WAREHOUSE.'/vouchers/1/cancel', ['reason' => 'Cancel this voucher'], ['Accept' => 'text/html'])
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN')->assertHeaderMissing('Location');
    }

    public function test_release_replays_with_the_generated_voucher_and_exposes_planning_counts(): void
    {
        $actor = $this->useFixtureRole('pmc');
        $revision = $this->fixture['revisions']['A']->id;
        $actor->getJson(self::PLANNING.'/options')->assertOk()->assertJsonPath('data.revisions.0.bom_status', 'published');
        $sales = $actor->getJson(self::PLANNING.'/sales-lines?order_no=CDU-OTHER&revision_id='.$revision)
            ->assertOk()->assertJsonPath('data.0.remaining', 20)->json('data.0.id');
        $input = $this->planInput(21) + ['sales_line_id' => $sales, 'planned_start_at' => now()->addDay()->startOfSecond()->toIso8601String()];
        $released = $actor->postJson(self::PLANNING.'/orders', $input)->assertCreated()
            ->assertJsonPath('data.orders.0.status', WorkOrder::STATUS_ACCEPTED)
            ->assertJsonPath('data.orders.0.vouchers.0.voucher_type', 'auto_on_release')
            ->assertJsonCount(1, 'data.vouchers')->json('data');
        $this->assertNotEmpty($released['warning']);
        $this->assertNotEmpty($released['orders'][0]['planned_start_at']);
        $this->assertDatabaseCount('scheduled_operations', 0);
        $actor->postJson(self::PLANNING.'/orders', $input)->assertOk()->assertJsonPath('data.voucher_ids', $released['voucher_ids']);
        $actor->postJson(self::PLANNING.'/orders', [...$input, 'quantity' => 22])->assertConflict();
        $actor->getJson(self::PLANNING.'/orders?q=BFF-WO')->assertOk()->assertJsonPath('data.0.planned_qty', 21)
            ->assertJsonPath('data.0.launched_qty', 0)->assertJsonPath('data.0.held_qty', 0);
        $id = $released['orders'][0]['id'];
        $actor->postJson(self::PLANNING."/orders/$id/reduce-quantity", ['request_key' => 'reduce-1', 'reason' => 'Demand reduced', 'new_target' => 20])
            ->assertOk()->assertJsonPath('data.removed_qty', 1);
        $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE.'/vouchers?q=BFF-WO')
            ->assertOk()->assertJsonPath('data.vouchers.0.id', $released['voucher_ids'][0])->assertJsonPath('data.counts.requested', 1);
    }

    public function test_voucher_detail_and_terminal_sign_queue_and_verification_expose_the_same_material_classification(): void
    {
        $order = $this->releaseOrder(1);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        $lot = $this->stockLot('SIGN-CLASSIFICATION');
        app(MaterialVoucherService::class)->issueLine($voucher, $line, [
            'lot' => $lot->lot_number, 'quantity' => 1,
        ], $this->fixture['users']['receiving']);
        $classification = [
            'material_id' => $line->material_id, 'tracking_type' => 'batch', 'supply_mode' => 'factory_bind', 'is_consumable' => false,
        ];
        $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE."/vouchers/{$voucher->id}")
            ->assertOk()->assertJson(['data' => ['lines' => [['id' => $line->id, ...$classification]]]]);

        $badges = app(StationBadgeAccess::class);
        $admin = User::factory()->admin()->create(['tenant_id' => $order->tenant_id]);
        $badges->assign($admin, $this->fixture['users']['operator']->id, 'SIGN-OPERATOR');
        $token = $badges->bind($admin, $this->fixture['stations'][0]->id, null);
        $this->actingAsGuest()->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);
        $session = $this->postJson('/station-terminal/badge', ['code' => 'SIGN-OPERATOR', 'revision' => 0, 'intent' => 'auto'])
            ->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $item = ['voucher_line_id' => $line->id, ...$classification];
        $this->getJson('/station-terminal/material-sign/queue?voucher_id='.$voucher->id, $headers)
            ->assertOk()->assertJsonPath('pending_count', 1)
            ->assertJson(['vouchers' => [['items' => [$item]]], 'active_voucher' => ['items' => [$item]]]);
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lot->lot_number, 'mode' => 'verify', 'operation' => (string) Str::uuid(),
        ], $headers)->assertOk()->assertJsonPath('status', 'verify_required')->assertJson(['transfer' => $item]);
        $this->assertSame('0.0000', $line->refresh()->qty_received);
    }

    public function test_vouchers_and_traveler_expose_the_frozen_operation_and_physical_destinations(): void
    {
        $order = $this->releaseOrder(1);
        $line = $this->fixture['line'];
        [$first, $second] = $this->fixture['stations'];
        $offlineLine = Line::factory()->create(['name' => '预装产线']);
        $offlineStation = Workstation::factory()->for($offlineLine)->create(['name' => '换热补水预装工位']);
        $auto = Voucher::where('work_order_id', $order->id)->sole();
        $material = $auto->lines()->sole();
        $lot = $this->stockLot('DESTINATION-LOT');
        $vouchersService = app(MaterialVoucherService::class);
        $issued = $vouchersService->issueLine($auto, $material, ['lot' => $lot->lot_number, 'quantity' => 1], $this->fixture['users']['receiving']);
        $vouchersService->receiveLine($auto, $issued, ['lot' => $lot->lot_number, 'quantity' => 1], $this->fixture['users']['operator']);
        ProcessInspectionFixture::qualify($this->fixture);
        $this->executionAction('operator', 'launch', ['order_id' => $order->id, 'station_id' => $first->id, 'psn' => 'DESTINATION-UNIT']);
        $unit = SerialUnit::where('psn', 'DESTINATION-UNIT')->sole()->id;
        $card = DB::table('execution_cards')->where('serial_unit_id', $unit)->sole();

        $plan = Execution::plan($card->release_id);
        $plan['steps'][0] = [...$plan['steps'][0], 'stage' => 'online', 'stations' => [$second->id, $first->id]];
        $plan['steps'][] = [...$plan['steps'][0], 'id' => 'offline-30', 'number' => 30, 'name' => ' 换热补水预装 ',
            'stage' => 'offline', 'station' => $offlineStation->id, 'stations' => null, 'traveler' => ['responsible' => ' 预装员 ']];
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => Execution::json($plan)]);
        DB::table('execution_station_claims')->insert([
            'card_id' => $card->id, 'step_no' => 1, 'cycle' => Execution::stepCycle($card, 1),
            'workstation_id' => $first->id, 'claimed_by' => $this->fixture['users']['operator']->id, 'claimed_at' => now(),
        ]);

        $auto->lines()->save($material->replicate()->fill(['line_no' => 2, 'step_no' => 30]));
        $emergency = $auto->replicate()->fill([
            'voucher_no' => 'ISS-EMERGENCY-DESTINATION', 'voucher_type' => Voucher::EMERGENCY_REISSUE,
            'source_key' => null, 'serial_unit_id' => $unit,
        ]);
        $emergency->save();
        $emergency->lines()->save($material->replicate());
        $auto->update(['line_id' => null, 'execution_release_id' => null]);
        $offlineLine->delete();
        $this->assertSoftDeleted($offlineStation);

        $lineData = $line->only('id', 'code', 'name');
        $offlineLineData = $offlineLine->only('id', 'code', 'name');
        $stationData = fn (Workstation $station, array $parent) => [...$station->only('id', 'code', 'name'), 'line' => $parent];
        $firstData = $stationData($first, $lineData);
        $secondData = $stationData($second, $lineData);
        $offlineData = $stationData($offlineStation, $offlineLineData);
        $vouchers = self::WAREHOUSE.'/vouchers';
        $warehouse = $this->useFixtureRole('receiving');
        $warehouse->getJson("$vouchers?work_order_id=$order->id")->assertOk()
            ->assertJsonCount(2, 'data.vouchers')->assertJsonPath('data.vouchers.0.line', $lineData)
            ->assertJsonPath('data.vouchers.1.line', $lineData);
        $warehouse->getJson("$vouchers/$auto->id")->assertOk()
            ->assertJsonPath('data.line', $lineData)
            ->assertJsonPath('data.lines.0.step_name', $plan['steps'][0]['name'])
            ->assertJsonPath('data.lines.0.step_stage', 'online')
            ->assertJsonPath('data.lines.0.workstations', [$secondData, $firstData])
            ->assertJsonPath('data.lines.0.step_location', "$line->name · {$second->name}、$first->name")
            ->assertJsonPath('data.lines.1.step_name', '换热补水预装')
            ->assertJsonPath('data.lines.1.step_stage', 'offline')
            ->assertJsonPath('data.lines.1.step_responsible', '预装员')
            ->assertJsonPath('data.lines.1.workstations', [$offlineData])
            ->assertJsonPath('data.lines.1.step_location', "$offlineLine->name / $offlineStation->name");
        $warehouse->getJson("$vouchers/$emergency->id")->assertOk()
            ->assertJsonPath('data.voucher_type', Voucher::EMERGENCY_REISSUE)
            ->assertJsonPath('data.lines.0.workstations', [$firstData])
            ->assertJsonPath('data.lines.0.step_location', "$line->name · $first->name");

        $traveler = $this->useFixtureRole('operator')->getJson("/api/mes/v1/orders/$order->id/traveler")->assertOk()
            ->assertJsonCount(3, 'data.workstations')->json('data.workstations');
        $this->assertEquals([...$offlineData, 'line_id' => $offlineLine->id], collect($traveler)->firstWhere('id', $offlineStation->id));
        $this->assertEquals([...$secondData, 'line_id' => $line->id], collect($traveler)->firstWhere('id', $second->id));
    }

    public function test_readiness_preview_is_read_only_scoped_and_consumes_shared_stock_once_across_steps(): void
    {
        $revision = $this->fixture['revisions']['A']->id;
        $line = $this->fixture['line'];
        $path = self::PLANNING.'/readiness-preview';
        $url = "$path?revision_id=$revision&quantity=2";
        $this->getJson($url)->assertUnauthorized();
        $this->useFixtureRole('operator')->getJson($url)->assertForbidden();
        $this->useFixtureRole('pmc')->getJson($path.'?quantity=0')->assertUnprocessable()->assertJsonValidationErrors(['revision_id', 'quantity']);
        $this->getJson("$path?revision_id=$revision&quantity=1000000")->assertUnprocessable();
        $this->getJson($path.'?revision_id=99999999&quantity=1')->assertNotFound();
        $wrong = Line::factory()->create(['tenant_id' => $line->tenant_id, 'code' => 'A-FIRST', 'is_active' => true]);
        $this->getJson("$url&line_id=$wrong->id")->assertUnprocessable();
        $this->fixture['users']['pmc']->lines()->attach($wrong);
        $this->getJson("$url&line_id=$wrong->id")->assertUnprocessable();
        $this->stockLot('PREVIEW-WRONG', revision: 'B', stockQuantity: 30);
        $this->getJson($url)->assertOk()->assertJsonPath('data.line_id', $line->id)
            ->assertJsonPath('data.is_ready', false)->assertJsonPath('data.steps.0.items.0.shortage_qty', 2);
        $this->stockLot('PREVIEW-PRIMARY', stockQuantity: 3);
        $this->getJson("$url&line_id=$line->id")->assertOk()->assertJsonPath('data.is_ready', true);

        $bom = DB::table('execution_boms')->where('product_revision_id', $revision);
        $item = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR)[0];
        $bom->update(['materials' => Execution::json([$item, ['step' => 2] + $item,
            ['step' => 2, 'supply_mode' => 'factory_consumable', 'revision' => 'C'] + $item,
            ['supply_mode' => 'factory_consumable', 'qty' => 0] + $item, ['supply_mode' => 'supplier_provided'] + $item])]);
        $data = $this->getJson($url)->assertOk()->assertJsonPath('data.total_items', 3)
            ->assertJsonPath('data.binding_shortage_count', 1)->assertJsonPath('data.consumable_shortage_count', 1)
            ->assertJsonPath('data.steps.1.items.0.shortage_qty', 1)->assertJsonPath('data.is_ready', false)->json('data');
        $this->getJson($url)->assertOk()->assertJsonPath('data', $data);
        $this->assertDatabaseCount('work_orders', 0);
        $this->assertDatabaseCount('execution_releases', 0);
        $this->assertDatabaseCount('execution_material_vouchers', 0);
    }

    public function test_preview_requires_a_current_permanent_substitute_and_converts_its_signed_ratio(): void
    {
        $order = $this->releaseOrder(1);
        $revision = $order->product_revision_id;
        $path = self::PLANNING."/readiness-preview?revision_id=$revision&quantity=2";
        $actual = Material::where('code', 'CDU-WRONG')->sole();
        $this->stockLot('PREVIEW-ALT', $actual, stockQuantity: 4);
        $service = app(SubstituteApprovals::class);
        $service->register($order, ['scope' => 'permanent', 'step_no' => 1,
            'primary_material_id' => $this->fixture['material']->id, 'primary_revision' => 'A',
            'actual_material_code' => $actual->code, 'actual_revision' => 'A', 'primary_quantity' => 1, 'actual_quantity' => 2,
            'valid_from' => today()->toDateString(), 'requires_quality' => true, 'reason' => '替代试用', 'engineering_reference' => 'ALT-1',
        ], $this->fixture['users']['engineer']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.is_ready', false);
        $id = DB::table('execution_substitute_approvals')->sole()->id;
        $service->confirmQuality($order, $id, 'ALT-Q', $this->fixture['users']['quality']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.is_ready', true)->assertJsonPath('data.steps.0.items.0.substitute_qty', 2);
        DB::table('execution_substitute_approvals')->where('id', $id)->update(['temporary_release_id' => $order->execution_release_id]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.is_ready', false);
    }

    public function test_consumables_are_diagnosed_separately_from_binding_progress_on_the_frozen_step(): void
    {
        $revision = $this->fixture['revisions']['A']->id;
        $other = Material::where('code', 'CDU-WRONG')->sole();
        $bom = DB::table('execution_boms')->where('product_revision_id', $revision);
        $rows = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR);
        $rows[] = ['id' => $other->id, 'code' => $other->code, 'revision' => 'A', 'qty' => 2, 'step' => 2, 'supply_mode' => 'factory_consumable'];
        $bom->update(['materials' => Execution::json($rows)]);
        $order = $this->releaseOrder(1);
        $plan = Execution::plan($order->execution_release_id);
        $materials = app(StepMaterials::class);
        $this->assertSame([], $materials->progress($plan, 2, null, $materials->forOrder($order)));
        $lot = $this->stockLot('CONSUMABLE', $other, stockQuantity: 2);
        $path = "/api/mes/v1/orders/$order->id/readiness";
        $this->useFixtureRole('operator')->getJson($path)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonCount(1, 'data.steps')
            ->assertJsonPath('data.steps.0.step_name', $plan['steps'][0]['name'])->assertJsonPath('data.items.0.step_name', $plan['steps'][0]['name'])
            ->assertJsonPath('data.consumables.0.step_name', $plan['steps'][1]['name'])->assertJsonPath('data.consumables.0.required_qty', 2)
            ->assertJsonPath('data.consumables.0.status', 'awaiting_warehouse_issue');
        $service = app(MaterialVoucherService::class);
        $voucher = $service->ensureReleaseVoucher($order);
        $line = $voucher->lines()->where('is_consumable', true)->sole();
        $input = ['lot' => $lot->lot_number, 'quantity' => 2];
        $service->issueLine($voucher, $line, $input, $this->fixture['users']['receiving']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.consumables.0.issued_qty', 2)
            ->assertJsonPath('data.consumables.0.status', 'awaiting_line_sign');
        $service->receiveLine($voucher, $line, $input, $this->fixture['users']['operator']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.consumables.0.signed_qty', 2)->assertJsonPath('data.consumables.0.status', 'ready');
    }

    public function test_work_order_plan_options_encode_only_the_second_sorted_line_as_a_list(): void
    {
        $line = $this->fixture['line'];
        $line->update(['code' => 'Z-COMPATIBLE']);
        $first = Line::factory()->create(['tenant_id' => $line->tenant_id, 'code' => 'A-INCOMPATIBLE', 'is_active' => true]);
        $this->fixture['users']['pmc']->lines()->attach($first);

        $data = $this->useFixtureRole('pmc')->getJson(self::PLANNING.'/options')->assertOk()->json('data');
        $this->assertSame([$first->id, $line->id], array_column($data['lines'], 'id'));
        $option = collect($data['revisions'])->firstWhere('id', $this->fixture['revisions']['A']->id);
        $this->assertTrue(array_is_list($option['line_ids']));
        $this->assertSame([$line->id], $option['line_ids']);
    }

    public function test_work_order_plan_reduce_and_cancel_bind_integer_targets_and_cancel_the_unissued_voucher(): void
    {
        $reduce = $this->useFixtureRole('pmc')->postJson(self::PLANNING.'/orders', $this->planInput(3))->assertCreated()->json('data');
        $cancel = $this->postJson(self::PLANNING.'/orders', [...$this->planInput(1), 'plan_ref' => 'BFF-CANCEL'])->assertCreated()->json('data');
        $reduceId = $reduce['orders'][0]['id'];
        $cancelId = $cancel['orders'][0]['id'];
        $bindings = [];
        DB::listen(function (QueryExecuted $query) use (&$bindings) {
            if (str_starts_with($query->sql, 'insert into "execution_plan_adjustments"')) {
                $bindings[] = [$query->bindings[2], $query->bindings[3], $query->bindings[4]];
            }
        });

        $this->postJson(self::PLANNING."/orders/$reduceId/reduce-quantity", ['request_key' => 'reduce', 'reason' => 'New demand', 'new_target' => 2])
            ->assertOk()->assertJsonPath('data.order.planned_qty', 2)->assertJsonPath('data.order.launched_qty', 0);
        $this->postJson(self::PLANNING."/orders/$cancelId/cancel", ['request_key' => 'cancel', 'reason' => 'Demand withdrawn'])
            ->assertOk()->assertJsonPath('data.order.status', WorkOrder::STATUS_CANCELLED)->assertJsonPath('data.order.planned_qty', 0);

        $this->assertSame([[3, 2, 0], [1, 0, 0]], $bindings);
        $this->assertDatabaseHas('execution_material_vouchers', ['id' => $reduce['voucher_ids'][0], 'status' => 'requested']);
        $this->assertDatabaseHas('execution_material_vouchers', ['id' => $cancel['voucher_ids'][0], 'status' => 'cancelled',
            'cancelled_reason' => '随工单计划取消：Demand withdrawn']);
        $cancelled = Voucher::findOrFail($cancel['voucher_ids'][0]);
        $this->getJson(self::PLANNING.'/orders?active_only=true&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $reduceId);
        $this->getJson(self::WAREHOUSE.'/vouchers?status=cancelled')->assertOk()
            ->assertJsonPath('data.counts.cancelled', 1)->assertJsonPath('data.vouchers.0.id', $cancelled->id);
        $this->getJson(self::WAREHOUSE.'/vouchers?voucher_no='.$cancelled->voucher_no)->assertOk()
            ->assertJsonPath('data.vouchers.0.status', Voucher::CANCELLED);
        $this->getJson(self::WAREHOUSE.'/vouchers')->assertOk()->assertJsonCount(1, 'data.vouchers');
    }

    public function test_csrf_failure_and_split_cancellation_keep_the_json_transport(): void
    {
        $this->useFixtureRole('pmc');
        $csrf = $this->app->make(ValidateCsrfToken::class);
        $this->app->instance(ValidateCsrfToken::class, new class
        {
            public function handle(): never
            {
                throw new TokenMismatchException;
            }
        });
        $this->post(self::PLANNING.'/orders', $this->planInput(), ['Accept' => 'text/html'])->assertStatus(419)
            ->assertJsonPath('code', 'CSRF_MISMATCH')->assertHeaderMissing('Location');
        $this->app->instance(ValidateCsrfToken::class, $csrf);

        $input = [
            'order_no' => 'BFF-SPLIT', 'revision_id' => $this->fixture['revisions']['A']->id,
            'splits' => [['line_id' => $this->fixture['line']->id, 'quantity' => 2]],
        ];
        $released = $this->postJson(self::PLANNING.'/orders', $input)->assertCreated()->json('data');
        $id = $released['orders'][0]['id'];
        $voucher = $released['voucher_ids'][0];
        $command = ['request_key' => 'cancel-1', 'reason' => 'Demand withdrawn'];
        $this->postJson(self::PLANNING."/orders/$id/cancel", $command)
            ->assertOk()->assertJsonPath('data.new_target', 0)->assertJsonPath('data.order.status', WorkOrder::STATUS_CANCELLED)
            ->assertJsonPath('data.order.vouchers.0.status', 'cancelled');
        $this->postJson(self::PLANNING."/orders/$id/cancel", $command)
            ->assertOk()->assertJsonPath('data.order.vouchers.0.status', 'cancelled');
        $this->assertDatabaseHas('execution_material_voucher_lines', ['voucher_id' => $voucher, 'deleted_at' => null]);
        $warehouse = $this->useFixtureRole('receiving');
        $warehouse->getJson(self::WAREHOUSE.'/vouchers')->assertOk()->assertJsonCount(0, 'data.vouchers')
            ->assertJsonPath('data.counts.requested', 0);
        $warehouse->getJson(self::WAREHOUSE.'/vouchers?status=cancelled')->assertOk()->assertJsonPath('data.vouchers.0.id', $voucher)
            ->assertJsonPath('data.vouchers.0.cancelled_reason', '随工单计划取消：Demand withdrawn');
    }

    public function test_zero_launch_plan_cancellation_preserves_an_auto_voucher_with_posted_stock(): void
    {
        $released = $this->useFixtureRole('pmc')->postJson(self::PLANNING.'/orders', $this->planInput())->assertCreated()->json('data');
        $order = $released['orders'][0]['id'];
        $voucher = $released['voucher_ids'][0];
        $lot = $this->stockLot('BFF-BEFORE-CANCEL');
        $path = self::WAREHOUSE."/vouchers/$voucher";
        $warehouse = $this->useFixtureRole('receiving');
        $line = $warehouse->getJson($path)->assertOk()->json('data.lines.0.id');
        $document = $warehouse->postJson("$path/lines/$line/issue", ['lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'BFF-PICK'])
            ->assertOk()->assertJsonPath('data.status', 'picking')->json('data.stock_documents.0.id');
        $this->useFixtureRole('pmc')->postJson(self::PLANNING."/orders/$order/cancel", ['request_key' => 'cancel-2', 'reason' => 'Demand withdrawn'])
            ->assertOk()->assertJsonPath('data.order.status', WorkOrder::STATUS_CANCELLED)->assertJsonPath('data.order.vouchers.0.status', 'picking');
        $this->assertDatabaseHas('stock_documents', ['id' => $document, 'status' => StockDocument::STATUS_POSTED]);
        $this->assertDatabaseHas('execution_material_vouchers', ['id' => $voucher, 'status' => 'picking', 'cancelled_reason' => null]);
    }

    public function test_manual_voucher_cancellation_requires_warehouse_issue_permission(): void
    {
        $released = $this->useFixtureRole('pmc')->postJson(self::PLANNING.'/orders', $this->planInput())->assertCreated()->json('data');
        $voucher = $released['voucher_ids'][0];
        $path = self::WAREHOUSE."/vouchers/$voucher/cancel";
        $this->useFixtureRole('operator')->postJson($path, ['reason' => 'Duplicate voucher'])
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->assertDatabaseHas('execution_material_vouchers', ['id' => $voucher, 'status' => 'requested']);
        $this->useFixtureRole('receiving')->postJson($path, ['reason' => 'Duplicate voucher'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancelled_reason', 'Duplicate voucher');
    }

    public function test_manual_voucher_posts_issue_and_tracks_a_short_receipt_and_erp_reference(): void
    {
        $released = $this->useFixtureRole('pmc')->postJson(self::PLANNING.'/orders', $this->planInput())->assertCreated()->json('data');
        $order = $released['orders'][0]['id'];
        $autoVoucher = $released['voucher_ids'][0];
        $lot = $this->stockLot('BFF-LOT');
        $operator = $this->useFixtureRole('operator');
        $voucher = $operator->postJson(self::WAREHOUSE.'/vouchers', [
            'work_order_id' => $order, 'priority' => 'urgent', 'notes' => 'Prepare material', 'lines' => [
                ['material_id' => $lot->material_id, 'quantity' => '4.000'],
            ],
        ])->assertCreated()->assertJsonPath('data.voucher_type', 'production_request')->json('data');
        $id = $voucher['id'];
        $line = $voucher['lines'][0]['id'];
        $path = self::WAREHOUSE."/vouchers/$id/lines/$line";
        $issue = ['lot' => $lot->lot_number, 'quantity' => '4.000', 'reference' => 'BFF-ISSUE'];
        $operator->postJson($path.'/issue', $issue)->assertForbidden();
        $warehouse = $this->useFixtureRole('receiving');
        $wrongParent = self::WAREHOUSE."/vouchers/$autoVoucher/lines/$line";
        $warehouse->postJson($wrongParent.'/issue', $issue)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->assertDatabaseCount('execution_transfers', 0);
        $posted = $warehouse->postJson($path.'/issue', $issue)->assertOk()->assertJsonPath('data.status', 'issued')->json('data');
        $document = $posted['stock_documents'][0]['id'];
        $transfer = $posted['execution_transfers'][0]['id'];
        $warehouse->postJson($path.'/issue', $issue)->assertOk()->assertJsonCount(1, 'data.execution_transfers');
        $warehouse->postJson(self::WAREHOUSE."/vouchers/$id/cancel", ['reason' => 'Cancel issued material'])->assertUnprocessable();
        $receive = ['lot' => $lot->lot_number, 'quantity' => '3.000', 'transfer_id' => $transfer, 'discrepancy_reason' => 'One unit missing'];
        $warehouse->postJson($path.'/receive', $receive)->assertForbidden();
        $plainOperator = User::factory()->create([
            'tenant_id' => $this->fixture['users']['operator']->tenant_id,
            'force_password_change' => false,
        ])->assignRole('Operator')->givePermissionTo(Execution::OPERATE);
        $plainOperator->lines()->syncWithoutDetaching([$this->fixture['line']->id]);
        $this->fixture['users']['plain_operator'] = $plainOperator;
        $this->useFixtureRole('plain_operator')->postJson($path.'/receive', $receive)->assertForbidden();

        $pureSigner = User::factory()->create([
            'tenant_id' => $this->fixture['users']['operator']->tenant_id,
            'force_password_change' => false,
        ])->assignRole('Operator')->givePermissionTo(Execution::MATERIAL_SIGN);
        $pureSigner->lines()->syncWithoutDetaching([$this->fixture['line']->id]);
        $this->fixture['users']['pure_signer'] = $pureSigner;
        $this->useFixtureRole('pure_signer')->getJson('/api/mes/v1/me')->assertOk()
            ->assertJsonPath('data.default_home', '/mes/warehouse/issues');

        $this->fixture['users']['receiving']->givePermissionTo(Execution::MATERIAL_SIGN);
        $this->useFixtureRole('receiving')->postJson($wrongParent.'/receive', $receive)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->postJson($path.'/receive', $receive)->assertUnprocessable()->assertJsonValidationErrors(['execution']);
        $this->assertDatabaseHas('execution_transfers', ['id' => $transfer, 'signed_at' => null, 'signed_by' => null]);
        $this->useFixtureRole('pure_signer')->postJson($path.'/receive', $receive)->assertOk()->assertJsonPath('data.status', 'discrepancy')
            ->assertJsonPath('data.lines.0.qty_discrepancy', '1.0000');
        $this->useFixtureRole('plain_operator')->postJson(self::WAREHOUSE."/transfers/$transfer/supplement", [
            'lot' => $lot->lot_number, 'quantity' => '1.000', 'reference' => 'SUP-NO-SIGN', 'reason' => 'Plain operator denied',
        ])->assertForbidden();
        $this->useFixtureRole('pure_signer')->postJson(self::WAREHOUSE."/transfers/$transfer/supplement", [
            'lot' => $lot->lot_number, 'quantity' => '1.000', 'reference' => 'SUP-BY-SIGNER', 'reason' => 'Confirmed by signer',
        ])->assertOk();
        $this->useFixtureRole('operator')->getJson(self::WAREHOUSE.'/vouchers?status=discrepancy&priority=urgent')->assertOk()
            ->assertJsonPath('data.counts.discrepancy', 0)->assertJsonPath('data.counts.urgent', 0);
        $warehouse = $this->useFixtureRole('receiving');
        $warehouse->getJson(self::WAREHOUSE.'/vouchers?priority=urgent')->assertOk()->assertJsonCount(0, 'data.vouchers');
        $warehouse->getJson(self::WAREHOUSE.'/vouchers?priority=urgent&status=received')->assertOk()
            ->assertJsonPath('data.vouchers.0.requested_by_name', $this->fixture['users']['operator']->name)
            ->assertJsonPath('data.vouchers.0.issued_by_name', $this->fixture['users']['receiving']->name)
            ->assertJsonPath('data.vouchers.0.signed_by_name', $pureSigner->name);
        $warehouse->postJson(self::WAREHOUSE."/vouchers/$id/erp-voucher", ['erp_voucher_no' => 'VOUCHER-ERP-1', 'erp_sync_status' => 'posted'])
            ->assertOk()->assertJsonPath('data.stock_documents.0.erp_reference', 'VOUCHER-ERP-1');
        $reconcile = self::WAREHOUSE."/erp/stock-documents/$document/reconcile";
        $evidence = ['erp_reference' => 'MANUAL-ERP-1', 'erp_notes' => 'Reference from warehouse paperwork'];
        $warehouse->postJson($reconcile, [...$evidence, 'erp_synced_at' => now()->toIso8601String()])->assertUnprocessable()
            ->assertJsonValidationErrors(['erp_synced_at']);
        $warehouse->postJson($reconcile, $evidence)->assertOk()
            ->assertJsonPath('data.voucher.id', $id)->assertJsonPath('data.erp_status', 'pending')->assertJsonPath('data.erp_synced_at', null)
            ->assertJsonPath('data.erp_reference', 'VOUCHER-ERP-1')->assertJsonPath('data.manual_reconcile.erp_reference', 'MANUAL-ERP-1')
            ->assertJsonPath('data.manual_reconcile.erp_notes', $evidence['erp_notes'])
            ->assertJsonPath('data.reconciled_by_name', $this->fixture['users']['receiving']->name);
        $warehouse->postJson($reconcile, $evidence)->assertOk();
        $this->assertSame(1, AuditLog::where('entity_type', StockDocument::class)->where('entity_id', $document)
            ->where('action', 'stock_document.manual_reconcile')->count());
        $warehouse->postJson($reconcile, ['erp_reference' => 'OVERWRITE'])->assertConflict();
        $warehouse->getJson(self::WAREHOUSE.'/erp/reconciliation?unsynced_only=true&q=MANUAL-ERP-1')->assertOk()
            ->assertJsonPath('data.stock_documents.0.id', $document)->assertJsonPath('data.stock_documents.0.erp_status', 'pending');

        [, $key] = ApiKey::issue([
            'name' => 'ERP stock test', 'tenant_id' => $this->fixture['users']['receiving']->tenant_id,
            'scopes' => [ApiScope::StockRead->value, ApiScope::StockWrite->value],
        ]);
        $export = '/api/v1/erp/stock-documents';
        $headers = ['X-Api-Key' => $key];
        $warehouse->getJson($export.'?unsynced_only=1', $headers)->assertOk()
            ->assertJsonFragment(['id' => $document, 'erp_reference' => 'VOUCHER-ERP-1', 'erp_synced_at' => null]);
        $warehouse->postJson("$export/$document/ack", ['erp_reference' => 'ERP-ACK-1'])->assertUnauthorized();
        $warehouse->postJson("$export/$document/ack", ['erp_reference' => 'ERP-ACK-1'], $headers)->assertOk()
            ->assertJsonPath('data.erp_reference', 'ERP-ACK-1');
        $warehouse->getJson($export.'?unsynced_only=1', $headers)->assertOk()->assertJsonMissing(['id' => $document]);
        $warehouse->postJson(self::WAREHOUSE."/vouchers/$id/erp-voucher", ['erp_voucher_no' => 'VOUCHER-ERP-2'])
            ->assertOk()->assertJsonPath('data.stock_documents.0.erp_reference', 'ERP-ACK-1');
        $warehouse->getJson(self::WAREHOUSE.'/erp/reconciliation?q=MANUAL-ERP-1')->assertOk()
            ->assertJsonPath('data.stock_documents.0.erp_reference', 'ERP-ACK-1')->assertJsonPath('data.stock_documents.0.erp_status', 'acknowledged')
            ->assertJsonPath('data.stock_documents.0.manual_reconcile.erp_reference', 'MANUAL-ERP-1');
        $foreign = $this->userInOtherTenant(InspectionPermissions::RECEIVE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreign, 'web')->get(self::WAREHOUSE."/vouchers/$id")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->postJson($reconcile, ['erp_reference' => 'CROSS-TENANT'])->assertNotFound();
    }

    public function test_material_voucher_review_allows_extra_and_substitute_approvals_without_stock_movement(): void
    {
        $order = $this->useFixtureRole('pmc')->postJson(self::PLANNING.'/orders', $this->planInput())->assertCreated()->json('data.orders.0');
        $material = $this->fixture['material'];
        $extraPath = self::WAREHOUSE.'/extra-requests';
        $voucher = Voucher::where('work_order_id', $order['id'])->sole();
        $voucherPath = self::WAREHOUSE."/vouchers/$voucher->id";
        $lineId = $voucher->lines()->sole()->id;
        foreach (['engineer' => Execution::ENGINEER, 'quality' => Execution::QUALITY] as $role => $permission) {
            $this->fixture['users'][$role]->syncPermissions([$permission]);
            $this->useFixtureRole($role)->getJson(self::WAREHOUSE.'/vouchers')->assertOk()->assertJsonPath('data.vouchers.0.id', $voucher->id);
            $this->getJson($voucherPath)->assertOk()->assertJsonPath('data.id', $voucher->id);
            $this->getJson($extraPath.'?work_order_id='.$order['id'])->assertOk();
            $this->getJson(self::WAREHOUSE.'/substitutes?work_order_id='.$order['id'])->assertOk();
            $this->postJson("$voucherPath/lines/$lineId/issue", ['lot' => 'LOT', 'quantity' => 1])->assertForbidden();
            $this->postJson("$voucherPath/lines/$lineId/receive", ['lot' => 'LOT', 'quantity' => 1])->assertForbidden();
        }
        $operator = $this->useFixtureRole('operator');
        $extra = $operator->postJson($extraPath, [
            'work_order_id' => $order['id'], 'material_id' => $material->id, 'material_revision' => 'A',
            'quantity' => '1.000', 'reason' => 'Extra assembly material',
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $operator->postJson("$extraPath/$extra/approve", ['side' => 'engineering'])->assertForbidden();
        $this->useFixtureRole('engineer')->postJson("$extraPath/$extra/approve", ['side' => 'engineering'])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $this->useFixtureRole('quality')->postJson("$extraPath/$extra/approve", ['side' => 'quality'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->getJson($extraPath.'?status=approved')->assertOk()->assertJsonPath('data.0.id', $extra)
            ->assertJsonPath('data.0.material_code', $material->code)->assertJsonPath('data.0.material_name', $material->name);

        $path = self::WAREHOUSE.'/substitutes';
        $approved = $this->useFixtureRole('engineer')->postJson($path, [
            'work_order_id' => $order['id'], 'release_id' => $order['release_id'],
            'bom_line' => ['step' => 1, 'material_id' => $material->id, 'revision' => 'A'],
            'scope' => 'long', 'actual_material_code' => $material->code, 'actual_revision' => 'B',
            'primary_quantity' => '1.000', 'actual_quantity' => '1.000', 'valid_from' => today()->toDateString(),
            'engineering_reference' => 'ENG-1', 'requires_quality' => true, 'reason' => 'Equivalent released revision',
        ])->assertCreated()->assertJsonPath('data.status', 'pending_quality')->json('data.id');
        $this->postJson("$path/$approved/confirm-quality", ['quality_reference' => 'QUALITY-1'])->assertForbidden();
        $quality = $this->useFixtureRole('quality');
        $quality->postJson("$path/$approved/confirm-quality", ['quality_reference' => 'QUALITY-1'])->assertOk()->assertJsonPath('data.status', 'active');
        $row = $quality->getJson("$path?work_order_id={$order['id']}&q=装泵")->assertOk()
            ->assertJsonPath('data.0.id', $approved)->assertJsonPath('data.0.step_name', '装泵')->json('data.0');
        $this->assertStringStartsWith('装泵 · ', $row['label']);
        $quality->postJson("$path/$approved/revoke", ['reason' => 'Use primary material'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $quality->getJson("$path?work_order_id={$order['id']}&include_inactive=true")->assertOk()->assertJsonPath('data.0.status', 'revoked');
    }

    public function test_over_receipt_review_respects_purchase_capacity_and_quarantine_on_both_putaway_paths(): void
    {
        $base = self::WAREHOUSE.'/receiving';
        $line = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        $this->useFixtureRole('quality')->postJson("$base/purchase-lines/{$line->id}/standard", ['mode' => 'ordinary'])->assertCreated();
        $row = [
            'delivery_line_no' => '1', 'order_no' => 'CDU-PO', 'purchase_line_no' => '10', 'material_code' => 'CDU-PUMP',
            'material_revision' => 'A', 'expected_qty' => '4.000', 'received_qty' => '5.000',
        ];
        $payload = ['supplier_code' => 'CDU-SUP', 'delivery_no' => 'OVER-1', 'rows' => [$row]];
        $this->useFixtureRole('receiving')->postJson("$base/intake-delivery", $payload + ['location_code' => 'QUAR-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['location_code']);
        $this->assertDatabaseCount('purchase_receipts', 0);
        $id = $this->postJson("$base/intake-delivery", $payload)->assertCreated()
            ->assertJsonPath('data.receipts.0.intake_hold', 'over')->json('data.receipts.0.id');
        $review = "$base/receipts/$id/review";
        $note = ['purchase_review_note' => '已核实实收五件', 'purchase_line_id' => $line->id];
        $this->postJson($review, $note)->assertForbidden();
        $this->useFixtureRole('buyer')->postJson($review, [])->assertUnprocessable()->assertJsonValidationErrors(['purchase_review_note']);
        $receipt = $this->postJson($review, $note)->assertOk()->assertJsonPath('data.intake_hold', null)
            ->assertJsonPath('data.receiving_state', 'ready_to_put_away')->assertJsonPath('data.material.tracking_type', 'batch')
            ->assertJsonPath('data.purchase_review_note', $note['purchase_review_note'])->json('data');
        $this->postJson($review, $note)->assertUnprocessable();
        $this->getJson("$base/purchase-lines?order_no=CDU-PO")->assertOk()->assertJsonPath('data.0.remaining_qty', '95.000')
            ->assertJsonMissing(['code' => 'QUAR-01']);
        $this->getJson("$base/receipts")->assertOk()->assertJsonMissing(['code' => 'QUAR-01']);
        $put = "$base/receipts/$id/put-away";
        $this->useFixtureRole('receiving')->postJson($put, ['location_code' => 'QUAR-01', 'lot_code' => $receipt['lot_code']])
            ->assertUnprocessable()->assertJsonValidationErrors(['location_code']);
        $this->assertDatabaseMissing('material_lots', ['lot_number' => $receipt['lot_code']]);
        $good = ['location_code' => 'CDU-R01', 'lot_code' => $receipt['lot_code']];
        $document = $this->postJson($put, $good)->assertOk()->json('data.stock_document.document_no');
        $this->assertNotEmpty($document);
        $this->postJson($put, $good)->assertOk()->assertJsonPath('data.receipt.document_no', $document);
        $blocked = $this->postJson("$base/intake-delivery", [
            ...$payload, 'delivery_no' => 'OVER-2', 'rows' => [[...$row, 'received_qty' => '96.000']],
        ])->assertCreated()->assertJsonPath('data.receipts.0.intake_hold', 'purchase_unavailable')->json('data.receipts.0.id');
        $this->useFixtureRole('buyer')->postJson("$base/receipts/$blocked/review", $note)->assertUnprocessable();
        $this->assertSame(95.0, $line->remainingQuantity());
        $this->postJson("$base/purchase-lines/{$line->id}/close", ['close_reason' => '尾数不再到货'])->assertOk();
        $this->getJson("$base/receipts?delivery_no=OVER-1")->assertOk()->assertJsonPath('data.0.purchase_line_closed', true);
    }

    public function test_quarantine_blocks_issuing_even_if_a_released_lot_is_scanned_directly(): void
    {
        $order = $this->releaseOrder(3);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        $lot = $this->stockLot('QUARANTINE-BATCH');
        $bin = ReceivingLocation::where('code', 'QUAR-01')->sole();
        $lot->update(['extra_data' => ['revision' => 'A', 'receiving_location_id' => $bin->id]]);
        $base = self::WAREHOUSE."/vouchers/{$voucher->id}";
        $issue = "$base/lines/{$line->id}/issue";
        $payload = ['lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'BIN-ISSUE'];
        $this->useFixtureRole('operator')->postJson($issue, $payload)->assertForbidden();
        $this->useFixtureRole('receiving')->getJson($base)->assertOk()->assertJsonCount(0, 'data.lines.0.available_lots');
        $this->getJson("$base/prep-list")->assertOk()->assertJsonPath('data.items.0.warehouse_available_qty', '0.0000');
        $this->postJson($issue, $payload)->assertUnprocessable()->assertJsonValidationErrors(['execution']);
        $this->assertDatabaseCount('execution_transfers', 0);
        $bin->update(['is_quarantine' => false]);
        $this->getJson($base)->assertOk()->assertJsonPath('data.lines.0.available_lots.0.lot_number', $lot->lot_number);
        $this->postJson($issue, $payload)->assertOk();
        $bin->update(['is_quarantine' => true]);
        $this->postJson($issue, $payload)->assertOk();
        $this->postJson($issue, [...$payload, 'reference' => 'NEW-ISSUE'])->assertUnprocessable();
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertSame('9.0000', $lot->fresh()->quantity_available);
    }

    public function test_erp_prep_list_uses_net_issues_for_write_offs_and_returns_across_all_views(): void
    {
        $order = $this->releaseOrder(4);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        $lot = $this->stockLot('PREP-NET');
        $base = self::WAREHOUSE."/vouchers/{$voucher->id}";
        $linePath = "$base/lines/{$line->id}";
        $transfer = $this->useFixtureRole('receiving')->postJson("$linePath/issue", [
            'lot' => $lot->lot_number, 'quantity' => 4, 'reference' => 'PREP-ISSUE',
        ])->assertOk()->assertJsonPath('data.issued_by_name', $this->fixture['users']['receiving']->name)->json('data.execution_transfers.0.id');
        $this->useFixtureRole('operator')->postJson("$linePath/receive", [
            'lot' => $lot->lot_number, 'quantity' => 3, 'transfer_id' => $transfer, 'discrepancy_reason' => '短收一件',
        ])->assertOk()->assertJsonPath('data.execution_transfers.0.signed_by_name', $this->fixture['users']['operator']->name);
        $adjust = ['lot' => $lot->lot_number, 'quantity' => 1, 'reference' => 'NET-ADJ', 'reason' => '核销短收'];
        $writeOff = self::WAREHOUSE."/transfers/$transfer/write-off";
        $this->postJson($writeOff, $adjust)->assertForbidden();
        $this->useFixtureRole('receiving')->postJson($writeOff, [...$adjust, 'quantity' => 2])->assertUnprocessable();
        $this->postJson($writeOff, $adjust)->assertOk();
        $this->postJson($writeOff, $adjust)->assertOk();
        $this->getJson("$base/prep-list")->assertOk()->assertJsonPath('data.items.0.qty_pending_issue', '1.0000');
        $return = [...$adjust, 'transfer_id' => $transfer, 'reference' => 'NET-RET', 'reason' => '余料退回'];
        $this->postJson(self::WAREHOUSE.'/returns', $return)->assertCreated();
        $this->postJson(self::WAREHOUSE.'/returns', $return)->assertOk();
        foreach (['summary', 'by_job', 'by_workstation'] as $mode) {
            $this->getJson("$base/prep-list?mode=$mode")->assertOk()
                ->assertJsonPath('data.items.0.qty_issued', '2.0000')->assertJsonPath('data.items.0.qty_pending_issue', '2.0000')
                ->assertJsonPath('data.summary.total_issued', '2.0000')->assertJsonPath('data.summary.total_pending_issue', '2.0000');
        }
        $this->useFixtureRole('pmc')->getJson(self::PLANNING.'/orders?active_only=true')
            ->assertOk()->assertJsonPath('data.0.issued_materials.0.issued_qty', '2.0000');
    }

    public function test_inventory_navigation_permissions_do_not_grant_writes_or_serial_access(): void
    {
        $lot = $this->stockLot('INV-READ');
        foreach (['warehouse.inventory', 'tab:warehouse'] as $grant) {
            $actor = User::factory()->create(['tenant_id' => $lot->tenant_id, 'force_password_change' => false]);
            $this->fixture['users']['viewer'] = $actor->givePermissionTo(Permission::findOrCreate($grant, 'web'));
            $this->useFixtureRole('viewer')->getJson(self::WAREHOUSE.'/inventory/materials')->assertOk()
                ->assertJsonPath('data.0.lot_number', $lot->lot_number);
            $this->getJson(self::WAREHOUSE.'/bins?warehouse_id='.$lot->warehouse_id)->assertOk()->assertJsonFragment(['code' => 'CDU-R01']);
            $this->getJson(self::WAREHOUSE.'/inventory/finished-goods')->assertOk();
            $this->getJson(self::WAREHOUSE.'/inventory/materials?status=unknown')->assertUnprocessable();
            $this->getJson(self::WAREHOUSE."/lots/$lot->id/serials")->assertForbidden();
            $this->postJson(self::WAREHOUSE.'/bins', [])->assertForbidden();
            $this->postJson(self::WAREHOUSE.'/warehouses', [])->assertForbidden();
            $this->getJson(self::WAREHOUSE.'/erp/reconciliation')->assertForbidden();
        }
    }

    public function test_only_managers_can_create_tenant_scoped_warehouses_and_replace_the_same_kind_default(): void
    {
        $url = self::WAREHOUSE.'/warehouses';
        $payload = ['code' => 'SF-WH', 'name' => '半成品仓', 'description' => '预装暂存',
            'kind' => Warehouse::KIND_SEMI_FINISHED, 'is_default' => true];
        $this->postJson($url, $payload)->assertUnauthorized();
        $this->useFixtureRole('receiving')->postJson($url, $payload)->assertForbidden();

        $tenant = $this->fixture['line']->tenant_id;
        $foreign = Warehouse::factory()->create([...$payload, 'tenant_id' => Tenant::factory()->create()->id]);
        $previous = Warehouse::factory()->isDefault()->create(['kind' => Warehouse::KIND_SEMI_FINISHED]);
        $raw = Warehouse::findOrFail($this->fixture['line']->warehouse_id);
        $raw->makeDefault();
        $this->fixture['users']['manager'] = User::factory()->create(['tenant_id' => $tenant])
            ->assignRole(Role::findOrCreate('Warehouse Manager', 'web'));
        $this->useFixtureRole('manager')->postJson($url, ['code' => '', 'name' => '', 'kind' => 'unknown', 'is_default' => 'yes'])
            ->assertUnprocessable()->assertJsonValidationErrors(['code', 'name', 'kind', 'is_default']);
        $this->postJson($url, $payload + ['tenant_id' => $foreign->tenant_id])->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.kind', 'semi_finished')
            ->assertJsonPath('data.is_default', true)->assertJsonPath('data.description', '预装暂存')->json('data.id');
        $this->assertSame($tenant, Warehouse::findOrFail($id)->tenant_id);
        $this->assertFalse($previous->refresh()->is_default);
        $this->assertTrue($raw->refresh()->is_default);
        $this->assertDatabaseHas('warehouses', ['id' => $foreign->id, 'is_default' => true]);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertSame($id, Warehouse::resolveDefault(Warehouse::KIND_SEMI_FINISHED)->id);
        $this->postJson($url, ['code' => 'SF-ALT', 'name' => '半成品二仓', 'kind' => 'semi_finished'])
            ->assertCreated()->assertJsonPath('data.is_default', false);
        $warehouses = $this->getJson(self::WAREHOUSE.'/bins')->assertOk()
            ->assertJsonFragment(['id' => $id, 'code' => 'SF-WH', 'kind' => 'semi_finished', 'is_default' => true])
            ->json('meta.warehouses');
        $this->assertNotContains($foreign->id, array_column($warehouses, 'id'));
        $bin = ['code' => 'SF-01', 'name' => '半成品一号位', 'warehouse_id' => $id];
        $this->postJson(self::WAREHOUSE.'/bins', $bin + ['is_quarantine' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('is_quarantine');
        $this->postJson(self::WAREHOUSE.'/bins', $bin)->assertCreated()->assertJsonPath('data.type', 'semi_finished');
        $snapshot = SerialExecutionFixture::snapshot();
        $this->assertThrows(fn () => app(ImportPurchaseReceivingSnapshot::class)->importData([
            'snapshot_at' => now()->toIso8601String(), 'lines' => $snapshot['lines'],
            'locations' => [['warehouse_code' => 'SF-WH', 'code' => 'SF-01', 'name' => '隔离区', 'is_quarantine' => true]],
        ], $tenant), \DomainException::class, '隔离区须设置在可存放原料的仓库。');
        $this->assertDatabaseHas('receiving_locations', ['warehouse_id' => $id, 'code' => 'SF-01', 'is_quarantine' => false]);
    }

    public function test_inventory_scope_includes_legacy_lots_without_leaking_foreign_or_finished_stock(): void
    {
        $url = self::WAREHOUSE.'/inventory/materials';
        $mixed = Warehouse::factory()->create();
        $semi = Warehouse::factory()->create(['kind' => Warehouse::KIND_SEMI_FINISHED]);
        $finished = Warehouse::factory()->finishedGoods()->create();
        foreach (['MIXED' => $mixed->id, 'LEGACY' => null, 'SEMI' => $semi->id, 'FG' => $finished->id] as $code => $warehouse) {
            MaterialLot::factory()->create(['lot_number' => 'SCOPE-'.$code, 'warehouse_id' => $warehouse]);
        }
        MaterialLot::factory()->create(['lot_number' => 'SCOPE-OLD-SF', 'warehouse_id' => $mixed->id,
            'extra_data' => ['source' => 'semi_finished_receipt']]);
        MaterialLot::factory()->create(['lot_number' => 'SCOPE-FOREIGN', 'tenant_id' => Tenant::factory()->create()->id,
            'extra_data' => ['source' => 'semi_finished_receipt']]);

        $this->useFixtureRole('receiving')->getJson($url.'?scope=invalid')->assertUnprocessable()->assertJsonValidationErrors('scope');
        $this->getJson($url.'?q=SCOPE-')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['lot_number' => 'SCOPE-MIXED'])->assertJsonFragment(['lot_number' => 'SCOPE-LEGACY'])
            ->assertJsonMissingPath('data.0.semi_finished_units');
        $this->getJson($url.'?scope=semi_finished&q=SCOPE-')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['lot_number' => 'SCOPE-SEMI'])->assertJsonFragment(['lot_number' => 'SCOPE-OLD-SF'])
            ->assertJsonPath('data.0.semi_finished_units', []);
        $this->getJson($url.'?scope=all&q=SCOPE-')->assertOk()->assertJsonCount(5, 'data')
            ->assertJsonFragment(['lot_number' => 'SCOPE-FG'])->assertJsonMissing(['lot_number' => 'SCOPE-FOREIGN']);
    }

    public function test_delivery_rolls_back_earlier_rows_and_returns_labels_for_recorded_receipts(): void
    {
        $line = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        $this->useFixtureRole('quality')->postJson(self::WAREHOUSE."/receiving/purchase-lines/{$line->id}/standard", ['mode' => 'ordinary'])->assertCreated();
        $row = [
            'delivery_line_no' => '1', 'order_no' => 'CDU-PO', 'purchase_line_no' => '10', 'material_code' => 'CDU-PUMP',
            'material_revision' => 'A', 'expected_qty' => '4.000', 'received_qty' => '4.000',
        ];
        $second = [...$row, 'delivery_line_no' => '2', 'supplier_lots' => [['reference' => 'SUP-LOT-2', 'quantity' => '4.000']]];
        $header = ['supplier_code' => 'CDU-SUP', 'delivery_no' => 'BFF-DELIVERY'];
        $intake = self::WAREHOUSE.'/receiving/intake-delivery';
        $warehouse = $this->useFixtureRole('receiving');
        $warehouse->postJson($intake, $header + ['rows' => [$row, [...$second, 'received_qty' => '3.000']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['rows.1.supplier_lots'], 'errors');
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inspections', 0);
        $rows = $warehouse->postJson($intake, ['header' => $header, 'rows' => [$row, $second]])->assertCreated()
            ->assertJsonCount(2, 'data.receipts')->assertJsonPath('data.receipts.0.status', 'pending_putaway')->json('data.receipts');
        $this->assertSame('/operator/receiving/'.$rows[0]['id'].'/label', $rows[0]['label_url']);
        $warehouse->postJson($intake, $header + ['rows' => [$row, $second]])->assertOk();
        $this->assertSame(2, PurchaseReceipt::count());
        $warehouse->getJson(self::WAREHOUSE.'/receiving/receipts?status=pending_putaway')->assertOk()->assertJsonCount(2, 'data');
        $warehouse->getJson(self::WAREHOUSE.'/receiving/receipts?status=held')->assertOk()->assertJsonCount(0, 'data');
        $warehouse->getJson(self::WAREHOUSE.'/receiving/delivery?barcode='.$rows[0]['lot_code'])->assertOk()->assertJsonCount(2, 'data.receipts');
        $warehouse->getJson(self::WAREHOUSE.'/receiving/purchase-lines?q=CDU-SUP')->assertOk()->assertJsonPath('data.0.remaining_qty', '92.000');
        $tenantKey = $this->fixture['users']['receiving']->tenant_id ?? 0;
        PurchaseDeliveryLine::create([
            'tenant_key' => $tenantKey,
            'supplier_code' => 'CDU-SUP',
            'delivery_no' => 'SHD-00000001',
            'delivery_line_no' => '1.1',
            'source_line' => [
                'organization_code' => 'ORG-1',
                'order_no' => 'CDU-PO',
                'purchase_line_no' => '10',
                'material_code' => 'CDU-PUMP',
                'material_revision' => 'A',
                'expected_qty' => '2.000',
            ],
            'snapshot_at' => now(),
        ]);
        PurchaseDeliveryLine::create([
            'tenant_key' => $tenantKey,
            'supplier_code' => 'CDU-SUP',
            'delivery_no' => 'BFF-DELIVERY',
            'delivery_line_no' => '1',
            'source_line' => [
                'organization_code' => 'ORG-1',
                'order_no' => 'CDU-PO',
                'purchase_line_no' => '10',
                'material_code' => 'CDU-PUMP',
                'material_revision' => 'A',
                'expected_qty' => '4.000',
            ],
            'snapshot_at' => now(),
        ]);
        $warehouse->getJson(self::WAREHOUSE.'/receiving/purchase-lines?order_no=CDU-PO')
            ->assertOk()
            ->assertJsonCount(1, 'meta.electronic_deliveries')
            ->assertJsonPath('meta.electronic_deliveries.0.delivery_no', 'SHD-00000001')
            ->assertJsonPath('meta.electronic_deliveries.0.pending_lines', 1);
        $this->fixture['material']->update(['default_intake_mode' => 'quality']);
        $warehouse->getJson(self::WAREHOUSE.'/receiving/delivery?barcode=SHD-00000001')
            ->assertOk()->assertJsonPath('data.rows.0.material.default_intake_mode', 'quality');
        $warehouse->postJson(self::WAREHOUSE."/receiving/receipts/{$rows[0]['id']}/put-away", [
            'lot_code' => $rows[0]['lot_code'], 'location_code' => 'CDU-R01',
        ])->assertOk()->assertJsonPath('data.receipt.status', 'put_away');
        MaterialLot::where('lot_number', $rows[0]['lot_code'])->update(['expiry_date' => '2027-12-06']);
        $warehouse->getJson(self::WAREHOUSE.'/inventory/materials?q='.$rows[0]['lot_code'])->assertOk()
            ->assertJsonPath('data.0.bin.code', 'CDU-R01')->assertJsonPath('data.0.expiry_date', '2027-12-06');
        $warehouse->getJson(self::WAREHOUSE.'/inventory/finished-goods')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_opening_stock_displays_the_posted_document_number_on_confirmation_and_filtered_history(): void
    {
        $opening = self::WAREHOUSE.'/opening-stock';
        $data = [
            'source_reference' => 'BFF-OPEN', 'source_row' => '3', 'quality_state' => 'cleared',
            'material_code' => 'CDU-PUMP', 'revision' => 'A', 'location_code' => 'CDU-R01',
            'original_label' => '原始泵标签', 'lot_number' => 'OPEN-PUMP', 'quantity' => '2.000', 'quality_reference' => 'QC-OPEN',
        ];
        $this->useFixtureRole('receiving')->postJson($opening.'/preview', $data)->assertForbidden();
        $token = $this->useFixtureRole('quality')->postJson($opening.'/preview', $data)->assertOk()->json('data.token');
        $count = $this->postJson($opening.'/confirm', ['token' => $token])->assertCreated()->json('data');
        $document = StockDocument::findOrFail($count['stock_document_id']);
        $this->assertSame($document->document_no, $count['document_no']);
        $this->assertThrows(fn () => app(StockDocumentService::class)->cancel($document), ValidationException::class);
        $this->assertTrue($document->refresh()->isPosted());
        $this->getJson($opening.'?q=BFF-OPEN&state=cleared')->assertOk()->assertJsonCount(1, 'data.counts')
            ->assertJsonPath('data.counts.0.document_no', $document->document_no);
        $this->getJson($opening.'?state=pending')->assertOk()->assertJsonCount(0, 'data.counts');
    }

    public function test_opening_ticket_is_bound_and_bins_require_management_permission(): void
    {
        $warehouse = $this->useFixtureRole('receiving');
        $opening = self::WAREHOUSE.'/opening-stock';
        $token = $warehouse->postJson($opening.'/preview', [
            'source_reference' => 'BFF-COUNT', 'source_row' => '1', 'quality_state' => 'pending',
        ])->assertOk()->json('data.token');
        $this->assertDatabaseCount('opening_stock_counts', 0);
        $this->useFixtureRole('quality')->postJson($opening.'/confirm', ['token' => $token])->assertConflict()->assertJsonPath('code', 'STALE_PREVIEW');
        $this->useFixtureRole('receiving')->postJson($opening.'/confirm', ['token' => $token])->assertCreated()
            ->assertJsonPath('data.quality_state', OpeningStockCount::PENDING);
        $this->postJson($opening.'/confirm', ['token' => $token])->assertOk();
        $this->getJson($opening)->assertOk()->assertJsonCount(1, 'data.counts')->assertJsonStructure(['data' => ['bins', 'materials']]);
        $this->postJson(self::WAREHOUSE.'/bins', [])->assertForbidden();

        $admin = User::factory()->create(['tenant_id' => $this->fixture['users']['receiving']->tenant_id]);
        $admin->assignRole('Admin');
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $id = $this->actingAs($admin, 'web')->postJson(self::WAREHOUSE.'/bins', [
            'warehouse_id' => $this->fixture['line']->warehouse_id, 'code' => 'BFF-BIN', 'name' => 'BFF bin', 'is_quarantine' => true,
        ])->assertCreated()->assertJsonPath('data.is_quarantine', true)->json('data.id');
        $this->putJson(self::WAREHOUSE."/bins/$id", ['is_quarantine' => false])->assertOk()->assertJsonPath('data.is_quarantine', false);
        $otherWarehouse = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $admin->tenant_id]);
        $this->putJson(self::WAREHOUSE."/bins/$id", ['warehouse_id' => $otherWarehouse->id, 'is_quarantine' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['warehouse_id']);
        $this->getJson(self::WAREHOUSE.'/bins?q=BFF-BIN')->assertOk()->assertJsonPath('data.0.is_quarantine', false)
            ->assertJsonPath('data.0.warehouse_id', $this->fixture['line']->warehouse_id)
            ->assertJsonFragment($otherWarehouse->only('id', 'code', 'name'));
    }

    private function intakePayload(string $delivery, bool $direct = false): array
    {
        return [
            'header' => ['supplier_code' => 'CDU-SUP', 'delivery_no' => $delivery, ...($direct ? ['location_code' => 'CDU-R01'] : [])],
            'rows' => [[
                'delivery_line_no' => '1', 'order_no' => 'CDU-PO', 'purchase_line_no' => '10', 'material_code' => 'CDU-PUMP',
                'material_revision' => 'A', 'expected_qty' => '1.000', 'received_qty' => '1.000',
            ]],
        ];
    }

    public function test_ordinary_default_skips_even_a_generic_plan_and_preserves_the_original_decision_on_replay(): void
    {
        $path = self::WAREHOUSE.'/receiving';
        $material = $this->fixture['material'];
        $material->update(['default_intake_mode' => 'ordinary']);
        InspectionPlan::factory()->create(['material_id' => null, 'material_type_id' => null, 'tenant_id' => $material->tenant_id]);
        $this->useFixtureRole('receiving')->getJson("$path/purchase-lines?order_no=CDU-PO")->assertOk()
            ->assertJsonPath('data.0.material.default_intake_mode', 'ordinary');
        $this->postJson("$path/intake-delivery", $this->intakePayload('IQC-DIRECT', true))->assertCreated()
            ->assertJsonPath('data.receipts.0.status', 'put_away')->assertJsonPath('data.receipts.0.intake_mode', 'ordinary')
            ->assertJsonPath('data.receipts.0.inspection_id', null)->assertJsonPath('data.summary.put_away', 1);
        $payload = $this->intakePayload('IQC-REPLAY');
        $receipt = $this->postJson("$path/intake-delivery", $payload)->assertCreated()->assertJsonPath('data.receipts.0.can_put_away', true)
            ->json('data.receipts.0');
        $material->update(['default_intake_mode' => 'quality']);
        $this->postJson("$path/intake-delivery", $payload)->assertOk()->assertJsonPath('data.receipts.0.id', $receipt['id'])
            ->assertJsonPath('data.receipts.0.material.default_intake_mode', 'quality')->assertJsonPath('data.receipts.0.intake_mode', 'ordinary');
        $this->getJson("$path/receipts?status=pending_putaway")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $receipt['id'])->assertJsonPath('data.0.can_put_away', true);
        $this->postJson("$path/receipts/{$receipt['id']}/put-away", ['lot_code' => $receipt['lot_code'], 'location_code' => 'CDU-R01'])
            ->assertOk()->assertJsonPath('data.receipt.status', 'put_away');
        $this->assertDatabaseCount('inspections', 0);
    }

    public function test_quality_default_routes_to_inspection_and_revision_standards_override_in_both_directions(): void
    {
        $path = self::WAREHOUSE.'/receiving';
        $line = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        $line->material->update(['default_intake_mode' => 'quality']);
        $receipt = $this->useFixtureRole('receiving')->postJson("$path/intake-delivery", $this->intakePayload('IQC-REQUIRED', true))
            ->assertCreated()->assertJsonPath('data.summary.pending_iqc', 1)->assertJsonPath('data.receipts.0.can_put_away', false)
            ->assertJsonPath('data.receipts.0.intake_mode', 'quality')->json('data.receipts.0');
        $this->assertNotNull($receipt['inspection_id']);
        $this->assertDatabaseHas('purchase_receipts', ['id' => $receipt['id'], 'intake_mode' => 'quality', 'intake_standard_id' => null]);
        $this->useFixtureRole('quality')->postJson("$path/purchase-lines/$line->id/standard", ['mode' => 'ordinary'])->assertCreated();
        $this->useFixtureRole('receiving')->postJson("$path/intake-delivery", $this->intakePayload('IQC-OVERRIDE-SKIP', true))
            ->assertCreated()->assertJsonPath('data.receipts.0.status', 'put_away')->assertJsonPath('data.receipts.0.intake_mode', 'ordinary')
            ->assertJsonPath('data.receipts.0.material.default_intake_mode', 'quality');
        $line->material->update(['default_intake_mode' => 'ordinary']);
        $this->useFixtureRole('quality')->postJson("$path/purchase-lines/$line->id/standard", ['mode' => 'iqc'])->assertCreated();
        $this->useFixtureRole('receiving')->postJson("$path/intake-delivery", $this->intakePayload('IQC-OVERRIDE-CHECK', true))
            ->assertCreated()->assertJsonPath('data.receipts.0.status', 'pending_iqc')->assertJsonPath('data.receipts.0.intake_mode', 'quality')
            ->assertJsonPath('data.receipts.0.material.default_intake_mode', 'ordinary');
        $this->getJson("$path/receipts?status=pending_iqc")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.counts.pending_putaway', 0);
        $this->postJson("$path/receipts/{$receipt['id']}/put-away", ['lot_code' => $receipt['lot_code'], 'location_code' => 'CDU-R01'])
            ->assertUnprocessable()->assertJsonValidationErrors('lot_code');
    }

    public function test_quality_default_without_plan_blocks_putaway_until_an_explicit_standard_refresh(): void
    {
        $path = self::WAREHOUSE.'/receiving';
        $material = $this->fixture['material'];
        $material->update(['default_intake_mode' => 'quality']);
        InspectionPlan::where('material_id', $material->id)->update(['is_active' => false]);
        $row = $this->useFixtureRole('receiving')->postJson("$path/intake-delivery", $this->intakePayload('IQC-HOLD', true))
            ->assertCreated()->assertJsonPath('data.receipts.0.intake_hold', 'standard_pending')
            ->assertJsonPath('data.receipts.0.inspection_id', null)->assertJsonPath('data.receipts.0.intake_mode', 'quality')
            ->assertJsonPath('data.receipts.0.can_put_away', false)->assertJsonPath('data.summary.held', 1)->json('data.receipts.0');
        $material->update(['default_intake_mode' => 'ordinary']);
        $id = $row['id'];
        $this->postJson("$path/receipts/$id/put-away", ['lot_code' => $row['lot_code'], 'location_code' => 'CDU-R01'])
            ->assertUnprocessable()->assertJsonValidationErrors('lot_code');
        // A missing hold flag alone must not let an uninspected quality receipt pass either gate.
        $receipt = PurchaseReceipt::findOrFail($id);
        $receipt->update(['intake_hold' => null]);
        $this->assertFalse($receipt->canPutAway());
        $this->getJson("$path/receipts?status=pending_putaway")->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.counts.held', 1)->assertJsonPath('meta.today_summary.pending_putaway', 0);
        $receipt->update(['intake_hold' => 'standard_pending']);
        $this->useFixtureRole('quality')->postJson("$path/receipts/$id/refresh-standard")->assertOk()
            ->assertJsonPath('data.intake_mode', 'ordinary')->assertJsonPath('data.intake_hold', null)->assertJsonPath('data.can_put_away', true);
        $this->assertDatabaseHas('purchase_receipts', ['id' => $id, 'intake_mode' => 'ordinary', 'put_away_at' => null]);
    }

    public function test_legacy_receive_cannot_bypass_either_material_intake_mode(): void
    {
        $this->useFixtureRole('receiving');
        $line = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        foreach (Material::INTAKE_MODES as $mode) {
            $line->material->update(['default_intake_mode' => $mode]);
            $payload = $this->intakePayload('LEGACY-'.strtoupper($mode));
            try {
                app(PurchaseReceivingService::class)->receive([
                    ...$payload['header'], ...$payload['rows'][0], 'purchase_line_id' => $line->id,
                ], $this->fixture['users']['receiving']);
                $this->fail('旧收货入口不得绕过物料来料质检配置。');
            } catch (ValidationException $error) {
                $this->assertStringContainsString('逐行交付收货', $error->errors()['purchase_line_id'][0]);
            }
        }
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inspections', 0);
    }

    public function test_unconfigured_ordinary_intake_direct_putaway_and_today_ledger_summary(): void
    {
        $tenantId = $this->fixture['users']['receiving']->tenant_id;
        $material = Material::factory()->create([
            'tenant_id' => $tenantId,
            'code' => 'NO-PLAN-MAT',
            'name' => '免检直入物料',
            'unit_of_measure' => 'EA',
            'is_active' => true,
        ]);
        $poLine = PurchaseOrderLine::create([
            'tenant_id' => $tenantId,
            'organization_code' => 'ORG-1',
            'order_no' => 'PO-NO-STD',
            'line_no' => '1',
            'material_id' => $material->id,
            'supplier_code' => 'SUP-NO-STD',
            'project_no' => 'PRJ-88',
            'revision' => null,
            'ordered_qty' => 20,
            'snapshot_at' => now(),
        ]);

        $intake = self::WAREHOUSE.'/receiving/intake-delivery';
        $warehouse = $this->useFixtureRole('receiving');

        // 1. No intake standard and no inspection plan -> goes straight to pending_putaway (not standard_pending).
        $plainRow = [
            'delivery_line_no' => '1',
            'order_no' => 'PO-NO-STD',
            'purchase_line_no' => '1',
            'organization_code' => 'ORG-1',
            'material_code' => 'NO-PLAN-MAT',
            'material_revision' => null,
            'expected_qty' => '5.000',
            'received_qty' => '5.000',
        ];
        $warehouse->postJson($intake, [
            'header' => ['supplier_code' => 'SUP-NO-STD', 'delivery_no' => 'DN-PENDING-PUTAWAY'],
            'rows' => [$plainRow],
        ])->assertCreated()
            ->assertJsonPath('data.receipts.0.status', 'pending_putaway')
            ->assertJsonPath('data.receipts.0.can_put_away', true)
            ->assertJsonPath('data.receipts.0.intake_hold', null)
            ->assertJsonPath('data.summary.pending_putaway', 1);

        // 2. Invalid location_code rolls back the entire delivery intake.
        $warehouse->postJson($intake, [
            'header' => ['supplier_code' => 'SUP-NO-STD', 'delivery_no' => 'DN-BAD-BIN', 'location_code' => 'MISSING-BIN'],
            'rows' => [$plainRow],
        ])->assertUnprocessable()->assertJsonValidationErrors(['location_code']);
        $this->assertDatabaseMissing('purchase_receipts', ['delivery_no' => 'DN-BAD-BIN']);

        // 3. Valid location_code completes intake + put-away in a single atomic transaction, and replays idempotently.
        $directPayload = [
            'header' => ['supplier_code' => 'SUP-NO-STD', 'delivery_no' => 'DN-DIRECT-BIN', 'location_code' => 'CDU-R01'],
            'rows' => [$plainRow],
        ];
        $directRes = $warehouse->postJson($intake, $directPayload)->assertCreated()
            ->assertJsonPath('data.receipts.0.status', 'put_away')
            ->assertJsonPath('data.receipts.0.location.code', 'CDU-R01')
            ->assertJsonPath('data.summary.put_away', 1)
            ->json('data.receipts.0');
        $this->assertNotEmpty($directRes['stock_document_no']);
        $warehouse->postJson($intake, $directPayload)->assertOk()
            ->assertJsonPath('data.receipts.0.stock_document_id', $directRes['stock_document_id']);
        $this->assertSame(1, StockDocument::where('id', $directRes['stock_document_id'])->count());

        // A previous day's receipt put away today must appear once in both the ledger and KPI.
        PurchaseReceipt::whereKey($directRes['id'])->update(['created_at' => now()->subDay()]);
        // 4. Today ledger returns counts, today_summary, bins, and enriched fields.
        $warehouse->getJson(self::WAREHOUSE.'/receiving/receipts?range=today&status=all')
            ->assertOk()
            ->assertJsonPath('meta.counts.all', 2)
            ->assertJsonPath('meta.counts.pending_putaway', 1)
            ->assertJsonPath('meta.counts.put_away', 1)
            ->assertJsonPath('meta.today_summary.received_lines', 2)
            ->assertJsonPath('meta.today_summary.put_away_lines', 1)
            ->assertJsonPath('meta.today_summary.pending_putaway', 1)
            ->assertJsonPath('data.0.material.code', 'NO-PLAN-MAT')
            ->assertJsonPath('data.0.location.code', 'CDU-R01')
            ->assertJsonPath('data.0.project_no', 'PRJ-88')
            ->assertJsonFragment(['code' => 'CDU-R01']);

        // 5. Explicit MODE_QUALITY without inspection plan still enters standard_pending, and publishing ordinary with receipt_id resolves it in 1 step.
        $this->useFixtureRole('quality')->postJson(self::WAREHOUSE."/receiving/purchase-lines/{$poLine->id}/standard", [
            'mode' => 'iqc',
        ])->assertCreated();
        $heldId = $this->useFixtureRole('receiving')->postJson($intake, [
            'header' => ['supplier_code' => 'SUP-NO-STD', 'delivery_no' => 'DN-HELD-STD'],
            'rows' => [$plainRow],
        ])->assertCreated()
            ->assertJsonPath('data.receipts.0.status', 'held')
            ->assertJsonPath('data.receipts.0.intake_hold', 'standard_pending')
            ->json('data.receipts.0.id');

        $this->useFixtureRole('quality')->postJson(self::WAREHOUSE."/receiving/purchase-lines/{$poLine->id}/standard", [
            'mode' => 'ordinary',
            'receipt_id' => $heldId,
        ])->assertCreated()
            ->assertJsonPath('data.receipt.status', 'pending_putaway')
            ->assertJsonPath('data.receipt.can_put_away', true);
    }

    public function test_voucher_exposes_all_active_material_warehouses_sorts_preferred_first_and_allows_cross_warehouse_issue(): void
    {
        $tenantId = $this->fixture['line']->tenant_id;
        $primaryWarehouse = Warehouse::findOrFail($this->fixture['line']->warehouse_id);
        $altWarehouse = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $tenantId, 'code' => 'ALT-RAW', 'name' => '二号原料仓']);
        $inactiveWarehouse = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $tenantId, 'code' => 'OFF-RAW', 'is_active' => false]);
        $fgWarehouse = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $tenantId, 'code' => 'FG-ONLY']);
        $foreignTenant = Tenant::create(['name' => 'Cross tenant warehouse']);
        $foreignWarehouse = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $foreignTenant->id, 'code' => 'EXT-RAW']);

        $material = $this->fixture['material'];
        $stockIn = function (Warehouse $wh, string $code, float $qty) use ($material) {
            $lot = MaterialLot::factory()->create([
                'tenant_id' => $wh->tenant_id,
                'material_id' => $material->id,
                'lot_number' => $code,
                'warehouse_id' => $wh->id,
                'quantity_received' => $qty,
                'quantity_available' => 0,
                'extra_data' => ['revision' => 'A'],
            ]);
            if ($wh->tenant_id === $this->fixture['line']->tenant_id) {
                $stock = app(StockDocumentService::class);
                $actor = $this->fixture['users']['receiving'];
                $stock->post($stock->createDraft([
                    'tenant_id' => $actor->tenant_id,
                    'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
                    'warehouse_id' => $wh->id,
                    'lines' => [[
                        'material_id' => $material->id,
                        'material_lot_id' => $lot->id,
                        'quantity' => $qty,
                    ]],
                ], $actor), $actor);
            }

            return $lot->fresh();
        };

        // Stock alt warehouse BEFORE primary warehouse so FIFO alone would put alt first; sorting must still prioritize preferred warehouse.
        $this->travelTo(now()->subMinutes(10));
        $altLot = $stockIn($altWarehouse, 'LOT-ALT-01', 10);
        $this->travelBack();
        $primaryLot = $stockIn($primaryWarehouse, 'LOT-PRI-01', 10);
        $inactiveLot = $stockIn($inactiveWarehouse, 'LOT-OFF-01', 10);
        $fgLot = $stockIn($fgWarehouse, 'LOT-FG-01', 10);
        $fgWarehouse->update(['kind' => Warehouse::KIND_FINISHED_GOODS]);

        $this->useFixtureRole('pmc')->postJson(self::PLANNING.'/orders', $this->planInput(4))->assertCreated();
        $order = WorkOrder::where('order_no', 'BFF-WO')->sole();
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();

        $detail = $this->useFixtureRole('receiving')->getJson(self::WAREHOUSE."/vouchers/{$voucher->id}")
            ->assertOk()
            ->assertJsonPath('data.warehouse.id', $primaryWarehouse->id)
            ->assertJsonPath('data.warehouse.code', $primaryWarehouse->code)
            ->json('data.lines.0.available_lots');
        $this->assertSame(['LOT-PRI-01', 'LOT-ALT-01'], array_column($detail, 'lot_number'));
        $this->assertSame($primaryWarehouse->code, $detail[0]['warehouse_code']);
        $this->assertSame($altWarehouse->code, $detail[1]['warehouse_code']);
        $this->assertSame($altWarehouse->name, $detail[1]['warehouse_name']);

        // Single-line cross-warehouse issue succeeds and posts StockDocument against the lot's actual warehouse.
        $this->postJson(self::WAREHOUSE."/vouchers/{$voucher->id}/lines/{$line->id}/issue", [
            'lot' => $altLot->lot_number, 'quantity' => 2, 'reference' => 'CROSS-SINGLE',
        ])->assertOk();
        $this->assertSame($altWarehouse->id, StockDocument::where('type', StockDocument::TYPE_MATERIAL_ISSUE)->latest('id')->firstOrFail()->warehouse_id);

        // Batch cross-warehouse issue also succeeds.
        $this->postJson(self::WAREHOUSE."/vouchers/{$voucher->id}/batch-issue", [
            'reference' => 'CROSS-BATCH',
            'items' => [['line_id' => $line->id, 'lot' => $altLot->lot_number, 'quantity' => 2]],
        ])->assertOk()->assertJsonPath('data.status', Voucher::ISSUED);
        $this->assertSame('6.0000', $altLot->fresh()->quantity_available);

        // Inactive or finished-goods warehouse lots cannot be issued.
        $extraVoucher = $this->useFixtureRole('operator')->postJson(self::WAREHOUSE.'/vouchers', [
            'work_order_id' => $order->id,
            'warehouse_id' => $altWarehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 2]],
        ])->assertCreated()
            ->assertJsonPath('data.warehouse_id', $altWarehouse->id)
            ->assertJsonPath('data.warehouse.code', 'ALT-RAW')
            ->json('data');

        $this->useFixtureRole('operator')->postJson(self::WAREHOUSE.'/vouchers', [
            'work_order_id' => $order->id,
            'warehouse_id' => null,
            'lines' => [['material_id' => $material->id, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('data.warehouse_id', null)->assertJsonPath('data.warehouse', null);

        $this->useFixtureRole('operator')->postJson(self::WAREHOUSE.'/vouchers', [
            'work_order_id' => $order->id,
            'warehouse_id' => $inactiveWarehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 1]],
        ])->assertUnprocessable();

        $this->useFixtureRole('operator')->postJson(self::WAREHOUSE.'/vouchers', [
            'work_order_id' => $order->id,
            'warehouse_id' => $foreignWarehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 1]],
        ])->assertNotFound();

        $extraLineId = $extraVoucher['lines'][0]['id'];
        foreach ([$inactiveLot->lot_number, $fgLot->lot_number] as $badLot) {
            $this->useFixtureRole('receiving')->postJson(self::WAREHOUSE."/vouchers/{$extraVoucher['id']}/lines/{$extraLineId}/issue", [
                'lot' => $badLot, 'quantity' => 1, 'reference' => 'BAD-'.$badLot,
            ])->assertUnprocessable();
        }
    }

    private function planInput(int $quantity = 4): array
    {
        return [
            'plan_ref' => 'BFF-WO', 'revision_id' => $this->fixture['revisions']['A']->id,
            'line_id' => $this->fixture['line']->id, 'quantity' => $quantity,
        ];
    }

    public function test_readiness_tracks_quarantined_inactive_and_non_issuable_locations(): void
    {
        $order = $this->releaseOrder(1);
        $lot = $this->stockLot('READINESS-FILTER');
        $bin = ReceivingLocation::where('code', 'QUAR-01')->sole();
        $lot->update(['extra_data' => ['revision' => 'A', 'receiving_location_id' => $bin->id]]);
        $ready = fn () => app(MaterialReadiness::class)
            ->forOrder($order, $this->fixture['users']['pmc'])['items'][0];
        $this->assertEquals(0, $ready()['available']);
        $bin->update(['is_quarantine' => false, 'is_active' => false]);
        $this->assertEquals(0, $ready()['available']);
        $bin->update(['is_active' => true]);
        $this->assertEquals(10, $ready()['available']);
        $this->assertSame($bin->code, $ready()['lots'][0]['bin']);
        $lot->warehouse->update(['kind' => Warehouse::KIND_FINISHED_GOODS]);
        $this->assertEquals(0, $ready()['available']);
    }

    public function test_planning_options_do_not_query_per_line_and_revision_pair(): void
    {
        $this->useFixtureRole('pmc');
        $measure = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->getJson(self::PLANNING.'/options')->assertOk();
            $count = collect(DB::getQueryLog())
                ->reject(fn (array $entry) => str_contains($entry['query'], 'request_logs'))
                ->count();
            DB::disableQueryLog();

            return $count;
        };
        $measure();
        $baseline = $measure();
        $lines = Line::factory()->count(5)->create(['tenant_id' => $this->fixture['line']->tenant_id, 'is_active' => true]);
        $this->fixture['users']['pmc']->lines()->attach($lines->modelKeys());
        $this->assertSame($baseline, $measure());
    }
}
