<?php

namespace App\Services\Execution;

use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StationQualifications
{
    public const TABLE = 'execution_capability_qualifications';

    public const CRAFTS = 'execution_capability_qualification_crafts';

    public static function direct(User $actor): Builder
    {
        return DB::table('execution_qualifications')->where('user_id', $actor->id)
            ->where('valid_until', '>=', today()->toDateString());
    }

    public static function capabilities(User $actor): Builder
    {
        return DB::table(self::TABLE.' as q')
            ->join('workstation_types as t', 't.id', '=', 'q.workstation_type_id')
            ->where(['q.tenant_key' => $actor->tenant_id ?? 0, 'q.user_id' => $actor->id, 't.is_active' => true])
            ->whereNull('t.deleted_at')->where(fn (Builder $types) => $types
            ->whereNull('t.tenant_key')->orWhere('t.tenant_key', $actor->tenant_id ?? 0))
            ->where('q.valid_until', '>=', today()->toDateString());
    }

    public static function qualifiedForStep(User $actor, Workstation|int $station, ?int $capabilityId, bool $critical, bool $shiftSupport = false): bool
    {
        $id = $station instanceof Workstation ? $station->id : $station;
        if (self::direct($actor)->where('workstation_id', $id)->when($critical, fn ($query) => $query->whereNotNull('approved_by'))->exists()) {
            return true;
        }

        $station = $station instanceof Workstation ? $station : self::station($actor, $id);

        return $station !== null && self::hasLineAccess($actor, $station, $shiftSupport) && self::capabilities($actor)
            ->whereIn('q.workstation_type_id', self::stepCapabilityIds($station, $capabilityId))
            ->when($critical, fn ($query) => $query->whereNotNull('q.approved_by'))->exists();
    }

    public static function canAccessStation(User $actor, Workstation $station, bool $critical = false, bool $shiftSupport = false): bool
    {
        return self::direct($actor)->where('workstation_id', $station->id)
            ->when($critical, fn ($query) => $query->whereNotNull('approved_by'))->exists()
            || (self::hasLineAccess($actor, $station, $shiftSupport) && self::capabilities($actor)->whereIn('q.workstation_type_id',
                self::additionalCapabilities(collect([$station->id]))->get($station->id, collect())
                    ->push($station->workstation_type_id)->filter())
                ->when($critical, fn ($query) => $query->whereNotNull('q.approved_by'))->exists());
    }

    private static function hasLineAccess(User $actor, Workstation $station, bool $shiftSupport): bool
    {
        $support = app(ShiftSupport::class);

        return $station->tenant_id === $actor->tenant_id && ($support->permanent($actor, (int) $station->line_id)
            || ($shiftSupport && $support->allows($actor, (int) $station->line_id)));
    }

    public static function forStations(User $actor, Collection $stations, bool $shiftSupport = false): Closure
    {
        $stations = $stations->keyBy('id');
        $direct = self::direct($actor)->get(['workstation_id', 'approved_by'])->keyBy('workstation_id');
        $capabilities = self::capabilities($actor)->get(['q.workstation_type_id', 'q.approved_by'])->keyBy('workstation_type_id');
        $stations = $stations->whereStrict('tenant_id', $actor->tenant_id);
        if ($capabilities->isEmpty()) {
            $stations = collect();
        } elseif (! $actor->hasAnyRole(['Admin', 'Supervisor'])) {
            $lines = $actor->lines()->pluck('lines.id');
            if ($shiftSupport) {
                $lines = $lines->merge(app(ShiftSupport::class)->active($actor)->pluck('line_id'));
            }
            $stations = $stations->whereIn('line_id', $lines);
        }
        $additional = self::additionalCapabilities($stations->keys());

        return static function (int $stationId, bool $critical = false, ?int $capabilityId = null) use ($stations, $direct, $capabilities, $additional): bool {
            $permit = $direct->get($stationId);
            if ($permit && (! $critical || $permit->approved_by !== null)) {
                return true;
            }
            $station = $stations->get($stationId);

            return $station && self::stepCapabilityIds($station, $capabilityId, $additional->get($stationId, collect()))
                ->contains(fn ($id) => ($permit = $capabilities->get($id)) && (! $critical || $permit->approved_by !== null));
        };
    }

    public static function station(User $actor, int $id): ?Workstation
    {
        return Workstation::whereHas('line', fn ($line) => $line->where('tenant_id', $actor->tenant_id))->find($id);
    }

    public static function additionalCapabilities(Collection $stationIds): Collection
    {
        return DB::table('execution_workstation_capabilities')->whereIn('workstation_id', $stationIds)
            ->get(['workstation_id', 'workstation_type_id'])->groupBy('workstation_id')
            ->map(fn (Collection $rows) => $rows->pluck('workstation_type_id')->map(fn ($id) => (int) $id));
    }

    public static function stepCapabilityIds(Workstation $station, ?int $capabilityId, ?Collection $additional = null): Collection
    {
        $primary = $station->workstation_type_id === null ? null : (int) $station->workstation_type_id;
        if ($primary !== null && ($capabilityId === null || $primary === $capabilityId)) {
            return collect([$primary]);
        }

        $additional ??= self::additionalCapabilities(collect([$station->id]))->get($station->id, collect());

        return $capabilityId === null ? $additional : $additional->filter(fn ($id) => $id === $capabilityId);
    }

    public function assignCapability(User $person, WorkstationType $capability, string $expiry, User $actor, ?array $craftIds = null): object
    {
        $this->authorizeManager($actor);
        abort_unless($person->tenant_id === $actor->tenant_id && $capability->isAvailableTo($actor->tenant_id), 404);
        Execution::require($person->isUserAccount(), '请选择本组织内的个人账号。');
        Execution::require($capability->is_active && ! $capability->trashed(), '请选择已启用的工位能力。');
        Execution::require($expiry >= today()->toDateString(), '资格有效期不能早于今天。');
        $tenant = $actor->tenant_id ?? 0;

        return DB::transaction(function () use ($person, $capability, $expiry, $actor, $craftIds, $tenant) {
            $key = ['tenant_key' => $tenant, 'user_id' => $person->id, 'workstation_type_id' => $capability->id];
            DB::table(self::TABLE)->upsert([$key + [
                'assigned_by' => $actor->id, 'approved_by' => null, 'valid_until' => $expiry,
                'created_at' => now(), 'updated_at' => now(),
            ]], array_keys($key), ['assigned_by', 'approved_by', 'valid_until', 'updated_at']);
            $row = DB::table(self::TABLE)->where($key)->lockForUpdate()->firstOrFail();

            if ($craftIds !== null) {
                $craftIds = array_map('intval', $craftIds);
                $valid = DB::table('execution_crafts')->where('tenant_key', $tenant)->whereIn('id', $craftIds)->count();
                if ($valid !== count($craftIds)) {
                    throw ValidationException::withMessages(['craft_ids' => '请选择本组织内的作业工种。']);
                }
                $grants = DB::table(self::CRAFTS)->where('capability_qualification_id', $row->id);
                $existing = $grants->pluck('craft_id')->all();
                $grants->whereNotIn('craft_id', $craftIds)->delete();
                DB::table(self::CRAFTS)->insert(array_map(fn (int $id) => [
                    'capability_qualification_id' => $row->id, 'craft_id' => $id,
                    'assigned_by' => $actor->id, 'created_at' => now(),
                ], array_diff($craftIds, $existing)));
            }

            return $row;
        }, 3);
    }

    public function certifyCapability(int $id, User $actor): object
    {
        abort_unless($actor->isUserAccount() && ($actor->hasRole('Admin') || Execution::can($actor, Execution::ENGINEER)
            || Execution::can($actor, Execution::QUALITY)), 403);

        return DB::transaction(function () use ($id, $actor) {
            $query = $this->owned($id, $actor);
            $row = (clone $query)->lockForUpdate()->firstOrFail();
            User::where('tenant_id', $actor->tenant_id)->where('account_type', 'user')->findOrFail($row->user_id);
            WorkstationType::availableTo($actor->tenant_id)->active()->findOrFail($row->workstation_type_id);
            Execution::require((int) $row->assigned_by !== $actor->id && (int) $row->user_id !== $actor->id,
                '关键能力确认须由授权人和被授权人之外的人员办理。');
            Execution::require($row->valid_until >= today()->toDateString(), '已过期的能力资格不能确认。');
            if ($row->approved_by === null) {
                $query->update(['approved_by' => $actor->id, 'updated_at' => now()]);
            }

            return $query->firstOrFail();
        }, 3);
    }

    public function revokeCapability(int $id, User $actor): void
    {
        $this->authorizeManager($actor);
        abort_unless($this->owned($id, $actor)->delete(), 404);
    }

    private function owned(int $id, User $actor): Builder
    {
        return DB::table(self::TABLE)->where(['id' => $id, 'tenant_key' => $actor->tenant_id ?? 0])
            ->whereIn('user_id', User::where('tenant_id', $actor->tenant_id)->withTrashed()->select('id'));
    }

    private function authorizeManager(User $actor): void
    {
        abort_unless($actor->isUserAccount(), 403);
        if (! $actor->hasRole('Admin')) {
            Execution::authorize($actor, Execution::SUPERVISE);
        }
    }
}
