<?php

namespace App\Services\Line;

use App\Events\User\UserAssignedToLine;
use App\Models\Line;
use App\Models\LineUser;
use App\Models\User;
use App\Services\Execution\Execution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Assign shop-floor personnel to a production line from the line page or a
 * Production Planner substitution. The assignment records line responsibility.
 *
 * The line is touched on every change by the {@see LineUser} pivot, whatever
 * the path, so screens that follow lines live (the planner's staffing badges
 * and insights) refresh.
 */
class LineOperatorAssignment
{
    public function eligibleMembers(Line $line): Builder
    {
        $permissions = [Execution::OPERATE, Execution::MATERIAL_SIGN, Execution::QUALITY, Execution::FINAL, Execution::DEVICE];
        $floorDuties = fn (Builder $query) => $query->where('guard_name', 'web')->whereIn('name', $permissions);
        $role = fn (string $name) => fn (Builder $query) => $query->where('guard_name', 'web')->where('name', $name);

        return User::where('tenant_id', $line->tenant_id)->where(fn (Builder $query) => $query
            ->whereHas('roles', $role('Operator'))
            ->orWhere(fn (Builder $staff) => $staff->where('account_type', 'user')
                ->whereHas('roles', $role('Supervisor'))
                ->where(fn (Builder $withDuty) => $withDuty->whereHas('permissions', $floorDuties)
                    ->orWhereHas('roles.permissions', $floorDuties))));
    }

    /**
     * @throws \DomainException with a user-facing message when the account cannot be assigned
     */
    public function assign(Line $line, User $user): void
    {
        DB::transaction(function () use ($line, $user) {
            Line::whereKey($line->id)->lockForUpdate()->firstOrFail();
            if (! $this->eligibleMembers($line)->whereKey($user->id)->exists()) {
                throw new \DomainException(__('Choose personnel with shop-floor duties in this organization.'));
            }
            if ($line->users()->where('user_id', $user->id)->exists()) {
                throw new \DomainException(__('This person is already assigned to this line.'));
            }

            $line->users()->attach($user->id);
            DB::afterCommit(fn () => UserAssignedToLine::dispatch($user, $line));
        });
    }

    public function unassign(Line $line, User $user): void
    {
        if ($line->tenant_id !== $user->tenant_id) {
            throw new \DomainException(__('Choose personnel with shop-floor duties in this organization.'));
        }

        $line->users()->detach($user->id);
    }
}
