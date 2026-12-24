<?php

namespace App\Services\Warehouse;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Material\StockMovementService;
use App\Support\TenantContext;
use App\Support\Units\UnitNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owns the lifecycle of a stock document (#212): create as draft, post, cancel.
 *
 * Posting is the only thing that moves stock. It is deliberately concentrated
 * here so every path — manual UI entry, ERP import, automatic generation from a
 * work order — produces the same three effects:
 *
 *   1. the per-warehouse balance in warehouse_stocks moves,
 *   2. for material lines, materials.stock_quantity and the stock_movements
 *      ledger move through StockMovementService (the single entry point for
 *      material stock), and the material lot's available quantity follows,
 *   3. the document becomes immutable (posted).
 *
 * Cancelling a posted document reverses all of it, so a mis-posted release can
 * be undone without editing balances by hand.
 */
class StockDocumentService
{
    /** How many times a generated document number is retried on a collision. */
    private const NUMBER_ATTEMPTS = 20;

    public function __construct(
        private StockMovementService $stockMovements,
        private WarehouseStockService $warehouseStock,
    ) {}

    /**
     * Create a draft document with its lines.
     *
     * @param  array<string, mixed>  $attributes  document columns; `lines` holds the line rows
     */
    public function createDraft(array $attributes, ?User $user = null): StockDocument
    {
        $lines = $attributes['lines'] ?? [];
        unset($attributes['lines']);
        $sourceKey = $attributes['source_key'] ?? null;
        unset($attributes['source_key']);

        if ($lines === []) {
            throw ValidationException::withMessages([
                'lines' => __('A stock document needs at least one line.'),
            ]);
        }

        $type = $attributes['type'];

        // Advance on each collision even if the transaction still sees the same
        // maximum. Explicit numbers belong to the caller and are never retried.
        $attempts = isset($attributes['document_no']) ? 1 : self::NUMBER_ATTEMPTS;

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($attributes, $lines, $type, $user, $sourceKey, $attempt) {
                    $warehouse = $this->resolveWarehouse($attributes['warehouse_id'] ?? null, $type);
                    $tenantId = $this->resolveTenantId($attributes['tenant_id'] ?? $warehouse->tenant_id, $user);
                    $explicitNo = $attributes['document_no'] ?? null;
                    $documentNo = $explicitNo ?? $this->nextDocumentNumber($type, $attempt - 1, $tenantId);
                    $document = StockDocument::create([
                        ...$attributes,
                        'warehouse_id' => $warehouse->id,
                        'document_no' => $documentNo,
                        'status' => StockDocument::STATUS_DRAFT,
                        'created_by_id' => $attributes['created_by_id'] ?? $user?->id,
                    ]);
                    if ($explicitNo !== null) {
                        $this->advanceSequenceIfMatching($document->tenant_id, $explicitNo);
                    }
                    $this->assertSemiFinishedMaterials($warehouse, $document, $lines);

                    if ($sourceKey !== null) {
                        $document->forceFill(['source_key' => $sourceKey])->save();
                    }

                    foreach (array_values($lines) as $index => $line) {
                        $document->lines()->create([
                            ...$this->normaliseLine($line, $document),
                            'sort_order' => $line['sort_order'] ?? $index,
                        ]);
                    }

                    return $document->load('lines');
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($sourceKey !== null && str_contains(strtolower($e->getMessage()), 'source_key')) {
                    throw $e;
                }

                if ($attempt >= $attempts) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Apply a draft document to stock. Idempotent by status: a document that is
     * already posted is returned untouched rather than double-counted.
     */
    public function post(StockDocument $document, ?User $user = null): StockDocument
    {
        return DB::transaction(function () use ($document, $user) {
            if ($document->work_order_id !== null) {
                \App\Services\Execution\Execution::lockForNoKeyUpdate(WorkOrder::where('id', $document->work_order_id))->first();
            }

            // Re-read under a row lock and only then judge the status: checking it
            // outside the transaction lets two concurrent posts both pass the guard
            // and apply the same lines twice.
            $locked = \App\Services\Execution\Execution::lockForNoKeyUpdate(StockDocument::where('id', $document->getKey()))->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'status' => __('That item was already removed.'),
                ]);
            }

            if ($locked->isPosted()) {
                return $locked;
            }

            if (! $locked->isDraft()) {
                throw ValidationException::withMessages([
                    'status' => __('Only a draft document can be posted.'),
                ]);
            }

            $document = $locked;
            $document->load('lines');

            if ($document->lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'lines' => __('A stock document needs at least one line.'),
                ]);
            }

            $warehouse = $this->resolveWarehouse($document->warehouse_id, $document->type);
            $this->assertSemiFinishedMaterials($warehouse, $document, $document->lines);
            $this->lockEntitiesForDocument($document);

            app(\App\Services\Execution\FinishedGoodsService::class)->validateDocument($document);
            foreach ($document->lines as $line) {
                $this->applyLine($document, $line, reverse: false, user: $user);
            }

            $document->update([
                'status' => StockDocument::STATUS_POSTED,
                'posted_at' => now(),
                'posted_by_id' => $user?->id,
            ]);

            return $document->refresh();
        }, 3);
    }

    /**
     * Reverse a posted document. A draft is cancelled without touching stock
     * (nothing was applied yet).
     */
    public function cancel(StockDocument $document, ?User $user = null, ?string $reason = null): StockDocument
    {
        return DB::transaction(function () use ($document, $user, $reason) {
            if ($document->work_order_id !== null) {
                \App\Services\Execution\Execution::lockForNoKeyUpdate(WorkOrder::where('id', $document->work_order_id))->first();
            }

            // Same reason as post(): the status decides whether stock is reversed,
            // so it must be read under the lock that guards the reversal.
            $locked = \App\Services\Execution\Execution::lockForNoKeyUpdate(StockDocument::where('id', $document->getKey()))->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'status' => __('That item was already removed.'),
                ]);
            }

            if ($locked->status === StockDocument::STATUS_CANCELLED) {
                return $locked;
            }

            $document = $locked;

            if ($document->isPosted()) {
                $document->load('lines');
                app(\App\Services\Execution\FinishedGoodsService::class)->reverse($document, $user);
                $this->lockEntitiesForDocument($document);

                foreach ($document->lines as $line) {
                    $this->applyLine($document, $line, reverse: true, user: $user);
                }
            }

            $document->update([
                'status' => StockDocument::STATUS_CANCELLED,
                'notes' => $reason
                    ? trim(($document->notes ? $document->notes."\n" : '').__('Cancelled: ').$reason)
                    : $document->notes,
            ]);

            return $document->refresh();
        }, 3);
    }

    /**
     * Record that the ERP has booked its own counterpart of this document, so
     * the export endpoint stops offering it.
     */
    public function acknowledge(StockDocument $document, ?string $erpReference = null): StockDocument
    {
        $document->update([
            'erp_reference' => $erpReference ?? $document->erp_reference,
            'erp_synced_at' => now(),
        ]);

        return $document->refresh();
    }

    /**
     * Document numbers are unique per tenant across types. Allocates the next
     * sequence atomically per (tenant_key, prefix, year) without scanning
     * stock_documents in steady state.
     */
    public function nextDocumentNumber(string $type, int $offset = 0, ?int $tenantId = null): string
    {
        $prefix = match ($type) {
            StockDocument::TYPE_MATERIAL_ISSUE => 'MI',
            StockDocument::TYPE_MATERIAL_RECEIPT => 'MR',
            StockDocument::TYPE_PRODUCT_RECEIPT => 'PR',
            StockDocument::TYPE_PRODUCT_ISSUE => 'PI',
            default => 'SD',
        };

        $resolvedTenantId = $this->resolveTenantId($tenantId);
        $tenantKey = $resolvedTenantId ?? 0;
        $year = now()->year;
        $step = 1 + max(0, $offset);
        $now = now()->toDateTimeString();
        $conn = $this->sequenceConnection();

        // Steady-state hot path: single atomic row update with zero scan of stock_documents.
        $row = $conn->selectOne(
            'UPDATE stock_document_sequences
             SET last_seq = last_seq + ?, updated_at = ?
             WHERE tenant_key = ? AND prefix = ? AND year = ?
             RETURNING last_seq',
            [$step, $now, $tenantKey, $prefix, $year]
        );

        if ($row !== null) {
            return sprintf('%s/%d/%04d', $prefix, $year, (int) $row->last_seq);
        }

        // Lazy initialization for a new (tenant, prefix, year) bucket or legacy DB rows:
        // seed from the maximum existing sequence once, then atomically upsert + return.
        $existingMax = $this->maxExistingSequence($tenantKey, $prefix, $year);
        $initial = $existingMax + $step;
        $greatestFn = $conn->getDriverName() === 'sqlite' ? 'MAX' : 'GREATEST';

        $inserted = $conn->selectOne(
            "INSERT INTO stock_document_sequences (tenant_id, tenant_key, prefix, year, last_seq, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (tenant_key, prefix, year)
             DO UPDATE SET last_seq = {$greatestFn}(stock_document_sequences.last_seq, EXCLUDED.last_seq - ?) + ?,
                           updated_at = EXCLUDED.updated_at
             RETURNING last_seq",
            [$resolvedTenantId, $tenantKey, $prefix, $year, $initial, $now, $step, $step]
        );

        return sprintf('%s/%d/%04d', $prefix, $year, (int) $inserted->last_seq);
    }

    /**
     * On PostgreSQL outside unit tests, run sequence increments on a dedicated
     * autocommit connection so the counter row lock is released in <1ms and can
     * never overlap or deadlock with outer business transactions (R-02/R-05).
     */
    private function sequenceConnection(): \Illuminate\Database\Connection
    {
        $default = DB::connection();
        if ($default->getDriverName() !== 'pgsql' || app()->runningUnitTests()) {
            return $default;
        }

        $name = 'pgsql_stock_doc_seq';
        if (! config("database.connections.{$name}")) {
            $defaultName = config('database.default');
            config(["database.connections.{$name}" => config("database.connections.{$defaultName}")]);
        }

        return DB::connection($name);
    }

    private function resolveTenantId(?int $explicitTenantId = null, ?User $user = null): ?int
    {
        if ($explicitTenantId !== null) {
            return $explicitTenantId;
        }

        $tenant = app(TenantContext::class);
        $tenantId = $tenant->isEstablished() ? $tenant->id() : auth()->user()?->tenant_id;

        if ($tenantId !== null) {
            return (int) $tenantId;
        }

        return $user?->tenant_id !== null ? (int) $user->tenant_id : null;
    }

    private function maxExistingSequence(int $tenantKey, string $prefix, int $year): int
    {
        $base = "{$prefix}/{$year}/";
        $baseLength = strlen($base);
        $existing = DB::table('stock_documents')
            ->whereRaw('COALESCE(tenant_id, 0) = ?', [$tenantKey])
            ->where('document_no', 'like', $base.'%')
            ->pluck('document_no');

        $max = 0;
        foreach ($existing as $documentNo) {
            $suffix = substr((string) $documentNo, $baseLength);
            if ($suffix !== '' && ctype_digit($suffix)) {
                $max = max($max, (int) $suffix);
            }
        }

        return $max;
    }

    private function advanceSequenceIfMatching(?int $tenantId, string $documentNo): void
    {
        if (! preg_match('/^([A-Z0-9]{2,16})\/(\d{4})\/(\d+)$/', $documentNo, $matches)) {
            return;
        }

        $tenantKey = $tenantId ?? 0;
        $prefix = $matches[1];
        $year = (int) $matches[2];
        $seq = (int) $matches[3];
        $now = now()->toDateTimeString();
        $conn = $this->sequenceConnection();
        $greatestFn = $conn->getDriverName() === 'sqlite' ? 'MAX' : 'GREATEST';

        $conn->statement(
            "INSERT INTO stock_document_sequences (tenant_id, tenant_key, prefix, year, last_seq, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (tenant_key, prefix, year)
             DO UPDATE SET last_seq = {$greatestFn}(stock_document_sequences.last_seq, EXCLUDED.last_seq),
                           updated_at = EXCLUDED.updated_at",
            [$tenantId, $tenantKey, $prefix, $year, $seq, $now]
        );
    }

    /**
     * Move one line's quantity in every place stock is tracked.
     *
     * `reverse` flips the sign, which is all a cancellation needs.
     */
    private function applyLine(StockDocument $document, $line, bool $reverse, ?User $user): void
    {
        // The shop floor already took this quantity off the lot, the location and
        // the plant-wide stock when it consumed it. The line documents that for the
        // warehouse and the ERP; moving stock again would count it twice, and a
        // correction of it belongs to the consumption, not to this document.
        if ($line->booked_at_source) {
            return;
        }

        $signed = round($document->direction() * (float) ($line->getRawOriginal('quantity') ?? $line->quantity) * ($reverse ? -1 : 1), 4);
        $issuing = ! $reverse && $signed < 0;

        $material = $document->isMaterialDocument() && $line->material_id !== null
            ? Material::find($line->material_id)
            : null;

        // Before anything moves: an issue the stock cannot cover is refused here, not
        // rolled back after the balances have already been written.
        $this->guardNegativeStock($document, $line, $material, $signed, $issuing);

        $this->adjustWarehouseStock($document, $line, $signed);

        if (! $material) {
            return;
        }

        // materials.stock_quantity + the stock_movements ledger. The movement
        // type mirrors the direction so the ledger reads the same as a shop-floor
        // consumption or an inbound receipt.
        $this->stockMovements->record(
            material: $material,
            movementType: $signed < 0 ? StockMovement::TYPE_CONSUME : StockMovement::TYPE_RECEIPT,
            signedQuantity: $signed,
            user: $user,
            sourceType: StockMovement::SOURCE_STOCK_DOCUMENT,
            sourceId: $document->id,
            reason: $document->document_no,
            warehouseId: $document->warehouse_id,
        );

        if ($line->material_lot_id !== null) {
            $this->adjustLot($line->material_lot_id, $signed, (int) $line->material_id, $issuing);
        }
    }

    /**
     * Move the (warehouse, item[, lot]) balance, creating the row on first use.
     * Lot-tracked material lines keep both a lot row and the warehouse total for
     * that material, so a per-material view does not have to sum lots.
     */
    private function adjustWarehouseStock(StockDocument $document, $line, float $signed): void
    {
        $isMaterial = $document->isMaterialDocument();

        $keys = [
            'warehouse_id' => $document->warehouse_id,
            'material_id' => $isMaterial ? $line->material_id : null,
            'product_type_id' => $isMaterial ? null : $line->product_type_id,
        ];

        try {
            if ($isMaterial && $line->material_lot_id !== null) {
                $this->warehouseStock->adjust(
                    [...$keys, 'material_lot_id' => $line->material_lot_id],
                    $signed,
                    $line->unit_of_measure,
                );
            }

            $this->warehouseStock->adjust([...$keys, 'material_lot_id' => null], $signed, $line->unit_of_measure);
        } catch (\RuntimeException) {
            // The shared service is used by non-HTTP callers too, so it reports a
            // plain runtime failure; posting turns it back into a form error.
            throw ValidationException::withMessages([
                'lines' => __('Could not read the stock balance to update. Try again.'),
            ]);
        }
    }

    /** Keep the lot's remaining quantity in step with what was issued/returned. */
    private function adjustLot(int $lotId, float $signed, int $materialId, bool $issuing): void
    {
        $lot = \App\Services\Execution\Execution::lockForNoKeyUpdate(MaterialLot::where('id', $lotId))->first();

        // A lot belonging to another material is not this line's stock to move —
        // the form request rejects it, and a payload assembled elsewhere must not
        // slip past that.
        if (! $lot || (int) $lot->material_id !== $materialId) {
            return;
        }

        if ($issuing && \App\Services\Quality\MaterialLotStopService::isStopped($lotId)) {
            throw ValidationException::withMessages(['lines' => '该批次已质量停用，不能过账发料。']);
        }

        $currentAvailable = (float) ($lot->getRawOriginal('quantity_available') ?? $lot->quantity_available ?? 0);
        $lot->quantity_available = round($currentAvailable + $signed, 4);

        // A lot drained by an issue is consumed; returning stock to an emptied
        // lot makes it usable again.
        if ($lot->quantity_available <= 0 && $lot->status === MaterialLot::STATUS_RELEASED) {
            $lot->status = MaterialLot::STATUS_CONSUMED;
        } elseif ($lot->quantity_available > 0 && $lot->status === MaterialLot::STATUS_CONSUMED) {
            $lot->status = MaterialLot::STATUS_RELEASED;
        }

        $lot->save();
    }

    /**
     * Honour the system-wide "block negative stock" setting, the same switch the
     * material allocation and shop-floor consumption paths respect, plus lot release/expiry
     * rules when issuing from a specific lot.
     */
    private function guardNegativeStock(StockDocument $document, $line, ?Material $material, float $signed, bool $issuing): void
    {
        $blocksNegative = $this->warehouseStock->blocksNegativeStock();

        if ($material === null) {
            if ($signed >= 0 || ! $blocksNegative || $line->product_type_id === null) {
                return;
            }

            $productBalance = $this->warehouseStock->lockOrCreate([
                'warehouse_id' => $document->warehouse_id,
                'product_type_id' => $line->product_type_id,
            ]);
            $productAvailable = (float) ($productBalance->getRawOriginal('quantity') ?? $productBalance->quantity ?? 0);

            if (round($productAvailable + $signed, 4) < 0) {
                throw ValidationException::withMessages([
                    'lines' => sprintf(
                        '过账后仓库 %s 中成品库存将低于 0（当前可用 %s）。',
                        $document->warehouse?->code ?? $document->warehouse_id,
                        $productAvailable
                    ),
                ]);
            }

            return;
        }

        if ($line->material_lot_id !== null) {
            $lot = \App\Services\Execution\Execution::lockForNoKeyUpdate(MaterialLot::where('id', $line->material_lot_id))->first();

            if ($lot && (int) $lot->material_id === (int) $material->id) {
                if ($issuing) {
                    if (\App\Services\Quality\MaterialLotStopService::isStopped($lot->id)) {
                        throw ValidationException::withMessages(['lines' => '该批次已质量停用，不能过账发料。']);
                    }

                    if ($lot->status !== MaterialLot::STATUS_RELEASED) {
                        throw ValidationException::withMessages([
                            'lines' => sprintf('批次 %s 状态为「%s」，仅已放行批次可过账发料。', $lot->lot_number ?? $lot->id, match ($lot->status) {
                                MaterialLot::STATUS_RECEIVED => '已收货',
                                MaterialLot::STATUS_QUARANTINE => '隔离中',
                                MaterialLot::STATUS_CONSUMED => '已耗尽',
                                MaterialLot::STATUS_EXPIRED => '已过期',
                                MaterialLot::STATUS_REJECTED => '已拒收',
                                default => '未放行',
                            }),
                        ]);
                    }

                    if ($lot->isExpired()) {
                        throw ValidationException::withMessages([
                            'lines' => sprintf('批次 %s 已过有效期，不能过账发料。', $lot->lot_number ?? $lot->id),
                        ]);
                    }
                }

                if ($signed < 0 && $blocksNegative) {
                    $lotAvailable = (float) ($lot->getRawOriginal('quantity_available') ?? $lot->quantity_available ?? 0);
                    if (round($lotAvailable + $signed, 4) < 0) {
                        throw ValidationException::withMessages([
                            'lines' => sprintf('批次 %s 可用数量不足（当前 %s，需要 %s）。', $lot->lot_number ?? $lot->id, $lotAvailable, abs($signed)),
                        ]);
                    }

                    $lotWarehouse = $this->warehouseStock->lockOrCreate([
                        'warehouse_id' => $document->warehouse_id,
                        'material_id' => $material->id,
                        'material_lot_id' => $lot->id,
                    ]);
                    $lotWarehouseQty = (float) ($lotWarehouse->getRawOriginal('quantity') ?? $lotWarehouse->quantity ?? 0);
                    if (round($lotWarehouseQty + $signed, 4) < 0) {
                        throw ValidationException::withMessages([
                            'lines' => sprintf(
                                '仓库 %s 中批次 %s 库存不足（当前 %s，需要 %s）。',
                                $document->warehouse?->code ?? $document->warehouse_id,
                                $lot->lot_number ?? $lot->id,
                                $lotWarehouseQty,
                                abs($signed)
                            ),
                        ]);
                    }
                }
            }
        }

        if ($signed >= 0 || ! $blocksNegative) {
            return;
        }

        // Locked, not just read: the lock is held for the rest of this transaction, so
        // the balance cannot be spent by a concurrent posting between the check here
        // and the move that follows it.
        $balance = $this->warehouseStock->lockOrCreate([
            'warehouse_id' => $document->warehouse_id,
            'material_id' => $material->id,
        ]);
        $bulkAvailable = (float) ($balance->getRawOriginal('quantity') ?? $balance->quantity ?? 0);

        if (round($bulkAvailable + $signed, 4) < 0) {
            throw ValidationException::withMessages([
                'lines' => __('Posting would drive :material below zero at :warehouse (:available available).', [
                    'material' => $material->code,
                    'warehouse' => $document->warehouse?->code ?? $document->warehouse_id,
                    'available' => $bulkAvailable,
                ]),
            ]);
        }

        $globalAvailable = (float) ($material->getRawOriginal('stock_quantity') ?? $material->stock_quantity ?? 0);

        if (round($globalAvailable + $signed, 4) < 0) {
            throw ValidationException::withMessages([
                'lines' => __('Posting would drive :material below zero stock (:available available).', [
                    'material' => $material->code,
                    'available' => $globalAvailable,
                ]),
            ]);
        }
    }

    /**
     * Lock materials, lots, and warehouse stock rows in deterministic canonical order before mutating.
     */
    private function lockEntitiesForDocument(StockDocument $document): void
    {
        $activeLines = $document->lines->reject(fn ($line) => (bool) $line->booked_at_source);
        $isMaterial = $document->isMaterialDocument();

        if ($isMaterial) {
            $materialIds = $activeLines->pluck('material_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values();

            if ($materialIds->isNotEmpty()) {
                \App\Services\Execution\Execution::lockForNoKeyUpdate(Material::whereIn('id', $materialIds)->orderBy('id'))->get();
            }

            $lotIds = $activeLines->pluck('material_lot_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values();

            if ($lotIds->isNotEmpty()) {
                \App\Services\Execution\Execution::lockForNoKeyUpdate(MaterialLot::whereIn('id', $lotIds)->orderBy('id'))->get();
            }
        }

        $slots = [];
        foreach ($activeLines as $line) {
            $materialId = $isMaterial ? ($line->material_id !== null ? (int) $line->material_id : null) : null;
            $productTypeId = $isMaterial ? null : ($line->product_type_id !== null ? (int) $line->product_type_id : null);
            $lotId = $isMaterial && $line->material_lot_id !== null ? (int) $line->material_lot_id : null;

            if ($materialId === null && $productTypeId === null) {
                continue;
            }

            $bulkKey = sprintf('%d:%d:%d:0', $document->warehouse_id, $materialId ?? 0, $productTypeId ?? 0);
            $slots[$bulkKey] = [
                'warehouse_id' => $document->warehouse_id,
                'material_id' => $materialId,
                'product_type_id' => $productTypeId,
                'material_lot_id' => null,
                'unit' => $line->unit_of_measure,
            ];

            if ($lotId !== null) {
                $lotKey = sprintf('%d:%d:%d:%d', $document->warehouse_id, $materialId ?? 0, $productTypeId ?? 0, $lotId);
                $slots[$lotKey] = [
                    'warehouse_id' => $document->warehouse_id,
                    'material_id' => $materialId,
                    'product_type_id' => $productTypeId,
                    'material_lot_id' => $lotId,
                    'unit' => $line->unit_of_measure,
                ];
            }
        }

        uasort($slots, static fn (array $a, array $b): int => [
            $a['warehouse_id'],
            $a['material_id'] ?? 0,
            $a['product_type_id'] ?? 0,
            $a['material_lot_id'] ?? 0,
        ] <=> [
            $b['warehouse_id'],
            $b['material_id'] ?? 0,
            $b['product_type_id'] ?? 0,
            $b['material_lot_id'] ?? 0,
        ]);

        foreach ($slots as $slot) {
            $this->warehouseStock->lockOrCreate([
                'warehouse_id' => $slot['warehouse_id'],
                'material_id' => $slot['material_id'],
                'product_type_id' => $slot['product_type_id'],
                'material_lot_id' => $slot['material_lot_id'],
            ], $slot['unit']);
        }
    }

    /**
     * Coerce a submitted line into the columns its document type uses, so a
     * product line can never smuggle in a material id (and vice versa).
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function normaliseLine(array $line, StockDocument $document): array
    {
        $isMaterial = $document->isMaterialDocument();
        $materialId = $isMaterial ? ($line['material_id'] ?? null) : null;
        $quantity = round(abs((float) ($line['quantity'] ?? 0)), 4);

        if ($quantity <= 0) {
            throw ValidationException::withMessages([
                'lines' => '单据明细数量必须大于 0。',
            ]);
        }

        $unit = isset($line['unit_of_measure']) ? trim((string) $line['unit_of_measure']) : null;
        $unit = $unit === '' ? null : $unit;

        if ($isMaterial && $materialId !== null && $unit !== null) {
            $material = Material::find($materialId);
            if ($material && ! UnitNormalizer::forCurrentTenant()->same($unit, $material->unit_of_measure)) {
                throw ValidationException::withMessages([
                    'lines' => sprintf(
                        '物料 %s 的计量单位「%s」与基础单位「%s」不一致。',
                        $material->code,
                        $unit,
                        $material->unit_of_measure
                    ),
                ]);
            }
        }

        return [
            'material_id' => $materialId,
            'product_type_id' => $isMaterial ? null : ($line['product_type_id'] ?? null),
            'material_lot_id' => $isMaterial ? ($line['material_lot_id'] ?? null) : null,
            'lot_number' => $line['lot_number'] ?? null,
            'quantity' => $quantity,
            'unit_of_measure' => $unit,
            'booked_at_source' => $isMaterial && (bool) ($line['booked_at_source'] ?? false),
            'notes' => $line['notes'] ?? null,
        ];
    }

    /** Recheck every line on posting, including lines booked at source. */
    private function assertSemiFinishedMaterials(Warehouse $warehouse, StockDocument $document, iterable $lines): void
    {
        if (! $warehouse->acceptsSemiFinished()) {
            return;
        }

        $ids = collect($lines)->pluck('material_id')->unique();
        $manufactured = Material::where('tenant_id', $document->tenant_id)->whereIn('id', $ids)
            ->manufactured()->orderBy('id')->lockForUpdate()->pluck('id');
        if ($warehouse->tenant_id !== $document->tenant_id || $manufactured->count() !== $ids->count()) {
            throw ValidationException::withMessages(['lines' => '半成品仓的出入库单只能包含自制物料。']);
        }
    }

    /**
     * Resolve the warehouse to post against, falling back to the default for the
     * document's kind. Fails loudly rather than silently posting to the wrong
     * kind of warehouse.
     */
    private function resolveWarehouse(?int $warehouseId, string $type): Warehouse
    {
        $kind = StockDocument::warehouseKindFor($type);

        $warehouse = $warehouseId
            ? Warehouse::sharedLock()->find($warehouseId)
            : Warehouse::resolveDefault($kind);

        if (! $warehouse) {
            throw ValidationException::withMessages([
                'warehouse_id' => __('No warehouse is configured for this document type.'),
            ]);
        }

        $accepts = $kind === Warehouse::KIND_FINISHED_GOODS
            ? $warehouse->acceptsProducts()
            : $warehouse->acceptsIssuableMaterials();

        if (! $accepts) {
            throw ValidationException::withMessages([
                'warehouse_id' => __('Warehouse :code cannot hold this kind of item.', ['code' => $warehouse->code]),
            ]);
        }

        return $warehouse;
    }
}
