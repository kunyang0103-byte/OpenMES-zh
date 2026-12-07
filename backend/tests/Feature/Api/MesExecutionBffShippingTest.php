<?php

namespace Tests\Feature\Api;

use App\Http\Requests\Api\Mes\Execution\ExecutionReceipt;
use App\Models\Pallet;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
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

        return ["/api/mes/v1/shipping/shipments/{$shipment->id}/{$suffix}", $command === 'scan' ? ['code' => $pallet->pallet_no] : []];
    }

    private function recordLegacyReceipt(string $url, array $payload, User $actor): array
    {
        $key = (string) Str::uuid();
        $request = Request::create($url, 'POST', $payload, server: ['HTTP_IDEMPOTENCY_KEY' => $key]);
        $request->setUserResolver(fn () => $actor);
        app(ExecutionReceipt::class)->handle($request, fn () => response()->json(['ok' => true, 'data' => []]));

        return ['Idempotency-Key' => $key];
    }
}
