<?php

namespace App\Services\Execution;

use App\Models\Line;
use App\Models\User;
use App\Models\Workstation;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StationQualifications
{
    public static function direct(User $actor): Builder
    {
        return DB::table('execution_qualifications')->where('user_id', $actor->id)
            ->where('valid_until', '>=', today()->toDateString());
    }

    public static function qualifiedForStep(User $actor, Workstation|int $station, ?int $capabilityId = null, bool $critical = false, bool $shiftSupport = false): bool
    {
        if ($actor->isWorkstationAccount()) {
            return false;
        }

        $station = $station instanceof Workstation ? $station : self::station($actor, $station);
        if ($station === null || ! $station->is_active || $station->trashed()) {
            return false;
        }

        $line = $station->loadMissing('line')->line;

        return $line !== null && ! $line->trashed() && $line->tenant_id === $actor->tenant_id && $line->is_active
            && self::hasLineAccess($actor, $station, $shiftSupport);
    }

    public static function canAccessStation(User $actor, Workstation $station, bool $critical = false, bool $shiftSupport = false): bool
    {
        return self::qualifiedForStep($actor, $station, null, $critical, $shiftSupport);
    }

    private static function hasLineAccess(User $actor, Workstation $station, bool $shiftSupport): bool
    {
        $support = app(ShiftSupport::class);

        return $station->tenant_id === $actor->tenant_id && ($support->permanent($actor, (int) $station->line_id)
            || ($shiftSupport && $support->allows($actor, (int) $station->line_id)));
    }

    public static function forStations(User $actor, Collection $stations, bool $shiftSupport = false): Closure
    {
        if ($actor->isWorkstationAccount() || $stations->isEmpty()) {
            return static fn (): bool => false;
        }

        $allowedLineIds = Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)->pluck('id');
        if (! $actor->hasAnyRole(['Admin', 'Supervisor'])) {
            $lines = $actor->lines()->pluck('lines.id');
            if ($shiftSupport) {
                $lines = $lines->merge(app(ShiftSupport::class)->active($actor)->pluck('line_id'));
            }
            $allowedLineIds = $allowedLineIds->intersect($lines);
        }

        $candidates = $stations->whereStrict('tenant_id', $actor->tenant_id)
            ->whereNull('deleted_at')->whereIn('line_id', $allowedLineIds);
        $allowedStations = $candidates->whereStrict('is_active', true)->pluck('id');
        $projected = $candidates->filter(fn (Workstation $station) => ! array_key_exists('is_active', $station->getAttributes()));
        if ($projected->isNotEmpty()) {
            // Worklists may omit is_active from their workstation projection.
            $allowedStations = $allowedStations->merge(Workstation::active()->where('tenant_id', $actor->tenant_id)
                ->whereIn('line_id', $allowedLineIds)->whereKey($projected->pluck('id')->all())->pluck('id'));
        }
        $allowedStations = $allowedStations->flip();

        return static fn (int $stationId, bool $critical = false, ?int $capabilityId = null): bool => $allowedStations->has($stationId);
    }

    public static function station(User $actor, int $id): ?Workstation
    {
        return Workstation::with('line')->whereNull('deleted_at')
            ->whereHas('line', fn ($line) => $line->where('tenant_id', $actor->tenant_id))->find($id);
    }

    public static function additionalCapabilities(Collection $stationIds): Collection
    {
        return DB::table('execution_workstation_capabilities')->whereIn('workstation_id', $stationIds)
            ->get(['workstation_id', 'workstation_type_id'])->groupBy('workstation_id')
            ->map(fn (Collection $rows) => $rows->pluck('workstation_type_id')->map(fn ($id) => (int) $id));
    }
}
