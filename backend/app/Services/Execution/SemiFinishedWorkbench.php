<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SemiFinishedWorkbench
{
    public function __construct(private SemiFinishedStockService $stock) {}

    public function forUser(User $actor, array $filters, int $perPage): array
    {
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->select('id', 'order_no', 'product_type_id');
        $cards = DB::table('execution_cards as c')
            ->joinSub($orders, 'wo', 'wo.id', '=', 'c.work_order_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->whereColumn('u.work_order_id', 'wo.id')->where('u.tenant_id', $actor->tenant_id);
        $search = trim((string) ($filters['q'] ?? ''));
        $term = $search === '' ? null : '%'.$search.'%';
        $canStore = SemiFinishedStockService::authorized($actor);
        $pending = $this->pending($actor, clone $cards, $term, $perPage, (int) ($filters['pending_page'] ?? $filters['page'] ?? 1));
        $parents = DB::table('serial_units as p')->where('p.tenant_id', $actor->tenant_id)
            ->joinSub($orders, 'target', 'target.id', '=', 'p.work_order_id')
            ->select('p.id', 'p.serial_no', 'p.work_order_id', 'target.order_no');
        $receipts = $this->receipts($actor, $cards, $parents, $term);
        $counts = (clone $receipts)->select([])->selectRaw('count(*) as total, count(binding.id) as installed')->first();
        $stocked = $receipts->latest('r.received_at')->latest('r.id')
            ->paginate($perPage, ['*'], 'stocked_page', (int) ($filters['stocked_page'] ?? $filters['page'] ?? 1), (int) $counts->total)
            ->through($this->stockedUnit(...));

        return [
            'summary' => ['pending' => $pending->total(), 'stocked' => $stocked->total() - $counts->installed, 'installed' => (int) $counts->installed],
            'can_store' => $canStore,
            'pending_units' => $pending->items(),
            'stocked_units' => $stocked->items(),
            'pagination' => ['pending' => $this->page($pending), 'stocked' => $this->page($stocked)],
            'locations' => $this->stock->locationOptions($actor),
        ];
    }

    private function pending(User $actor, Builder $cards, ?string $term, int $perPage, int $page): LengthAwarePaginator
    {
        // Use the release frozen on the card. A newer release on the order may have a different end mode.
        $pending = $cards->join('execution_releases as rel', 'rel.id', '=', 'c.release_id')
            ->whereColumn('rel.work_order_id', 'wo.id')->where('rel.plan->end_mode', 'semi_finished')
            ->whereNotNull('c.completed_at')->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)
            ->whereNotExists(fn ($q) => $q->from(PreassemblyInventory::BATCHES)->whereColumn('work_order_id', 'wo.id'))
            ->whereNotExists(fn ($q) => $q->from(SemiFinishedStockService::RECEIPTS)->whereColumn('card_id', 'c.id'))
            ->when($term, fn ($q) => $q->where(fn ($q) => $q->whereLike('wo.order_no', $term)
                ->orWhereLike('u.serial_no', $term)->orWhereLike('u.psn', $term)
                ->orWhereExists(fn ($match) => $match->from('materials as m')
                    ->join('process_templates as t', 't.id', '=', 'm.producing_process_template_id')
                    ->where('m.tenant_id', $actor->tenant_id)->where('t.tenant_id', $actor->tenant_id)
                    ->whereNull('m.deleted_at')->whereNull('t.deleted_at')
                    ->where('m.is_active', true)->where('m.is_manufactured', true)
                    ->whereColumn('t.product_type_id', 'wo.product_type_id')
                    ->where(fn ($q) => $q->whereLike('m.code', $term)->orWhereLike('m.name', $term)))))
            ->orderBy('c.completed_at')->orderBy('c.id')->paginate($perPage, ['c.*'], 'pending_page', $page);
        if ($pending->isEmpty()) {
            return $pending;
        }

        // Only evaluate eligibility for visible, completed candidates on this page.
        $rows = $pending->getCollection();
        $units = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('id', $rows->pluck('serial_unit_id'))
            ->with('workOrder.productRevision')->get()->keyBy('id');
        $plans = DB::table('execution_releases')->whereIn('id', $rows->pluck('release_id')->unique())->pluck('plan', 'id')
            ->map(fn ($raw) => json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
        $canStore = SemiFinishedStockService::authorized($actor);

        return $pending->through(function ($card) use ($units, $plans, $canStore) {
            $unit = $units[$card->serial_unit_id];
            $state = $this->stock->canStore($unit, $card, $plans[$card->release_id], $unit->workOrder);

            return [
                ...$unit->only('id', 'serial_no', 'psn', 'work_order_id'), 'order_no' => $unit->workOrder->order_no,
                'completed_at' => Carbon::parse($card->completed_at)->toIso8601String(),
                'material' => $state['material'], 'lifecycle_status' => 'pending',
                'can_store' => $canStore && $state['eligible'] && ! $state['stored'], 'reason' => $state['reason'],
            ];
        });
    }

    private function receipts(User $actor, Builder $cards, Builder $parents, ?string $term): Builder
    {
        // Keep the installation state even when the destination line is outside the actor's scope.
        return $cards->join(SemiFinishedStockService::RECEIPTS.' as r', 'r.card_id', '=', 'c.id')
            ->where('r.tenant_key', $actor->tenant_id ?? 0)->whereColumn('r.serial_unit_id', 'u.id')->whereColumn('r.work_order_id', 'wo.id')
            ->join('materials as m', 'm.id', '=', 'r.material_id')->where('m.tenant_id', $actor->tenant_id)
            ->join('material_lots as lot', 'lot.id', '=', 'r.material_lot_id')->where('lot.tenant_id', $actor->tenant_id)
            ->join('stock_documents as doc', 'doc.id', '=', 'r.stock_document_id')->where('doc.tenant_id', $actor->tenant_id)
            ->join('warehouses as w', 'w.id', '=', 'doc.warehouse_id')->where('w.tenant_id', $actor->tenant_id)
            ->join('receiving_locations as loc', 'loc.id', '=', 'r.location_id')->where('loc.tenant_id', $actor->tenant_id)
            ->leftJoin('serial_unit_components as binding', fn ($join) => $join->on('binding.component_serial_unit_id', '=', 'u.id')
                ->where('binding.tenant_id', $actor->tenant_id)->whereNull('binding.unbound_at'))
            ->leftJoinSub($parents, 'parent', 'parent.id', '=', 'binding.serial_unit_id')
            ->when($term, fn ($q) => $q->where(fn ($q) => $q->whereLike('wo.order_no', $term)
                ->orWhereLike('u.serial_no', $term)->orWhereLike('u.psn', $term)
                ->orWhereLike('m.code', $term)->orWhereLike('m.name', $term)->orWhereLike('lot.lot_number', $term)
                ->orWhereLike('parent.serial_no', $term)->orWhereLike('parent.order_no', $term)))
            ->select([
                'u.id', 'u.serial_no', 'u.psn', 'wo.id as work_order_id', 'wo.order_no', 'c.completed_at', 'r.received_at',
                'm.id as material_id', 'm.code as material_code', 'm.name as material_name', 'lot.id as lot_id', 'lot.lot_number',
                'doc.id as document_id', 'doc.document_no', 'loc.id as location_id', 'loc.code as location_code', 'loc.name as location_name',
                'w.id as warehouse_id', 'w.code as warehouse_code', 'w.name as warehouse_name',
                'binding.id as binding_id', 'parent.id as parent_id', 'parent.serial_no as parent_serial_no',
                'parent.work_order_id as parent_order_id', 'parent.order_no as parent_order_no',
            ]);
    }

    private function stockedUnit(object $row): array
    {
        return [
            'id' => $row->id, 'serial_no' => $row->serial_no, 'psn' => $row->psn,
            'work_order_id' => $row->work_order_id, 'order_no' => $row->order_no,
            'completed_at' => $row->completed_at ? Carbon::parse($row->completed_at)->toIso8601String() : null,
            'received_at' => Carbon::parse($row->received_at)->toIso8601String(),
            'lifecycle_status' => $row->binding_id ? 'installed' : 'stocked',
            'material' => ['id' => $row->material_id, 'code' => $row->material_code, 'name' => $row->material_name],
            'lot' => ['id' => $row->lot_id, 'lot_number' => $row->lot_number],
            'document' => ['id' => $row->document_id, 'document_no' => $row->document_no],
            'warehouse' => ['id' => $row->warehouse_id, 'code' => $row->warehouse_code, 'name' => $row->warehouse_name],
            'location' => ['id' => $row->location_id, 'code' => $row->location_code, 'name' => $row->location_name],
            'parent' => $row->parent_id ? [
                'id' => $row->parent_id, 'serial_no' => $row->parent_serial_no,
                'work_order_id' => $row->parent_order_id, 'order_no' => $row->parent_order_no,
            ] : null,
        ];
    }

    private function page(LengthAwarePaginator $page): array
    {
        return [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'last_page' => $page->lastPage(),
        ];
    }
}
