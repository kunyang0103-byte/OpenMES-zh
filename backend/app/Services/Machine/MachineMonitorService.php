<?php

namespace App\Services\Machine;

use App\Models\MachineEvent;
use App\Models\MachineTag;
use App\Models\Workstation;
use App\Models\WorkstationState;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read model for the live machine monitor. Derives current state, today's
 * availability and production counts directly from the workstation_states
 * timeline and the machine_events store.
 */
class MachineMonitorService
{
    /**
     * Live status for one workstation: current state, time in state, today's
     * availability % and good/reject counts.
     */
    public function liveStatus(Workstation $workstation): array
    {
        return $this->statuses(collect([$workstation]))->first();
    }

    /** Three bounded queries for the entire set, in the caller's station order. */
    public function statuses(Collection $stations): Collection
    {
        if ($stations->isEmpty()) {
            return collect();
        }
        $ids = $stations->pluck('id');
        $now = now();
        $start = $now->copy()->startOfDay();
        $pgsql = DB::getDriverName() === 'pgsql';

        $open = WorkstationState::whereIntegerInRaw('workstation_id', $ids)->whereNull('ended_at')
            ->latest('started_at')->latest('id')->get()->unique('workstation_id')->keyBy('workstation_id');

        // Include a slice that began yesterday, clipping both ends to today's elapsed time.
        $duration = $pgsql
            ? 'greatest(0, extract(epoch from (least(coalesce(ended_at, ?::timestamp), ?::timestamp) - greatest(started_at, ?::timestamp))))'
            : 'max(0, min(unixepoch(coalesce(ended_at, ?)), unixepoch(?)) - max(unixepoch(started_at), unixepoch(?)))';
        $slices = WorkstationState::whereIntegerInRaw('workstation_id', $ids)
            ->where('started_at', '<=', $now)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $start))
            ->select('workstation_id', 'state')->selectRaw("sum($duration) as seconds", [$now, $now, $start])
            ->groupBy('workstation_id', 'state')->toBase()->get()->groupBy('workstation_id');

        // Keep MachineEvent::counterKind semantics, including legacy untyped counts.
        $kind = $pgsql ? "payload->>'kind'" : "json_extract(payload, '$.kind')";
        $delta = $pgsql
            ? "case when payload->>'delta' ~ '^[+-]?[0-9]+([.][0-9]+)?([eE][+-]?[0-9]+)?$' then (payload->>'delta')::numeric else 0 end"
            : "cast(json_extract(payload, '$.delta') as real)";
        $counters = MachineEvent::whereIntegerInRaw('workstation_id', $ids)
            ->where('event_type', MachineEvent::TYPE_COUNTER)->whereBetween('event_timestamp', [$start, $now])
            ->select('workstation_id')
            ->selectRaw("sum(case when coalesce($kind, 'good') not in ('reject', 'total') then $delta else 0 end) as good")
            ->selectRaw("sum(case when $kind = 'reject' then $delta else 0 end) as rejects")
            ->groupBy('workstation_id')->toBase()->get()->keyBy('workstation_id');

        return $stations->map(fn (Workstation $station) => $this->computeStatus(
            $station, $open->get($station->id), $slices->get($station->id, collect()), $counters->get($station->id),
        ));
    }

    private function computeStatus(Workstation $workstation, ?WorkstationState $current, Collection $slices, ?object $counters): array
    {
        $runningSec = (int) $slices->where('state', WorkstationState::RUNNING)->sum('seconds');
        $lossSec = (int) $slices->whereIn('state', WorkstationState::LOSS_STATES)->sum('seconds');
        $totalSec = (int) $slices->sum('seconds');
        $availability = $totalSec > 0 ? round($runningSec / $totalSec * 100, 1) : null;
        $good = (float) ($counters->good ?? 0);
        $reject = (float) ($counters->rejects ?? 0);
        $total = $good + $reject;
        $quality = $total > 0 ? round($good / $total * 100, 1) : null;

        return [
            'workstation' => $workstation,
            'state' => $current?->state ?? 'UNKNOWN',
            'since' => $current?->started_at,
            'metadata' => $current?->metadata ?? [],
            'availability' => $availability,
            'quality' => $quality,
            'good' => $good,
            'reject' => $reject,
            'running_seconds' => $runningSec,
            'loss_seconds' => $lossSec,
            'is_live' => $current !== null,
        ];
    }

    /**
     * Fleet view: live status for every workstation that has machine tags
     * (i.e. is wired to a machine connection).
     */
    public function fleetStatus(): array
    {
        $workstations = Workstation::with('line:id,name')
            ->whereIn('id', MachineTag::whereNotNull('workstation_id')->select('workstation_id'))
            ->orderBy('name')->get();

        return $this->statuses($workstations)->all();
    }

    public function stateColor(string $state): string
    {
        return match ($state) {
            WorkstationState::RUNNING => 'green',
            WorkstationState::IDLE => 'amber',
            WorkstationState::SETUP => 'blue',
            WorkstationState::STOPPED => 'gray',
            WorkstationState::FAULT => 'red',
            WorkstationState::WAITING => 'yellow',
            WorkstationState::CLEANING => 'purple',
            WorkstationState::MAINTENANCE => 'orange',
            default => 'slate',
        };
    }
}
