<?php

namespace App\Services\Material;

use App\Models\Material;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Warehouse\WarehouseStockService;
use App\Support\ModuleRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManualMaterialReceiptService
{
    public function receive(Material $material, float $quantity, string $reference, User $user): StockMovement
    {
        $quantity = round($quantity, 4);
        if ($quantity <= 0) {
            throw ValidationException::withMessages([
                'quantity' => '手动收货数量必须大于 0。',
            ]);
        }

        return DB::transaction(function () use ($material, $quantity, $reference, $user) {
            $material = Material::whereKey($material->id)->lockForUpdate()->firstOrFail();
            // Serialize receipts for this material before checking the document
            // reference: retrying a submitted form must not receive it twice.
            $existing = StockMovement::where('material_id', $material->id)
                ->where('source_type', 'manual_receipt')->where('reason', $reference)->first();
            if ($existing) {
                if (abs((float) $existing->quantity - $quantity) > 0.00005) {
                    throw ValidationException::withMessages([
                        'reference' => __('This receipt reference has already been used with a different quantity.'),
                    ]);
                }

                return $existing;
            }

            $warehouse = ModuleRegistry::isModuleEnabled('warehouse')
                ? Warehouse::resolveDefault(Warehouse::KIND_RAW_MATERIAL)
                : null;

            if ($warehouse) {
                app(WarehouseStockService::class)->adjust([
                    'warehouse_id' => $warehouse->id,
                    'material_id' => $material->id,
                    'material_lot_id' => null,
                ], $quantity, $material->unit_of_measure);
            }

            return app(StockMovementService::class)->record(
                $material,
                StockMovement::TYPE_RECEIPT,
                $quantity,
                user: $user,
                sourceType: 'manual_receipt',
                reason: $reference,
                warehouseId: $warehouse?->id,
                adjustGlobal: true,
            );
        });
    }
}
