<?php

namespace App\Services\Execution;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Models\Workstation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ShippingCommandAccess
{
    public static function authorizeCommand(Request $request): void
    {
        if ($request->routeIs('mes-execution.shipment-create')) {
            $actor = $request->user();
            Execution::authorize($actor, Execution::SHIP);
            Gate::forUser($actor)->authorize('viewAny', Shipment::class);
        } elseif ($request->routeIs('mes-execution.shipment-confirm', 'mes-execution.shipment-cancel',
            'mes-execution.shipment-scan', 'mes-execution.shipment-unload', 'mes-execution.shipment-logistics')) {
            self::shipmentForCommand($request, (int) $request->route('shipment'));
        }
    }

    public static function shipmentForCommand(Request $request, int $id): Shipment
    {
        $ability = match (true) {
            $request->routeIs('mes-execution.shipment-confirm') => 'confirm',
            $request->routeIs('mes-execution.shipment-cancel') => 'cancel',
            $request->routeIs('mes-execution.shipment-scan', 'mes-execution.shipment-unload', 'mes-execution.shipment-logistics') => 'load',
            default => abort(403),
        };

        if (! $request->attributes->has(Shipment::class)) {
            $actor = $request->user();
            $shipment = self::shipment($actor, $id, $ability);
            if ($ability === 'confirm' && $shipment->items()->whereNotNull('loaded_at')->exists()
                && $shipment->items()->whereNull('loaded_at')->exists()) {
                Gate::forUser($actor)->authorize('confirmShort', $shipment);
            }
            $request->attributes->set(Shipment::class, $shipment);
        }

        return $request->attributes->get(Shipment::class);
    }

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
