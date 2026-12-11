<?php

namespace App\Support;

use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class WorkbenchPermissions
{
    public const ALL = [
        ...Execution::GRANTS,
        'create work orders', 'edit work orders', 'view work orders',
        InspectionPermissions::RECEIVE, InspectionPermissions::CLOSE_RECEIVING,
        'tab:warehouse', 'warehouse.issue', 'warehouse.inventory',
        ...InspectionPermissions::ALL,
    ];

    public static function selectedRoles(User $actor, User $target, string $type, array $data, array $packRoles = []): ?Collection
    {
        $ids = $data['role_ids'] ?? null;
        $names = $data['roles'] ?? (array_key_exists('role', $data) ? array_filter([$data['role']]) : null);
        $roles = Role::where('guard_name', 'web');
        if ($type === 'workstation') {
            $operator = (clone $roles)->where('name', 'Operator')->firstOrFail();
            abort_unless(AccountRights::mayAssignRole($actor, $operator->name, $target), 403);
            if (($ids !== null && array_map('intval', $ids) !== [$operator->id]) || ($names !== null && array_values($names) !== ['Operator'])) {
                throw ValidationException::withMessages(['roles' => '工位账号必须使用操作员角色。']);
            }

            return collect([$operator]);
        }
        if ($ids === null && $names === null && $packRoles === []) {
            if ($target->exists && $target->hasRole(ShippedUnitTrace::ROLE) && $target->roles->count() > 1) {
                throw ValidationException::withMessages(['roles' => '售后账号必须单独使用售后角色。']);
            }

            return null;
        }
        if ($ids === null) {
            $names ??= $target->exists ? $target->getRoleNames()->all() : [];
            $names = array_values(array_unique([...$names, ...$packRoles]));
            $selected = $roles->whereIn('name', $names)->get();
            abort_unless($selected->count() === count($names), 404);
        } else {
            $selected = (clone $roles)->whereKey($ids)->get();
            abort_unless($selected->count() === count($ids), 404);
            if ($packRoles !== []) {
                $fromPacks = $roles->whereIn('name', $packRoles)->get();
                abort_unless($fromPacks->count() === count($packRoles), 404);
                $selected = $selected->merge($fromPacks);
            }
        }
        abort_unless($selected->every(fn (Role $role) => AccountRights::mayAssignRole($actor, $role->name, $target)), 403);
        if ($selected->count() > 1 && $selected->contains('name', ShippedUnitTrace::ROLE)) {
            throw ValidationException::withMessages(['roles' => '售后账号必须单独使用售后角色。']);
        }

        return $selected;
    }

    public static function syncGrants(
        User $actor,
        User $target,
        ?array $grants,
        string $field = 'workbench_permissions',
        array $managedPermissions = self::ALL,
    ): void {
        if ($target->hasRole(ShippedUnitTrace::ROLE)) {
            if ($grants) {
                throw ValidationException::withMessages([$field => '售后账号不能持有内部工作台权限。']);
            }
            $target->syncPermissions($target->getDirectPermissions()->where('name', ShippedUnitTrace::PERMISSION));

            return;
        }
        if ($grants === null) {
            return;
        }

        $managed = $target->getDirectPermissions()->whereIn('name', $managedPermissions)->pluck('name');
        foreach ($grants as $grant) {
            abort_unless(AccountRights::mayGrant($actor, $grant, $target), 403);
        }
        foreach ($managed->diff($grants) as $removed) {
            $target->revokePermissionTo($removed);
        }
        foreach (array_diff($grants, $managed->all()) as $grant) {
            $target->givePermissionTo(Permission::findOrCreate($grant, 'web'));
        }
    }
}
