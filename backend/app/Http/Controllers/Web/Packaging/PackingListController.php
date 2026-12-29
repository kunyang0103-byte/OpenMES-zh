<?php

namespace App\Http\Controllers\Web\Packaging;

use App\Enums\PalletStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AfterSalesTraceRequest;
use App\Http\Requests\PrintMultipleLabelsRequest;
use App\Models\Pallet;
use App\Services\Packaging\LabelGenerator;
use App\Services\Packaging\SerialUnitPdfFontMetrics;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\DownloadName;
use App\Support\PalletPackingList;
use Barryvdh\DomPDF\Facade\Pdf;

/** The packing list that travels with a pallet: what is in every carton, by serial number. */
class PackingListController extends Controller
{
    public function __construct(private readonly LabelGenerator $labels) {}

    public function pallet(PrintMultipleLabelsRequest $request, Pallet $pallet)
    {
        $request->ensureVisible($pallet);

        return $this->render($pallet, PalletPackingList::data($pallet));
    }

    public function afterSales(AfterSalesTraceRequest $request, ShippedUnitTrace $trace)
    {
        $unit = $trace->find($request->validated('serial'), $request->user());
        $pallet = $unit?->pallet()->withTrashed()->where('tenant_id', $unit->tenant_id)->first();
        if (! $pallet) {
            $carton = $unit?->carton()->where('tenant_id', $unit->tenant_id)->whereNull('pallet_id')->first();
            abort_unless($carton && $unit->pallet_id === null, 404);
            // An unsaved header selects null pallet_id. The shipped-unit filter
            // in PalletPackingList still limits both queries to this serial.
            $pallet = (new Pallet)->forceFill([
                'tenant_id' => $unit->tenant_id,
                'pallet_no' => $carton->carton_no,
                'status' => PalletStatus::Shipped,
                'created_at' => $carton->created_at,
                'shipped_at' => $carton->shipped_at ?? $unit->shipped_at,
            ]);
        }

        return $this->render($pallet, PalletPackingList::data($pallet, $unit))
            ->header('Cache-Control', 'private, no-store');
    }

    private function render(Pallet $pallet, array $list)
    {
        $pdf = Pdf::loadView('packaging.pdf.packing-list', [
            'list' => $list,
            'qrPng' => $this->labels->qrPng($pallet->pallet_no, 200),
            'generatedAt' => now()->format('Y-m-d H:i'),
        ])->setPaper('a4');

        return SerialUnitPdfFontMetrics::register($pdf)->stream('packing-list-'.DownloadName::safe($pallet->pallet_no).'.pdf');
    }
}
