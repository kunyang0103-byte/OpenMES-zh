<?php

namespace App\Services\Quality;

use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Traceability\LotWhereUsedService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class MaterialLotStopService
{
    public const MESSAGE = '该台含质量停用批次，须由质量核查放行。';

    public function __construct(private readonly LotWhereUsedService $trace) {}

    public static function open(int $lotId): Builder
    {
        return DB::table('execution_lot_stops')->where('material_lot_id', $lotId)->whereNull('released_at');
    }

    public static function stoppedLots(): Builder
    {
        return DB::table('execution_lot_stop_lots as l')
            ->join('execution_lot_stops as s', 's.id', '=', 'l.stop_id')
            ->whereNull('s.released_at')->select('l.material_lot_id');
    }

    public static function isStopped(int $lotId): bool
    {
        return self::stoppedLots()->where('l.material_lot_id', $lotId)->exists();
    }

    public static function heldUnits(): Builder
    {
        return DB::table('execution_lot_stop_units as u')
            ->join('execution_lot_stops as s', 's.id', '=', 'u.stop_id')
            ->whereNull('s.released_at')->where('u.held', true)->select('u.serial_unit_id');
    }

    public static function holds(SerialUnit $unit): bool
    {
        return ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)
            && self::heldUnits()->where('u.serial_unit_id', $unit->id)->exists();
    }

    public function stop(MaterialLot $lot, string $reason, User $actor): int
    {
        Execution::authorize($actor, Execution::QUALITY);
        abort_unless($lot->tenant_id === $actor->tenant_id, 404);

        return DB::transaction(function () use ($lot, $reason, $actor) {
            $lotIds = ComponentRecoveryService::lotFamily($lot);
            if (! in_array($lot->id, $lotIds, true)) {
                $lotIds[] = $lot->id;
            }
            sort($lotIds);

            $familyLots = MaterialLot::withTrashed()
                ->where('tenant_id', $actor->tenant_id)
                ->whereIntegerInRaw('id', $lotIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lot = $familyLots->get($lot->id)
                ?? MaterialLot::withTrashed()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($lot->id);

            if ($open = self::open($lot->id)->value('id')) {
                return (int) $open;
            }

            do {
                $newLots = array_diff(ComponentRecoveryService::lotFamily($lot), $lotIds);
                if ($newLots !== []) {
                    sort($newLots);
                    $lockedNew = MaterialLot::withTrashed()
                        ->where('tenant_id', $actor->tenant_id)
                        ->whereIntegerInRaw('id', $newLots)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');
                    $familyLots = $familyLots->union($lockedNew);
                    $lotIds = [...$lotIds, ...$newLots];
                }
            } while ($newLots !== []);
            sort($lotIds);

            $units = collect();
            // Unit and lot locks also gate binding and shipment. Re-read after taking the
            // locks to include a parent installation that finished while we were waiting.
            do {
                $impact = $this->trace->whereUsed($lot, LotWhereUsedService::MAX_DEPTH, LotWhereUsedService::MAX_LIMIT, exactBindings: true);
                Execution::require(! $impact['truncated'], '批次追溯超出安全处理范围，须由质量核清后停用。');
                $ids = collect([...$impact['direct_units'], ...$impact['parent_units']])->pluck('id')->diff($units->keys());
                if ($ids->isNotEmpty()) {
                    $units = $units->union(SerialUnit::where('tenant_id', $actor->tenant_id)->whereIntegerInRaw('id', $ids->all())
                        ->orderBy('id')->lockForUpdate()->get(['id', 'status'])->keyBy('id'));
                }
            } while ($ids->isNotEmpty());

            $openPriorByLot = DB::table('execution_lot_stop_lots as l')
                ->join('execution_lot_stops as s', 's.id', '=', 'l.stop_id')
                ->whereNull('s.released_at')
                ->whereIntegerInRaw('l.material_lot_id', $lotIds)
                ->whereNotNull('l.previous_status')
                ->orderBy('s.id')
                ->pluck('l.previous_status', 'l.material_lot_id');

            $priorStatuses = [];
            foreach ($lotIds as $id) {
                $member = $familyLots->get($id);
                if (! $member) {
                    continue;
                }
                $prior = $member->status === MaterialLot::STATUS_QUARANTINE && $openPriorByLot->has($id)
                    ? $openPriorByLot->get($id)
                    : $member->status;
                $priorStatuses[$id] = $prior;
                if (in_array($member->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)) {
                    $member->update(['status' => MaterialLot::STATUS_QUARANTINE]);
                }
            }

            $previous = $priorStatuses[$lot->id] ?? $lot->status;
            $stop = DB::table('execution_lot_stops')->insertGetId([
                'material_lot_id' => $lot->id, 'previous_status' => $previous, 'reason' => $reason,
                'stopped_by' => $actor->id, 'stopped_at' => now(),
            ]);
            foreach (array_chunk($lotIds, 100) as $ids) {
                DB::table('execution_lot_stop_lots')->insert(array_map(fn ($id) => [
                    'stop_id' => $stop,
                    'material_lot_id' => $id,
                    'previous_status' => $priorStatuses[$id] ?? null,
                ], $ids));
            }
            $current = collect([...$impact['direct_units'], ...$impact['parent_units']])->pluck('id')->flip();
            $units->intersectByKeys($current)->chunk(100)->each(function ($chunk) use ($stop) {
                DB::table('execution_lot_stop_units')->insert($chunk->map(fn (SerialUnit $unit) => [
                    'stop_id' => $stop, 'serial_unit_id' => $unit->id, 'status_at_stop' => $unit->status,
                    'held' => ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true),
                ])->values()->all());
            });

            return $stop;
        }, 3);
    }

    /** The caller locks and personally signs this particular stop before closing it. */
    public function release(MaterialLot $lot, object $stop, string $reason, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        abort_unless($lot->tenant_id === $actor->tenant_id && (int) $stop->material_lot_id === $lot->id, 404);

        DB::transaction(function () use ($lot, $stop, $reason, $actor) {
            $lockedStop = DB::table('execution_lot_stops')->where('id', $stop->id)->lockForUpdate()->firstOrFail();
            Execution::require(! $lockedStop->released_at, '该停用记录已经放行。');

            $stopLots = DB::table('execution_lot_stop_lots')
                ->where('stop_id', $lockedStop->id)
                ->orderBy('material_lot_id')
                ->get(['material_lot_id', 'previous_status']);

            $lotIds = $stopLots->pluck('material_lot_id')
                ->map(fn ($id) => (int) $id)
                ->push($lot->id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $familyLots = MaterialLot::withTrashed()
                ->where('tenant_id', $actor->tenant_id)
                ->whereIntegerInRaw('id', $lotIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            DB::table('execution_lot_stops')->where('id', $lockedStop->id)->update([
                'released_by' => $actor->id, 'released_at' => now(), 'release_reason' => $reason,
            ]);

            $previousByLot = $stopLots->pluck('previous_status', 'material_lot_id');

            foreach ($lotIds as $id) {
                $member = $familyLots->get($id);
                if (! $member || $member->status !== MaterialLot::STATUS_QUARANTINE) {
                    continue;
                }

                $prior = $previousByLot->get($id);
                if ($prior === null && $id === $lot->id) {
                    $prior = $lockedStop->previous_status;
                }

                if (! in_array($prior, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)) {
                    continue;
                }

                // Preserve an independent manual hold placed on top of this lot.
                if ($member->held_at !== null && $member->released_at === null) {
                    continue;
                }

                $targetStatus = $member->isExpired()
                    ? MaterialLot::STATUS_EXPIRED
                    : ((float) $member->quantity_available > 0 ? MaterialLot::STATUS_RELEASED : MaterialLot::STATUS_CONSUMED);

                // An independently active source stop still excludes this lot from use.
                if (self::isStopped($member->id)) {
                    $hasSnapshotStop = DB::table('execution_lot_stop_lots as l')
                        ->join('execution_lot_stops as s', 's.id', '=', 'l.stop_id')
                        ->whereNull('s.released_at')
                        ->where('l.material_lot_id', $member->id)
                        ->whereNotNull('l.previous_status')
                        ->exists();

                    if (! $hasSnapshotStop) {
                        $member->status = $targetStatus;
                        $member->saveQuietly();
                        \App\Sync\CollectionBroadcaster::flush($member);
                    }

                    continue;
                }

                $member->status = $targetStatus;
                $member->save();
            }
        }, 3);
    }
}
