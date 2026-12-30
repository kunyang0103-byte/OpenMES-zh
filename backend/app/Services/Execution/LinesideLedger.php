<?php

namespace App\Services\Execution;

use App\Models\LinesideBalance;
use App\Models\LinesideMovement;
use App\Models\LinesideWarehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Only the virtual balance is mutable. Every change has a signed journal entry. */
class LinesideLedger
{
    public static function quantity(mixed $value): BigDecimal
    {
        return BigDecimal::of((string) $value)->toScale(4, RoundingMode::HalfUp);
    }

    // Legacy receipt revisions can be longer than the 64-character ledger key.
    public static function revision(?string $value): string
    {
        $value = (string) $value;

        return mb_strlen($value) <= 64 ? $value : mb_substr($value, 0, 39).'~'.substr(hash('sha256', $value), 0, 24);
    }

    /** Resolve all new identities in deterministic order before acquiring any balance lock. */
    public function post(LinesideWarehouse $warehouse, array $entries, bool $manual = false): Collection
    {
        if ($entries === []) {
            return collect();
        }

        return DB::transaction(fn () => $this->postLocked($warehouse, $entries, $manual), attempts: 3);
    }

    private function postLocked(LinesideWarehouse $warehouse, array $entries, bool $manual): Collection
    {
        $tenant = $warehouse->tenant_id;
        $identity = [
            'tenant_id' => $tenant, 'tenant_key' => $tenant ?? 0,
            'lineside_warehouse_id' => $warehouse->id,
        ];
        $now = now();
        $rows = [];
        foreach ($entries as $entry) {
            $revision = self::revision($entry['material_revision']);
            $key = Execution::json([$entry['material_id'], $revision, $entry['category']]);
            $rows[$key] = [
                ...$identity, 'line_id' => $warehouse->line_id, 'material_id' => $entry['material_id'], 'category' => $entry['category'],
                'material_revision' => $revision === '' ? null : $revision, 'revision_key' => $revision,
                'uom' => $entry['uom'], 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        ksort($rows);
        foreach (array_chunk($rows, 75) as $chunk) {
            DB::table('lineside_balances')->insertOrIgnore($chunk);
        }
        $query = LinesideBalance::where($identity)->where(function ($match) use ($rows) {
            foreach ($rows as $row) {
                $match->orWhere(function ($branch) use ($row) {
                    $branch->where('material_id', $row['material_id'])
                        ->where('revision_key', $row['revision_key'])
                        ->where('category', $row['category']);
                });
            }
        });
        $balances = Execution::lockForNoKeyUpdate($query->orderBy('id'))->get()
            ->keyBy(fn ($row) => Execution::json([$row->material_id, $row->revision_key, $row->category]));

        $posted = collect();
        foreach ($entries as $entry) {
            $key = Execution::json([$entry['material_id'], self::revision($entry['material_revision']), $entry['category']]);
            $balance = $balances->get($key);
            abort_unless($balance, 404);
            $posted->push($this->append($balance, $entry, $manual));
        }

        return $posted;
    }

    /** The caller holds this row FOR UPDATE until the entire operation commits. */
    public function append(LinesideBalance $balance, array $entry, bool $manual = false): LinesideMovement
    {
        $prior = LinesideMovement::where('tenant_key', $balance->tenant_key)
            ->where('idempotency_key', $entry['idempotency_key'])->first();
        if ($prior) {
            if ($manual) {
                abort_unless($prior->lineside_warehouse_id === $balance->lineside_warehouse_id, 404);
                abort_unless(hash_equals((string) $prior->payload_hash, $entry['payload_hash']), 409, '此操作编号已用于不同的手工流水。');
            }

            return $prior;
        }

        $delta = self::quantity($entry['quantity_delta']);
        $after = self::quantity($balance->on_hand_qty)->plus($delta);
        if ($entry['movement_type'] === 'return_to_warehouse') {
            Execution::require(! $after->isNegative(), '退料数量超过线边仓现存量，请核对已消耗数量。');
        }
        if (($manual && $delta->isNegative()) || $entry['movement_type'] === 'bad_part_quarantine') {
            Execution::require(! $after->isNegative(), '扣减数量不能超过线边仓现存量。');
        }
        [$column, $change] = match ($entry['movement_type']) {
            'receive_transfer', 'receive_supplement', 'opening_balance' => ['total_received_qty', $delta],
            'return_to_warehouse' => ['total_returned_qty', $delta->negated()],
            'stocktake_adjust' => ['total_adjusted_qty', $delta],
            'component_bind', 'bind_restore', 'consumable_backflush', 'manual_consume', 'scrap_writeoff', 'bad_part_quarantine' => ['total_consumed_qty', $delta->negated()],
        };
        $now = now();
        $movementLineId = array_key_exists('line_id', $entry) ? $entry['line_id'] : $balance->line_id;
        $movement = LinesideMovement::create([
            ...$entry, 'tenant_id' => $balance->tenant_id, 'tenant_key' => $balance->tenant_key,
            'lineside_warehouse_id' => $balance->lineside_warehouse_id, 'balance_id' => $balance->id,
            'line_id' => $movementLineId, 'material_id' => $balance->material_id,
            'material_revision' => $balance->material_revision, 'category' => $balance->category, 'uom' => $balance->uom,
            'quantity_delta' => (string) $delta, 'balance_after' => (string) $after,
            'occurred_at' => $now, 'created_at' => $now,
        ]);
        $balance->update([
            'on_hand_qty' => (string) $after, $column => (string) self::quantity($balance->$column)->plus($change),
            'last_project_ref' => $entry['project_ref'] ?? $balance->last_project_ref, 'last_movement_at' => $now,
        ]);

        return $movement;
    }
}
