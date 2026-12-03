<?php

namespace App\Services\Execution;

use App\Models\Line;
use App\Models\User;
use App\Models\Workstation;
use App\Support\ShiftWindow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ShiftSupport
{
    public function mayManage(User $actor): bool
    {
        return ! $actor->isWorkstationAccount() && ($actor->hasRole('Admin')
            || Execution::can($actor, Execution::SUPERVISE));
    }

    public function manageableLines(User $actor): Builder
    {
        return Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)
            ->when(! $actor->hasRole('Admin'), fn ($query) => $query->whereIn('id', $actor->lines()->select('lines.id')));
    }

    public function eligibleMembers(User $actor): Builder
    {
        return User::where('tenant_id', $actor->tenant_id)->whereKeyNot($actor->id)
            ->where(fn ($query) => $query->whereNull('account_type')->orWhere('account_type', '!=', 'workstation'))
            ->role('Operator')
            ->where(fn ($query) => $query->whereNull('worker_id')->orWhereHas('worker', fn ($worker) => $worker
                ->where('is_active', true)->where('tenant_id', $actor->tenant_id)));
    }

    public function grant(User $actor, int $lineId, int $personId, string $reason): void
    {
        abort_unless($this->mayManage($actor), 403);
        DB::transaction(function () use ($actor, $lineId, $personId, $reason) {
            $line = $this->manageableLines($actor)->findOrFail($lineId);
            $person = $this->eligibleMembers($actor)->lockForUpdate()->findOrFail($personId);
            Execution::authorize($person, Execution::OPERATE);
            Execution::require(! $this->permanent($person, $line->id), '此成员已拥有该产线的正式权限。');
            $now = now();
            $window = ShiftWindow::at($line->id, $now);
            Execution::require($window !== null, '该产线当前没有排定班次。');
            if ($this->active($person)->where('line_id', $line->id)->exists()) {
                return;
            }
            DB::table('execution_shift_support')->insert([
                'user_id' => $person->id, 'line_id' => $line->id, 'shift_id' => $window->shift->id,
                'granted_by' => $actor->id, 'reason' => $reason,
                'shift_started_at' => $window->start->copy()->utc(), 'expires_at' => $window->end->copy()->utc(),
                'granted_at' => $now->copy()->utc(),
            ]);
        });
    }

    public function revoke(User $actor, int $grantId): void
    {
        abort_unless($this->mayManage($actor), 403);
        $grant = DB::table('execution_shift_support')->whereIn('line_id', $this->manageableLines($actor)->select('id'))
            ->where('id', $grantId)->firstOrFail();
        DB::table('execution_shift_support')->where('id', $grant->id)->whereNull('revoked_at')
            ->where('expires_at', '>', now()->utc())->update(['revoked_at' => now()->utc(), 'revoked_by' => $actor->id]);
    }

    public function permanent(User $actor, int $lineId): bool
    {
        return $actor->hasAnyRole(['Admin', 'Supervisor'])
            || $actor->lines()->where('lines.id', $lineId)->exists();
    }

    public function active(User $actor): QueryBuilder
    {
        $query = DB::table('execution_shift_support')->where('user_id', $actor->id)
            ->whereIn('line_id', Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)->select('id'))
            ->whereNull('revoked_at')->where('expires_at', '>', now()->utc());
        if (! $actor->hasRole('Operator') || ! Execution::can($actor, Execution::OPERATE)
            || ($actor->worker_id && ! $actor->worker()->where('is_active', true)->where('tenant_id', $actor->tenant_id)->exists())) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    public function allows(User $actor, int $lineId): bool
    {
        return $this->active($actor)->where('line_id', $lineId)->exists();
    }

    public function visibleLines(User $actor): Builder
    {
        return Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)
            ->where(fn ($query) => $query->whereIn('id', $actor->lines()->select('lines.id'))
                ->orWhereIn('id', $this->active($actor)->select('line_id')));
    }

    public function constrainOrders(Builder $orders, User $actor): Builder
    {
        if ($actor->hasAnyRole(['Admin', 'Supervisor'])) {
            return $orders;
        }

        return $orders->where(fn ($query) => $query->whereIn('line_id', $actor->lines()->select('lines.id'))
            ->orWhere(fn ($borrowed) => $borrowed->whereNotNull('execution_release_id')
                ->whereIn('line_id', $this->active($actor)->select('line_id'))));
    }

    public function guardStation(User $actor, int $lineId, int $stationId): void
    {
        if (! $this->permanent($actor, $lineId)) {
            abort_unless($this->allows($actor, $lineId) && Workstation::active()
                ->where('line_id', $lineId)->whereKey($stationId)->exists(), 403, '临时支援已失效或工位不属于支援产线。');
        }
    }

    public function expiresAt(object $grant): Carbon
    {
        return Carbon::parse($grant->expires_at, 'UTC');
    }
}
