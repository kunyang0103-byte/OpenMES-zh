<?php

namespace App\Services\Execution;

use App\Models\AuditLog;
use App\Models\Line;
use App\Models\User;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class PersonnelCapabilities
{
    public function craftsList(User $actor): Collection
    {
        return $this->craftsWithCounts($actor)->orderBy('c.name')->orderBy('c.id')->get()
            ->map($this->craftItem(...));
    }

    public function seedCraftPresets(User $actor): array
    {
        $presets = [
            '电装接线' => '强电/配电柜与核心电气线束接线作业',
            '氩弧焊' => '不锈钢管路与特种结构焊接作业',
            '气密氦检' => '管路保压、气密与氦质谱检漏作业',
            '耐压测试' => '电气绝缘、耐压及通电功能测试作业',
        ];

        return DB::transaction(function () use ($actor, $presets) {
            $created = $skipped = [];
            foreach ($presets as $name => $description) {
                $inserted = DB::table('execution_crafts')->insertOrIgnore([
                    'tenant_key' => $actor->tenant_id ?? 0, 'name' => $name, 'description' => $description,
                    'created_by' => $actor->id, 'created_at' => now(),
                ]);
                if ($inserted) {
                    $created[] = $name;
                } else {
                    $skipped[] = $name;
                }
            }

            $items = $this->craftsList($actor);
            foreach ($items->whereInStrict('name', $created) as $item) {
                $this->auditCraft($actor, $item->id, 'created', null, ['name' => $item->name, 'description' => $item->description]);
            }

            return ['created' => $created, 'skipped' => $skipped, 'items' => $items];
        }, 3);
    }

    public function createCraft(User $actor, string $name, ?string $description = null): object
    {
        $data = $this->namedItem($name, $description);

        try {
            return DB::transaction(function () use ($actor, $data) {
                $id = DB::table('execution_crafts')->insertGetId($data + [
                    'tenant_key' => $actor->tenant_id ?? 0,
                    'created_by' => $actor->id,
                    'created_at' => now(),
                ]);
                $this->auditCraft($actor, $id, 'created', null, $data);

                return $this->craftItem($this->craftsWithCounts($actor)->where('c.id', $id)->firstOrFail());
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => '该特殊技能名称已存在。']);
        }
    }

    public function updateCraft(User $actor, int $id, array $data): object
    {
        try {
            return DB::transaction(function () use ($actor, $id, $data) {
                $craft = $this->craftQuery($actor)->where('id', $id);
                $existing = (clone $craft)->lockForUpdate()->firstOrFail(['name', 'description']);
                $values = $this->namedItem(
                    $data['name'] ?? $existing->name,
                    array_key_exists('description', $data) ? $data['description'] : $existing->description,
                );
                $changes = array_intersect_key($values, $data);
                $before = (array) $existing;
                $after = array_replace($before, $changes);
                if ($after !== $before) {
                    $craft->update($changes);
                    $this->auditCraft($actor, $id, 'updated', $before, $after);
                }

                return $this->craftItem($this->craftsWithCounts($actor)->where('c.id', $id)->firstOrFail());
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => '该特殊技能名称已存在。']);
        }
    }

    public function deleteCraft(User $actor, int $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            $craft = $this->craftQuery($actor)->where('id', $id);
            $existing = (clone $craft)->lockForUpdate()->firstOrFail(['name', 'description']);
            $assignments = DB::table('execution_user_crafts')->where('tenant_key', $actor->tenant_id ?? 0)->where('craft_id', $id);
            $trashedUsers = User::onlyTrashed()->where('tenant_id', $actor->tenant_id)->select('id');
            if ((clone $assignments)->whereNotIn('user_id', $trashedUsers)->exists()) {
                throw ValidationException::withMessages(['craft' => '已有人员持有该特殊技能，请先由主管或管理员解除人员分配。']);
            }
            if (DB::table('execution_capability_pack_crafts')->where('craft_id', $id)->exists()) {
                throw ValidationException::withMessages(['craft' => '岗位能力包仍包含该特殊技能，请先解除引用。']);
            }
            if (DB::table('execution_qualification_crafts')->where('craft_id', $id)->exists()) {
                throw ValidationException::withMessages(['craft' => '工位资质仍引用该特殊技能，请先解除引用。']);
            }
            if ($this->usedInRoutes($actor, $id) || $this->usedInStandardActions($actor, $id)) {
                throw ValidationException::withMessages(['craft' => '工艺路线或标准动作仍引用该特殊技能，无法删除。']);
            }
            if ($this->usedInOperationTemplates($actor, $id)) {
                throw ValidationException::withMessages(['craft' => '工序模板仍引用该特殊技能，无法删除。']);
            }
            if ($this->usedInReleases($actor, $id)) {
                throw ValidationException::withMessages(['craft' => '已下达工单的工艺快照仍引用该特殊技能，无法删除。']);
            }

            $assignments->whereIn('user_id', $trashedUsers)->delete();
            $craft->delete();
            $this->auditCraft($actor, $id, 'deleted', (array) $existing, null);
        }, 3);
    }

    public function userCraftsIndex(User $actor, array $filters = []): array
    {
        $people = $this->people($actor)->orderBy('name')->orderBy('id');
        $lines = Line::where('tenant_id', $actor->tenant_id)->orderBy('code')->orderBy('id');
        $items = (clone $people)->with([
            'lines' => fn ($query) => $query->where('lines.tenant_id', $actor->tenant_id)
                ->select('lines.id', 'lines.code', 'lines.name')->orderBy('lines.id'),
        ]);
        if (isset($filters['user_id'])) {
            (clone $people)->findOrFail($filters['user_id']);
            $items->whereKey($filters['user_id']);
        }
        if (isset($filters['line_id'])) {
            (clone $lines)->findOrFail($filters['line_id']);
            $items->whereHas('lines', fn ($query) => $query->where('lines.id', $filters['line_id']));
        }
        if (isset($filters['craft_id'])) {
            $this->craftQuery($actor)->where('id', $filters['craft_id'])->firstOrFail();
            $items->whereIn('id', DB::table('execution_user_crafts')
                ->where('tenant_key', $actor->tenant_id ?? 0)->where('craft_id', $filters['craft_id'])->select('user_id'));
        }
        if (isset($filters['q'])) {
            $needle = '%'.$filters['q'].'%';
            $items->where(fn ($query) => $query->whereLike('name', $needle)->orWhereLike('username', $needle));
        }

        $roster = $items->get(['id', 'name', 'username']);
        $craftsByUser = $this->craftsForUsers($actor, $roster->modelKeys());
        $crafts = StationCrafts::options($actor);

        return [
            'items' => $roster->map(fn (User $person) => [
                'user_name' => $person->name, 'username' => $person->username,
                'line_ids' => $person->lines->modelKeys(),
                'lines' => $person->lines->map(fn (Line $line) => $line->only('id', 'code', 'name')),
                ...$this->userCraftData($person->id, $craftsByUser->get($person->id, collect())),
            ]),
            'users' => $people->get(['id', 'name', 'username']),
            'lines' => $lines->get(['id', 'code', 'name']),
            'crafts' => $crafts,
            'packs' => $this->packItems($actor, activeOnly: true, craftsCatalog: $crafts)['items'],
        ];
    }

    public function craftsForUsers(User $actor, array $userIds): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        $tenant = $actor->tenant_id ?? 0;

        return DB::table('execution_user_crafts as u')
            ->join('execution_crafts as c', 'c.id', '=', 'u.craft_id')
            ->where(['u.tenant_key' => $tenant, 'c.tenant_key' => $tenant])->whereIn('u.user_id', $userIds)
            ->orderBy('c.id')->get(['u.user_id', 'c.id', 'c.name'])
            ->groupBy('user_id')->map(fn (Collection $rows) => $rows->map($this->craftOption(...)));
    }

    public function syncUserCrafts(User $actor, User $person, array $craftIds): array
    {
        abort_unless($person->tenant_id === $actor->tenant_id, 404);

        return DB::transaction(function () use ($actor, $person, $craftIds) {
            $person = User::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($person->id);
            $this->requirePersonalAccount($person);
            $this->lockCrafts($actor, $craftIds);
            $this->writeLockedUserCrafts($actor, $person, $craftIds, 'replace');

            return $this->userCraftData($person->id, $this->craftsForUsers($actor, [$person->id])->get($person->id, collect()));
        }, 3);
    }

    public function batchSyncUserCrafts(User $actor, array $userIds, string $mode, array $craftIds = [], array $packIds = []): array
    {
        if (! in_array($mode, ['add', 'replace', 'remove'], true)) {
            throw ValidationException::withMessages(['mode' => '请选择添加、替换或移除。']);
        }

        return DB::transaction(function () use ($actor, $userIds, $mode, $craftIds, $packIds) {
            $people = User::where('tenant_id', $actor->tenant_id)->whereKey($userIds)->orderBy('id')->lockForUpdate()->get();
            abort_unless($people->count() === count($userIds), 404);
            foreach ($people as $person) {
                $this->requirePersonalAccount($person, 'user_ids');
            }

            $craftIds = array_values(array_unique([...$craftIds, ...$this->resolvePacksForUser($actor, $packIds)['craft_ids']]));
            if ($mode !== 'replace' && $craftIds === []) {
                throw ValidationException::withMessages(['craft_ids' => '请选择至少一项小能力或岗位能力包。']);
            }
            $this->lockCrafts($actor, $craftIds);
            foreach ($people as $person) {
                $this->writeLockedUserCrafts($actor, $person, $craftIds, $mode);
            }

            $craftsByUser = $this->craftsForUsers($actor, $people->modelKeys());

            return [
                'updated_count' => $people->count(),
                'items' => $people->map(fn (User $person) => $this->userCraftData($person->id, $craftsByUser->get($person->id, collect()))),
            ];
        }, 3);
    }

    public function packsIndex(User $actor, bool $activeOnly = false): array
    {
        return $this->packItems($actor, $activeOnly);
    }

    private function packItems(User $actor, bool $activeOnly = false, ?Collection $craftsCatalog = null): array
    {
        $packs = $this->packQuery($actor)->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('name')->orderBy('id')->get();
        $roles = $this->webRoles()->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $roleIds = $roles->pluck('id', 'name');
        $craftsByPack = $this->packCrafts($actor, $packs->pluck('id')->all());

        return [
            'items' => $packs->map(fn (object $pack) => $this->packItem($pack, $roleIds, $craftsByPack->get($pack->id, collect()))),
            'roles' => $roles,
            'crafts' => $craftsCatalog ?? StationCrafts::options($actor),
        ];
    }

    public function savePack(User $actor, ?int $packId, array $data): array
    {
        try {
            return DB::transaction(function () use ($actor, $packId, $data) {
                $packs = $this->packQuery($actor);
                $existing = $packId === null ? null : (clone $packs)->where('id', $packId)->lockForUpdate()->firstOrFail();
                $details = $this->namedItem(
                    $data['name'] ?? $existing?->name ?? '',
                    array_key_exists('description', $data) ? $data['description'] : $existing?->description,
                );
                $roles = $this->packRoles($data, $existing);
                $grants = $data['execution_grants'] ?? $this->decodeJson($existing?->execution_grants);
                if (array_diff($grants, Execution::GRANTS) !== []) {
                    throw ValidationException::withMessages(['execution_grants' => '请选择有效的执行权限。']);
                }
                if (isset($data['craft_ids'])) {
                    $this->lockCrafts($actor, $data['craft_ids']);
                }

                $values = $details + [
                    'role_names' => Execution::json($roles->pluck('name')->all()),
                    'execution_grants' => Execution::json(array_values(array_unique($grants))),
                    'is_active' => (bool) ($data['is_active'] ?? $existing?->is_active ?? true),
                    'updated_at' => now(),
                ];
                if ($existing === null) {
                    $packId = $packs->insertGetId($values + [
                        'tenant_key' => $actor->tenant_id ?? 0, 'created_by' => $actor->id, 'created_at' => now(),
                    ]);
                } else {
                    (clone $packs)->where('id', $packId)->update($values + ['updated_by' => $actor->id]);
                }
                if (isset($data['craft_ids'])) {
                    DB::table('execution_capability_pack_crafts')->where('pack_id', $packId)->delete();
                    DB::table('execution_capability_pack_crafts')->insert(array_map(
                        fn ($id) => ['pack_id' => $packId, 'craft_id' => (int) $id], array_unique($data['craft_ids']),
                    ));
                }

                return $this->packItem($packs->where('id', $packId)->firstOrFail(),
                    $roles->pluck('id', 'name'), $this->packCrafts($actor, [$packId])->get($packId, collect()));
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => '该岗位能力包名称已存在。']);
        }
    }

    public function deletePack(User $actor, int $packId): void
    {
        DB::transaction(function () use ($actor, $packId) {
            $pack = $this->packQuery($actor)->where('id', $packId);
            (clone $pack)->lockForUpdate()->firstOrFail();
            $pack->delete();
        }, 3);
    }

    public function resolvePacksForUser(User $actor, array $packIds): array
    {
        if ($packIds === []) {
            return ['role_names' => [], 'execution_grants' => [], 'craft_ids' => []];
        }

        $packIds = array_values(array_unique($packIds));
        $packs = $this->packQuery($actor)->whereIn('id', $packIds)->where('is_active', true)
            ->orderBy('id')->lockForUpdate()->get();
        if ($packs->count() !== count($packIds)) {
            throw ValidationException::withMessages(['capability_pack_ids' => '请选择本组织内已启用的岗位能力包。']);
        }

        return [
            'role_names' => $packs->flatMap(fn (object $pack) => $this->decodeJson($pack->role_names))->unique()->values()->all(),
            'execution_grants' => $packs->flatMap(fn (object $pack) => $this->decodeJson($pack->execution_grants))->unique()->values()->all(),
            'craft_ids' => $this->packCrafts($actor, $packIds)->collapse()->pluck('id')->unique()->sort()->values()->all(),
        ];
    }

    private function auditCraft(User $actor, int $id, string $action, ?array $before, ?array $after): void
    {
        AuditLog::create([
            'tenant_id' => $actor->tenant_id, 'user_id' => $actor->id,
            'entity_type' => 'execution_craft', 'entity_id' => $id, 'action' => $action,
            'before_state' => $before, 'after_state' => $after,
        ]);
    }

    private function craftQuery(User $actor): Builder
    {
        return DB::table('execution_crafts')->where('tenant_key', $actor->tenant_id ?? 0);
    }

    private function craftsWithCounts(User $actor): Builder
    {
        $tenant = $actor->tenant_id ?? 0;
        $users = DB::table('execution_user_crafts as u')->where('u.tenant_key', $tenant)
            ->whereIn('u.user_id', $this->people($actor)->select('users.id'))
            ->selectRaw('u.craft_id, COUNT(*) as user_count')->groupBy('u.craft_id');
        $packs = DB::table('execution_capability_pack_crafts as p')
            ->whereIn('p.pack_id', $this->packQuery($actor)->select('id'))
            ->selectRaw('p.craft_id, COUNT(*) as pack_count')->groupBy('p.craft_id');

        return DB::table('execution_crafts as c')->where('c.tenant_key', $tenant)
            ->leftJoinSub($users, 'users_per_craft', 'users_per_craft.craft_id', '=', 'c.id')
            ->leftJoinSub($packs, 'packs_per_craft', 'packs_per_craft.craft_id', '=', 'c.id')
            ->select(['c.id', 'c.name', 'c.description', 'c.created_at', 'users_per_craft.user_count', 'packs_per_craft.pack_count']);
    }

    private function craftItem(object $craft): object
    {
        $craft->id = (int) $craft->id;
        $craft->user_count = (int) $craft->user_count;
        $craft->pack_count = (int) $craft->pack_count;

        return $craft;
    }

    private function craftOption(object $craft): array
    {
        return ['id' => (int) $craft->id, 'name' => $craft->name];
    }

    private function people(User $actor): EloquentBuilder
    {
        return User::where('tenant_id', $actor->tenant_id)->where('account_type', 'user');
    }

    private function requirePersonalAccount(User $person, string $field = 'user_id'): void
    {
        if ($person->isWorkstationAccount()) {
            throw ValidationException::withMessages([$field => '请选择个人账号，工位账号不能持有个人小能力。']);
        }
    }

    private function userCraftData(int $userId, Collection $crafts): array
    {
        return ['user_id' => $userId, 'craft_ids' => $crafts->pluck('id')->all(), 'crafts' => $crafts->all()];
    }

    private function lockCrafts(User $actor, array $craftIds): void
    {
        $craftIds = array_unique(array_map('intval', $craftIds));
        if (count($this->lockedCraftIds($actor, $craftIds)) !== count($craftIds)) {
            throw ValidationException::withMessages(['craft_ids' => '请选择本组织内的小能力。']);
        }
    }

    public function lockedCraftIds(User $actor, array $craftIds): array
    {
        return $this->craftQuery($actor)->whereIntegerInRaw('id', $craftIds)->orderBy('id')->lockForUpdate()->pluck('id')->all();
    }

    /** The caller holds the user and craft row locks for this tenant. */
    public function writeLockedUserCrafts(User $actor, User $person, array $craftIds, string $mode): void
    {
        abort_unless($person->tenant_id === $actor->tenant_id, 404);
        $key = ['tenant_key' => $actor->tenant_id ?? 0, 'user_id' => $person->id];
        $assignments = DB::table('execution_user_crafts')->where($key);
        if ($mode === 'remove') {
            $assignments->whereIn('craft_id', $craftIds)->delete();

            return;
        }

        if ($mode === 'replace') {
            (clone $assignments)->whereNotIn('craft_id', $craftIds)->delete();
        }
        $new = array_diff($craftIds, $assignments->pluck('craft_id')->all());
        $now = now();
        DB::table('execution_user_crafts')->insert(array_map(
            fn ($id) => $key + ['craft_id' => (int) $id, 'assigned_by' => $actor->id, 'created_at' => $now], array_unique($new),
        ));
    }

    private function packQuery(User $actor): Builder
    {
        return DB::table('execution_capability_packs')->where('tenant_key', $actor->tenant_id ?? 0);
    }

    private function webRoles(): EloquentBuilder
    {
        return Role::where('guard_name', 'web');
    }

    private function packRoles(array $data, ?object $existing): Collection
    {
        $field = isset($data['role_ids']) ? 'role_ids' : 'role_names';
        $values = array_values(array_unique($data[$field] ?? $this->decodeJson($existing?->role_names)));
        $roles = $this->webRoles()->whereIn($field === 'role_ids' ? 'id' : 'name', $values)
            ->orderBy('name')->get(['id', 'name']);
        if ($roles->count() !== count($values)) {
            abort_if($field === 'role_ids', 404);
            throw ValidationException::withMessages([$field => '请选择有效的角色。']);
        }
        if ($roles->contains('name', 'Admin')) {
            throw ValidationException::withMessages([$field => '岗位能力包不能包含系统管理员角色。']);
        }
        if ($roles->count() > 1 && $roles->contains('name', ShippedUnitTrace::ROLE)) {
            throw ValidationException::withMessages([$field => '售后角色不能与其他角色组合在能力包中。']);
        }

        return $roles;
    }

    private function packCrafts(User $actor, array $packIds): Collection
    {
        if ($packIds === []) {
            return collect();
        }

        return DB::table('execution_capability_pack_crafts as p')
            ->join('execution_crafts as c', 'c.id', '=', 'p.craft_id')
            ->where('c.tenant_key', $actor->tenant_id ?? 0)->whereIn('p.pack_id', $packIds)
            ->orderBy('c.id')->get(['p.pack_id', 'c.id', 'c.name'])
            ->groupBy('pack_id')->map(fn (Collection $rows) => $rows->map($this->craftOption(...)));
    }

    private function packItem(object $pack, Collection $roleIds, Collection $crafts): array
    {
        $roleNames = $this->decodeJson($pack->role_names);

        return [
            'id' => (int) $pack->id, 'name' => $pack->name, 'description' => $pack->description, 'is_active' => (bool) $pack->is_active,
            'role_ids' => $roleIds->only($roleNames)->values()->all(),
            'role_names' => $roleNames, 'execution_grants' => $this->decodeJson($pack->execution_grants),
            'craft_ids' => $crafts->pluck('id')->all(), 'crafts' => $crafts->all(),
        ];
    }

    private function namedItem(string $name, ?string $description): array
    {
        $name = Str::trim($name);
        $description = Str::trim($description ?? '');
        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessages(['name' => '请填写名称，长度不能超过 100 个字符。']);
        }
        if (mb_strlen($description) > 255) {
            throw ValidationException::withMessages(['description' => '说明不能超过 255 个字符。']);
        }

        return ['name' => $name, 'description' => $description === '' ? null : $description];
    }

    private function decodeJson(?string $json): array
    {
        return json_decode($json ?? '[]', true, 512, JSON_THROW_ON_ERROR) ?? [];
    }

    private function usedInRoutes(User $actor, int $craftId): bool
    {
        $routes = DB::table('execution_route_versions as r')
            ->join('product_revisions as v', 'v.id', '=', 'r.product_revision_id')
            ->join('product_types as p', 'p.id', '=', 'v.product_type_id')
            ->where('p.tenant_id', $actor->tenant_id)->select(['r.id', 'r.definition', 'r.frozen']);

        foreach ($routes->lazyById(500, 'r.id', 'id') as $row) {
            if ($this->planReferencesCraft($row->definition, $craftId) || $this->planReferencesCraft($row->frozen, $craftId)) {
                return true;
            }
        }

        return false;
    }

    private function usedInStandardActions(User $actor, int $craftId): bool
    {
        $actions = DB::table('execution_action_versions as v')
            ->join('process_segments as s', 's.id', '=', 'v.process_segment_id')
            ->where('s.tenant_id', $actor->tenant_id)->select(['v.id', 'v.definition']);

        foreach ($actions->lazyById(500, 'v.id', 'id') as $row) {
            $parameters = $this->decodeJson($row->definition)['parameters'] ?? [];
            if ((int) ($parameters['craft_id'] ?? 0) === $craftId || (int) ($parameters['mutual_craft'] ?? 0) === $craftId) {
                return true;
            }
        }

        return false;
    }

    private function usedInOperationTemplates(User $actor, int $craftId): bool
    {
        $templates = DB::table('execution_operation_templates')
            ->where('tenant_id', $actor->tenant_id)->select(['id', 'definition']);

        foreach ($templates->lazyById(500) as $row) {
            if ($this->stepReferencesCraft($this->decodeJson($row->definition), $craftId)) {
                return true;
            }
        }

        return false;
    }

    private function usedInReleases(User $actor, int $craftId): bool
    {
        $releases = DB::table('execution_releases as r')
            ->join('work_orders as o', 'o.id', '=', 'r.work_order_id')
            ->where('o.tenant_id', $actor->tenant_id)->select(['r.id', 'r.plan']);

        foreach ($releases->lazyById(500, 'r.id', 'id') as $row) {
            if ($this->planReferencesCraft($row->plan, $craftId)) {
                return true;
            }
        }

        return false;
    }

    private function planReferencesCraft(?string $json, int $craftId): bool
    {
        foreach ($this->decodeJson($json)['steps'] ?? [] as $step) {
            if ($this->stepReferencesCraft($step, $craftId)) {
                return true;
            }
        }

        return false;
    }

    private function stepReferencesCraft(array $step, int $craftId): bool
    {
        if ((int) ($step['craft_id'] ?? 0) === $craftId) {
            return true;
        }
        foreach ($step['actions'] ?? [] as $action) {
            if ((int) ($action['parameters']['mutual_craft'] ?? 0) === $craftId) {
                return true;
            }
        }

        return false;
    }
}
