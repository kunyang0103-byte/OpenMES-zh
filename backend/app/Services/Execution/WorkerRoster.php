<?php

namespace App\Services\Execution;

use App\Models\Line;
use App\Models\StationBadge;
use App\Models\User;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WorkerRoster
{
    public const EXCLUDED_ROLES = ['Admin', 'Supervisor', ShippedUnitTrace::ROLE];

    public function __construct(private StationBadgeAccess $badges, private PersonnelCapabilities $capabilities) {}

    public function targets(User $actor): Builder
    {
        return User::where('tenant_id', $actor->tenant_id)->where('account_type', 'user')
            ->where('ad_disabled', false)
            ->whereDoesntHave('roles', fn ($roles) => $roles->whereIn('name', self::EXCLUDED_ROLES));
    }

    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $assigned = $this->assignedBadges($actor)->select('user_id');
        $query = $this->targets($actor)
            ->where(fn ($people) => $people->where(fn ($local) => $local->where('auth_source', 'local')->where('workbench_login_enabled', false))
                ->orWhereIn('id', $assigned)->orWhere($this->badges->rosterCandidates(...)));
        if (isset($filters['line_id'])) {
            Line::where('tenant_id', $actor->tenant_id)->findOrFail($filters['line_id']);
            $query->whereHas('lines', fn ($lines) => $lines->where('lines.id', $filters['line_id']));
        }
        if (isset($filters['craft_id'])) {
            $tenant = $actor->tenant_id ?? 0;
            DB::table('execution_crafts')->where('tenant_key', $tenant)->where('id', $filters['craft_id'])->firstOrFail();
            $query->whereIn('id', DB::table('execution_user_crafts')->where('tenant_key', $tenant)
                ->where('craft_id', $filters['craft_id'])->select('user_id'));
        }
        if (isset($filters['badge_status'])) {
            $query->whereIn('id', $assigned, not: $filters['badge_status'] === 'unassigned');
        }
        if (filled($filters['q'] ?? null)) {
            $needle = '%'.$filters['q'].'%';
            $query->where(fn ($people) => $people->whereLike('name', $needle)->orWhereLike('username', $needle)
                ->orWhereHas('worker', fn ($workers) => $workers->where('tenant_id', $actor->tenant_id)->whereLike('code', $needle)));
        }

        return $query->orderBy('name')->orderBy('id')->paginate($filters['per_page'] ?? 25);
    }

    private function assignedBadges(User $actor): Builder
    {
        return StationBadge::where('tenant_id', $actor->tenant_id)->whereNotNull('fingerprint');
    }

    public function materialSignerCounts(User $actor): Collection
    {
        $grant = fn ($permissions) => $permissions->where('name', Execution::MATERIAL_SIGN);
        $signers = $this->targets($actor)
            ->whereHas('worker', fn ($worker) => $worker->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->whereHas('stationBadge', fn ($badge) => $badge->where('tenant_id', $actor->tenant_id)
                ->whereNotNull('fingerprint')->whereColumn('station_badges.worker_id', 'users.worker_id'))
            ->where(fn ($users) => $users->whereHas('permissions', $grant)->orWhereHas('roles.permissions', $grant));

        return DB::table('line_user')->whereIn('user_id', $signers->select('id'))
            ->groupBy('line_id')->selectRaw('line_id, count(distinct user_id) as total')->pluck('total', 'line_id');
    }

    public function items(User $actor, ModelCollection $users): Collection
    {
        $users->load([
            'roles.permissions', 'permissions',
            'worker' => fn ($worker) => $worker->where('tenant_id', $actor->tenant_id)->select('id', 'tenant_id', 'code', 'is_active'),
            'lines' => fn ($lines) => $lines->where('lines.tenant_id', $actor->tenant_id)
                ->select('lines.id', 'lines.name', 'lines.code')->orderBy('lines.id'),
        ]);
        $ids = $users->modelKeys();
        $assigned = $this->assignedBadges($actor)->whereIn('user_id', $ids)->pluck('user_id')->flip();
        $craftsByUser = $this->capabilities->craftsForUsers($actor, $ids);
        $certifications = DB::table('execution_user_certifications')->where('tenant_key', $actor->tenant_id ?? 0)
            ->whereIn('user_id', $ids)->where('valid_until', '>=', today()->toDateString())
            ->orderBy('cert_code')->orderBy('id')->get(['user_id', 'id', 'cert_code', 'cert_name', 'cert_no', 'valid_until'])->groupBy('user_id');

        return $users->map(function (User $user) use ($assigned, $craftsByUser, $certifications) {
            $crafts = $craftsByUser->get($user->id, collect());

            return [
                'user_id' => $user->id, 'name' => $user->name, 'username' => $user->username,
                'employee_code' => $user->worker?->code ?? $user->username,
                'has_pin' => filled($user->pin),
                'workbench_login_enabled' => $user->canLoginWorkbench(),
                'line_ids' => $user->lines->modelKeys(), 'lines' => $user->lines->map(fn (Line $line) => $line->only('id', 'code', 'name')),
                'craft_ids' => $crafts->pluck('id'), 'crafts' => $crafts,
                'certifications' => $certifications->get($user->id, collect())->map(fn ($cert) => [
                    'id' => $cert->id, 'cert_code' => $cert->cert_code, 'cert_name' => $cert->cert_name,
                    'cert_no' => $cert->cert_no, 'valid_until' => $cert->valid_until,
                ]),
                'badge_assigned' => $assigned->has($user->id),
                ...$this->badges->rosterStatus($user),
            ];
        })->values();
    }
}
