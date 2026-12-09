<?php

namespace App\Services\Traceability;

use App\Enums\ShipmentStatus;
use App\Models\SerialUnit;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Services\Execution\Execution;
use App\Support\DownloadName;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Adapter\CPDF;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ShippedPackingList
{
    /** Freeze the single-unit document while shipment confirmation holds the load locks. */
    public function freeze(Shipment $shipment, Collection $loaded): void
    {
        $dispatch = DB::table('execution_dispatch_units as d')->join('execution_cards as c', 'c.id', '=', 'd.card_id')
            ->where('d.shipment_id', $shipment->id)->get(['d.id', 'c.serial_unit_id']);
        if ($dispatch->isEmpty()) {
            return;
        }
        $units = SerialUnit::where('tenant_id', $shipment->tenant_id)->whereIn('id', $dispatch->pluck('serial_unit_id'))
            ->with('carton', 'pallet')->get()->keyBy('id');
        foreach ($dispatch as $row) {
            $unit = $units->get($row->serial_unit_id);
            $item = $unit ? $loaded->first(fn (ShipmentItem $item) => $this->matches($item, $unit)) : null;
            abort_unless($unit && $item && $unit->status === SerialUnit::STATUS_SHIPPED && $unit->shipped_at, 409);
            $snapshot = Execution::json($this->snapshot($unit, $shipment, $item));
            DB::table('execution_dispatch_units')->where('id', $row->id)->update([
                'packing_list_snapshot' => $snapshot, 'packing_list_snapshot_sha256' => hash('sha256', $snapshot),
            ]);
        }
    }

    public function download(SerialUnit $unit): Response
    {
        return DB::transaction(function () use ($unit) {
            $confirmed = DB::table('execution_dispatch_units as d')
                ->join('execution_cards as c', 'c.id', '=', 'd.card_id')->join('shipments as s', 's.id', '=', 'd.shipment_id')
                ->where('c.serial_unit_id', $unit->id)->where('s.tenant_id', $unit->tenant_id)
                ->first(['d.id', 'd.shipment_id', 's.status', 's.confirmed_at']);
            $dispatch = null;
            if ($confirmed) {
                abort_unless($confirmed->status === ShipmentStatus::Confirmed->value && $confirmed->confirmed_at, 409);
                $dispatch = DB::table('execution_dispatch_units')->where('shipment_id', $confirmed->shipment_id)
                    ->where('id', $confirmed->id)->lockForUpdate()->firstOrFail();
            }
            if ($dispatch?->packing_list_snapshot !== null) {
                $digest = hash('sha256', $dispatch->packing_list_snapshot);
                abort_unless($dispatch->packing_list_snapshot_sha256 && hash_equals($dispatch->packing_list_snapshot_sha256, $digest), 409,
                    'The confirmed packing-list snapshot failed its integrity check.');
                $snapshot = json_decode($dispatch->packing_list_snapshot, true, flags: JSON_THROW_ON_ERROR);
                abort_unless(($snapshot['unit_id'] ?? null) === $unit->id && ($snapshot['serial'] ?? null) === $unit->serial_no
                    && ($snapshot['shipment_id'] ?? null) === (int) $dispatch->shipment_id, 409);
            } else {
                $snapshot = $this->legacySnapshot($unit, $dispatch?->shipment_id);
                $digest = hash('sha256', Execution::json($snapshot));
            }

            $bytes = $this->render($snapshot, $digest);
            $pdfDigest = hash('sha256', $bytes);
            if ($dispatch?->packing_list_pdf_sha256) {
                abort_unless(hash_equals($dispatch->packing_list_pdf_sha256, $pdfDigest), 409,
                    'The packing-list PDF failed its integrity check.');
            } elseif ($dispatch?->packing_list_snapshot !== null) {
                DB::table('execution_dispatch_units')->where('id', $dispatch->id)->update(['packing_list_pdf_sha256' => $pdfDigest]);
            }

            return response($bytes, 200, ['Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="packing-list-'.DownloadName::safe($unit->serial_no).'.pdf"',
                'X-Content-SHA256' => $pdfDigest]);
        });
    }

    private function legacySnapshot(SerialUnit $unit, ?int $shipmentId): array
    {
        $unit->load([
            'carton' => fn ($q) => $q->where('tenant_id', $unit->tenant_id),
            'pallet' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
        ]);
        abort_unless($unit->pallet || $unit->carton, 404);
        $confirmed = fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id)
            ->where('status', ShipmentStatus::Confirmed)->whereNotNull('confirmed_at')
            ->when($shipmentId === null, fn ($q) => $q->where('confirmed_at', '<=', $unit->shipped_at));
        $item = ShipmentItem::withTrashed()->where('tenant_id', $unit->tenant_id)->whereNotNull('loaded_at')
            ->when($shipmentId, fn ($q) => $q->where('shipment_id', $shipmentId))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('unit_type', ShipmentItem::TYPE_PALLET)->where('pallet_id', $unit->pallet?->id ?? 0))
                ->orWhere(fn ($q) => $q->where('unit_type', ShipmentItem::TYPE_CARTON)->where('carton_id', $unit->carton?->id ?? 0)))
            ->whereHas('shipment', $confirmed)->with(['shipment' => $confirmed])->latest('loaded_at')->latest('id')->first();
        abort_if($shipmentId !== null && ! $item, 409, 'The confirmed shipment does not include the unit’s container.');

        // Directly shipped legacy units can predate shipment loading records.
        return $this->snapshot($unit, $item?->shipment, $item);
    }

    private function matches(ShipmentItem $item, SerialUnit $unit): bool
    {
        return $item->tenant_id === $unit->tenant_id && $item->isLoaded() && match ($item->unit_type) {
            ShipmentItem::TYPE_PALLET => $unit->pallet_id !== null && (int) $item->pallet_id === (int) $unit->pallet_id,
            ShipmentItem::TYPE_CARTON => $unit->carton_id !== null && (int) $item->carton_id === (int) $unit->carton_id,
            default => false,
        };
    }

    private function snapshot(SerialUnit $unit, ?Shipment $shipment, ?ShipmentItem $item): array
    {
        $carton = $unit->carton?->tenant_id === $unit->tenant_id ? $unit->carton?->carton_no : null;
        $pallet = $unit->pallet?->tenant_id === $unit->tenant_id ? $unit->pallet?->pallet_no : null;

        return [
            'unit_id' => $unit->id,
            'serial' => $unit->serial_no,
            'shipment_id' => $shipment?->id,
            'shipment_item_id' => $item?->id,
            'shipment' => $shipment?->shipment_no,
            'shipped_at' => ($shipment?->confirmed_at ?? $unit->shipped_at)->utc()->toIso8601String(),
            'carton' => $item?->unit_type === ShipmentItem::TYPE_CARTON ? $item->identifier : $carton,
            'pallet' => $item?->unit_type === ShipmentItem::TYPE_PALLET ? $item->identifier : $pallet,
        ];
    }

    private function render(array $snapshot, string $digest): string
    {
        $rows = [
            'Serial number' => $snapshot['serial'],
            'Shipment' => $snapshot['shipment'],
            'Shipped at (UTC)' => $snapshot['shipped_at'],
            'Pallet' => $snapshot['pallet'],
            'Carton' => $snapshot['carton'],
        ];
        $table = collect($rows)->filter()->map(fn ($value, $label) => '<tr><th>'.e($label).'</th><td>'.e($value).'</td></tr>')->implode('');
        $pdf = Pdf::loadHTML('<html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans;font-size:12pt}th{text-align:left;padding-right:20pt}</style>'
            .'</head><body><h1>Packing list</h1><table>'.$table.'</table><p>Quantity: 1</p></body></html>')->setPaper('a4');
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        abort_unless($canvas instanceof CPDF, 500);
        $date = 'D:'.Carbon::parse($snapshot['shipped_at'])->utc()->format('YmdHis').'Z';
        $canvas->get_cpdf()->addInfo('CreationDate', $date);
        $canvas->get_cpdf()->addInfo('ModDate', $date);
        $canvas->get_cpdf()->fileIdentifier = substr($digest, 0, 32);

        return $pdf->output();
    }
}
