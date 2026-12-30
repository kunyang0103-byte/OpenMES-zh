<?php

use App\Extension\Contracts\ScopeProvider;
use App\Models\Line;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\InspectionPermissions;
use App\Sync\ShapeRegistry;
use App\Sync\Shapes\WorkstationTypesShape;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('operator-line.{line}', function ($user, string $line) {
    if (! ctype_digit($line) || ! Line::whereKey($line)->exists()) {
        return false;
    }
    if ($user->hasAnyRole(['Admin', 'Supervisor'])) {
        return true;
    }

    return $user->hasRole('Operator') && (
        $user->lines()->whereKey($line)->exists()
        || (string) $user->workstation?->line_id === $line
    );
});

/**
 * Synced-collection channels (Reverb). Private channel per collection, namespaced
 * by tenant so a user only receives their own tenant's rows (tenantKey = the
 * user's tenant_id, or "g" for null — mirrors the null-safe TenantScope).
 *
 * This is the authorization for the read path: without it any authenticated
 * user would receive every tenant's row deltas.
 */
Broadcast::channel('col.{tenant}.{collection}', function ($user, string $tenant, string $collection) {
    if (! $user) {
        return false;
    }

    // "{tenant}@{partition}" is the same collection narrowed to one scope of a
    // scoping module (App\Extension\Contracts\ScopeProvider) — e.g. one plant.
    $partition = null;
    if (str_contains($tenant, '@')) {
        [$tenant, $partition] = explode('@', $tenant, 2);
        if (preg_match('/^[A-Za-z0-9_-]+$/', $partition) !== 1) {
            return false;
        }
    }

    // Same gate as the snapshot (CollectionController): the collection's own
    // access rule, so a user never gets live rows they can't load, or the reverse.
    $shape = app(ShapeRegistry::class)->find($collection);
    if ($shape === null || ! $shape->allows($user)) {
        return false;
    }

    // A tenant/plant delta contains every line. Only snapshots apply the per-user line filter.
    if (ShapeRegistry::requiresLineScope($shape, $user)) {
        return false;
    }

    $sharedWorkstationTypes = $tenant === 'g' && $shape instanceof WorkstationTypesShape;
    if ($tenant !== $shape->tenantChannel($user) && ! $sharedWorkstationTypes) {
        return false;
    }

    // Whether this user may hear this partition — or, with none, the whole
    // collection. A person confined to one plant must not be able to subscribe
    // to the unpartitioned channel and receive every plant's rows.
    return app(ScopeProvider::class)->allowsPartition($user, $collection, $partition);
});

/**
 * Live shift monitor — one private channel per workstation, carrying the nudge
 * that its shift changed (ShiftMonitorChanged).
 *
 * Same audience as the screen itself: the monitor is reachable by Admin and
 * Supervisor, so subscribing to a station's channel must be too. The nudge
 * carries no production data, but the snapshot it prompts does, and that fetch
 * is authorized separately by the route.
 */
Broadcast::channel('shift-monitor.{workstation}', function ($user, string $workstation) {
    if (! $user || ! ctype_digit($workstation)) {
        return false;
    }

    return $user->hasAnyRole(['Admin', 'Supervisor'])
        && Workstation::active()->onActiveLine($user->tenant_id)->whereKey($workstation)->exists();
});

Broadcast::channel('mes.tenant.{tenant}.{topic}', function ($user, string $tenant, string $topic): bool {
    if (! $user || $user->isWorkstationAccount() || $user->force_password_change || $user->hasRole(ShippedUnitTrace::ROLE)) {
        return false;
    }

    $expected = $user->tenant_id === null ? 'g' : (string) $user->tenant_id;
    if ($tenant !== $expected) {
        return false;
    }

    $supervises = $user->hasAnyRole(['Admin', 'Supervisor']) || Execution::can($user, Execution::SUPERVISE);

    return match ($topic) {
        'wallboard' => $supervises,
        'orders' => $supervises
            || $user->checkPermissionTo('view work orders')
            || $user->checkPermissionTo('create work orders')
            || $user->checkPermissionTo('edit work orders')
            || $user->checkPermissionTo('approve work order changes'),
        'quality' => $supervises
            || Execution::can($user, Execution::QUALITY)
            || Execution::can($user, Execution::FINAL)
            || $user->checkPermissionTo(InspectionPermissions::PERFORM)
            || $user->checkPermissionTo(InspectionPermissions::DISPOSITION),
        'maintenance' => $supervises
            || Execution::can($user, Execution::ENGINEER)
            || Execution::can($user, Execution::QUALITY)
            || $user->checkPermissionTo('manage system settings'),
        'terminal' => $supervises
            || $user->hasRole('Operator')
            || Execution::can($user, Execution::OPERATE)
            || Execution::can($user, Execution::MATERIAL_SIGN)
            || Execution::can($user, Execution::DEVICE),
        default => false,
    };
});
