<?php

namespace Tests\Feature\Api;

use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\SalesDispatchService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\WallboardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
        $challenge = $this->useFixtureRole('fqc')->postJson($fqc.'/signature', $sign)->assertOk()->json('data.challenge');
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson($fqc, [...$sign, 'quality_method' => 'pin', 'quality_challenge' => $challenge, 'quality_credential' => $pin])
            ->assertOk()->assertJsonPath('data.receipt.verified', true);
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
