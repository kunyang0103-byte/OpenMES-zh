<?php

namespace App\Services\Execution;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StationCrafts
{
    public static function options(User $actor): Collection
    {
        return DB::table('execution_crafts')->where('tenant_key', $actor->tenant_id ?? 0)
            ->orderBy('name')->get(['id', 'name']);
    }

    public static function definition(User $actor, int $id): object
    {
        $craft = DB::table('execution_crafts')->where('tenant_key', $actor->tenant_id ?? 0)
            ->where('id', $id)->first(['id', 'name']);
        Execution::require($craft !== null, '请选择本组织内的作业工种。');

        return $craft;
    }

    public static function create(User $actor, string $name): void
    {
        Execution::authorize($actor, Execution::SUPERVISE);
        $name = trim($name);
        Execution::require($name !== '', '请填写作业工种名称。');
        $created = DB::table('execution_crafts')->insertOrIgnore([
            'tenant_key' => $actor->tenant_id ?? 0, 'name' => $name,
            'created_by' => $actor->id, 'created_at' => now(),
        ]);
        Execution::require($created === 1, '该作业工种已存在。');
    }

    public static function replace(User $actor, int $qualificationId, array $craftIds): void
    {
        Execution::authorize($actor, Execution::SUPERVISE);
        $craftIds = array_map('intval', $craftIds);
        $valid = DB::table('execution_crafts')->where('tenant_key', $actor->tenant_id ?? 0)
            ->whereIn('id', $craftIds)->count();
        Execution::require($valid === count($craftIds), '请选择本组织内的作业工种。');
        DB::transaction(function () use ($actor, $qualificationId, $craftIds) {
            $qualification = DB::table('execution_qualifications')->where('id', $qualificationId)
                ->whereIn('user_id', User::where('tenant_id', $actor->tenant_id)
                    ->where('account_type', '!=', 'workstation')->select('id'))
                ->whereExists(fn (Builder $query) => $query->from('workstations as w')
                    ->join('lines as l', 'l.id', '=', 'w.line_id')
                    ->whereColumn('w.id', 'execution_qualifications.workstation_id')->where('l.tenant_id', $actor->tenant_id))
                ->lockForUpdate()->firstOrFail();
            $grants = DB::table('execution_qualification_crafts')->where('qualification_id', $qualification->id);
            $existing = $grants->pluck('craft_id')->all();
            $grants->whereNotIn('craft_id', $craftIds)->delete();
            $new = array_diff($craftIds, $existing);
            if ($new !== []) {
                DB::table('execution_qualification_crafts')->insert(array_map(fn (int $craftId) => [
                    'qualification_id' => $qualification->id, 'craft_id' => $craftId,
                    'assigned_by' => $actor->id, 'created_at' => now(),
                ], $new));
            }
        });
    }

    public static function assigned(User $actor, Collection $qualificationIds): Collection
    {
        return DB::table('execution_qualification_crafts as g')
            ->join('execution_crafts as c', 'c.id', '=', 'g.craft_id')->where('c.tenant_key', $actor->tenant_id ?? 0)
            ->whereIn('g.qualification_id', $qualificationIds)->orderBy('c.name')
            ->get(['g.qualification_id', 'c.id', 'c.name'])->groupBy('qualification_id');
    }

    public static function forUser(User $actor): Collection
    {
        return self::validGrants($actor)->get(['q.workstation_id', 'g.craft_id'])
            ->groupBy('workstation_id')->map(fn (Collection $rows) => $rows->pluck('craft_id'));
    }

    public static function allows(Collection $grants, array $step, int $station): bool
    {
        return ! isset($step['craft_id']) || ($grants->get($station)?->contains((int) $step['craft_id']) ?? false);
    }

    public static function permitted(User $actor, array $step, int $station): bool
    {
        return ! isset($step['craft_id'])
            || self::validGrants($actor)->where('q.workstation_id', $station)->where('g.craft_id', $step['craft_id'])->exists();
    }

    private static function validGrants(User $actor): Builder
    {
        return DB::table('execution_qualifications as q')
            ->join('execution_qualification_crafts as g', 'g.qualification_id', '=', 'q.id')
            ->join('execution_crafts as c', 'c.id', '=', 'g.craft_id')
            ->where('q.user_id', $actor->id)->where('c.tenant_key', $actor->tenant_id ?? 0)
            ->whereDate('q.valid_until', '>=', today());
    }
}
