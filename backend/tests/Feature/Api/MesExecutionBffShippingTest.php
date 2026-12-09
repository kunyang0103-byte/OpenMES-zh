<?php

namespace Tests\Feature\Api;

use App\Http\Requests\Api\Mes\Execution\ExecutionReceipt;
use App\Models\Batch;
use App\Models\Line;
use App\Models\Pallet;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Tenant;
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
        $denied = User::factory()->create()->givePermissionTo(Execution::SHIP);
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

    public function test_create_and_short_confirm_policies_run_before_request_validation(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $operator = User::factory()->create()->assignRole('Operator')->givePermissionTo(Execution::SHIP);
        $supervisor = User::factory()->create()->assignRole('Supervisor')->givePermissionTo(Execution::SHIP);
        [$confirm, , $shipment] = $this->shipmentCommand('confirm', null);
        ShipmentItem::factory()->for($shipment)->create(['loaded_at' => null]);
        $create = '/api/mes/v1/shipping/shipments';
        $invalidKey = ['Idempotency-Key' => 'invalid-uuid'];
        $key = ['Idempotency-Key' => (string) Str::uuid()];

        $this->actingAs($operator);
        $this->postJson($create, [], $invalidKey)->assertForbidden();
        $this->postJson($create, [], $key)->assertForbidden();
        $this->postJson($confirm, ['short_reason' => []], $invalidKey)->assertForbidden();
        $this->postJson($confirm, ['short_reason' => []], $key)->assertForbidden();
        $this->assertDatabaseCount('station_operations', 0);

        $this->actingAs($supervisor);
        $this->postJson($create, [], $invalidKey)->assertUnprocessable()->assertJsonValidationErrors('operation');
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
