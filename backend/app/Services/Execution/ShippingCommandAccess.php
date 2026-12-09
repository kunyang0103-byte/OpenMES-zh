<?php

namespace App\Services\Execution;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Models\Workstation;
use Illuminate\Support\Facades\Gate;

class ShippingCommandAccess
{
    public static function shipment(User $actor, int $id, string $ability): Shipment
    {
        Execution::authorize($actor, Execution::SHIP);
        $shipment = Shipment::where('tenant_id', $actor->tenant_id)->findOrFail($id);
        Gate::forUser($actor)->authorize($ability, $shipment);
        app(SalesDispatchService::class)->authorizeShipmentOrders($shipment, $actor);

        return $shipment;
    }

    public static function item(Shipment $shipment, int $id): ShipmentItem
    {
        return $shipment->items()->where('tenant_id', $shipment->tenant_id)->findOrFail($id);
    }

    public static function station(User $actor, ?int $requested, ?int $selected): ?int
    {
        $id = $requested ?? $selected ?? $actor->workstation_id;
        if ($id) {
            Workstation::active()->whereHas('line', fn ($line) => $line->where('tenant_id', $actor->tenant_id))->findOrFail($id);
        }

        return $id;
    }
}
