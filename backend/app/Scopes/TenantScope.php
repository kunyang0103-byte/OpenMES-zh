<?php

namespace App\Scopes;

use App\Models\Issue;
use App\Models\Line;
use App\Models\LineUser;
use App\Models\MaintenanceEvent;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // hasUser() checks internal guard state without triggering user loading from session,
        // avoiding infinite recursion when the scope is applied during authentication.
        $tenant = app(TenantContext::class);
        if ($tenant->isEstablished() || (app()->bound('request') && app('request') !== null && auth()->hasUser())) {
            $builder->where($model->qualifyColumn('tenant_id'),
                $tenant->isEstablished() ? $tenant->id() : auth()->user()->tenant_id);
        }
    }

    /** Explicit assignments narrow the whole plant for managers too. Jobs have no line assignments. */
    public static function linesFor(?int $tenantId, ?User $actor): Builder
    {
        $lines = Line::where('tenant_id', $tenantId);
        if ($actor === null) {
            return $lines;
        }

        $assigned = LineUser::where('user_id', $actor->id);

        return $lines->where(function (Builder $scope) use ($actor, $assigned) {
            $scope->whereIn('id', (clone $assigned)->select('line_id'));
            if ($actor->hasAnyRole(['Admin', 'Supervisor'])) {
                $scope->orWhereNotExists($assigned->select('line_id')->toBase());
            }
        });
    }

    public static function unrestrictedLines(User $actor): bool
    {
        return $actor->hasAnyRole(['Admin', 'Supervisor']) && ! LineUser::where('user_id', $actor->id)->exists();
    }

    public static function ordersFor(?int $tenantId, ?User $actor): Builder
    {
        return WorkOrder::where('tenant_id', $tenantId)
            ->whereIn('line_id', self::linesFor($tenantId, $actor)->select('id'));
    }

    public static function openIssuesFor(?User $actor): Builder
    {
        $tenantId = $actor?->tenant_id;
        $orders = self::ordersFor($tenantId, $actor)->select('id');
        $downtime = fn ($row) => $row->where('tenant_id', $tenantId)
            ->whereIn('line_id', self::linesFor($tenantId, $actor)->select('id'));

        return Issue::whereIn('status', [Issue::STATUS_OPEN, Issue::STATUS_ACKNOWLEDGED])
            ->where(fn ($q) => $q->whereNotNull('work_order_id')->orWhereNotNull('production_downtime_id'))
            ->where(fn ($q) => $q->whereNull('work_order_id')->orWhereIn('work_order_id', $orders))
            ->where(fn ($q) => $q->whereNull('production_downtime_id')->orWhereHas('productionDowntime', $downtime))
            ->where(fn ($q) => $q->whereNull('batch_step_id')->orWhereHas('batchStep.batch',
                fn ($batch) => $batch->whereIn('work_order_id', $orders)));
    }

    public static function maintenanceFor(User $actor): Builder
    {
        $tenantId = $actor->tenant_id;
        $lines = self::linesFor($tenantId, $actor)->select('id');
        $ownedTool = fn ($tool) => $tool->where(fn ($owned) => $owned
            ->whereHas('workstationType', fn ($type) => $type
                ->where('tenant_key', $tenantId ?? 0)
                ->when($tenantId === null, fn ($type) => $type->orWhereNull('tenant_key')))
            ->when($tenantId === null, fn ($owned) => $owned->orWhereNull('workstation_type_id')));
        $targets = fn ($query) => $query
            ->where(fn ($q) => $q->whereNull('line_id')->orWhereIn('line_id', $lines))
            ->where(fn ($q) => $q->whereNull('workstation_id')->orWhereHas('workstation',
                fn ($station) => $station->where('tenant_id', $tenantId)->whereIn('line_id', $lines)))
            ->where(fn ($q) => $q->whereNull('assigned_to_id')->orWhereHas('assignedTo',
                fn ($user) => $user->withTrashed()->where('tenant_id', $tenantId)))
            ->where(fn ($q) => $q->whereNull('tool_id')
                ->orWhereHas('tool', $ownedTool)
                ->when($tenantId !== null, fn ($q) => $q->orWhere(fn ($anchored) => $anchored
                    ->where(fn ($hasAnchor) => $hasAnchor->whereNotNull('line_id')->orWhereNotNull('workstation_id'))
                    ->whereHas('tool.workstationType', fn ($type) => $type->whereNull('tenant_key')))));

        $events = $targets(MaintenanceEvent::query())
            ->where(fn ($q) => $q->whereNull('schedule_id')->orWhereHas('schedule', $targets));

        // A record without a target has no tenant or line evidence. Legacy standalone managers
        // may still see it, while a scoped user must have a visible line or station.
        $unrestricted = self::unrestrictedLines($actor);
        if (! $unrestricted || $tenantId !== null) {
            $events->where(fn ($q) => $q->whereNotNull('line_id')->orWhereNotNull('workstation_id')
                ->when($unrestricted, fn ($q) => $q->orWhereHas('tool', $ownedTool))
                ->orWhereHas('schedule', fn ($schedule) => $schedule->where(fn ($s) => $s
                    ->whereNotNull('line_id')->orWhereNotNull('workstation_id'))));
        }

        return $events;
    }
}
