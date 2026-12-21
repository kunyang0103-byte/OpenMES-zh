<?php

namespace App\Http\Controllers\Api\Mes\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Warehouse\InventoryRequest;
use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware as Json;
use App\Models\AuditLog;
use App\Models\ExecutionErpSyncRun;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Erp\ErpReadSyncService;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Quality\MaterialLotStopService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryErpController extends Controller
{
    private const MANUAL_RECONCILE = 'stock_document.manual_reconcile';

    public function materials(InventoryRequest $request): JsonResponse
    {
        $actor = $request->user();
        $tenant = $actor->tenant_id;
        $filters = $request->validated();
        $scope = $filters['scope'] ?? 'raw';
        $receiptBins = $this->receivingBins($actor);
        $stopped = MaterialLotStopService::stoppedLots();
        $query = MaterialLot::where('tenant_id', $tenant)
            ->with(['material' => fn ($q) => $q->where('tenant_id', $tenant)->select('id', 'code', 'name', 'tracking_type'),
                'warehouse' => fn ($q) => $q->where('tenant_id', $tenant)->select('id', 'code', 'name'),
                'warehouseStocks' => fn ($q) => $q->where('tenant_id', $tenant)->orderBy('warehouse_id')->orderBy('id')]);
        if ($scope === 'raw') {
            // Older semi-finished receipts may still reference a raw warehouse.
            $query->where(fn ($q) => $q->whereNull('warehouse_id')
                ->orWhereHas('warehouse', fn ($w) => $w->where('tenant_id', $tenant)->forMaterials()))
                ->where(fn ($q) => $q->whereNull('extra_data->source')
                    ->orWhere('extra_data->source', '!=', SemiFinishedStockService::SOURCE));
        } elseif ($scope === 'semi_finished') {
            $query->where(fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->where('tenant_id', $tenant)->forSemiFinished())
                ->orWhere('extra_data->source', SemiFinishedStockService::SOURCE));
        }
        foreach (['warehouse_id', 'material_id'] as $field) {
            $query->when(isset($filters[$field]), fn ($q) => $q->where($field, $filters[$field]));
        }
        match ($filters['status'] ?? null) {
            'held' => $query->whereIn('id', $stopped),
            'quarantined', MaterialLot::STATUS_QUARANTINE => $query->where('status', MaterialLot::STATUS_QUARANTINE),
            MaterialLot::STATUS_RELEASED => $query->where('status', MaterialLot::STATUS_RELEASED)->whereNotIn('id', $stopped),
            null => $query->where(fn ($q) => $q->whereIn('status', [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_QUARANTINE])
                ->orWhereIn('id', $stopped)),
            default => $query->where('status', $filters['status']),
        };
        $query->when($filters['bin_id'] ?? null, fn ($q, $bin) => $q->where(fn ($w) => $w
            ->whereJsonContains('extra_data->receiving_location_id', (int) $bin)
            ->orWhereIn('id', (clone $receiptBins)->where('r.receiving_location_id', $bin)->select('l.material_lot_id'))))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($w) => $w
                ->whereLike('lot_number', '%'.$term.'%')->orWhereLike('supplier_lot_no', '%'.$term.'%')
                ->orWhereHas('material', fn ($m) => $m->whereLike('code', '%'.$term.'%')->orWhereLike('name', '%'.$term.'%'))));

        $page = $query->latest('id')->paginate($request->perPage(), page: $request->pageNumber());
        $lots = $page->getCollection();
        ['pools' => $pools, 'units' => $units] = app(LotSerialRegistry::class)->poolsWithUnitsForLots($tenant, $lots);
        $semiFinished = $scope === 'semi_finished' ? $this->semiFinishedUnits($actor, $units) : null;
        $stockedBins = $receiptBins->whereIn('l.material_lot_id', $lots->modelKeys())->pluck('r.receiving_location_id', 'l.material_lot_id');
        $bins = $this->binQuery($actor)->whereKey($stockedBins->merge($lots->map(fn ($lot) => $lot->extra_data['receiving_location_id'] ?? null))
            ->filter()->values()->all())->get(['id', 'code', 'name', 'warehouse_id', 'is_active', 'is_quarantine'])->keyBy('id');
        $held = $stopped->whereIn('l.material_lot_id', $lots->modelKeys())->pluck('l.material_lot_id')->flip();

        return Json::page($page, function (MaterialLot $lot) use ($stockedBins, $bins, $held, $pools, $semiFinished) {
            $binId = $lot->extra_data['receiving_location_id'] ?? $stockedBins->get($lot->id);
            $isHeld = $held->has($lot->id);
            $stocked = $lot->warehouseStocks->firstWhere('warehouse_id', $lot->warehouse_id);
            $serials = [];
            if ($semiFinished !== null && ! $isHeld && $lot->status === MaterialLot::STATUS_RELEASED
                && $lot->quantity_available > 0 && ! $lot->isExpired() && ($pools[$lot->id]['free_serials'] ?? 0) > 0) {
                // A partial issue reserves quantity. No individual SN is assigned until installation.
                $serials = $semiFinished->get($lot->id, []);
            }

            return [
                ...$lot->only('id', 'lot_number', 'status', 'material_id', 'warehouse_id', 'quantity_received',
                    'quantity_available', 'supplier_lot_no', 'unit_of_measure', 'held_at', 'hold_reason'),
                'expiry_date' => $lot->expiry_date?->toDateString(),
                'material' => $lot->material, 'warehouse' => $lot->warehouse, 'stock_balances' => $lot->warehouseStocks->map->only(
                    ['id', 'warehouse_id', 'quantity', 'unit_of_measure', 'erp_synced_at']),
                'revision' => $lot->extra_data['revision'] ?? null, 'bin_id' => $binId, 'bin' => $bins->get($binId),
                'is_held' => $isHeld, 'on_hand_qty' => $stocked?->quantity,
                'serial_pool' => $pools[$lot->id] ?? null,
                ...($semiFinished !== null ? ['semi_finished_units' => $serials] : []),
            ];
        });
    }

    private function semiFinishedUnits(User $actor, Collection $units): Collection
    {
        $units = $units->reject(fn (SerialUnit $unit) => ! empty($unit->extra_data['hold']));
        if ($units->isEmpty()) {
            return collect();
        }

        return DB::table(SemiFinishedStockService::RECEIPTS.' as r')
            ->join('work_orders as o', 'o.id', '=', 'r.work_order_id')
            ->join('stock_documents as d', 'd.id', '=', 'r.stock_document_id')
            ->where('r.tenant_key', $actor->tenant_id ?? 0)
            ->where('o.tenant_id', $actor->tenant_id)->whereNull('o.deleted_at')
            ->where('d.tenant_id', $actor->tenant_id)->whereNull('d.deleted_at')->where('d.status', StockDocument::STATUS_POSTED)
            ->whereIntegerInRaw('r.serial_unit_id', $units->keys())->orderBy('r.id')
            ->get(['r.material_lot_id', 'r.serial_unit_id', 'r.work_order_id', 'o.order_no'])
            ->filter(fn ($row) => (int) $units[$row->serial_unit_id]->extra_data['received_lot_id'] === $row->material_lot_id)
            ->groupBy('material_lot_id')->map(fn ($rows) => $rows->map(fn ($row) => [
                'id' => $row->serial_unit_id, 'serial_no' => $units[$row->serial_unit_id]->serial_no,
                'work_order_id' => $row->work_order_id, 'order_no' => $row->order_no,
            ]));
    }

    public function finishedGoods(InventoryRequest $request): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $filters = $request->validated();
        $query = DB::table('execution_stock_units as s')
            ->join('execution_cards as c', 'c.id', '=', 's.card_id')
            ->join('work_orders as o', 'o.id', '=', 'c.work_order_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->join('receiving_locations as b', 'b.id', '=', 's.location_id')
            ->join('stock_documents as d', 'd.id', '=', 's.stock_document_id')
            ->where('o.tenant_id', $tenant)->where('b.tenant_id', $tenant)->where('d.tenant_id', $tenant)->where('u.tenant_id', $tenant)
            ->whereNull('o.deleted_at')->whereNull('d.deleted_at')
            ->where('d.status', StockDocument::STATUS_POSTED)->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES);
        foreach (['warehouse_id' => 'b.warehouse_id', 'bin_id' => 'b.id', 'product_id' => 'o.product_type_id', 'serial' => 'u.serial_no'] as $filter => $column) {
            $query->when(isset($filters[$filter]), fn ($q) => $q->where($column, $filters[$filter]));
        }
        $query->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($s) => $s->whereLike('u.serial_no', '%'.$term.'%')
            ->orWhereLike('o.order_no', '%'.$term.'%')->orWhereLike('b.code', '%'.$term.'%')));

        $page = $query->select(['s.id', 'u.id as unit_id', 'u.serial_no', 'u.status', 'u.packed_at', 'u.carton_id', 'u.pallet_id',
            'c.fqc_at', 'o.id as work_order_id', 'o.order_no', 'b.id as bin_id', 'b.code as bin_code',
            'b.warehouse_id', 'd.id as stock_document_id', 'd.document_no', 'd.posted_at'])
            ->orderByDesc('d.posted_at')->orderByDesc('s.id')->paginate($request->perPage(), page: $request->pageNumber());

        return Json::page($page, fn ($row) => [
            ...((array) $row), 'serial' => $row->serial_no,
            'package_status' => $row->packed_at ? 'packed' : 'unpacked',
            'fqc_at' => $row->fqc_at ? Carbon::parse($row->fqc_at)->toIso8601String() : null,
        ]);
    }

    public function bins(InventoryRequest $request): JsonResponse
    {
        $actor = $request->user();
        $filters = $request->validated();
        $query = $this->binQuery($actor)->with('warehouse:id,code,name,kind')
            ->where('is_active', $filters['is_active'] ?? true)
            ->when(isset($filters['is_quarantine']), fn ($q) => $q->where('is_quarantine', $filters['is_quarantine']))
            ->when($filters['warehouse_id'] ?? null, fn ($q, $id) => $q->where('warehouse_id', $id))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($t) => $t
                ->whereLike('code', '%'.$term.'%')->orWhereLike('name', '%'.$term.'%')));

        $warehouses = Warehouse::where('tenant_id', $actor->tenant_id)->orderBy('code')->orderBy('id')
            ->get(['id', 'code', 'name', 'kind', 'is_default']);

        return Json::page($query->orderBy('code')->orderBy('id')->paginate($request->perPage(), page: $request->pageNumber()),
            $this->presentBin(...), meta: ['warehouses' => $warehouses]);
    }

    public function storeWarehouse(InventoryRequest $request): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $input = $request->validated();
        try {
            $warehouse = DB::transaction(function () use ($tenant, $input) {
                $warehouse = Warehouse::create([
                    ...$input, 'tenant_id' => $tenant, 'is_active' => true, 'is_default' => false,
                ]);
                if ($input['is_default'] ?? false) {
                    $warehouse->makeDefault();
                }

                return $warehouse;
            });
        } catch (UniqueConstraintViolationException) {
            if (Warehouse::where('tenant_id', $tenant)->where('code', $input['code'])->exists()) {
                throw ValidationException::withMessages(['code' => '该仓库编码已被占用。']);
            }

            throw ValidationException::withMessages(['is_default' => '同类仓库的默认设置已变更，请刷新后重试。']);
        }

        return Json::success($warehouse->only('id', 'code', 'name', 'kind', 'description', 'is_default', 'is_active'), 201);
    }

    public function storeBin(InventoryRequest $request): JsonResponse
    {
        return $this->saveBin($request);
    }

    public function updateBin(InventoryRequest $request, string $bin): JsonResponse
    {
        return $this->saveBin($request, (int) $bin);
    }

    private function saveBin(InventoryRequest $request, ?int $id = null): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();

        try {
            $bin = DB::transaction(function () use ($actor, $input, $id) {
                $bins = $this->binQuery($actor);
                $bin = $id === null ? new ReceivingLocation(['tenant_id' => $actor->tenant_id, 'is_active' => true, 'is_quarantine' => false])
                    : (clone $bins)->lockForUpdate()->findOrFail($id);
                $warehouse = Warehouse::where('tenant_id', $actor->tenant_id)->findOrFail($input['warehouse_id'] ?? $bin->warehouse_id);
                if (($input['is_quarantine'] ?? $bin->is_quarantine) && ! $warehouse->acceptsMaterials()) {
                    throw ValidationException::withMessages(['is_quarantine' => '隔离区须设置在可存放原料的仓库。']);
                }
                $code = $input['code'] ?? $bin->code;
                if ((clone $bins)->where('code', $code)->when($id !== null, fn ($q) => $q->whereKeyNot($id))->exists()) {
                    throw ValidationException::withMessages(['code' => '该库位编码已被占用。']);
                }
                $bin->fill($input)->save();

                return $bin;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => '该库位编码已被占用。']);
        }

        return Json::success($this->presentBin($bin), $id === null ? 201 : 200);
    }

    private function binQuery(User $actor): Builder
    {
        return ReceivingLocation::where('tenant_id', $actor->tenant_id)
            ->whereHas('warehouse', fn ($q) => $q->where('tenant_id', $actor->tenant_id));
    }

    private function presentBin(ReceivingLocation $bin): array
    {
        $bin->loadMissing('warehouse:id,code,name,kind');
        $type = $bin->is_quarantine ? 'quarantine' : $bin->warehouse?->kind;

        return [
            ...$bin->only('id', 'code', 'name', 'warehouse_id', 'is_active', 'is_quarantine'),
            'warehouse' => $bin->warehouse, 'type' => $type,
        ];
    }

    private function receivingBins(User $actor)
    {
        return DB::table('stock_document_lines as l')->join('purchase_receipts as r', 'r.stock_document_id', '=', 'l.stock_document_id')
            ->where('r.tenant_id', $actor->tenant_id)->whereNull('l.deleted_at')
            ->whereNotNull('l.material_lot_id')->whereNotNull('r.receiving_location_id');
    }

    public function reconciliation(InventoryRequest $request, ErpReadSyncService $sync): JsonResponse
    {
        $actor = $request->user();
        $filters = $request->validated();
        $query = StockDocument::where('tenant_id', $actor->tenant_id)->posted()->with('workOrder:id,order_no');
        foreach (['warehouse_id', 'work_order_id', 'type'] as $field) {
            $query->when(isset($filters[$field]), fn ($q) => $q->where($field, $filters[$field]));
        }
        $page = $query->when($filters['unsynced_only'] ?? false, fn ($q) => $q->notSynced())
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($c) => $c
                ->whereLike('document_no', '%'.$term.'%')->orWhereLike('erp_reference', '%'.$term.'%')
                ->orWhereIn('id', $this->manualReconciliations()->whereLike('after_state->erp_reference', '%'.$term.'%')->select('entity_id'))))
            ->latest('id')->paginate($request->perPage(), page: $request->pageNumber());
        $documentIds = $page->getCollection()->modelKeys();
        $vouchers = $this->documentVouchers($actor, $documentIds);
        $reconciliations = $this->manualReconciliations()
            ->with(['user' => fn ($q) => $q->withTrashed()->where('tenant_id', $actor->tenant_id)->select('id', 'name')])
            ->whereIn('entity_id', $documentIds)
            ->latest('id')->get()->unique('entity_id')->keyBy('entity_id');

        return Json::success([
            'erp_sync' => $sync->overview($actor->tenant_id, warehouse: true),
            'stock_documents' => $page->getCollection()->map(fn ($doc) => $this->presentDocument(
                $doc, $vouchers->get($doc->id), $reconciliations->get($doc->id),
            )),
        ], meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]);
    }

    public function triggerSync(InventoryRequest $request, ErpReadSyncService $sync): JsonResponse
    {
        $actor = $request->user();
        try {
            $run = $sync->sync(tenant: $actor->tenant_id, scope: $request->validated('source', 'all'),
                trigger: 'manual', triggeredBy: $actor->id);
        } catch (DomainException $e) {
            if ($e->getCode() !== 409) {
                throw $e;
            }

            return Json::error(409, 'STATE_CONFLICT', $e->getMessage());
        }

        return Json::success($sync->presentRun($run, includeSamples: true));
    }

    public function syncRun(InventoryRequest $request, string $run, ErpReadSyncService $sync): JsonResponse
    {
        $row = ExecutionErpSyncRun::where('tenant_key', $request->user()->tenant_id ?? 0)->findOrFail((int) $run);

        return Json::success($sync->presentRun($row, includeSamples: true));
    }

    public function reconcile(InventoryRequest $request, string $document): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();
        $reference = $input['erp_reference'];

        return DB::transaction(function () use ($actor, $input, $reference, $document) {
            $doc = StockDocument::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($document);
            if (! $doc->isPosted()) {
                return Json::error(409, 'STATE_CONFLICT', 'Only posted stock documents can be reconciled.');
            }
            $stamp = $doc->voucher_erp_stamp;
            $provisional = $doc->erp_synced_at === null && isset($stamp['voucher_id']) && $doc->erp_reference === ($stamp['reference'] ?? null);
            if (($doc->erp_synced_at || filled($doc->erp_reference)) && ! $provisional && $doc->erp_reference !== $reference) {
                return Json::error(409, 'STATE_CONFLICT', 'The stock document already has an independent ERP reference.');
            }
            $manual = $this->manualReconciliations()->where('entity_id', $doc->id)->latest('id')->first();
            $previous = $manual?->after_state;
            if (! $doc->erp_synced_at) {
                if ($previous && $previous['erp_reference'] !== $reference) {
                    return Json::error(409, 'STATE_CONFLICT', 'A manual reconciliation reference is already recorded.');
                }
                $state = [
                    'erp_reference' => $reference,
                    'erp_notes' => array_key_exists('erp_notes', $input) ? $input['erp_notes'] : ($previous['erp_notes'] ?? null),
                    'tenant_id' => $actor->tenant_id,
                ];
                if ($previous !== $state) {
                    // A browser reference is reconciliation evidence. ERP export remains pending until an ERP acknowledgement.
                    $manual = AuditLog::create([
                        'entity_type' => StockDocument::class, 'entity_id' => $doc->id, 'action' => self::MANUAL_RECONCILE,
                        'user_id' => $actor->id, 'before_state' => $previous, 'after_state' => $state,
                    ]);
                }
            }
            $vouchers = $this->documentVouchers($actor, [$doc->id]);

            return Json::success($this->presentDocument($doc, $vouchers->get($doc->id), $manual));
        });
    }

    private function manualReconciliations(): Builder
    {
        return AuditLog::where('entity_type', StockDocument::class)->where('action', self::MANUAL_RECONCILE);
    }

    private function documentVouchers(User $actor, array $ids): Collection
    {
        $transfers = DB::table('execution_transfers as t')
            ->join('execution_material_voucher_lines as l', 'l.id', '=', 't.voucher_line_id')
            ->join('execution_material_vouchers as v', 'v.id', '=', 'l.voucher_id')
            ->where('v.tenant_id', $actor->tenant_id)->where('l.tenant_id', $actor->tenant_id)
            ->whereColumn('v.work_order_id', 't.work_order_id')->whereNull('l.deleted_at')->whereNull('v.deleted_at');
        $issues = (clone $transfers)->whereIn('t.stock_document_id', $ids)->get(['t.stock_document_id', 'v.id', 'v.voucher_no']);
        $returns = $transfers->join('execution_returns as r', 'r.transfer_id', '=', 't.id')
            ->whereIn('r.stock_document_id', $ids)->get(['r.stock_document_id', 'v.id', 'v.voucher_no']);

        return $issues->merge($returns)->keyBy('stock_document_id');
    }

    private function presentDocument(StockDocument $doc, ?object $voucher, ?AuditLog $manual): array
    {
        $doc->loadMissing('workOrder:id,order_no');
        $manual?->loadMissing(['user' => fn ($q) => $q->withTrashed()->where('tenant_id', $doc->tenant_id)->select('id', 'name')]);
        $evidence = $manual ? [
            'erp_reference' => $manual->after_state['erp_reference'],
            'erp_notes' => $manual->after_state['erp_notes'] ?? null,
            'recorded_at' => $manual->created_at->toIso8601String(),
            'recorded_by' => $manual->user_id,
        ] : null;

        return [
            ...$doc->only('id', 'document_no', 'type', 'status', 'warehouse_id', 'work_order_id', 'posted_at', 'erp_reference', 'erp_synced_at'),
            'erp_status' => $doc->erp_synced_at ? 'acknowledged' : 'pending',
            'manual_reconciled' => $manual !== null,
            'reconciled_by_name' => $manual?->user?->name,
            'manual_erp_reference' => $evidence['erp_reference'] ?? null,
            'manual_reconciled_at' => $evidence['recorded_at'] ?? null,
            'manual_reconcile' => $evidence,
            'work_order' => $doc->workOrder?->only('id', 'order_no'),
            'voucher' => $voucher ? ['id' => $voucher->id, 'voucher_no' => $voucher->voucher_no] : null,
        ];
    }
}
