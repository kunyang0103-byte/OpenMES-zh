<?php

namespace Tests\Feature\Api;

use App\Http\Requests\Api\Mes\Execution\ExecutionReceipt;
use App\Models\Batch;
use App\Models\Line;
use App\Models\Pallet;
use App\Models\ProductRevision;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesExecutionBffShippingTest extends TestCase
{
    use RefreshDatabase;

    public static function writes(): array
    {
        return [
            ['scan', false], ['unload', false], ['confirm', false], ['cancel', false],
            ['scan', true], ['unload', true], ['confirm', true], ['cancel', true],
        ];
    }

    public function test_shipping_dispatch_writes_and_replay_require_the_order_line(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        $line = Line::factory()->create(['tenant_id' => $tenant->id]);
        $order = WorkOrder::factory()->for($line)->create(['tenant_id' => $tenant->id]);
        $revision = ProductRevision::factory()->create(['product_type_id' => $order->product_type_id]);
        $unit = SerialUnit::factory()->for($order)->create(['tenant_id' => $tenant->id]);
        $batch = Batch::factory()->for($order)->create();
        $releaseId = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => 1, 'plan' => '{}', 'created_at' => now(),
        ]);
        $cardId = DB::table('execution_cards')->insertGetId([
            'work_order_id' => $order->id, 'release_id' => $releaseId,
            'serial_unit_id' => $unit->id, 'batch_id' => $batch->id, 'ordinal' => 1,
        ]);
        $salesLineId = DB::table('execution_sales_lines')->insertGetId([
            'tenant_key' => $tenant->id, 'order_no' => 'SO-1', 'line_no' => '1', 'customer_code' => 'CUSTOMER-1',
            'product_type_id' => $order->product_type_id, 'revision' => $revision->revision_code,
            'quantity' => 1, 'active' => true, 'snapshot_at' => now(),
        ]);
        [$url, $payload, $shipment, $item] = $this->shipmentCommand('unload', $tenant->id);
        $shipment->update(['erp_reference' => 'SO-1']);
        DB::table('execution_dispatch_units')->insert([
            'sales_line_id' => $salesLineId, 'card_id' => $cardId, 'shipment_id' => $shipment->id,
        ]);
        $shipper = User::factory()->create(['tenant_id' => $tenant->id])->assignRole('Operator')->givePermissionTo(Execution::SHIP);
        $this->actingAs($shipper);

        foreach ([
            [$url, $payload],
            ["/api/mes/v1/shipping/shipments/{$shipment->id}/scan", ['code' => $item->identifier]],
            ["/api/mes/v1/shipping/shipments/{$shipment->id}/confirm", []],
        ] as [$endpoint, $input]) {
            $this->postJson($endpoint, $input, ['Idempotency-Key' => (string) Str::uuid()])->assertNotFound();
            $legacy = $this->recordLegacyReceipt($endpoint, $input, $shipper, ['id' => $shipment->id]);
            $this->postJson($endpoint, $input, $legacy)->assertNotFound();
        }

        $this->assertNotNull($item->fresh()->loaded_at);
        $this->assertDatabaseCount('shipment_scans', 0);
        $shipper->lines()->attach($line);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $result = $this->postJson($url, $payload, $key)->assertOk()->json();
        $this->postJson($url, $payload, $key)->assertOk()->assertExactJson($result);
        $this->assertNull($item->fresh()->loaded_at);
    }

    public function test_shipment_replay_revalidates_the_session_station_fallback(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shipper = User::factory()->create()->assignRole('Operator')->givePermissionTo(Execution::SHIP);
        $station = Workstation::factory()->for(Line::factory())->create(['is_active' => true]);
        [$url, $payload] = $this->shipmentCommand('scan', null);

        $this->actingAs($shipper)->withSession(['selected_workstation_id' => $station->id]);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $result = $this->postJson($url, $payload, $key)->assertOk()->json();
        $this->postJson($url, $payload, $key)->assertOk()->assertExactJson($result);

        $station->update(['is_active' => false]);
        $this->postJson($url, $payload, $key)->assertNotFound();
        $this->postJson($url, $payload)->assertNotFound();
        $this->assertDatabaseCount('shipment_scans', 1);
    }

    public function test_shipping_permission_and_shipment_policy_precede_uuid_and_body_validation(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        [$url, $payload] = $this->shipmentCommand('scan', null);
        $ungranted = User::factory()->create()->assignRole('Operator');
        $denied = User::factory()->create(['account_type' => 'workstation'])->givePermissionTo(Execution::SHIP);
        $allowed = User::factory()->create()->assignRole('Operator')->givePermissionTo(Execution::SHIP);
        $malformed = ['Idempotency-Key' => 'invalid-uuid'];
        $key = ['Idempotency-Key' => (string) Str::uuid()];

        $this->actingAs($ungranted)->postJson('/api/mes/v1/shipping/shipments', [], $malformed)->assertForbidden();
        $this->postJson($url, [], $malformed)->assertForbidden();
        $this->actingAs($denied)->postJson($url, [], $malformed)->assertForbidden();
        $this->postJson($url, [], $key)->assertForbidden();
        $this->postJson($url, [])->assertForbidden();
        $this->assertDatabaseCount('station_operations', 0);

        $this->actingAs($allowed)->postJson($url, $payload, $malformed)->assertUnprocessable()
            ->assertJsonValidationErrors('operation');
        $this->postJson($url, [], $key)->assertUnprocessable()->assertJsonValidationErrors('code');
        $recorded = $this->postJson($url, $payload, $key)->assertOk()->json();
        $this->postJson($url, $payload, $key)->assertOk()->assertExactJson($recorded);
        $this->assertDatabaseCount('shipment_scans', 1);
    }

    public function test_shipping_operator_can_create_a_dispatch_but_cannot_confirm_short_or_cancel_without_a_grant(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $operator = User::factory()->create(['username' => 'cdu-shipping'])->assignRole('Operator');
        $supervisor = User::factory()->create()->assignRole('Supervisor')->givePermissionTo(Execution::SHIP);
        [$confirm, , $shipment] = $this->shipmentCommand('confirm', null);
        ShipmentItem::factory()->for($shipment)->create(['loaded_at' => null]);
        $create = '/api/mes/v1/shipping/shipments';
        $cancel = "$create/{$shipment->id}/cancel";
        $invalidKey = ['Idempotency-Key' => 'invalid-uuid'];
        $key = ['Idempotency-Key' => (string) Str::uuid()];

        $this->actingAs($operator);
        $this->postJson($create, [], $invalidKey)->assertForbidden();
        $this->postJson($create, [], $key)->assertForbidden();
        $this->postJson($cancel, [], $invalidKey)->assertForbidden();
        $this->postJson($cancel, [], $key)->assertForbidden();
        $operator->givePermissionTo(Execution::SHIP);
        $this->postJson($create, [], $invalidKey)->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->postJson($create, [], $key)->assertUnprocessable()->assertJsonValidationErrors(['sales_order', 'rows']);
        $this->postJson($confirm, ['short_reason' => []], $invalidKey)->assertForbidden();
        $this->postJson($confirm, ['short_reason' => []], $key)->assertForbidden();
        $this->assertDatabaseCount('station_operations', 0);

        $order = WorkOrder::factory()->inProgress()->create();
        $operator->lines()->attach($order->line_id);
        $batch = Batch::factory()->for($order)->create();
        $revision = ProductRevision::factory()->create(['product_type_id' => $order->product_type_id]);
        $pallet = Pallet::factory()->closed()->for($order)->create(['qty' => 1, 'quality_status' => Pallet::QUALITY_PASS]);
        $unit = SerialUnit::factory()->for($order)->for($batch)->for($pallet)->create(['packed_at' => now()]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(),
            'plan' => Execution::json(['revision' => $revision->revision_code, 'steps' => [], 'bom' => []]),
        ]);
        $card = DB::table('execution_cards')->insertGetId([
            'work_order_id' => $order->id, 'release_id' => $release, 'serial_unit_id' => $unit->id, 'batch_id' => $batch->id,
            'ordinal' => 1, 'fqc_at' => now(),
        ]);
        $receipt = StockDocument::factory()->productReceipt()->posted()->create();
        $bin = ReceivingLocation::create(['warehouse_id' => $receipt->warehouse_id, 'code' => 'SHIP-FG', 'name' => 'Finished goods']);
        DB::table('execution_stock_units')->insert(['card_id' => $card, 'stock_document_id' => $receipt->id, 'location_id' => $bin->id]);
        $salesLine = DB::table('execution_sales_lines')->insertGetId([
            'order_no' => 'SO-SHIPPING', 'line_no' => '10', 'customer_code' => 'SHIP-CUSTOMER', 'product_type_id' => $order->product_type_id,
            'revision' => $revision->revision_code, 'quantity' => 1, 'active' => true, 'snapshot_at' => now(),
        ]);
        $body = ['shipment_no' => 'DISPATCH-SHIPPING', 'sales_order' => 'SO-SHIPPING', 'rows' => [['line' => '10', 'serial' => $unit->serial_no]]];
        $nonDock = User::factory()->create();
        $nonDock->lines()->attach($order->line_id);
        $this->actingAs($nonDock)->postJson($create, $body, $key)->assertForbidden();
        $this->postJson($create, $body, $key)->assertForbidden();
        $this->assertDatabaseMissing('shipments', ['shipment_no' => $body['shipment_no']]);
        $this->assertDatabaseCount('station_operations', 0);

        $this->actingAs($operator);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $scan = '/api/mes/v1/shipping/dispatch-scan?barcode='.strtolower($pallet->pallet_no);
        $pallet->update(['quality_status' => Pallet::QUALITY_FAIL]);
        $this->getJson($scan)->assertUnprocessable();
        $this->postJson($create, $body, $key)->assertUnprocessable();
        $pallet->update(['quality_status' => Pallet::QUALITY_PASS]);
        $this->getJson($scan)->assertOk()->assertJsonPath('data.rows.0.serial', $unit->serial_no);
        $dispatch = $this->postJson($create, $body, $key)->assertCreated()->assertJsonPath('data.totals.expected', 1)->json();
        $this->postJson($create, $body, $key)->assertCreated()->assertExactJson($dispatch);
        $this->assertDatabaseHas('shipments', ['id' => $dispatch['data']['id'], 'created_by_id' => $operator->id]);
        $this->assertDatabaseHas('execution_dispatch_units', ['sales_line_id' => $salesLine, 'card_id' => $card, 'shipment_id' => $dispatch['data']['id']]);

        $offList = Pallet::factory()->closed()->for($order)->create(['quality_status' => Pallet::QUALITY_PASS]);
        SerialUnit::factory()->for($order)->for($batch)->for($offList)->create(['packed_at' => now()]);
        $this->postJson($create.'/'.$dispatch['data']['id'].'/scan', ['code' => $offList->pallet_no], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.scan.result', 'unexpected')->assertJsonPath('data.status', 'planned');

        $legacy = $this->recordLegacyReceipt($create, $body, $nonDock, $dispatch['data']);
        $this->actingAs($nonDock)->postJson($create, $body, $legacy)->assertForbidden();

        $this->actingAs($supervisor);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson($confirm, [], $key)->assertUnprocessable()->assertJsonValidationErrors('short_reason');
        $result = $this->postJson($confirm, ['short_reason' => 'Approved partial load'], $key)->assertOk()->json();
        $this->postJson($confirm, ['short_reason' => 'Approved partial load'], $key)->assertOk()->assertExactJson($result);
    }

    #[DataProvider('writes')]
    public function test_shipping_writes_and_replays_require_permission_and_scope(string $command, bool $standalone): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        $tenantId = $standalone ? null : $tenant->id;
        $foreignId = $standalone ? $tenant->id : null;
        $operator = User::factory()->create(['tenant_id' => $tenantId])->assignRole('Operator');
        $shipper = User::factory()->create(['tenant_id' => $tenantId])
            ->assignRole($command === 'cancel' ? 'Supervisor' : 'Operator')->givePermissionTo(Execution::SHIP);

        [$url, $payload] = $this->shipmentCommand($command, $tenantId);
        [$foreignUrl, $foreignPayload] = $this->shipmentCommand($command, $foreignId);
        $this->actingAs($operator)->postJson($url, $payload)->assertForbidden();
        $this->postJson($url, [])->assertForbidden();
        $this->postJson('/api/mes/v1/shipping/shipments', [])->assertForbidden();

        // A receipt recorded before the permission check was introduced still
        // carries the current access stamp for an actor lacking the grant.
        $legacy = $this->recordLegacyReceipt($url, $payload, $operator);
        $this->postJson($url, $payload, $legacy)->assertForbidden();
        $this->assertDatabaseCount('shipment_scans', 0);

        $this->actingAs($shipper)->postJson($foreignUrl, $foreignPayload)->assertNotFound();
        $foreign = $this->recordLegacyReceipt($foreignUrl, $foreignPayload, $shipper);
        $this->postJson($foreignUrl, $foreignPayload, $foreign)->assertNotFound();

        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $result = $this->postJson($url, $payload, $key)->assertOk()->json();
        $this->postJson($url, $payload, $key)->assertOk()->assertExactJson($result);
    }

    public function test_warehouse_and_personal_grants_allow_complete_loads_and_cancel_without_stale_scans(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->withSession(['locale' => 'zh-CN']);
        [$url, $payload, $shipment, $item] = $this->shipmentCommand('scan', null);
        $warehouse = User::factory()->create()->assignRole(Role::findOrCreate('Warehouse Manager', 'web'));
        $personal = User::factory()->create()->givePermissionTo(Execution::SHIP);
        foreach ([$warehouse, $personal] as $actor) {
            $this->assertTrue($actor->can('viewAny', Shipment::class));
            foreach (['view', 'load', 'confirm', 'cancel'] as $ability) {
                $this->assertTrue($actor->can($ability, $shipment));
            }
            $this->assertFalse($actor->can('confirmShort', $shipment));
        }
        $warehouse->givePermissionTo(Execution::SHIP);
        $this->actingAs($warehouse);
        $other = Pallet::factory()->closed()->create(['pallet_no' => 'PL-OFF', 'quality_status' => Pallet::QUALITY_PASS]);
        $item->pallet->update(['quality_status' => Pallet::QUALITY_FAIL]);
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        foreach ([
            ['no-such-box', 'unknown', '未识别到托盘或箱 NO-SUCH-BOX。'],
            [strtolower($other->pallet_no), 'unexpected', 'PL-OFF 不在本发运单上。'],
            [$payload['code'], 'blocked', '托盘 '.$payload['code'].' 质检不合格。'],
        ] as [$code, $verdict, $message]) {
            $this->postJson($url, ['code' => $code], $key())->assertOk()
                ->assertJsonPath('data.scan.result', $verdict)->assertJsonPath('data.scan.message', $message)
                ->assertJsonPath('data.status', 'planned')->assertJsonPath('data.totals.loaded', 0);
            $this->assertNull($shipment->refresh()->started_at);
        }
        $item->pallet->update(['quality_status' => Pallet::QUALITY_PASS]);
        $this->postJson($url, ['code' => strtolower($payload['code'])], $key())->assertOk()
            ->assertJsonPath('data.status', 'loading')->assertJsonPath('data.scan.message', $payload['code'].' 已装车。');
        $this->postJson($url, $payload, $key())->assertOk()->assertJsonPath('data.scan.result', 'duplicate');
        $this->assertSame($warehouse->id, $item->refresh()->loaded_by_id);
        $cancel = dirname($url).'/cancel';
        $operation = $key();
        $result = $this->actingAs($personal)->postJson($cancel, [], $operation)->assertOk()
            ->assertJsonPath('data.totals.loaded', 0)->assertJsonPath('data.can_cancel', false)->json();
        $this->postJson($cancel, [], $operation)->assertOk()->assertExactJson($result);
        $this->assertDatabaseHas('shipment_items', ['id' => $item->id, 'loaded_at' => null, 'loaded_by_id' => null]);
        $this->assertDatabaseCount('shipment_scans', 5);
        $this->assertFalse($personal->can('cancel', Shipment::factory()->confirmed()->create()));
    }

    public function test_units_linked_only_by_carton_are_counted_once_and_scrap_blocks_both_scans_and_confirmation(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->givePermissionTo(Execution::SHIP));
        [$url, $payload, $shipment, $item] = $this->shipmentCommand('scan', null);
        $carton = UnitCarton::factory()->closed()->create(['pallet_id' => $item->pallet_id, 'carton_no' => 'BOX-MIXED']);
        $unit = SerialUnit::factory()->create(['carton_id' => $carton->id, 'pallet_id' => null]);
        SerialUnit::factory()->create(['carton_id' => $carton->id, 'pallet_id' => $item->pallet_id]);
        $this->getJson(dirname($url))->assertOk()->assertJsonPath('data.items.0.unit_count', 2);
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $unit->update(['status' => SerialUnit::STATUS_SCRAPPED]);
        foreach ([$payload['code'], 'box-mixed'] as $code) {
            $this->postJson($url, ['code' => $code], $key())->assertOk()
                ->assertJsonPath('data.scan.result', 'blocked')->assertJsonPath('data.status', 'planned');
        }
        $unit->update(['status' => SerialUnit::STATUS_COMPLETED]);
        $this->postJson($url, $payload, $key())->assertOk()->assertJsonPath('data.scan.result', 'loaded');
        $unit->update(['status' => SerialUnit::STATUS_SCRAPPED]);
        $this->postJson(dirname($url).'/confirm', [], $key())->assertUnprocessable()->assertJsonValidationErrors('shipment');
        $this->assertNull($shipment->refresh()->confirmed_at);
    }

    private function shipmentCommand(string $command, ?int $tenantId): array
    {
        $shipment = Shipment::factory()->create(['tenant_id' => $tenantId]);
        $pallet = Pallet::factory()->closed()->create(['tenant_id' => $tenantId, 'quality_status' => Pallet::QUALITY_PASS]);
        $item = ShipmentItem::factory()->for($shipment)->forPallet($pallet)->create([
            'loaded_at' => in_array($command, ['unload', 'confirm'], true) ? now() : null,
        ]);
        $suffix = $command === 'unload' ? "items/{$item->id}/unload" : $command;

        return ["/api/mes/v1/shipping/shipments/{$shipment->id}/{$suffix}", $command === 'scan' ? ['code' => $pallet->pallet_no] : [], $shipment, $item];
    }

    private function recordLegacyReceipt(string $url, array $payload, User $actor, array $data = []): array
    {
        $key = (string) Str::uuid();
        $request = Request::create($url, 'POST', $payload, server: ['HTTP_IDEMPOTENCY_KEY' => $key]);
        $request->setUserResolver(fn () => $actor);
        app(ExecutionReceipt::class)->handle($request, fn () => response()->json(['ok' => true, 'data' => $data]));

        return ['Idempotency-Key' => $key];
    }
}
