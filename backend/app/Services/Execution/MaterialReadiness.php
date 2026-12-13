<?php

namespace App\Services\Execution;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\InspectionPermissions;
use Illuminate\Support\Facades\DB;

class MaterialReadiness
{
    public function forOrder(WorkOrder $order, User $actor): array
    {
        $plan = Execution::plan($order->execution_release_id);
        $availability = $this->forPlan($plan, $actor);
        $releases = DB::table('execution_cards')->where('work_order_id', $order->id)->where('release_id', '!=', $order->execution_release_id)
            ->whereNull('completed_at')->distinct()->pluck('release_id');
        foreach ($releases as $id) {
            $previous = $this->forPlan(Execution::plan($id), $actor);
            foreach ($previous['items'] as $item) {
                if (! collect($availability['items'])->contains(fn ($active) => $active['code'] === $item['code'] && $active['revision'] === $item['revision'])) {
                    $availability['items'][] = $item;
                }
            }
        }

        return $availability;
    }

    /** Unissued warehouse stock, in the exact material revision frozen on the order. */
    public function forPlan(array $plan, User $actor): array
    {
        $bom = collect(Execution::directBom($plan))->filter(Execution::requiresMaterialBinding(...));
        $master = Material::where('tenant_id', $actor->tenant_id)->whereIn('id', $bom->pluck('id'))->get()->keyBy('id');
        $stock = DB::table('warehouse_stocks as s')->join('material_lots as l', 's.material_lot_id', '=', 'l.id')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')->leftJoin('purchase_receipts as r', 'r.inspection_id', '=', 'l.inspection_id')
            ->leftJoin('receiving_locations as loc', 'loc.id', '=', 'r.receiving_location_id')
            ->where('s.tenant_id', $actor->tenant_id)->where('l.tenant_id', $actor->tenant_id)->where('w.tenant_id', $actor->tenant_id)
            ->where('w.is_active', true)->whereNull('w.deleted_at')->whereNull('l.deleted_at')
            ->whereIn('s.material_id', $bom->pluck('id'))->whereColumn('s.material_id', 'l.material_id')->whereColumn('s.warehouse_id', 'l.warehouse_id')
            ->where(fn ($q) => $q->whereNull('l.expiry_date')->orWhereDate('l.expiry_date', '>=', today()))
            ->whereNotIn('l.id', \App\Services\Quality\MaterialLotStopService::stoppedLots())
            ->where('l.status', MaterialLot::STATUS_RELEASED)->where('l.quantity_available', '>', 0)->where('s.quantity', '>', 0)
            ->orderBy('l.received_at')->orderBy('l.id')->get(['l.material_id', 'l.lot_number', 'l.extra_data', 's.quantity as balance', 'l.quantity_available',
                'w.code as warehouse', 'loc.code as bin', 'r.id as receipt_id', 'r.material_revision']);
        $items = [];
        $capacity = null;
        $steps = collect($plan['steps'] ?? [])->pluck('name', 'number');
        foreach ($bom->groupBy(fn ($m) => json_encode([$m['id'], $m['revision']])) as $entries) {
            $m = $entries->first();
            $lots = [];
            foreach ($stock->where('material_id', $m['id']) as $s) {
                $revision = $s->material_revision ?? (json_decode($s->extra_data ?? '{}', true)['revision'] ?? null);
                if ($revision !== $m['revision']) {
                    continue;
                }
                $lots[] = ['code' => $s->lot_number, 'warehouse' => $s->warehouse, 'bin' => $s->bin, 'qty' => min((float) $s->balance, (float) $s->quantity_available),
                    'label_url' => $s->receipt_id && $actor->checkPermissionTo(InspectionPermissions::RECEIVE) ? '/operator/receiving/'.$s->receipt_id.'/label' : null];
            }
            $need = (float) $entries->sum('qty');
            $available = round(array_sum(array_column($lots, 'qty')), 4);
            $canMake = $need > 0 ? (int) floor(round($available / $need, 8)) : 0;
            $capacity = $capacity === null ? $canMake : min($capacity, $canMake);
            $items[] = ['code' => $m['code'], 'name' => $master->get($m['id'])?->name, 'revision' => $m['revision'], 'per_unit' => $need,
                'unit' => $master->get($m['id'])?->unit_of_measure, 'available' => $available, 'lots' => $lots,
                'steps' => $entries->map(fn ($entry) => ['number' => $entry['step'], 'name' => $steps->get($entry['step']), 'qty' => $entry['qty']])->values()->all()];
        }

        return ['capacity' => $capacity ?? 0, 'items' => $items];
    }
}
