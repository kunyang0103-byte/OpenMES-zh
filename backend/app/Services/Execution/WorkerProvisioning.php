<?php

namespace App\Services\Execution;

use App\Models\Line;
use App\Models\User;
use App\Models\Worker;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\AccountRights;
use App\Support\WorkbenchPermissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;

class WorkerProvisioning
{
    public function __construct(private StationBadgeAccess $badges, private PersonnelCapabilities $capabilities) {}

    public function create(User $actor, array $data): Collection
    {
        $batch = array_key_exists('workers', $data);
        $rows = $data['workers'] ?? [$data];
        $defaults = Arr::except($data, ['workers']) + [
            'issue_badge' => true, 'can_operate_station' => true, 'can_material_sign' => false, 'craft_ids' => [],
        ];

        return DB::transaction(function () use ($actor, $batch, $rows, $defaults) {
            $lineIds = array_unique(array_merge($defaults['line_ids'], ...array_column($rows, 'line_ids')));
            $craftIds = array_unique(array_merge($defaults['craft_ids'], ...array_column($rows, 'craft_ids')));
            $lines = array_fill_keys($this->lockedLineIds($actor, $lineIds), true);
            $crafts = array_fill_keys($this->capabilities->lockedCraftIds($actor, $craftIds), true);
            $this->validateAssignments($defaults, $lines, $crafts);
            $users = new Collection;
            foreach ($rows as $index => $row) {
                try {
                    if ($batch) {
                        $this->validateAssignments($row, $lines, $crafts);
                    }
                    $users->push($this->createWorker($actor, $row + $defaults));
                } catch (ValidationException $exception) {
                    if (! $batch) {
                        throw $exception;
                    }
                    $errors = [];
                    foreach ($exception->errors() as $field => $messages) {
                        $errors["workers.$index.$field"] = $messages;
                    }
                    throw ValidationException::withMessages($errors);
                }
            }

            return $users;
        }, 3);
    }

    private function validateAssignments(array $data, array $lines, array $crafts): void
    {
        foreach ($data['line_ids'] ?? [] as $id) {
            if (! isset($lines[(int) $id])) {
                throw ValidationException::withMessages(['line_ids' => '请选择本组织内已启用的产线。']);
            }
        }
        foreach ($data['craft_ids'] ?? [] as $id) {
            if (! isset($crafts[(int) $id])) {
                throw ValidationException::withMessages(['craft_ids' => '请选择本组织内的小能力。']);
            }
        }
    }

