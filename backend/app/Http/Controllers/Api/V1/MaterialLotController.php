<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexMaterialLotRequest;
use App\Http\Requests\Api\V1\MaterialLotWhereUsedRequest;
use App\Models\BatchStep;
use App\Models\BatchStepLotConsumption;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialSublot;
use App\Models\StockMovement;
use App\Services\Material\StockMovementService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\LotWhereUsedService;
use App\Services\Traceability\TraceabilityService;
use App\Services\Warehouse\WarehouseStockService;
use App\Support\ModuleRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Read API + consumption recording for {@see MaterialLot}.
 *
 * Genealogy queries are answered with two eager-loaded paths:
 *   forward  — consumptions → batchStep → batch → workOrder + product_type
 *   backward — material → bomItems (where this lot's material was consumed
 *              by upstream batches) plus parent-lot lookup for sublot chains
 *
 * Both endpoints return a flat shape; pagination is intentional only on the
 * index — detail / genealogy fits in one response for a single lot.
 */
class MaterialLotController extends Controller
{
    public function index(IndexMaterialLotRequest $request): JsonResponse
    {
        $query = MaterialLot::query()->with(['material', 'source', 'inspection']);

        if ($materialId = $request->query('material_id')) {
            $query->where('material_id', $materialId);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        // Our own lot number, exact - so a lot named in a complaint is found in one call.
        $lotNumber = trim((string) $request->validated('lot_number'));
        if ($lotNumber !== '') {
            $query->where('lot_number', $lotNumber);
        }
        if ($supplier = $request->query('supplier_lot_no')) {
            $query->where('supplier_lot_no', 'like', '%'.$supplier.'%');
        }
        if ($expiring = $request->query('expiring_within_days')) {
            $until = now()->addDays((int) $expiring)->toDateString();
            $query->whereNotNull('expiry_date')
                ->whereBetween('expiry_date', [now()->toDateString(), $until]);
        }
        if ($request->boolean('available_only')) {
            $query->available();
        }

        $perPage = max(1, min((int) $request->query('per_page', 30), 100));
        $page = $query->orderByDesc('received_at')->paginate($perPage);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(MaterialLot $materialLot): JsonResponse
    {
        $materialLot->load(['material', 'source', 'inspection', 'sublots', 'createdBy']);

        return response()->json(['data' => $materialLot]);
    }

    /**
     * Forward genealogy: where did this lot go?
     *
     * Returns each batch step that consumed this lot (with its parent batch /
     * work order / product type), plus the consumed quantity per record.
     */
    public function forwardGenealogy(MaterialLot $materialLot, TraceabilityService $tracer): JsonResponse
    {
        $consumptions = $materialLot->consumptions()
            ->with([
                'batchStep:id,batch_id,name,step_number,status',
                'batchStep.batch:id,work_order_id,lot_number,produced_qty',
                'batchStep.batch.workOrder:id,order_no,product_type_id,status',
                'batchStep.batch.workOrder.productType:id,name,code',
                'sublot:id,parent_lot_id,sublot_number',
                'recordedBy:id,name',
            ])
            ->orderByDesc('consumed_at')
            ->get();

        return response()->json([
            'data' => [
                'lot' => $materialLot->only(['id', 'lot_number', 'material_id', 'status']),
                'consumptions' => $consumptions,
                'total_consumed' => (float) $consumptions->sum('quantity_consumed'),
                'consumed_in_steps' => $consumptions->pluck('batch_step_id')->unique()->values(),
                // Reverse "recall readiness" trace: the finished work orders and
                // units that transitively contain this lot (mirrors the web
                // traceability console's recall-impact panel).
                'recall' => $tracer->recallImpact(collect([$materialLot])),
            ],
        ]);
    }

    /**
     * Unit-level where-used: the serial units the lot was bound into, the units
     * that contain those (sub-assembly → product, walked up the component
     * bindings), a per-work-order summary, and the batch-level consumption the
     * answer falls back to when no unit bindings exist. `precision` says which.
     */
    public function whereUsed(MaterialLotWhereUsedRequest $request, MaterialLot $materialLot, LotWhereUsedService $whereUsed): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $whereUsed->whereUsed(
                $materialLot,
                (int) ($data['max_depth'] ?? LotWhereUsedService::DEFAULT_MAX_DEPTH),
                (int) ($data['limit'] ?? LotWhereUsedService::DEFAULT_LIMIT),
                $request->boolean('include_removed'),
            ),
        ]);
    }

    /**
     * Backward genealogy: what fed into this lot?
     *
     * Two answers depending on lot type:
     *   - Inbound raw lot: returns the inspection + supplier reference (terminal).
     *   - Semi-finished lot tied to a batch (extra_data.source_batch_id): returns
     *     all lots consumed by that source batch.
     *
     * NB: we don't yet model batch-output lots formally, so this endpoint
     * returns terminal data for raw lots and reads the optional
     * `extra_data.source_batch_id` hint to support hand-rolled chains.
     */
    public function backwardGenealogy(MaterialLot $materialLot): JsonResponse
    {
        // Prefer the formal FK column; fall back to the legacy extra_data hint.
        $sourceBatchId = $materialLot->source_batch_id
            ?? data_get($materialLot->extra_data, 'source_batch_id');
        $upstream = collect();

        if ($sourceBatchId) {
            $upstream = BatchStepLotConsumption::query()
                ->whereHas('batchStep', fn ($q) => $q->where('batch_id', $sourceBatchId))
                ->with([
                    'materialLot:id,lot_number,material_id,status',
                    'materialLot.material:id,name,code',
                    'batchStep:id,batch_id,name,step_number',
                ])
                ->orderByDesc('consumed_at')
                ->get();
        }

        return response()->json([
            'data' => [
                'lot' => $materialLot->only(['id', 'lot_number', 'material_id', 'status']),
                'inspection' => $materialLot->inspection,
                'supplier_lot_no' => $materialLot->supplier_lot_no,
                'supplier_reference' => $materialLot->supplier_reference,
                'source_container_no' => $materialLot->source_container_no,
                'source_batch_id' => $sourceBatchId,
                'upstream_consumptions' => $upstream,
            ],
        ]);
    }

    /**
     * Record a single consumption event against a batch step.
     *
     * Wrapped in a DB transaction so that genealogy insertion and the lot's
     * own decrement-and-status update happen atomically — partial writes would
     * leave the lot/qty out of sync with the audit trail.
     */
    public function consume(Request $request, MaterialLot $materialLot): JsonResponse
    {
        $data = $request->validate([
            'batch_step_id' => ['required', 'integer', 'exists:batch_steps,id'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'sublot_id' => ['nullable', 'integer', Rule::exists('material_sublots', 'id')
                ->where('parent_lot_id', $materialLot->id)],
        ]);

        if (! $materialLot->isAvailable() || $materialLot->isExpired()) {
            return response()->json([
                'message' => __('Lot is not available for consumption (status=:status).', ['status' => $materialLot->status]),
            ], 422);
        }

        $quantity = round((float) $data['quantity'], 4);
        if ($quantity <= 0) {
            return response()->json(['message' => '消耗数量必须大于 0。'], 422);
        }

        try {
            $consumption = DB::transaction(function () use ($materialLot, $data, $quantity, $request) {
                $material = $materialLot->material_id
                    ? Material::whereKey($materialLot->material_id)->lockForUpdate()->first()
                    : null;

                $materialLot = MaterialLot::whereKey($materialLot->id)->lockForUpdate()->firstOrFail();
                if (! $materialLot->isAvailable() || $materialLot->isExpired() || MaterialLotStopService::isStopped($materialLot->id)) {
                    throw new \DomainException(__('Lot is not available for consumption (status=:status).', ['status' => $materialLot->status]));
                }

                $warehouseStockService = app(WarehouseStockService::class);
                $syncWarehouse = $materialLot->warehouse_id !== null
                    && $material !== null
                    && ModuleRegistry::isModuleEnabled('warehouse');
                $blocksNegative = $warehouseStockService->blocksNegativeStock();

                if ($syncWarehouse) {
                    $bulkRow = $warehouseStockService->lockOrCreate([
                        'warehouse_id' => $materialLot->warehouse_id,
                        'material_id' => $material->id,
                        'material_lot_id' => null,
                    ], $material->unit_of_measure);
                    $lotRow = $warehouseStockService->lockOrCreate([
                        'warehouse_id' => $materialLot->warehouse_id,
                        'material_id' => $material->id,
                        'material_lot_id' => $materialLot->id,
                    ], $material->unit_of_measure);

                    if ($blocksNegative) {
                        $bulkAvail = (float) ($bulkRow->getRawOriginal('quantity') ?? $bulkRow->quantity ?? 0);
                        $lotWhAvail = (float) ($lotRow->getRawOriginal('quantity') ?? $lotRow->quantity ?? 0);
                        if (round($bulkAvail - $quantity, 4) < 0 || round($lotWhAvail - $quantity, 4) < 0) {
                            throw new \DomainException('仓库或批次库位库存不足，无法消耗。');
                        }
                    }
                }

                if ($blocksNegative && $material) {
                    $globalAvail = (float) ($material->getRawOriginal('stock_quantity') ?? $material->stock_quantity ?? 0);
                    if (round($globalAvail - $quantity, 4) < 0) {
                        throw new \DomainException('物料全局库存不足，无法消耗。');
                    }
                }

                // consume() throws on overflow — bubble up as 422.
                $materialLot->consume($quantity);

                if ($syncWarehouse) {
                    $warehouseStockService->adjust([
                        'warehouse_id' => $materialLot->warehouse_id,
                        'material_id' => $material->id,
                        'material_lot_id' => $materialLot->id,
                    ], -$quantity, $material->unit_of_measure);
                    $warehouseStockService->adjust([
                        'warehouse_id' => $materialLot->warehouse_id,
                        'material_id' => $material->id,
                        'material_lot_id' => null,
                    ], -$quantity, $material->unit_of_measure);
                }

                if ($material) {
                    app(StockMovementService::class)->record(
                        material: $material,
                        movementType: StockMovement::TYPE_CONSUME,
                        signedQuantity: -$quantity,
                        user: $request->user(),
                        sourceType: StockMovement::SOURCE_BATCH_STEP,
                        sourceId: (int) $data['batch_step_id'],
                        reason: 'Consumed from lot '.$materialLot->lot_number,
                        warehouseId: $materialLot->warehouse_id,
                        adjustGlobal: true,
                    );
                }

                $row = BatchStepLotConsumption::create([
                    'batch_step_id' => $data['batch_step_id'],
                    'material_lot_id' => $materialLot->id,
                    'sublot_id' => $data['sublot_id'] ?? null,
                    'quantity_consumed' => $quantity,
                    'consumed_at' => now(),
                    'recorded_by_id' => $request->user()?->id,
                ]);

                if (! empty($data['sublot_id'])) {
                    MaterialSublot::whereKey($data['sublot_id'])
                        ->update(['status' => MaterialSublot::STATUS_CONSUMED]);
                }

                return $row;
            });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => __('Consumption recorded'),
            'data' => [
                'consumption' => $consumption->load(['materialLot', 'batchStep']),
                'lot' => $materialLot->fresh(['material']),
            ],
        ], 201);
    }
}
