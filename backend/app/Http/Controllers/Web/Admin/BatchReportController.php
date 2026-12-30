<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Services\Packaging\SerialUnitPdfFontMetrics;
use App\Support\DownloadName;
use Barryvdh\DomPDF\Facade\Pdf;
use Inertia\Inertia;

class BatchReportController extends Controller
{
    public function show(Batch $batch)
    {
        $data = $this->gatherReportData($batch);

        return Inertia::render('admin/reports/BatchReport', $data);
    }

    public function pdf(Batch $batch)
    {
        $data = $this->gatherReportData($batch);

        $pdf = Pdf::loadView('admin.reports.batch-report-pdf', $data)
            ->setPaper('a4', 'portrait');

        $filename = 'report-'.DownloadName::safe($batch->lot_number ?? 'batch-'.$batch->id).'.pdf';

        return SerialUnitPdfFontMetrics::register($pdf)->download($filename);
    }

    private function gatherReportData(Batch $batch): array
    {
        $batch->load([
            'workOrder' => fn ($query) => $query->withTrashed()->with([
                'line' => fn ($line) => $line->withTrashed(),
                'productType' => fn ($product) => $product->withTrashed(),
            ]),
            'workstation',
            'steps.startedBy',
            'steps.completedBy',
            'processConfirmations.confirmedBy',
            'qualityChecks.samples',
            'qualityChecks.checkedBy',
            'packagingChecklist',
            'releasedBy',
        ]);

        $workOrder = $batch->workOrder;
        abort_if(auth()->check() && $workOrder && $workOrder->tenant_id !== auth()->user()->tenant_id, 404);
        $snapshot = $workOrder?->process_snapshot ?? [];
        $bom = $snapshot['bom'] ?? [];

        $bomWithTotals = array_map(function ($item) use ($batch) {
            if (! is_array($item)) {
                return [];
            }

            $qtyPerUnit = $item['quantity_per_unit'] ?? $item['quantity'] ?? null;
            $scrapPct = (float) ($item['scrap_percentage'] ?? 0);
            if ($qtyPerUnit !== null && is_numeric($qtyPerUnit)) {
                $baseQty = (float) $qtyPerUnit * (float) $batch->produced_qty;
                $scrapQty = $baseQty * ($scrapPct / 100);
                $item['total_qty'] = round($baseQty + $scrapQty, 2);
            }

            return $item;
        }, $bom);

        return [
            'batch' => $batch,
            'workOrder' => $workOrder,
            'bom' => $bomWithTotals,
            'steps' => $batch->steps,
            'confirmations' => $batch->processConfirmations,
            'qualityChecks' => $batch->qualityChecks,
            'checklist' => $batch->packagingChecklist,
        ];
    }
}
