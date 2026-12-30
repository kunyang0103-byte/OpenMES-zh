<?php

namespace App\Services\Packaging;

use App\Enums\PalletStatus;
use App\Models\PackagingScanLog;
use App\Models\Pallet;
use App\Models\ScrapEntry;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\WorkOrder;
use App\Models\WorkOrderShiftEntry;
use App\Support\ShiftWindow;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles a shift's flow for the handover screen: produced (shift entries and serial completions)
 * minus scrap = good, vs packed (scan logs) vs WIP (open pallets + unpacked)
 * vs shipped (shipped pallets), with the differences flagged. All figures are
 * scoped to the active shift window (ShiftWindow) and an optional production line.
 */
class ShiftHandoverCalculator
{
    public function compute(?int $lineId = null, ?int $tenantId = null): array
    {
        $tenantId ??= auth()->user()?->tenant_id;
        $window = ShiftWindow::current($lineId, Shift::forActiveTenantLines($tenantId));
        $start = $window->start;
        $end = $window->end;
        $shiftId = $window->shift?->id;
        $orders = WorkOrder::where('tenant_id', $tenantId)->when($lineId, fn ($q) => $q->where('line_id', $lineId))->select('id');
        $byLine = fn ($query) => $query->whereIn('work_order_id', clone $orders);

        // A released serial order may still have legacy shift entries. Count each unit once,
        // preferring the card timestamp and falling back to the serial's production stamp.
        $legacy = WorkOrderShiftEntry::whereIn('work_order_id', (clone $orders)->whereNull('execution_release_id'))
            ->whereDate('production_date', $window->businessDate)
            ->when($shiftId, fn ($q) => $q->where('shift_id', $shiftId))->sum('quantity');
        $serial = SerialUnit::where('serial_units.tenant_id', $tenantId)
            ->whereIn('serial_units.work_order_id', (clone $orders)->whereNotNull('execution_release_id'))
            ->leftJoin('execution_cards as c', fn ($join) => $join->on('c.serial_unit_id', '=', 'serial_units.id')
                ->on('c.work_order_id', '=', 'serial_units.work_order_id'))
            ->where('serial_units.status', '!=', SerialUnit::STATUS_SCRAPPED)
            ->where(fn ($q) => $q->where(fn ($card) => $card->where('c.completed_at', '>=', $start)->where('c.completed_at', '<', $end))
                ->orWhere(fn ($unit) => $unit->whereNull('c.completed_at')
                    ->where('serial_units.produced_at', '>=', $start)->where('serial_units.produced_at', '<', $end)))
            ->distinct()->count('serial_units.id');
        // The serial query counts good completions only. Add decisions to gross output and scrap together.
        $decisions = DB::table('execution_scrap_decisions as d')->join('execution_cards as c', 'c.id', '=', 'd.original_card_id')
            ->whereIn('c.work_order_id', clone $orders)
            ->where('d.created_at', '>=', $start)->where('d.created_at', '<', $end)->count();
        $produced = (int) round((float) $legacy) + $serial + $decisions;

        // Scrap reported during the window.
        $scrap = $decisions + (int) round((float) $byLine(
            ScrapEntry::query()
                ->where('reported_at', '>=', $start)->where('reported_at', '<', $end)
                ->when($shiftId, fn ($q) => $q->where('shift_id', $shiftId))
        )->sum('quantity'));

        $good = max(0, $produced - $scrap);

        // Packed — pieces scanned at the packing station during the window.
        $serialPacked = SerialUnit::where('tenant_id', $tenantId)->where('status', '!=', SerialUnit::STATUS_SCRAPPED)
            ->whereIn('work_order_id', (clone $orders)->whereNotNull('execution_release_id'))
            ->where('packed_at', '>=', $start)->where('packed_at', '<', $end);
        // Older stations logged only EAN scans, even on released orders. Prefer serials per order.
        $packed = $serialPacked->count() + $byLine(PackagingScanLog::query())
            ->whereNotIn('work_order_id', (clone $serialPacked)->select('work_order_id'))
            ->where('scanned_at', '>=', $start)->where('scanned_at', '<', $end)->count();

        // WIP — open pallets (their accumulated qty) + still-unpacked good output.
        $openPalletsQuery = $byLine(Pallet::where('tenant_id', $tenantId)->where('status', PalletStatus::Open->value));
        $openPalletsQty = (int) $openPalletsQuery->sum('qty');
        $openPalletsCount = (int) $openPalletsQuery->count();
        $unpacked = max(0, $good - $packed);
        $wipTotal = $openPalletsQty + $unpacked;

        // Shipped — pallets dispatched during the window. Attributed by the
        // one-time shipped_at stamp (not updated_at, which any later edit moves).
        $shipped = (int) $byLine(
            Pallet::where('tenant_id', $tenantId)
                ->where('status', PalletStatus::Shipped->value)
                ->where('shipped_at', '>=', $start)->where('shipped_at', '<', $end)
        )->sum('qty');

        $discrepancies = $this->discrepancies($good, $packed, $shipped, $unpacked);

        $openPallets = $byLine(
            Pallet::where('tenant_id', $tenantId)
                ->where('status', PalletStatus::Open->value)
                ->with('workOrder:id,order_no')
        )->orderByDesc('updated_at')->limit(100)->get()
            ->map(fn (Pallet $p) => [
                'id' => $p->id,
                'pallet_no' => $p->pallet_no,
                'order_no' => $p->workOrder?->order_no,
                'qty' => (int) $p->qty,
            ])->all();

        return [
            'line_id' => $lineId,
            'shift_id' => $shiftId,
            'shift' => $window->shiftPayload(),
            'window' => [
                'start' => $start->toIso8601String(),
                'end' => $end->toIso8601String(),
                'business_date' => $window->businessDate,
            ],
            'produced_qty' => $produced,
            'scrap_qty' => $scrap,
            'good_qty' => $good,
            'packed_qty' => $packed,
            'wip_open_pallets_qty' => $openPalletsQty,
            'wip_open_pallets_count' => $openPalletsCount,
            'wip_unpacked_qty' => $unpacked,
            'wip_total_qty' => $wipTotal,
            'shipped_qty' => $shipped,
            'discrepancies' => $discrepancies,
            'open_pallets' => $openPallets,
        ];
    }

    /**
     * Named, human-readable differences worth a supervisor's attention.
     */
    private function discrepancies(int $good, int $packed, int $shipped, int $unpacked): array
    {
        $out = [];

        if ($unpacked > 0) {
            $out['unpacked'] = [
                'label' => __('Good output not yet packed'),
                'value' => $unpacked,
                'severity' => 'warning',
            ];
        }

        $awaitingShipment = max(0, $packed - $shipped);
        if ($awaitingShipment > 0) {
            $out['awaiting_shipment'] = [
                'label' => __('Packed but not yet shipped'),
                'value' => $awaitingShipment,
                'severity' => 'info',
            ];
        }

        // Packed exceeding good output points at a data/count problem.
        if ($packed > $good) {
            $out['over_packed'] = [
                'label' => __('Packed exceeds good output — check counts'),
                'value' => $packed - $good,
                'severity' => 'danger',
            ];
        }

        return $out;
    }
}
