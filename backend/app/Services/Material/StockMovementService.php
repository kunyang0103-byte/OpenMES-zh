<?php

namespace App\Services\Material;

use App\Models\Material;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Execution\Execution;
use Illuminate\Support\Facades\DB;

/**
 * Single point of entry for any change to materials.stock_quantity.
 * Every callsite (allocation, consume, return, receipt, adjustment)
 * routes through here so the stock_movements ledger is the authoritative
 * audit trail and stock_quantity drift can be reconciled later.
 *
 * Use within an existing DB::transaction whenever possible — the method
 * locks the material row and re-reads it post-update to capture the
 * canonical balance_after value.
 */
class StockMovementService
{
    public function record(
        Material $material,
        string $movementType,
        float $signedQuantity,
        ?User $user = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $reason = null,
        ?int $warehouseId = null,
        bool $adjustGlobal = true,
    ): StockMovement {
        return DB::transaction(function () use ($material, $movementType, $signedQuantity, $user, $sourceType, $sourceId, $reason, $warehouseId, $adjustGlobal) {
            // Lock + re-read so the balance_after we record is the real
            // post-mutation value, even under concurrency.
            $locked = Execution::lockForNoKeyUpdate(Material::where('id', $material->id))->first();

            $signedQuantity = round($signedQuantity, 4);

            // Location-only movements pass adjustGlobal: false. Shop-floor consumption
            // is the case: the plant-wide quantity already went down when the material
            // was allocated, and moving it again here would count the same material
            // twice. The ledger row is still written — it is what makes the per-location
            // deduction auditable.
            if ($adjustGlobal) {
                $currentStock = (float) ($locked->getRawOriginal('stock_quantity') ?? $locked->stock_quantity ?? 0);
                $locked->stock_quantity = round($currentStock + $signedQuantity, 4);
                $locked->save();
            }

            $locked->refresh();
            $balanceAfter = round((float) ($locked->getRawOriginal('stock_quantity') ?? $locked->stock_quantity ?? 0), 4);

            return StockMovement::forceCreate([
                'tenant_id' => $locked->tenant_id ?? $material->tenant_id,
                'material_id' => $locked->id,
                // Warehouse attribution (#212); null for callers that do not
                // work per warehouse (allocation, shop-floor consumption).
                'warehouse_id' => $warehouseId,
                'affects_global' => $adjustGlobal,
                'movement_type' => $movementType,
                'quantity' => $signedQuantity,
                'balance_after' => $balanceAfter,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reason' => $reason,
                'performed_by' => $user?->id,
                'performed_at' => now(),
            ]);
        });
    }
}
