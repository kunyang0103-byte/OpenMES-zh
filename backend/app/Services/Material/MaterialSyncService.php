<?php

namespace App\Services\Material;

use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialType;
use App\Models\StockMovement;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MaterialSyncService
{
    /**
     * Import materials from an external system.
     * Matches by external_code + source_system. Creates or updates.
     *
     * @return array{created: int, updated: int, errors: array}
     */
    public function importFromExternalSystem(string $sourceSystem, array $materials): array
    {
        $result = ['created' => 0, 'updated' => 0, 'errors' => []];

        $tenantId = app(TenantContext::class)->id();
        $typeCache = MaterialType::availableTo($tenantId)
            ->orderByRaw('tenant_id IS NOT NULL')->orderBy('id')->pluck('id', 'code')->toArray();
        $defaultTypeId = $typeCache['raw_material'] ?? null;

        foreach ($materials as $index => $row) {
            try {
                $typeId = $defaultTypeId;
                if (isset($row['type']) && isset($typeCache[$row['type']])) {
                    $typeId = $typeCache[$row['type']];
                }

                $existing = Material::where('tenant_id', $tenantId)->where('external_code', $row['external_code'])
                    ->where('external_system', $sourceSystem)
                    ->first();

                if ($existing) {
                    $updateData = [
                        'name' => $row['name'],
                        'description' => $row['description'] ?? $existing->description,
                        'material_type_id' => $typeId,
                        'unit_of_measure' => $row['unit'] ?? $existing->unit_of_measure,
                        'extra_data' => $row['extra_data'] ?? $existing->extra_data,
                        'last_stock_sync_at' => now(),
                    ];
                    if (isset($row['min_stock_level'])) {
                        $updateData['min_stock_level'] = $row['min_stock_level'];
                    }
                    if (isset($row['unit_price'])) {
                        $updateData['unit_price'] = $row['unit_price'];
                    }
                    if (isset($row['price_currency'])) {
                        $updateData['price_currency'] = $row['price_currency'];
                    }
                    if (isset($row['ean'])) {
                        $updateData['ean'] = $row['ean'];
                    }
                    if (isset($row['supplier_name'])) {
                        $updateData['supplier_name'] = $row['supplier_name'];
                    }
                    if (isset($row['supplier_code'])) {
                        $updateData['supplier_code'] = $row['supplier_code'];
                    }
                    DB::transaction(function () use ($existing, $updateData, $row) {
                        $locked = Material::whereKey($existing->getKey())->lockForUpdate()->firstOrFail();
                        $locked->update($updateData);

                        if (isset($row['stock_quantity'])) {
                            $held = (float) MaterialAllocation::heldByRunningBatches()
                                ->where('material_id', $locked->getKey())
                                ->sum('allocated_qty');
                            $targetStock = round((float) $row['stock_quantity'] - $held, 4);
                            $currentStock = (float) ($locked->getRawOriginal('stock_quantity') ?? $locked->stock_quantity ?? 0);
                            $delta = round($targetStock - $currentStock, 4);

                            if (abs($delta) >= 0.0001) {
                                app(StockMovementService::class)->record(
                                    material: $locked,
                                    movementType: StockMovement::TYPE_ADJUSTMENT,
                                    signedQuantity: $delta,
                                    sourceType: StockMovement::SOURCE_ERP_SYNC,
                                    reason: 'External system material sync',
                                );
                            }
                        }
                    });
                    $result['updated']++;
                } else {
                    $code = $this->generateUniqueCode($row['external_code'], $tenantId);
                    $initialStock = round((float) ($row['stock_quantity'] ?? 0), 4);

                    DB::transaction(function () use ($code, $row, $typeId, $sourceSystem, $initialStock) {
                        $created = Material::create([
                            'code' => $code,
                            'name' => $row['name'],
                            'description' => $row['description'] ?? null,
                            'material_type_id' => $typeId,
                            'unit_of_measure' => $row['unit'] ?? 'pcs',
                            'external_code' => $row['external_code'],
                            'external_system' => $sourceSystem,
                            'extra_data' => $row['extra_data'] ?? null,
                            'stock_quantity' => 0,
                            'min_stock_level' => $row['min_stock_level'] ?? null,
                            'unit_price' => $row['unit_price'] ?? null,
                            'price_currency' => $row['price_currency'] ?? \App\Support\CurrencyRegistry::current(),
                            'ean' => $row['ean'] ?? null,
                            'supplier_name' => $row['supplier_name'] ?? null,
                            'supplier_code' => $row['supplier_code'] ?? null,
                            'last_stock_sync_at' => now(),
                        ]);

                        if (abs($initialStock) >= 0.0001) {
                            app(StockMovementService::class)->record(
                                material: $created,
                                movementType: StockMovement::TYPE_ADJUSTMENT,
                                signedQuantity: $initialStock,
                                sourceType: StockMovement::SOURCE_ERP_SYNC,
                                reason: 'External system material sync',
                            );
                        }
                    });
                    $result['created']++;
                }
            } catch (\Throwable $e) {
                $result['errors'][] = [
                    'index' => $index,
                    'external_code' => $row['external_code'] ?? null,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $result;
    }

    private function generateUniqueCode(string $externalCode, ?int $tenantId): string
    {
        $code = Str::upper(Str::slug($externalCode, '-'));
        $code = Str::limit($code, 47, '');
        $materials = Material::where('tenant_id', $tenantId);

        if (! (clone $materials)->where('code', $code)->exists()) {
            return $code;
        }

        $i = 1;
        while ((clone $materials)->where('code', "{$code}-{$i}")->exists()) {
            $i++;
        }

        return "{$code}-{$i}";
    }
}
