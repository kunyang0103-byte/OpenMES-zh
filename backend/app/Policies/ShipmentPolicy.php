<?php

namespace App\Policies;

use App\Enums\ShipmentStatus;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Support\InspectionPermissions;

/**
 * Shipments (#400): supervisors plan and manage loads; the dock (operators)
 * scans, undoes and confirms a complete load. A short load is a supervisor's
 * decision.
 */
class ShipmentPolicy
{
    private const DOCK = ['Operator', 'Supervisor', 'Admin'];

    private const MANAGERS = ['Supervisor', 'Admin'];

    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(self::DOCK) || $this->canDispatch($user);
    }

    private function canDispatch(User $user): bool
    {
        return ! $user->isWorkstationAccount()
            && ($user->hasRole('Warehouse Manager') || Execution::can($user, Execution::SHIP));
    }

    public function view(User $user, Shipment $shipment): bool
    {
        return $user->tenant_id === $shipment->tenant_id && $this->viewAny($user);
    }

    public function viewIssueDocuments(User $user, Shipment $shipment): bool
    {
        return $user->tenant_id === $shipment->tenant_id
            && ($user->hasAnyRole(['Admin', 'Warehouse Manager'])
                || Execution::can($user, Execution::SHIP) || Execution::can($user, InspectionPermissions::RECEIVE));
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(self::MANAGERS);
    }

    public function update(User $user, Shipment $shipment): bool
    {
        return $user->hasAnyRole(self::MANAGERS);
    }

    public function delete(User $user, Shipment $shipment): bool
    {
        return $user->hasAnyRole(self::MANAGERS);
    }

    public function cancel(User $user, Shipment $shipment): bool
    {
        if ($user->tenant_id !== $shipment->tenant_id || $shipment->confirmed_at !== null
            || (! $user->hasAnyRole(self::MANAGERS) && ! $this->canDispatch($user))) {
            return false;
        }

        // ExecutionReceipt reauthorizes a cancellation before looking up its original receipt.
        // The service rechecks the locked shipment and refuses any new write on a cancelled load.
        return $shipment->isActive() || ($shipment->status === ShipmentStatus::Cancelled
            && request()->routeIs('mes-execution.shipment-cancel')
            && filled(request()->header('Idempotency-Key') ?? request()->input('operation')));
    }

    /** Scan onto the truck and undo a scan. */
    public function load(User $user, Shipment $shipment): bool
    {
        return $user->tenant_id === $shipment->tenant_id && $this->viewAny($user);
    }

    /** Confirm a complete load. */
    public function confirm(User $user, Shipment $shipment): bool
    {
        return $user->tenant_id === $shipment->tenant_id && $this->viewAny($user);
    }

    /** Confirm a load with units missing. */
    public function confirmShort(User $user, Shipment $shipment): bool
    {
        return $user->hasAnyRole(self::MANAGERS);
    }
}
