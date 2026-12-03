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
            $lot = MaterialLot::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($lot->id);
            if ($open = self::open($lot->id)->value('id')) {
                return (int) $open;
            }

            $lotIds = [$lot->id];
            do {
                $newLots = array_diff(ComponentRecoveryService::lotFamily($lot), $lotIds);
                if ($newLots !== []) {
                    MaterialLot::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIntegerInRaw('id', $newLots)
                        ->orderBy('id')->lockForUpdate()->get(['id']);
                    $lotIds = [...$lotIds, ...$newLots];
                }
            } while ($newLots !== []);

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

            $previous = $lot->status;
            if (in_array($previous, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)) {
                $lot->update(['status' => MaterialLot::STATUS_QUARANTINE]);
            }
            $stop = DB::table('execution_lot_stops')->insertGetId([
                'material_lot_id' => $lot->id, 'previous_status' => $previous, 'reason' => $reason,
                'stopped_by' => $actor->id, 'stopped_at' => now(),
            ]);
            foreach (array_chunk($lotIds, 100) as $ids) {
                DB::table('execution_lot_stop_lots')->insert(array_map(fn ($id) => ['stop_id' => $stop, 'material_lot_id' => $id], $ids));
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
        Execution::require(! $stop->released_at, '该停用记录已经放行。');

        DB::table('execution_lot_stops')->where('id', $stop->id)->update([
            'released_by' => $actor->id, 'released_at' => now(), 'release_reason' => $reason,
        ]);
        if (in_array($stop->previous_status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
            && $lot->status === MaterialLot::STATUS_QUARANTINE) {
            $lot->status = $lot->isExpired() ? MaterialLot::STATUS_EXPIRED
                : ((float) $lot->quantity_available > 0 ? MaterialLot::STATUS_RELEASED : MaterialLot::STATUS_CONSUMED);
            // An independently active source stop still excludes this lot from use.
            if (self::isStopped($lot->id)) {
                $lot->saveQuietly();
                \App\Sync\CollectionBroadcaster::flush($lot);
            } else {
                $lot->save();
            }
        }
    }
}
