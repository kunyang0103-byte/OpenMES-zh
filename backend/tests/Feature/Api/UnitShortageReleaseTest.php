<?php

namespace Tests\Feature\Api;

use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\SalesDispatchService;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitShortageService;
use App\Services\Execution\WallboardService;
use App\Services\Execution\WorkOrderPlanService;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class UnitShortageReleaseTest extends TestCase
{
    use StationExecutionFixture;

    private const ORDERS = '/api/mes/v1/orders';

    #[TestWith(['username', 'password'])]
    #[TestWith(['email', 'pin'])]
    public function test_station_accepts_a_supervisor_account_without_a_badge_and_never_logs_credentials(string $identity, string $method): void
    {
        [$unit] = $this->signedAssembly();
        $supervisor = $this->fixture['users']['supervisor'];
        $supervisor->syncRoles(['Supervisor']);
        $supervisor->syncPermissions([]);
        $supervisor->lines()->detach();
        $secret = $method === 'pin' ? (string) random_int(100000, 999999) : Str::random(32);
        $supervisor->update([$method => Hash::make($secret), 'workbench_login_enabled' => true]);
        $this->enterStation();
        $payload = $this->authorization() + ['unit_id' => $unit->id, 'auth_method' => 'username',
            'username' => $supervisor->$identity, 'quality_method' => $method, 'quality_credential' => $secret];
        $this->inline('shortages/authorize?username=bad', $payload)->assertUnprocessable();
        $this->inline('shortages/authorize', $payload + ['badge_code' => 'unexpected'])->assertUnprocessable();
        $this->inline('shortages/authorize', ['username' => 'unknown-user'] + $payload)->assertForbidden()
            ->assertJsonPath('message', '次签账号不可用或未获本产线欠料放行权限。');
        $this->inline('shortages/authorize', ['quality_credential' => 'invalid'] + $payload)->assertUnauthorized();
        $this->inline('shortages/authorize', $payload)->assertCreated()->assertJsonPath('data.authorized_by', $supervisor->id);
        $event = $unit->history()->get()->pluck('parameters')->firstWhere('event', 'unit_shortage_secondary_signed');
        $this->assertSame('username', $event['identity_method']);
        $this->assertArrayNotHasKey('quality_credential', $event);
        $this->assertArrayNotHasKey('username', $event);
    }

    public function test_station_cancels_with_a_secondary_username_and_hides_account_eligibility(): void
    {
        [$unit] = $this->signedAssembly();
        $id = $this->useFixtureRole('supervisor')->postJson(self::ORDERS."/units/$unit->id/shortages", $this->authorization())
            ->assertCreated()->json('data.id');
        $signer = $this->fixture['users']['quality'];
        $pin = (string) random_int(100000, 999999);
        $signer->update(['pin' => Hash::make($pin)]);
        $this->enterStation();
        $path = "shortages/$id/cancel";
        $input = ['auth_method' => 'username', 'username' => $signer->username, 'quality_method' => 'pin',
            'quality_credential' => $pin, 'reason' => '物料已到，撤销放行', 'operation' => (string) Str::uuid()];
        $denied = $this->inline($path, ['username' => 'unknown-user'] + $input)->assertForbidden()
            ->assertJsonPath('message', '次签账号不可用或未获本产线欠料放行权限。')->json();
        $this->inline($path, ['username' => $this->operator->username] + $input)->assertForbidden()->assertExactJson($denied);
        $this->assertDatabaseHas('execution_unit_shortages', ['id' => $id, 'status' => 'open']);
        $this->inline($path, $input)->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancelled_by', $signer->id)->assertJsonPath('data.cancel_reason', $input['reason']);
    }

    public function test_failed_username_lookups_count_towards_the_terminal_secondary_identification_limit(): void
    {
        [$unit] = $this->signedAssembly();
        $this->enterStation();
        $terminal = StationTerminal::where('session_id', $this->headers['X-Station-Session'])->sole();
        config(['cache.default' => 'database']);
        $limiter = new CacheRateLimiter(Cache::store('database'));
        $limiter->for('station-badge-ingress', RateLimiter::limiter('station-badge-ingress'));
        RateLimiter::swap($limiter);
        $key = 'secondary-identify:'.$terminal->id;
        for ($attempt = 0; $attempt < 19; $attempt++) {
            RateLimiter::hit($key, 60);
        }
        $input = $this->authorization() + ['unit_id' => $unit->id, 'auth_method' => 'username', 'username' => 'unknown-user',
            'quality_method' => 'password', 'quality_credential' => Str::random(24)];
        $this->inline('shortages/authorize', $input)->assertForbidden();
        $this->assertSame(20, RateLimiter::attempts($key));
        $this->inline('shortages/authorize', $input)->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED');
        $this->assertDatabaseCount('execution_unit_shortages', 0);
    }

    public function test_station_rejects_ineligible_secondary_accounts_and_pending_is_never_release_credit(): void
    {
        [$unit] = $this->signedAssembly();
        $quality = $this->fixture['users']['quality'];
        $quality->lines()->detach();
        $this->enterStation();
        $input = $this->authorization() + ['unit_id' => $unit->id];
        $this->inline('shortages/authorize', $input + ['auth_method' => 'username', 'username' => $quality->username,
            'quality_method' => 'password', 'quality_credential' => Str::random(24)])->assertForbidden()
            ->assertJsonPath('message', '次签账号不可用或未获本产线欠料放行权限。');
        $this->inline('shortages/request', $input + ['username' => $quality->username])->assertUnprocessable();
        $id = $this->inline('shortages/request', $input)->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.requested_by', $this->operator->id)->json('data.id');
        $this->inline('shortages/request', $input)->assertCreated()->assertJsonPath('data.id', $id);
        $this->inline('shortages/request', ['reason' => '修改原因'] + $input)->assertConflict();
        $this->inline('shortages/request', $this->authorization() + ['unit_id' => $unit->id])->assertUnprocessable();
        $this->assertDatabaseHas('execution_unit_shortages', ['id' => $id, 'authorized_by' => null, 'authorized_at' => null]);
        $service = app(UnitShortageService::class);
        $card = Execution::card($unit);
        $assignments = app(StationAssignments::class);
        $this->assertTrue($assignments->hasExceptionOrShortage($unit, $card, ['number' => 1]));
        $this->assertSame([], $service->openQtyMapForCards([$card->id]));
        $this->assertSame([], $service->openCountsForUnits([$unit->id]));
        $this->assertTrue($service->openForUnit($unit)->isEmpty());
        $service->assertNoOpenShortages($unit);
        $material = app(UnitProductionService::class)->materialProgress($unit, Execution::plan($card->release_id), 1)[0];
        $this->assertSame(0.0, $material['authorized_short_qty']);
        $this->assertSame($id, $material['pending_shortages'][0]['id']);
        $this->assertOpenCounts($unit, 0);

        $list = '/api/mes/v1/shortages/pending';
        $path = self::ORDERS."/units/shortages/$id";
        $this->getJson($list)->assertForbidden();
        $this->postJson("$path/approve")->assertForbidden();
        $this->useFixtureRole('quality')->getJson($list)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("$path/approve")->assertNotFound();
        $this->asForeignUser(Execution::SUPERVISE)->postJson("$path/reject", ['reason' => '不可访问'])->assertNotFound();
        $this->useFixtureRole('supervisor')->getJson($list.'?per_page=0')->assertUnprocessable();
        $this->getJson($list)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.requested_by_name', $this->operator->name)->assertJsonPath('data.0.sn', $unit->serial_no)
            ->assertJsonPath('data.0.material_name', $this->fixture['material']->name);
        $this->getJson('/api/mes/v1/home')->assertOk()->assertJsonPath('data.pending_shortage_requests_count', 1)
            ->assertJsonPath('data.pending_shortage_requests.0.id', $id);
        $this->postJson("$path/reject")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $rejection = ['reason' => '已到料，请直接扫码', 'operation' => (string) Str::uuid()];
        $this->postJson("$path/reject", $rejection)->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson("$path/reject", $rejection)->assertOk()->assertJsonPath('data.reject_reason', $rejection['reason']);
        $this->postJson("$path/approve")->assertUnprocessable();
        $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');
        $this->assertFalse($assignments->hasExceptionOrShortage($unit, $card, ['number' => 1]));
        $this->assertOpenCounts($unit, 0);
    }

    public function test_station_cannot_request_pending_shortages_for_held_or_fqc_released_units(): void
    {
        [$unit] = $this->signedAssembly();
        $this->enterStation();
        $input = $this->authorization() + ['unit_id' => $unit->id];
        $prior = $unit->status;
        $unit->update(['status' => SerialUnit::STATUS_BLOCKED]);
        $this->inline('shortages/request', $input)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $unit->update(['status' => $prior, 'extra_data' => ['hold' => true]]);
        $this->inline('shortages/request', $input)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $unit->update(['extra_data' => []]);
        DB::table('execution_cards')->where('serial_unit_id', $unit->id)->update(['fqc_at' => now()]);
        $this->inline('shortages/request', $input)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_unit_shortages', 0);
    }

    public function test_approval_rechecks_frozen_unit_remaining_demand_and_replay(): void
    {
        [$unit] = $this->signedAssembly();
        $this->enterStation();
        $payload = ['unit_id' => $unit->id, 'qty_short' => 0.5];
        $first = $this->inline('shortages/request', $payload + $this->authorization())->assertCreated()->json('data.id');
        $second = $this->inline('shortages/request', $payload + $this->authorization())->assertCreated()->json('data.id');
        $base = self::ORDERS.'/units/shortages';
        $this->useFixtureRole('supervisor');
        $card = Execution::card($unit);
        DB::table('execution_cards')->where('id', $card->id)->update(['operation_cycles' => Execution::json([1 => 2])]);
        $this->postJson("$base/$first/approve")->assertUnprocessable()->assertJsonPath('errors.execution.0', '工序轮次已变更，请驳回原申请并重新核对。');
        DB::table('execution_cards')->where('id', $card->id)->update(['operation_cycles' => $card->operation_cycles]);
        $prior = $unit->status;
        $unit->update(['status' => SerialUnit::STATUS_BLOCKED]);
        $this->postJson("$base/$first/approve")->assertUnprocessable();
        $unit->update(['status' => $prior]);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson("$base/$first/approve", [], $key)->assertOk()->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.authorized_by', $this->fixture['users']['supervisor']->id);
        $this->postJson("$base/$first/approve", [], $key)->assertOk();
        $this->postJson("$base/$first/approve")->assertUnprocessable();
        $this->postJson(self::ORDERS."/units/$unit->id/shortages", ['qty_short' => 0.5] + $this->authorization())->assertCreated();
        $this->postJson("$base/$second/approve")->assertUnprocessable();
        $this->assertDatabaseHas('execution_unit_shortages', ['id' => $second, 'status' => 'pending']);
        $this->assertOpenCounts($unit, 2);
        app(WorkOrderPlanService::class)->recordScrap($unit->workOrder, $unit, [
            'approval_reference' => 'SCRAP-1', 'approved_by_name' => '质量主管', 'approved_on' => today()->toDateString(), 'reason' => '机体开裂',
        ], $this->fixture['users']['quality']);
        $this->assertSame(3, DB::table('execution_unit_shortages')->where('serial_unit_id', $unit->id)->where('status', 'cancelled')->count());
    }

    public function test_workflow_rollback_restores_legacy_constraints_without_fabricating_authorizations(): void
    {
        [$unit] = $this->signedAssembly();
        $this->enterStation();
        $row = ['unit_id' => $unit->id, 'qty_short' => 0.5];
        $pending = $this->inline('shortages/request', $row + $this->authorization())->assertCreated()->json('data.id');
        $open = $this->useFixtureRole('supervisor')->postJson(self::ORDERS."/units/$unit->id/shortages", $row + $this->authorization())
            ->assertCreated()->json('data.id');
        $table = 'execution_unit_shortages';
        $migration = require database_path('migrations/2026_12_17_100000_add_pending_workflow_to_unit_shortages_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn($table, 'requested_by'));
        $this->assertFalse(collect(Schema::getColumns($table))->firstWhere('name', 'authorized_by')['nullable']);
        $this->assertFalse(collect(Schema::getColumns($table))->firstWhere('name', 'authorized_at')['nullable']);
        $this->assertDatabaseMissing($table, ['id' => $pending]);
        $this->assertDatabaseHas($table, ['id' => $open, 'status' => 'open']);
        $this->assertTrue(Schema::hasIndex($table, 'unit_shortages_card_step_material_status_idx'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex($table, ['tenant_id', 'status']));
        $this->assertTrue(Schema::hasColumns($table, ['requested_by', 'requested_at', 'rejected_by', 'rejected_at', 'reject_reason']));
        $this->assertDatabaseHas($table, ['id' => $open, 'authorized_by' => $this->fixture['users']['supervisor']->id]);
        $this->assertTrue($unit->history()->get()->pluck('parameters')->contains('event', 'unit_shortage_requested'));
    }

    public function test_readiness_tracks_warehouse_balance_issue_and_line_signature_separately(): void
    {
        $order = $this->createOrder($this->assemblyDesign());
        $url = self::ORDERS."/{$order->id}/readiness";
        $this->getJson($url)->assertUnauthorized();
        $this->useFixtureRole('operator')->getJson($url)->assertOk()
            ->assertJsonPath('data.items.0.status', 'warehouse_shortage')->assertJsonPath('data.has_pending_sign', false);
        $lot = $this->stockLot('READY-PUMP', stockQuantity: 1);
        $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.status', 'awaiting_warehouse_issue');

        $voucher = $this->releaseVoucher($order);
        $line = $voucher->lines()->sole();
        $service = app(MaterialVoucherService::class);
        $input = ['lot' => $lot->lot_number, 'quantity' => 1];
        $service->issueLine($voucher, $line, $input, $this->fixture['users']['receiving']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.status', 'awaiting_line_sign')
            ->assertJsonPath('data.has_pending_sign', true)->assertJsonPath('data.pending_sign_count', 1);
        $service->receiveLine($voucher, $line, $input, $this->operator);
        $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.status', 'ready')
            ->assertJsonPath('data.has_pending_sign', false)->assertJsonPath('data.pending_sign_count', 0);
    }

    public function test_authorization_is_capped_per_unit_and_cancellation_keeps_the_audit_record(): void
    {
        [$unit] = $this->signedAssembly();
        $url = self::ORDERS."/units/{$unit->id}/shortages";
        $this->postJson($url, $this->authorization())->assertUnauthorized();
        $this->useFixtureRole('operator')->postJson($url, $this->authorization())->assertForbidden();
        $this->useFixtureRole('quality')->postJson($url, $this->authorization('deferred_sn'))->assertUnprocessable();
        $this->postJson($url, $this->authorization() + ['cycle' => 99])->assertConflict();
        $input = [...$this->authorization(), 'qty_short' => 0.5];
        $first = $this->postJson($url, $input)->assertCreated()->json('data.id');
        $this->postJson($url, $input)->assertCreated()->assertJsonPath('data.id', $first);
        $this->postJson($url, $this->authorization())->assertUnprocessable();
        $this->postJson($url, [...$input, 'operation' => (string) Str::uuid()])->assertCreated();
        $this->assertOpenCounts($unit, 2);

        $cancel = self::ORDERS."/shortages/$first/cancel";
        $reason = ['reason' => '撤销重复授权', 'operation' => (string) Str::uuid()];
        $this->postJson($cancel, $reason)->assertForbidden();
        $this->useFixtureRole('supervisor')->postJson($cancel, $reason)->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancel_reason', $reason['reason']);
        $this->postJson($cancel, $reason)->assertOk()->assertJsonPath('data.id', $first);
        $this->postJson($cancel, [...$reason, 'operation' => (string) Str::uuid()])->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($url.'?status=all')->assertOk()->assertJsonCount(2, 'data');
        $this->assertOpenCounts($unit, 1);

        $this->asForeignUser(Execution::SUPERVISE)->getJson($url)->assertNotFound();
        $this->postJson($url, $this->authorization())->assertNotFound();
        $this->postJson($cancel, [...$reason, 'operation' => (string) Str::uuid()])->assertNotFound();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_linear_rework_preserves_the_upstream_pass_and_its_shortage(bool $legacy): void
    {
        $design = $this->assemblyDesign(nextSteps: [['station' => 1, 'actions' => [['test', 'device_test', []], ['tested', 'finish_step', []]]]]);
        [$unit, $lot] = $this->signedAssembly($design);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        unset($plan['graph']);
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => Execution::json($plan)]);
        $id = $this->useFixtureRole('supervisor')->postJson(self::ORDERS."/units/{$unit->id}/shortages", $this->authorization())
            ->assertCreated()->json('data.id');
        $this->startUnit($unit);
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'completed');
        app(UnitQualityService::class)->openRework($unit->fresh(), 2, 2, '下游复测', $this->fixture['users']['quality']);
        $current = Execution::card($unit);
        $this->assertSame(1, Execution::stepCycle($current, 1));
        $this->assertSame(2, Execution::stepCycle($current, 2));
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'step_no' => 1, 'invalidated_at' => null, 'cycle' => 1]);
        if ($legacy) {
            DB::table('execution_cards')->where('id', $card->id)->update(['operation_cycles' => null]);
        }
        DB::table('execution_reworks')->where('card_id', $card->id)->update(['status' => 'closed', 'closed_at' => now()]);
        DB::table('execution_holds')->where('card_id', $card->id)->update(['cleared_at' => now()]);
        $unit->refresh()->update(['status' => SerialUnit::STATUS_IN_PRODUCTION]);
        $this->useFixtureRole('supervisor')->postJson(self::ORDERS."/shortages/$id/cancel", [
            'reason' => '前序完工后撤销', 'operation' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->resolve($unit, $id, $lot->lot_number);
    }

    public function test_resolving_the_last_shortage_closes_a_finished_single_step_order_once(): void
    {
        [$unit, $lot, $order] = $this->signedAssembly();
        $id = $this->useFixtureRole('supervisor')->postJson(self::ORDERS."/units/{$unit->id}/shortages", $this->authorization())
            ->assertCreated()->json('data.id');
        $this->startUnit($unit);
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'completed');
        $this->assertNotNull(Execution::card($unit)->completed_at);
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $order->refresh()->status);
        $this->useFixtureRole('supervisor')->postJson(self::ORDERS."/shortages/$id/cancel", [
            'reason' => '完工后撤销', 'operation' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseHas('execution_unit_shortages', ['id' => $id, 'status' => 'open']);
        $this->resolve($unit, $id, $lot->lot_number);
        $this->assertSame(WorkOrder::STATUS_DONE, $order->refresh()->status);
        $this->assertSame(1, (int) $order->produced_qty);
    }

    public function test_preassembly_handoff_and_installation_recheck_the_source_unit_shortage(): void
    {
        [$source, $lot, $order] = $this->signedAssembly();
        $this->useFixtureRole('supervisor')->postJson(self::ORDERS."/units/{$source->id}/shortages", $this->authorization())->assertCreated();
        $this->startUnit($source);
        $this->travel(3)->seconds();
        $this->scan($source->serial_no)->assertOk()->assertJsonPath('status', 'completed');
        $sourceCard = Execution::card($source);
        $bin = ReceivingLocation::create(['warehouse_id' => $lot->warehouse_id, 'code' => 'PA-BIN', 'name' => '预装交接位', 'is_active' => true]);
        $revision = $this->fixture['revisions']['A']->id;
        $batch = DB::table(PreassemblyInventory::BATCHES)->insertGetId([
            'tenant_key' => $source->tenant_id, 'request_id' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'PA-SHORT'),
            'code' => 'PA-SHORT', 'work_order_id' => $order->id, 'release_id' => $sourceCard->release_id, 'product_revision_id' => $revision,
            'workstation_id' => $this->station->id, 'location_id' => $bin->id, 'planned_qty' => 1, 'requires_quality' => false,
            'created_by' => $this->fixture['users']['pmc']->id,
        ]);
        $inventory = app(PreassemblyInventory::class);
        $this->assertShortageGate(fn () => $inventory->receive($batch, $source->serial_no, $this->operator));
        $this->assertDatabaseCount(PreassemblyInventory::PARTS, 0);

        // A legacy receipt must not let a shortage cross into another order.
        $code = 'PA-U-'.Str::ulid();
        DB::table(PreassemblyInventory::BATCHES)->where('id', $batch)->update(['status' => 'released']);
        DB::table(PreassemblyInventory::PARTS)->insert([
            'preassembly_batch_id' => $batch, 'source_card_id' => $sourceCard->id, 'code' => $code,
            'recorded_by' => $this->operator->id, 'recorded_at' => now(),
        ]);
        [$mainOrder] = ProcessInspectionFixture::order($this->fixture, 'WO-MAIN');
        $target = $this->launchUnit($mainOrder, 'UNIT-MAIN');
        $card = Execution::card($target);
        $step = Execution::unitStep(Execution::plan($card->release_id), 1);
        $step['traveler']['stock_feeders'] = [[
            'key' => 'pump', 'label' => '水泵', 'quantity' => 1, 'product_revision_id' => $revision,
            'station' => $this->station->id, 'requires_quality' => false,
        ]];
        $this->assertShortageGate(fn () => $inventory->bind($target, $card, $step, $this->station->id, ['pump' => [$code]], $this->operator));
        $this->assertDatabaseCount(PreassemblyInventory::BINDINGS, 0);
    }

    #[TestWith(['batch', 'missing_material', 'quality'])]
    #[TestWith(['serial', 'deferred_sn', 'supervisor'])]
    public function test_signed_exception_allows_assembly_but_all_final_gates_require_physical_fulfillment(string $tracking, string $kind, string $role): void
    {
        $this->fixture['material']->update(['tracking_type' => $tracking]);
        $design = $this->assemblyDesign(nextSteps: [['station' => 1, 'actions' => [['pack', 'pack_to_stock', []]]]]);
        $design['fqc'] = ['外观合格'];
        $order = $this->createOrder($design);
        $unit = app(UnitProductionService::class)->batchLaunch($order, 1, $this->operator, serials: ['DEFERRED-UNIT'])->sole();
        if ($tracking === 'serial') {
            $this->useFixtureRole('supervisor')->postJson(self::ORDERS."/units/{$unit->id}/shortages",
                [...$this->authorization($kind), 'qty_short' => 0.5])->assertUnprocessable();
        }
        $this->enterStation();
        $input = $this->authorization($kind) + ['unit_id' => $unit->id];
        $this->inline('shortages/authorize', $input)->assertUnprocessable()->assertJsonValidationErrors('badge_code');
        $input += $this->secondary($role);
        $id = $this->inline('shortages/authorize', $input)->assertCreated()->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.authorized_by', $this->fixture['users'][$role]->id)->json('data.id');
        $this->inline('shortages/authorize', $input)->assertCreated()->assertJsonPath('data.id', $id);
        $this->inline('shortages/authorize', [...$input, 'reason' => '变更放行理由'])->assertConflict();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.materials.0.authorized_short_qty', 1)->assertJsonPath('job.next.kind', 'finish');
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'completed');
        $card = Execution::card($unit);
        $this->assertSame([2], array_column(Execution::readySteps($card, Execution::plan($card->release_id)), 'number'));
        $this->assertSame(0, $unit->components()->count());
        $this->assertOpenCounts($unit, 1);

        $fqc = '/api/mes/v1/quality/fqc';
        $queue = $fqc.'-queue';
        $this->useFixtureRole('fqc')->getJson($queue)->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.counts', ['ready' => 0, 'shortage_blocked' => 1, 'all' => 1]);
        $this->getJson($queue.'?status=unknown')->assertUnprocessable();
        foreach (['all', 'shortage_blocked'] as $scope) {
            $this->getJson($queue.'?status='.$scope)->assertOk()->assertJsonPath('data.0.fqc_blocked_by_shortage', true)
                ->assertJsonPath('data.0.open_shortages_count', 1)->assertJsonPath('data.0.open_shortages_summary.0.id', $id);
        }
        $this->getJson($queue.'?unit_id='.$unit->id)->assertOk()->assertJsonPath('data.fqc_blocked_by_shortage', true)
            ->assertJsonPath('data.shortages.0.authorized_by_name', $this->fixture['users'][$role]->name);
        $this->getJson('/api/mes/v1/quality/summary')->assertOk()->assertJsonPath('data.pending_fqc', 0)
            ->assertJsonPath('data.shortage_blocked_fqc', 1);
        $sign = ['serial' => $unit->serial_no, 'checks' => $design['fqc']];
        $base = self::ORDERS."/units/{$unit->id}/packaging";
        $station = ['station_id' => $this->fixture['stations'][1]->id];
        $pallet = $station + ['code' => 'PAL-FULFILLED'];
        foreach ([
            $this->useFixtureRole('fqc')->postJson($fqc.'/signature', $sign),
            $this->useFixtureRole('operator')->postJson("$base/pallets", $pallet),
        ] as $blocked) {
            $this->assertStringContainsString('未关闭的欠料记录', $blocked->assertUnprocessable()->json('errors.execution.0'));
        }
        $goods = app(FinishedGoodsService::class);
        $this->assertShortageGate(fn () => $goods->assertPackable($unit));
        $this->assertShortageGate(fn () => $goods->store($unit, 'FG-1', $this->fixture['users']['receiving']));

        $serials = $tracking === 'serial' ? ['PUMP-LATE-SN'] : [];
        $lot = $this->supply($this->releaseVoucher($order), 'LATE-PUMP', $serials);
        $this->resolve($unit, $id, $serials[0] ?? $lot->lot_number);
        $this->assertSame($tracking === 'serial', $unit->components()->sole()->component_serial_unit_id !== null);
        $this->assertOpenCounts($unit, 0);

        $pin = (string) random_int(100000, 999999);
        $this->fixture['users']['fqc']->update(['pin' => Hash::make($pin)]);
        $this->useFixtureRole('fqc')->getJson($queue)->assertOk()->assertJsonPath('data.0.historical_shortages_count', 1)
            ->assertJsonPath('data.0.fqc_blocked_by_shortage', false);
        $this->getJson($queue.'?unit_id='.$unit->id)->assertOk()->assertJsonPath('data.shortages.0.status', 'resolved')
            ->assertJsonPath('data.shortages.0.resolved_by_name', $this->operator->name);
        $challenge = $this->useFixtureRole('fqc')->postJson($fqc.'/signature', $sign)->assertOk()->json('data.challenge');
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson($fqc, [...$sign, 'quality_method' => 'pin', 'quality_challenge' => $challenge, 'quality_credential' => $pin])
            ->assertOk()->assertJsonPath('data.receipt.verified', true);
        $this->getJson($queue.'?unit_id='.$unit->id)->assertNotFound();
        unset($this->defaultCookies[config('session.cookie')]);
        $palletId = $this->useFixtureRole('operator')->postJson("$base/pallets", $pallet)->assertCreated()->json('data.container.id');
        $this->postJson("$base/pack", $station + ['pallet_id' => $palletId])->assertOk();
        $this->postJson("$base/pallets/$palletId/close", $station)->assertOk()->assertJsonPath('data.package.state', 'sealed');
        ReceivingLocation::create(['warehouse_id' => Warehouse::where('code', 'CDU-FG')->sole()->id,
            'code' => 'FG-1', 'name' => '成品库位', 'is_active' => true]);
        $this->postJson(self::ORDERS.'/execution/store-product', $station + ['unit_id' => $unit->id, 'bin' => 'FG-1'])->assertOk();
        $this->assertDatabaseCount('execution_stock_units', 1);

        // Simulate a legacy packed unit with an open shortage. The failing transaction rolls back this fixture.
        $this->assertShortageGate(function () use ($unit, $id) {
            DB::table('execution_unit_shortages')->where('id', $id)->update([
                'status' => 'open', 'qty_resolved' => 0, 'resolved_at' => null, 'resolved_by' => null,
            ]);
            app(SalesDispatchService::class)->assertShippingDocument($unit->fresh()->pallet, null);
        });
        $this->assertDatabaseHas('execution_unit_shortages', ['id' => $id, 'status' => 'resolved']);
        $this->ship($unit);
    }

    private function authorization(string $kind = 'missing_material'): array
    {
        return [
            'step_no' => 1, 'material_id' => $this->fixture['material']->id, 'material_revision' => 'A',
            'kind' => $kind, 'qty_short' => 1, 'reason' => '等待补料后复核', 'operation' => (string) Str::uuid(),
        ];
    }

    private function assertOpenCounts(SerialUnit $unit, int $count): void
    {
        $summary = app(WallboardService::class)->snapshot($unit->tenant_id)['summary'];
        $this->assertSame($count, $summary['open_shortages_count']);
        $this->assertSame((int) ($count > 0), $summary['open_shortages_units']);
        $this->useFixtureRole('operator')->getJson(self::ORDERS."/{$unit->work_order_id}/traveler?unit_id={$unit->id}")
            ->assertOk()->assertJsonPath('data.open_shortages_count', $count)->assertJsonPath('data.unit.open_shortages_count', $count)
            ->assertJsonPath('data.open_shortages_units', (int) ($count > 0));
    }

    private function assertShortageGate(callable $action): void
    {
        try {
            DB::transaction($action);
            $this->fail('未关闭的欠料应阻止本操作。');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('未关闭的欠料记录', $e->errors()['execution'][0]);
        }
    }

    private function resolve(SerialUnit $unit, int $id, string $identifier): void
    {
        $url = self::ORDERS."/shortages/$id/resolve";
        $input = ['scanned_identifier' => $identifier, 'quantity' => 1, 'station_id' => $this->station->id, 'operation' => (string) Str::uuid()];
        $this->useFixtureRole('operator')->postJson($url, [...$input, 'quantity' => 2])->assertUnprocessable();
        $this->assertSame(0, $unit->components()->count());
        $this->postJson($url, $input)->assertOk()->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.qty_resolved', 1)->assertJsonPath('data.resolution_binding_ids', [$unit->components()->sole()->id]);
        $this->postJson($url, $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($url, [...$input, 'quantity' => 2])->assertConflict();
        $this->postJson($url, [...$input, 'operation' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame(1, $unit->components()->count());
    }

    private function ship(SerialUnit $unit): void
    {
        DB::table('execution_sales_lines')->insert([
            'tenant_key' => $unit->tenant_id, 'order_no' => 'SO-FULFILLED', 'line_no' => '10', 'customer_code' => 'CUSTOMER',
            'product_type_id' => $unit->workOrder->product_type_id, 'revision' => 'A', 'quantity' => 1, 'active' => true, 'snapshot_at' => now(),
        ]);
        $shipping = '/api/mes/v1/shipping';
        $barcode = $this->useFixtureRole('shipping')->getJson("$shipping/dispatch-scan?barcode={$unit->serial_no}")
            ->assertOk()->json('data.identifier');
        $this->fixture['users']['supervisor']->assignRole('Supervisor')->givePermissionTo(Execution::SHIP);
        $id = $this->useFixtureRole('supervisor')->postJson("$shipping/shipments", [
            'sales_order' => 'SO-FULFILLED', 'rows' => [['line' => '10', 'serial' => $unit->serial_no]],
        ])->assertCreated()->json('data.id');
        $this->useFixtureRole('shipping')->postJson("$shipping/shipments/$id/scan", ['code' => $barcode])
            ->assertOk()->assertJsonPath('data.scan.result', 'loaded');
        $this->postJson("$shipping/shipments/$id/confirm")->assertOk()->assertJsonPath('data.shipment.status', 'confirmed');
    }
}
