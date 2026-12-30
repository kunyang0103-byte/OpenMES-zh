<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Controllers\Web\AfterSalesTraceController;
use App\Http\Requests\AfterSalesTraceRequest;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\UnitCarton;
use App\Models\UnitStepHistory;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\FactoryTestReportPdf;
use App\Services\Traceability\ShippedPackingList;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\UnitSerialisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;

class TraceController
{
    private const LIMIT = 1000;

    private const UNIT_COLUMNS = ['id', 'work_order_id', 'serial_no', 'psn', 'status'];

    public function __construct(private ShippedUnitTrace $trace) {}

    private function internalScope(User $actor): array
    {
        abort_unless(Execution::can($actor, 'view work orders') && ! $actor->hasRole(ShippedUnitTrace::ROLE), 403);
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor);
        $units = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', (clone $orders)->select('id'));

        return [$orders, $units];
    }

    private function findSerial(Builder $units, User $actor, ?string $normalized): ?SerialUnit
    {
        if ($normalized === null || $normalized === '') {
            return null;
        }
        $claims = DB::table('execution_identifiers')->where('tenant_key', $actor->tenant_id ?? 0)
            ->where('identifier', $normalized)->whereNull('reserved_step_no');

        return (clone $units)->where(fn ($q) => $q->where('serial_no', $normalized)->orWhere('psn', $normalized)
            ->orWhereIn('id', $claims->select('serial_unit_id')))->latest('id')->first();
    }

    public function factoryTestReport(ExecutionRequest $request, FactoryTestReportPdf $report)
    {
        $actor = $request->user();
        [, $units] = $this->internalScope($actor);
        $term = $request->validated('q') ?? $request->validated('serial');
        $unit = $this->findSerial($units, $actor, app(UnitSerialisation::class)->normalize($term));
        abort_unless($unit, 404);

        return $report->download($unit, $request->validated('disposition', 'attachment'));
    }

    public function afterSalesFactoryTestReport(AfterSalesTraceRequest $request, FactoryTestReportPdf $report)
    {
        $unit = $this->trace->find($request->validated('serial'), $request->user());
        abort_unless($unit, 404);

        return $report->download($unit, $request->validated('disposition', 'attachment'));
    }

    public function search(ExecutionRequest $request)
    {
        $actor = $request->user();
        [$orders, $units] = $this->internalScope($actor);
        $term = $request->validated('q');
        $type = match ($request->validated('type')) {
            'wo', 'order' => 'work_order',
            'unit' => 'serial',
            'component', 'part_sn' => 'component_sn',
            default => $request->validated('type'),
        };
        $normalized = app(UnitSerialisation::class)->normalize($term);
        // A batch binding also stores the lot number as its component identifier.
        $types = $type ? [$type] : ['serial', 'lot', 'component_sn', 'work_order', 'pallet', 'preassembly'];
        foreach ($types as $candidate) {
            $found = match ($candidate) {
                'serial' => $this->serial($this->findSerial($units, $actor, $normalized), $actor, $orders),
                'lot' => $this->lot($this->findLot($term, $actor), $orders, $units),
                'component_sn' => $this->componentSn($term, $normalized, $actor, $orders, $units),
                'work_order' => ($order = (clone $orders)->whereRaw('UPPER(order_no) = ?', [strtoupper(trim($term))])
                    ->with(['line' => fn ($q) => $q->where('tenant_id', $actor->tenant_id)])
                    ->first(['id', 'order_no', 'status', 'line_id'])) ? [
                        'order' => $order->only('id', 'order_no', 'status', 'line_id') + [
                            'line_code' => $order->line?->code, 'line_name' => $order->line?->name,
                        ],
                        ...$this->unitResults((clone $units)->where('work_order_id', $order->id)),
                    ] : null,
                'pallet' => ($pallet = Pallet::where('tenant_id', $actor->tenant_id)->whereRaw('UPPER(pallet_no) = ?', [strtoupper(trim($term))])
                    ->whereIn('work_order_id', (clone $orders)->select('id'))->first()) ? [
                        'pallet' => $pallet->only('id', 'pallet_no', 'status'),
                        ...$this->unitResults((clone $units)->where(fn ($q) => $q->where('pallet_id', $pallet->id)
                            ->orWhereIn('carton_id', UnitCarton::where('tenant_id', $actor->tenant_id)->where('pallet_id', $pallet->id)->select('id')))),
                    ] : null,
                'preassembly' => $this->preassembly($term, clone $units),
            };
            if ($found !== null) {
                return ExecutionJson::success(['type' => $candidate, 'truncated' => false, ...$this->trace->isoTimes($found)]);
            }
        }

        abort(404);
    }

    private function unitResults(Builder $query): array
    {
        $units = $query->with('workOrder:id,order_no')->orderBy('id')->limit(self::LIMIT + 1)->get(self::UNIT_COLUMNS);

        return [
            'units' => $units->take(self::LIMIT)->map($this->unitSummary(...)),
            'truncated' => $units->count() > self::LIMIT,
        ];
    }

    private function unitSummary(SerialUnit $unit): array
    {
        return OrderTravelerController::unitData($unit) + ['order_no' => $unit->workOrder?->order_no];
    }

    private function serial(?SerialUnit $unit, User $actor, Builder $orders): ?array
    {
        if (! $unit) {
            return null;
        }
        $unit->load([
            'workOrder' => fn ($q) => $q->where('tenant_id', $unit->tenant_id),
            'workOrder.productType' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
            'workOrder.productRevision' => fn ($q) => $q->withTrashed()->whereHas('productType', fn ($product) => $product->withTrashed()
                ->where('tenant_id', $unit->tenant_id)),
            'history' => fn ($q) => $q->limit(self::LIMIT + 1),
            'history.workstation:id,name,code,line_id',
            'history.workstation.line:id,name,code',
            'history.operator:id,name',
            'history.batchStep:id,name,step_number',
            'carton' => fn ($q) => $q->where('tenant_id', $unit->tenant_id),
            'carton.pallet' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
            'pallet' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
        ]);
        $historyTruncated = $unit->history->count() > self::LIMIT;
        $unit->setRelation('history', $unit->history->take(self::LIMIT));
        $product = $unit->workOrder?->productType;
        $pallet = $unit->pallet ?? $unit->carton?->pallet;
        [$card, $plan] = $this->trace->cardAndPlan($unit);
        $stock = $card ? OrderTravelerController::putawayState($unit, $card) : null;
        [$material, $tree] = $this->trace->materialsAndTree($unit, $orders, $plan);
        $bindings = array_column($material, null, 'id');
        $steps = array_column($plan['steps'] ?? [], 'name', 'number');
        foreach ($unit->history as $entry) {
            $entry->summary = $this->historySummary($entry, $bindings, $steps);
        }
        $aliases = DB::table('execution_identifiers')->where(['tenant_key' => $unit->tenant_id ?? 0, 'serial_unit_id' => $unit->id])
            ->whereNull('reserved_step_no')->orderBy('identifier')->limit(self::LIMIT + 1)->pluck('identifier');

        return [
            'unit' => $this->unitSummary($unit) + [
                'product_code' => $product?->code, 'product_name' => $product?->name, 'product_kind' => $product?->product_kind,
                'revision_code' => $plan['revision'] ?? $unit->workOrder?->productRevision?->revision_code
                    ?? $unit->workOrder?->process_snapshot['revision']['revision_code'] ?? null,
            ],
            'truncated' => $historyTruncated || $aliases->count() > self::LIMIT,
            'aliases' => $aliases->take(self::LIMIT)->concat([$unit->psn, $unit->serial_no])->filter(fn ($alias) => filled($alias))->unique()->values(),
            'semi_finished_stock' => $card ? $this->semiFinishedStock($unit, $card->id) : null,
            'installed_in' => $this->installedIn($unit, $actor, $orders),
            'materials' => $material, 'material_tree' => $tree, 'history' => $unit->history,
            'order_consumable_batches' => $this->trace->orderConsumableBatches($unit, internal: true),
            'process_inspections' => $this->trace->inspectionsForInternal($unit, $card, $plan),
            'shipment' => $this->trace->shipmentForInternal($unit, $card),
            ...$this->trace->qualityHistoryForInternal($unit, $card),
            'packing' => [
                'carton_id' => $unit->carton?->id, 'pallet_id' => $pallet?->id, 'packed_at' => $unit->packed_at,
                'carton' => $unit->carton?->carton_no, 'pallet' => $pallet?->pallet_no, 'shipped_at' => $unit->shipped_at,
                'receipt_document_no' => $stock?->document_no, 'fg_bin_code' => $stock?->bin_code, 'posted_at' => $stock?->posted_at,
            ]];
    }

    private function semiFinishedStock(SerialUnit $unit, int $cardId): ?object
    {
        return DB::table(SemiFinishedStockService::RECEIPTS.' as r')
            ->join('stock_documents as d', 'd.id', '=', 'r.stock_document_id')
            ->join('material_lots as l', 'l.id', '=', 'r.material_lot_id')
            ->join('receiving_locations as b', 'b.id', '=', 'r.location_id')
            ->join('warehouses as w', 'w.id', '=', 'd.warehouse_id')
            ->where('r.tenant_key', $unit->tenant_id ?? 0)->where('r.card_id', $cardId)
            ->where('r.serial_unit_id', $unit->id)->where('r.work_order_id', $unit->work_order_id)
            ->where('d.tenant_id', $unit->tenant_id)->where('l.tenant_id', $unit->tenant_id)
            ->where('b.tenant_id', $unit->tenant_id)->where('w.tenant_id', $unit->tenant_id)
            ->first(['w.code as warehouse_code', 'w.name as warehouse_name', 'b.code as bin_code', 'b.name as bin_name',
                'l.lot_number', 'd.document_no', 'r.received_at']);
    }

    private function installedIn(SerialUnit $unit, User $actor, Builder $orders): ?object
    {
        return $unit->installedIn()->installed()->where('serial_unit_components.tenant_id', $actor->tenant_id)
            ->join('serial_units as parent', 'parent.id', '=', 'serial_unit_components.serial_unit_id')
            ->joinSub((clone $orders)->select('id', 'order_no'), 'o', 'o.id', '=', 'parent.work_order_id')
            ->leftJoin('batch_steps as s', 's.id', '=', 'serial_unit_components.batch_step_id')
            ->where('parent.tenant_id', $actor->tenant_id)->toBase()
            ->first(['parent.id as unit_id', DB::raw('COALESCE(parent.serial_no, parent.psn) as serial_no'),
                'parent.work_order_id', 'o.order_no', 's.step_number as step_no', 'serial_unit_components.bound_at']);
    }

    private function historySummary(UnitStepHistory $entry, array $bindings, array $steps): string
    {
        $data = array_filter((array) $entry->parameters, 'is_scalar');
        $event = $data['event'] ?? '';
        $binding = $bindings[$data['binding_id'] ?? ''] ?? [];
        $number = $data['step'] ?? $data['step_no'] ?? $entry->batchStep?->step_number ?? $binding['step_no'] ?? null;
        $name = $steps[$number] ?? $data['step_name'] ?? $entry->batchStep?->name ?? $binding['step_name'] ?? null;
        $step = $number !== null ? "工序 {$number}" : null;
        $parts = match ($event) {
            'component_bound', 'material_bound', 'component_unbound', 'material_unbound' => [
                $data['material_code'] ?? $data['material'] ?? $binding['material'] ?? null,
                $data['material_name'] ?? $binding['name'] ?? null,
                $data['identifier'] ?? $data['sn'] ?? $data['lot'] ?? $binding['identifier'] ?? null,
            ],
            'semi_finished_stock_received', 'semi_finished_receipt_reversed', 'finished_stock_received' => [
                $data['document'] ?? $data['document_no'] ?? null, $data['lot'] ?? $data['lot_number'] ?? null,
                $data['location'] ?? $data['bin_code'] ?? null,
            ],
            'step_finished', 'unit_step_completed' => [$step, $name, '已完工'],
            'unit_started', 'started' => ['单件上线', $data['psn'] ?? null],
            'unit_label_prepared', 'unit_label_confirmed', 'final_sn_bound' => [$step, $data['sn'] ?? null],
            'ipqc' => [$step, $name, match ($data['pass'] ?? null) {
                true => '巡检合格', false => '巡检不合格', default => '巡检记录',
            }],
            'fqc_signed' => ['终检放行'],
            'test' => [$data['run_id'] ?? null, match ($entry->result) {
                'pass' => '测试通过', 'fail' => '测试未通过', default => '测试记录',
            }],
            default => [$step, $name, $data['reference'] ?? $data['reason'] ?? $data['notes'] ?? $entry->notes],
        };

        return mb_substr(implode(' · ', array_filter($parts, 'filled')) ?: '生产记录', 0, 160);
    }

    public function internalEvidence(Request $request, int $evidence)
    {
        $actor = $request->user();
        $canTrace = ! $request->boolean('fqc') && Execution::can($actor, 'view work orders');
        abort_unless(($canTrace || Execution::can($actor, Execution::FINAL)) && ! $actor->hasRole(ShippedUnitTrace::ROLE), 403);

        $row = DB::table('execution_inspection_evidences')
            ->where('id', $evidence)
            ->where('tenant_id', $actor->tenant_id)
            ->first(['serial_unit_id', 'card_id', 'disk', 'path', 'sha256', 'mime_type']);
        abort_unless($row && ($canTrace || app(QualityController::class)->canViewFqcEvidence($actor, $row->serial_unit_id, $row->card_id)), 404);

        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->select('id');
        $visible = SerialUnit::where('tenant_id', $actor->tenant_id)
            ->whereKey($row->serial_unit_id)
            ->whereIn('work_order_id', $orders)
            ->exists();
        abort_unless($visible, 404);

        $storage = Storage::disk($row->disk ?: 'local');
        abort_unless($row->path && $storage->exists($row->path), 404);
        $bytes = $storage->get($row->path);
        abort_unless(is_string($bytes) && $row->sha256 && hash_equals($row->sha256, hash('sha256', $bytes)), 409);

        if (! $canTrace) {
            $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            abort_unless($type === $row->mime_type && in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true), 409);

            return response($bytes, 200, ['Content-Type' => $type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', 'inspection-evidence-'.$evidence.'.bin'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function findLot(string $term, User $actor): ?MaterialLot
    {
        $lots = MaterialLot::where('tenant_id', $actor->tenant_id);

        return (clone $lots)->where('lot_number', $term)->first()
            ?? $lots->whereRaw("UPPER(REPLACE(lot_number, ' ', '')) = ?", [strtoupper(str_replace(' ', '', trim($term)))])
                ->orderBy('id')->first();
    }

    // A warehouse receipt is visible until its lot is used exclusively on other lines.
    private function lotIsHidden(int $lotId, ?int $tenantId, Builder $orders, Builder $units): bool
    {
        $bindings = SerialUnitComponent::where('tenant_id', $tenantId)->where('material_lot_id', $lotId);
        $issues = DB::table('execution_transfers as t')->join('work_orders as o', 'o.id', '=', 't.work_order_id')
            ->where('o.tenant_id', $tenantId)->where('t.material_lot_id', $lotId);

        return ($bindings->exists() || $issues->exists())
            && ! $bindings->whereIn('serial_unit_id', (clone $units)->select('id'))->exists()
            && ! $issues->whereIn('t.work_order_id', (clone $orders)->select('id'))->exists();
    }

    private function lot(?MaterialLot $lot, Builder $orders, Builder $units): ?array
    {
        if (! $lot) {
            return null;
        }
        $bindings = SerialUnitComponent::where('tenant_id', $lot->tenant_id)->where('material_lot_id', $lot->id)
            ->whereIn('serial_unit_id', (clone $units)->select('id'))
            ->with(['unit:id,work_order_id,serial_no,psn,status', 'unit.workOrder:id,order_no'])
            ->orderBy('id')->limit(self::LIMIT + 1)->get();
        $issues = $this->trace->lotOrderIssues($lot, $orders);
        $truncated = $bindings->count() > self::LIMIT || $issues->count() > self::LIMIT;
        $bindings = $bindings->take(self::LIMIT);
        $issues = $issues->take(self::LIMIT);
        if ($bindings->isEmpty() && $issues->isEmpty() && $this->lotIsHidden($lot->id, $lot->tenant_id, $orders, $units)) {
            return null;
        }

        $lot->loadMissing(['material' => fn ($q) => $q->withTrashed()->where('tenant_id', $lot->tenant_id)]);
        $orderIds = $issues->filter(fn (array $issue) => $issue['signed_at'] !== null
            && ($issue['supply_mode'] === BomItem::SUPPLY_FACTORY_CONSUMABLE || $bindings->isEmpty()))
            ->pluck('work_order_id')->unique();
        $orderUnits = $orderIds->chunk(500)->flatMap(fn ($ids) => (clone $units)->whereIn('work_order_id', $ids)
            ->whereIntegerNotInRaw('id', $bindings->pluck('serial_unit_id'))->with('workOrder:id,order_no')
            ->orderBy('id')->limit(501)->get(self::UNIT_COLUMNS))->sortBy('id')->values();

        return [
            'truncated' => $truncated || $orderUnits->count() > 500,
            'lot' => $lot->only('id', 'lot_number', 'material_id', 'status', 'supplier_lot_no') + [
                'material_code' => $lot->material?->code, 'material_name' => $lot->material?->name,
                'tracking_type' => $lot->material?->tracking_type,
            ],
            'where_used' => $bindings->map(fn (SerialUnitComponent $row) => [
                'unit' => $this->unitSummary($row->unit), 'identifier' => $row->identifier,
                'captured_tracking_type' => $row->captured_tracking_type,
                'binding_id' => $row->id, 'quantity' => $row->quantity, 'bound_at' => $row->bound_at, 'unbound_at' => $row->unbound_at,
            ]),
            'order_issues' => $issues,
            'order_units' => $orderUnits->take(500)->map($this->unitSummary(...)),
            'active_stop' => MaterialLotStopService::open($lot->id)->first(),
        ];
    }

    private function componentSn(string $term, ?string $normalized, User $actor, Builder $orders, Builder $units): ?array
    {
        $candidates = array_values(array_unique(array_filter([trim($term), $normalized, strtoupper(trim($term))], 'filled')));
        if ($candidates === []) {
            return null;
        }

        $matchesSerial = fn ($q) => $q->whereIn('serial_no', $candidates)->orWhereIn('psn', $candidates);
        // Each lookup can use its own index. Apply the parent unit scope before
        // limiting each branch so hidden lines never displace visible history.
        $parts = SerialUnit::where('tenant_id', $actor->tenant_id)->where($matchesSerial)->select('id');
        $direct = SerialUnitComponent::where('tenant_id', $actor->tenant_id)->whereIn('identifier', $candidates);
        $linked = SerialUnitComponent::where('tenant_id', $actor->tenant_id)->whereIn('component_serial_unit_id', $parts);
        $visible = fn ($query) => (clone $query)->whereIn('serial_unit_id', (clone $units)->select('id'));
        $keys = fn ($query) => $visible($query)->orderByDesc('id')->limit(self::LIMIT + 1)->pluck('id');
        $ids = $keys($direct)->concat($keys($linked))->unique()->sortDesc()->values();
        $historical = fn ($q) => $q->withTrashed()->where('tenant_id', $actor->tenant_id);
        $visibleBindings = $ids->take(self::LIMIT)->reverse()->chunk(500)
            ->flatMap(fn ($chunk) => $visible(SerialUnitComponent::where('tenant_id', $actor->tenant_id))
                ->whereIn('id', $chunk)->with([
                    'unit:id,work_order_id,serial_no,psn,status', 'unit.workOrder:id,order_no',
                    'material' => fn ($q) => $historical($q)->select('id', 'code', 'name', 'tracking_type'),
                    'materialLot' => fn ($q) => $historical($q)->select('id', 'lot_number', 'supplier_lot_no'),
                    'batchStep:id,step_number', 'workstation' => fn ($q) => $historical($q)->select('id', 'code', 'name'),
                    'boundBy' => fn ($q) => $historical($q)->select('id', 'name'),
                ])->orderBy('id')->get())->values();
        if ($visibleBindings->isNotEmpty()) {
            $current = $visibleBindings->last(fn (SerialUnitComponent $binding) => $binding->unbound_at === null) ?? $visibleBindings->last();

            return [
                'truncated' => $ids->count() > self::LIMIT,
                'component' => $this->componentData(
                    $current->identifier ?? $normalized ?? trim($term), $current->material, $current->materialLot,
                    $current->unbound_at === null ? 'bound' : 'unbound', $current->captured_tracking_type
                ),
                'bindings' => $visibleBindings->map(fn (SerialUnitComponent $binding) => [
                    'binding_id' => $binding->id, 'identifier' => $binding->identifier,
                    'captured_tracking_type' => $binding->captured_tracking_type,
                    'unit' => OrderTravelerController::unitData($binding->unit), 'order_no' => $binding->unit->workOrder?->order_no,
                    'step_no' => $binding->batchStep?->step_number, 'workstation_name' => $binding->workstation?->name,
                    'bound_by_name' => $binding->boundBy?->name, 'quantity' => $binding->quantity,
                    'bound_at' => $binding->bound_at?->toAtomString(), 'unbound_at' => $binding->unbound_at?->toAtomString(),
                    'removed' => $binding->unbound_at !== null, 'unbind_reason' => $binding->unbind_reason,
                ]),
            ];
        }

        // Never expose a part on another line as an unbound warehouse receipt.
        if ($direct->exists() || $linked->exists()) {
            return null;
        }
        $part = SerialUnit::where('tenant_id', $actor->tenant_id)->whereNull('work_order_id')
            ->whereNotNull('material_id')->where($matchesSerial)->with(['material' => $historical])->first();
        if (! $part?->material) {
            return null;
        }
        $receivedLotId = filter_var($part->extra_data['received_lot_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($receivedLotId && $this->lotIsHidden($receivedLotId, $actor->tenant_id, $orders, $units)) {
            return null;
        }
        $lot = $receivedLotId ? MaterialLot::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->where('material_id', $part->material_id)->find($receivedLotId) : null;

        return [
            'component' => $this->componentData($part->serial_no ?? $part->psn, $part->material, $lot, 'received_unbound', null),
            'bindings' => [],
        ];
    }

    private function componentData(string $identifier, ?Material $material, ?MaterialLot $lot, string $status, ?string $capturedTrackingType = null): array
    {
        return [
            'identifier' => $identifier, 'material_id' => $material?->id, 'material_code' => $material?->code,
            'material_name' => $material?->name, 'tracking_type' => $capturedTrackingType ?? $material?->tracking_type,
            'captured_tracking_type' => $capturedTrackingType, 'material_tracking_type' => $material?->tracking_type,
            'lot_id' => $lot?->id, 'lot_number' => $lot?->lot_number, 'supplier_lot' => $lot?->supplier_lot_no,
            'status' => $status,
        ];
    }

    private function preassembly(string $code, $units): ?array
    {
        $identifiers = ['c.serial_unit_id', 'u.serial_no', 'u.psn', 'o.id as order_id', 'o.order_no'];
        $row = DB::table(PreassemblyInventory::PARTS.' as p')->join('execution_cards as c', 'c.id', '=', 'p.source_card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->join('work_orders as o', 'o.id', '=', 'u.work_order_id')
            ->join(PreassemblyInventory::BATCHES.' as batch', fn ($join) => $join->on('batch.id', '=', 'p.preassembly_batch_id')
                ->on('batch.work_order_id', '=', 'o.id'))
            ->where('p.code', strtoupper($code))->whereIn('c.serial_unit_id', (clone $units)->select('id'))
            ->first(['p.id', 'p.code', 'p.preassembly_batch_id', 'p.recorded_at', 'batch.code as batch_code', ...$identifiers]);
        if (! $row) {
            return null;
        }
        $edges = DB::table(PreassemblyInventory::BINDINGS.' as b')->join('execution_cards as c', 'c.id', '=', 'b.card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->join('work_orders as o', 'o.id', '=', 'u.work_order_id')
            ->where('b.preassembly_part_id', $row->id)->whereIn('c.serial_unit_id', (clone $units)->select('id'))
            ->orderBy('b.id')->limit(self::LIMIT + 1)->get(['b.id', 'b.step_no', 'b.bound_at', 'b.detached_at', ...$identifiers]);

        return ['part' => $row, 'bindings' => $edges->take(self::LIMIT), 'truncated' => $edges->count() > self::LIMIT];
    }

    public function unit(ExecutionRequest $request)
    {
        $unit = $this->trace->find($request->validated('serial'), $request->user());
        abort_unless($unit, 404);
        $data = $this->trace->details($unit);
        $data['tests'] = collect($data['tests'])->map(function (array $row) use ($unit) {
            if (! empty($row['evidence'])) {
                $row['evidence'] = route('after-sales.mes.trace-test', ['test' => $row['id'], 'serial' => $unit->serial_no], false);
            }

            return $row;
        });
        $data['packing_list_available'] = $unit->pallet !== null || $unit->carton !== null;
        $data['packing_list_url'] = $data['packing_list_available'] ? route('after-sales.mes.packing-list', ['serial' => $unit->serial_no], false) : null;
        if ($data['shipment'] !== null) {
            $data['shipment']['packing_list_available'] = $data['packing_list_available'];
            $data['shipment']['packing_list_url'] = $data['packing_list_url'];
        }

        return ExecutionJson::success($data);
    }

    public function test(AfterSalesTraceRequest $request, int $test)
    {
        return app(AfterSalesTraceController::class)->evidence($request, $this->trace, $test);
    }

    public function photo(AfterSalesTraceRequest $request, int $id)
    {
        return app(AfterSalesTraceController::class)->inspectionEvidence($request, $this->trace, $id);
    }

    public function packingList(AfterSalesTraceRequest $request, ShippedPackingList $packing)
    {
        $unit = $this->trace->find($request->validated('serial'), $request->user());
        abort_unless($unit, 404);

        return $packing->download($unit);
    }
}