    private function createWorker(User $actor, array $data): User
    {
        if (! $data['can_operate_station'] && ! $data['can_material_sign']) {
            throw ValidationException::withMessages(['can_operate_station' => '请选择工位作业或物料签收。']);
        }

        $pin = ($data['clear_pin'] ?? false) ? null : ($data['pin'] ?? $data['default_pin'] ?? null);
        $worker = new Worker(['code' => $data['employee_code'], 'name' => $data['name'], 'is_active' => true]);
        try {
            $worker->forceFill(['tenant_id' => $actor->tenant_id])->save();
            $user = User::create([
                'tenant_id' => $actor->tenant_id, 'worker_id' => $worker->id, 'account_type' => 'user',
                'name' => $data['name'], 'username' => $data['employee_code'], 'email' => null,
                'pin' => $pin === null ? null : Hash::make($pin),
                'password' => Str::password(40), 'workbench_login_enabled' => false, 'force_password_change' => false,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['employee_code' => '该工号已被使用。']);
        }

        $user->syncRoles(['Operator']);
        $this->setBadgeUses($actor, $user, $data);
        $user->lines()->sync($data['line_ids']);
        $this->capabilities->writeLockedUserCrafts($actor, $user, $data['craft_ids'], 'replace');
        if ($data['issue_badge']) {
            $this->badges->assign($actor, $user->id, $data['badge_code'] ?? $data['employee_code']);
        }

        return $user;
    }

    public function update(User $actor, int $id, array $data): User
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $user = $this->lockTargets($actor, [$id])->first();
            if ($user->canLoginWorkbench() && filled($data['pin'] ?? null)) {
                throw ValidationException::withMessages(['pin' => '已开通工作台登录的账号请由本人前往「账号安全」设置签名 PIN。']);
            }
            if ($data['clear_pin'] ?? false) {
                $user->update(['pin' => null]);
            } elseif (isset($data['pin'])) {
                $user->update(['pin' => Hash::make($data['pin'])]);
            }
            if (isset($data['name'])) {
                $user->update(['name' => $data['name']]);
                $worker = $user->worker()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->first();
                $worker?->update(['name' => $data['name']]);
            }
            if (isset($data['line_ids'])) {
                if ($data['line_ids'] === []) {
                    throw ValidationException::withMessages(['line_ids' => '请选择至少一条产线。']);
                }
                $assigned = $user->lines()->where('lines.tenant_id', $actor->tenant_id)->pluck('lines.id')->all();
                $this->lockLines($actor, $data['line_ids'], assigned: $assigned);
                $this->updateLines($user, 'replace', $data['line_ids']);
            }
            if (isset($data['can_operate_station']) || isset($data['can_material_sign'])) {
                $this->setBadgeUses($actor, $user, $data);
            }
            if (isset($data['craft_ids'])) {
                $this->capabilities->syncUserCrafts($actor, $user, $data['craft_ids']);
            }

            return $user;
        }, 3);
    }

    private function setBadgeUses(User $actor, User $user, array $data): void
    {
        foreach (['can_operate_station' => Execution::OPERATE, 'can_material_sign' => Execution::MATERIAL_SIGN] as $field => $grant) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $assigned = $user->getDirectPermissions()->contains('name', $grant);
            if ($data[$field]) {
                if ($user->hasRole(ShippedUnitTrace::ROLE)) {
                    throw ValidationException::withMessages([$field => '售后账号不能持有内部工牌权限。']);
                }
                abort_unless(AccountRights::mayGrant($actor, $grant, $user), 403);
                $user->givePermissionTo(Permission::findOrCreate($grant, 'web'));
            } elseif ($assigned) {
                $user->revokePermissionTo($grant);
            }
            if (! $data[$field] && Execution::can($user, $grant)) {
                throw ValidationException::withMessages([$field => '该用途由账号角色授予，请先调整工作台角色。']);
            }
            if ($assigned !== (bool) $data[$field]) {
                $this->markCustomized($user);
            }
        }
        if (! Execution::can($user, Execution::OPERATE) && ! Execution::can($user, Execution::MATERIAL_SIGN)
            && ! Execution::can($user, Execution::QUALITY) && ! Execution::can($user, Execution::FINAL)) {
            throw ValidationException::withMessages(['can_operate_station' => '请至少保留一项工牌用途。']);
        }
    }

    public function batchUpdate(User $actor, array $data): Collection
    {
        return DB::transaction(function () use ($actor, $data) {
            $users = $this->lockTargets($actor, $data['user_ids']);
            if (isset($data['line_mode'])) {
                $ids = $data['line_ids'];
                if ($ids === [] && $data['line_mode'] !== 'replace') {
                    throw ValidationException::withMessages(['line_ids' => '请选择至少一条产线。']);
                }
                $this->lockLines($actor, $ids, activeOnly: $data['line_mode'] !== 'remove');
                foreach ($users as $user) {
                    $this->updateLines($user, $data['line_mode'], $ids);
                }
            }
            if (isset($data['craft_mode'])) {
                $this->capabilities->batchSyncUserCrafts($actor, $data['user_ids'], $data['craft_mode'], $data['craft_ids']);
            }

            return $users;
        }, 3);
    }

    private function updateLines(User $user, string $mode, array $ids): void
    {
        $changed = match ($mode) {
            'add' => array_filter($user->lines()->syncWithoutDetaching($ids)),
            'remove' => $user->lines()->detach($ids),
            'replace' => array_filter($user->lines()->sync($ids)),
        };
        if ($changed) {
            $this->markCustomized($user);
        }
    }

    private function markCustomized(User $user): void
    {
        if ($user->isAdUser() && ! $user->ad_rights_customized) {
            $user->update(['ad_rights_customized' => true, 'ad_matched_rule' => null]);
        }
    }

    private function lockLines(User $actor, array $ids, bool $activeOnly = true, array $assigned = []): void
    {
        if (count($this->lockedLineIds($actor, $ids, $activeOnly, $assigned)) !== count($ids)) {
            throw ValidationException::withMessages(['line_ids' => $activeOnly ? '请选择本组织内已启用的产线。' : '请选择本组织内的产线。']);
        }
    }

    private function lockedLineIds(User $actor, array $ids, bool $activeOnly = true, array $assigned = []): array
    {
        return Line::where('tenant_id', $actor->tenant_id)->whereKey($ids)
            ->when($activeOnly, fn ($lines) => $lines->where(fn ($line) => $line->where('is_active', true)->orWhereIn('id', $assigned)))
            ->orderBy('id')->lockForUpdate()->pluck('id')->all();
    }

    private function lockTargets(User $actor, array $ids): Collection
    {
        $users = User::where('tenant_id', $actor->tenant_id)->where('account_type', 'user')->whereKey($ids)
            ->orderBy('id')->lockForUpdate()->get()->load('roles');
        abort_if($users->count() !== count($ids) || $users->contains(fn (User $user) => $user->hasAnyRole(WorkerRoster::EXCLUDED_ROLES)), 404);

        return $users;
    }

    public function enableWorkbench(User $actor, int $id, array $data): User
    {
        try {
            return DB::transaction(function () use ($actor, $id, $data) {
                $user = $this->lockTargets($actor, [$id])->first();
                $roles = WorkbenchPermissions::selectedRoles($actor, $user, 'user', $data);
                if ($roles !== null) {
                    $user->syncRoles($roles);
                }
                WorkbenchPermissions::syncGrants($actor, $user, $data['workbench_permissions'] ?? null);
                $user->setRememberToken(null);
                $user->tokens()->delete();
                $user->update(Arr::only($data, ['email', 'password']) + [
                    'pin' => null, 'workbench_login_enabled' => true, 'force_password_change' => $data['force_password_change'] ?? true,
                ]);

                return $user;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => '该邮箱已被使用。']);
        }
    }
}
