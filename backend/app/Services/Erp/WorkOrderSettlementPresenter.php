<?php

namespace App\Services\Erp;

use App\Models\AdditionalCost;
use App\Models\AllocationLotPick;
use App\Models\BatchStep;
use App\Models\MaterialAllocation;
use App\Models\ScrapEntry;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Services\Production\ProductionCostService;
use App\Services\Production\StepTimeService;
use App\Support\CurrencyRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Settlement sections of the ERP work-order export (`?include=`): what an ERP
 * needs to close a production order in one call — actual material consumption
 * with lots, scrap, and costs.
 *
 * Sources (the same ones the rest of the application uses):
 *  - consumption: the work order's material allocations, where the work-order
 *    page records consumption (consumed / scrap / returned qty) and lot picks;
 *    execution orders use component bindings and line-side consumption instead;
 *  - scrap: the order's scrap entries (soft-deleted ones excluded) and unit decisions;
 *  - costs: ProductionCostService buckets with actual execution materials
 *    replacing the BOM estimate on released orders. There is no
 *    machine-cost model in the application, so none is emitted;
 *  - operations: every batch step with its standard, operator-confirmed and
 *    recorded operator (labor) and machine minutes (#400), for an ERP that
 *    costs time itself.
 *
 * Read-only. Every child row is reached through the order's own relations, so
 * the order's tenant scope bounds everything returned. Person names (workers,
 * reporters) are intentionally left out.
 */
class WorkOrderSettlementPresenter
{
    public function __construct(private ProductionCostService $costs) {}

    private function reportingCurrency(): string
    {
        return CurrencyRegistry::current();
    }

    /**
     * Eager-load the shared order relations. Execution journals are aggregated
     * separately for each released order requesting the corresponding section.
     *
     * @param  list<string>  $includes
     */
    public function relations(array $includes): array
    {
        $relations = [];

        if (in_array('consumption', $includes, true) || in_array('costs', $includes, true)) {
            // One column list for both sections: two different constraints on the
            // same path would make the later one win and drop columns. A material
            // archived after the order closed is still the material that was used —
            // the ERP needs its code to post the consumption.
            $relations['materialAllocations.material'] = fn ($q) => $q->withTrashed()->select('id', 'code', 'name', 'unit_of_measure', 'unit_price', 'price_currency');
        }

        if (in_array('consumption', $includes, true)) {
            // A lot archived after the order closed is still the lot that was used.
            $relations['materialAllocations.lotPicks.lot'] = fn ($q) => $q->withTrashed()->select('id', 'lot_number');
        }

        if (in_array('scrap', $includes, true)) {
            $relations['scrapEntries.scrapReason'] = fn ($q) => $q->withTrashed()->select('id', 'code', 'name', 'category');
            $relations['scrapEntries.batchStep'] = fn ($q) => $q->select('id', 'batch_id', 'step_number', 'name');
            $relations['scrapEntries.batchStep.batch'] = fn ($q) => $q->select('id', 'batch_number');
        }

        if (in_array('costs', $includes, true)) {
            // BOM fallback for materials without recorded consumption.
            $relations[] = 'productType.processTemplates.bomItems.material';
            $relations[] = 'productType.processTemplates.bomItems.templateStep';
            $relations[] = 'employeeActivities.worker';
            // wageGroup is attached by an optional module; eager-loading it
            // unconditionally is a 500 on an installation without it.
            if (Worker::hasModuleRelation('wageGroup')) {
                $relations[] = 'employeeActivities.worker.wageGroup';
            }
            $relations['additionalCosts.costSource'] = fn ($q) => $q->withTrashed()->select('id', 'code', 'name');
        }

        if (in_array('operations', $includes, true)) {
            $relations['batches.steps.workstation'] = fn ($q) => $q->withTrashed()->select('id', 'code', 'name');
        }

        return $relations;
    }

    /**
     * The requested sections for one (eager-loaded) work order, keyed by name.
     *
     * @param  list<string>  $includes
     * @return array<string, array>
     */
    public function sections(WorkOrder $wo, array $includes): array
    {
        $out = [];
        $actual = $wo->execution_release_id && array_intersect(['consumption', 'costs'], $includes)
            ? $this->executionConsumption($wo) : null;

        if (in_array('consumption', $includes, true)) {
            $out['consumption'] = $actual['lines'] ?? $this->consumption($wo);
        }
        if (in_array('scrap', $includes, true)) {
            $out['scrap'] = $this->scrap($wo);
        }
        if (in_array('costs', $includes, true)) {
            $out['costs'] = $this->costs($wo, $actual['costs'] ?? null);
        }
        if (in_array('operations', $includes, true)) {
            $out['operations'] = $this->operations($wo);
        }

        return $out;
    }

