<?php

namespace App\Http\Controllers\Web\Packaging;

use App\Http\Controllers\Controller;
use App\Http\Requests\AfterSalesTraceRequest;
use App\Models\Pallet;
use App\Services\Packaging\LabelGenerator;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\PalletPackingList;
use Barryvdh\DomPDF\Facade\Pdf;

/** The packing list that travels with a pallet: what is in every carton, by serial number. */
class PackingListController extends Controller
{
    public function __construct(private readonly LabelGenerator $labels) {}

    public function pallet(Pallet $pallet)
    {
        return $this->render($pallet, PalletPackingList::data($pallet));
    }

    public function afterSales(AfterSalesTraceRequest $request, ShippedUnitTrace $trace)
    {
        $unit = $trace->find($request->validated('serial'), $request->user());
        $pallet = $unit?->pallet()->withTrashed()->where('tenant_id', $unit->tenant_id)->first();
        abort_unless($pallet, 404);

        return $this->render($pallet, PalletPackingList::data($pallet, $unit))
            ->header('Cache-Control', 'private, no-store');
    }

    private function render(Pallet $pallet, array $list)
    {
        return Pdf::loadView('packaging.pdf.packing-list', [
            'list' => $list,
            'qrPng' => $this->labels->qrPng($pallet->pallet_no, 200),
            'generatedAt' => now()->format('Y-m-d H:i'),
        ])->setPaper('a4')->stream('packing-list-'.\App\Support\DownloadName::safe($pallet->pallet_no).'.pdf');
    }
}