    /** Signed receipts are still stock. Only a binding or a consumption journal entry spends it. */
    private function executionConsumption(WorkOrder $wo): array
    {
        $bindings = DB::table('serial_unit_components as b')->join('serial_units as u', 'u.id', '=', 'b.serial_unit_id')
            ->where('u.work_order_id', $wo->id)->where('u.tenant_id', $wo->tenant_id)->where('b.tenant_id', $wo->tenant_id)
            ->where(fn ($q) => $q->whereNull('b.unbound_at')->orWhere('b.restores_lot_quota', false))
            ->selectRaw('b.material_id, b.material_lot_id, b.quantity as used_qty, 0 as scrap_qty, 0 as returned_qty, b.bound_at as booked_at');
        // Component ledger entries mirror the bindings above. Do not count them a second time.
        $movements = DB::table('lineside_movements')->where('tenant_id', $wo->tenant_id)->where('work_order_id', $wo->id)
            ->whereIn('movement_type', ['consumable_backflush', 'manual_consume', 'scrap_writeoff', 'return_to_warehouse'])
            ->selectRaw("material_id, material_lot_id,
                CASE WHEN movement_type IN ('consumable_backflush', 'manual_consume') THEN -quantity_delta ELSE 0 END as used_qty,
                CASE WHEN movement_type = 'scrap_writeoff' THEN -quantity_delta ELSE 0 END as scrap_qty,
                CASE WHEN movement_type = 'return_to_warehouse' THEN -quantity_delta ELSE 0 END as returned_qty,
                occurred_at as booked_at");
        $rows = DB::query()->fromSub($bindings->unionAll($movements), 'x')
            ->join('materials as m', 'm.id', '=', 'x.material_id')->where('m.tenant_id', $wo->tenant_id)
            ->leftJoin('material_lots as l', fn ($join) => $join->on('l.id', '=', 'x.material_lot_id')
                ->on('l.material_id', '=', 'm.id')->where('l.tenant_id', $wo->tenant_id))
            ->groupBy('m.id', 'm.code', 'm.name', 'm.unit_of_measure', 'm.unit_price', 'm.price_currency', 'l.lot_number')
            ->selectRaw('m.id, m.code, m.name, m.unit_of_measure, m.unit_price, m.price_currency, l.lot_number,
                SUM(x.used_qty) as used_qty, SUM(x.scrap_qty) as scrap_qty, SUM(x.returned_qty) as returned_qty, MAX(x.booked_at) as booked_at')
            ->orderBy('m.code')->orderBy('l.lot_number')->get()->groupBy('id');

        $lines = $costs = [];
        foreach ($rows as $lots) {
            $material = $lots->first();
            $qty = round((float) $lots->sum('used_qty'), 4);
            $lines[] = [
                'material_code' => $material->code, 'material_name' => $material->name, 'unit_of_measure' => $material->unit_of_measure,
                'consumed_qty' => $qty, 'scrap_qty' => round((float) $lots->sum('scrap_qty'), 4),
                'returned_qty' => round((float) $lots->sum('returned_qty'), 4),
                'status' => $qty > 0 ? MaterialAllocation::STATUS_CONSUMED : MaterialAllocation::STATUS_RETURNED,
                'consumed_at' => Carbon::parse($lots->max('booked_at'))->toIso8601String(),
                'lots' => $lots->whereNotNull('lot_number')->where('used_qty', '>', 0)
                    ->map(fn ($lot) => ['lot_number' => $lot->lot_number, 'quantity' => (float) $lot->used_qty])->values()->all(),
            ];
            if ($qty > 0) {
                $price = (float) $material->unit_price;
                $costs[] = [
                    'material_code' => $material->code, 'source' => 'actual', 'qty' => $qty, 'unit_price' => round($price, 4),
                    'currency' => $material->price_currency ?: $this->reportingCurrency(), 'line_total' => round($qty * $price, 2),
                ];
            }
        }

        return compact('lines', 'costs');
    }

    private function consumption(WorkOrder $wo): array
    {
        return $wo->materialAllocations
            ->filter(fn (MaterialAllocation $a) => (float) $a->consumed_qty > 0 || (float) $a->scrap_qty > 0)
            ->map(fn (MaterialAllocation $a) => [
                'material_code' => $a->material?->code,
                'material_name' => $a->material?->name,
                'unit_of_measure' => $a->material?->unit_of_measure,
                'consumed_qty' => (float) $a->consumed_qty,
                'scrap_qty' => (float) $a->scrap_qty,
                'returned_qty' => (float) $a->returned_qty,
                'status' => $a->status,
                'consumed_at' => $a->consumed_at?->toIso8601String(),
                'lots' => $a->lotPicks->map(fn (AllocationLotPick $pick) => [
                    'lot_number' => $pick->lot?->lot_number,
                    'quantity' => (float) $pick->picked_qty,
                ])->values()->all(),
            ])
            ->sortBy('material_code')
            ->values()
            ->all();
    }

    private function scrap(WorkOrder $wo): array
    {
        $entries = $wo->scrapEntries->sortBy('id');
        $decisions = $wo->execution_release_id
            ? DB::table('execution_scrap_decisions as d')->join('execution_cards as c', 'c.id', '=', 'd.original_card_id')
                ->where('c.work_order_id', $wo->id)->orderBy('d.id')->get(['d.reason', 'd.created_at'])
            : collect();

        return [
            'total_qty' => round($decisions->count() + (float) $entries->sum(fn (ScrapEntry $e) => (float) $e->quantity), 4),
            'entries' => $entries->map(fn (ScrapEntry $e) => [
                'quantity' => (float) $e->quantity,
                'reason' => $e->scrapReason ? [
                    'code' => $e->scrapReason->code,
                    'name' => $e->scrapReason->name,
                    'category' => $e->scrapReason->category,
                ] : null,
                'step' => $e->batchStep ? [
                    'batch_number' => $e->batchStep->batch?->batch_number,
                    'step_number' => $e->batchStep->step_number,
                    'name' => $e->batchStep->name,
                ] : null,
                'reported_at' => $e->reported_at?->toIso8601String(),
                'notes' => $e->notes,
            ])->concat($decisions->map(fn ($decision) => [
                'quantity' => 1, 'reason' => ['code' => 'EXECUTION_SCRAP', 'name' => $decision->reason, 'category' => 'execution'],
                'step' => null, 'reported_at' => Carbon::parse($decision->created_at)->toIso8601String(), 'notes' => null,
            ]))->values()->all(),
        ];
    }

    /** Every step of every batch with its times; labor and machine minutes are null when nothing was recorded. */
    private function operations(WorkOrder $wo): array
    {
        return $wo->batches->sortBy('batch_number')
            ->flatMap(fn ($batch) => $batch->steps->sortBy('step_number')->map(fn (BatchStep $s) => StepTimeService::operation($s, $batch)))
            ->values()
            ->all();
    }

    private function costs(WorkOrder $wo, ?array $actual): array
    {
        $currency = $this->reportingCurrency();
        $b = [
            'materials' => $actual === null ? $this->costs->materialCost($wo)
                : ['total' => round(array_sum(array_column($actual, 'line_total')), 2), 'items' => $actual],
            'labor' => $this->costs->laborCost($wo), 'additional' => $this->costs->additionalCost($wo),
        ];
        $total = round($b['materials']['total'] + $b['labor']['total'] + $b['additional']['total'], 2);
        $mixed = collect($b['materials']['items'])->contains(fn ($row) => $row['currency'] !== $currency)
            || $wo->additionalCosts->contains(fn ($cost) => $cost->currency && $cost->currency !== $currency);

        return [
            'currency' => $currency,
            'mixed_currency' => $mixed,
            'total_cost' => $total,
            'cost_per_unit' => $wo->produced_qty > 0 ? round($total / $wo->produced_qty, 4) : null,
            'materials' => [
                'total' => $b['materials']['total'],
                'items' => array_map(fn (array $i) => [
                    'material_code' => $i['material_code'],
                    'source' => $i['source'],
                    'qty' => $i['qty'],
                    'unit_price' => $i['unit_price'],
                    'currency' => $i['currency'],
                    'line_total' => $i['line_total'],
                ], $b['materials']['items']),
            ],
            'labor' => [
                'total' => $b['labor']['total'],
                // worker_name dropped on purpose: the code identifies the worker
                // to the ERP without exporting personal data.
                'items' => array_map(fn (array $i) => [
                    'worker_code' => $i['worker_code'],
                    'pay_type' => $i['pay_type'],
                    'basis' => $i['basis'],
                    'basis_unit' => $i['basis_unit'],
                    'rate' => $i['rate'],
                    'currency' => $currency,
                    'line_total' => $i['line_total'],
                ], $b['labor']['items']),
            ],
            'additional' => [
                'total' => $b['additional']['total'],
                'items' => $wo->additionalCosts->sortBy('id')->map(fn (AdditionalCost $c) => [
                    'description' => $c->description,
                    'cost_source_code' => $c->costSource?->code,
                    'cost_source_name' => $c->costSource?->name,
                    'amount' => round((float) $c->amount, 2),
                    'currency' => $c->currency ?: $currency,
                ])->values()->all(),
            ],
        ];
    }
}
