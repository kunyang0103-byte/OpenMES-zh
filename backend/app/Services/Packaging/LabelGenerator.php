<?php

namespace App\Services\Packaging;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\LabelTemplate;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\SerialUnit;
use App\Models\UnitCarton;
use App\Models\WorkOrder;
use BaconQrCode\Exception\WriterException;
use Barryvdh\DomPDF\Facade\Pdf;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Support\Collection;
use Picqer\Barcode\BarcodeGeneratorPNG;

class LabelGenerator
{
    /** Use only the caller's catalog. The fallback never revives a deleted layout. */
    public static function defaultTemplate(string $type, ?int $tenantId): LabelTemplate
    {
        $template = LabelTemplate::defaultFor($type, $tenantId);
        if (! $template && $tenantId === null && ! LabelTemplate::forScope(null)->withTrashed()->forType($type)->exists()) {
            LabelTemplate::ensureDefaultsForScope(null);
            $template = LabelTemplate::defaultFor($type);
        }

        $enabled = array_filter($template?->fields_config ?? []);
        if ($template && isset(LabelTemplate::SIZES[$template->size])
            && array_intersect_key($enabled, LabelTemplate::defaultFieldsFor($type))
            && ($type !== LabelTemplate::TYPE_SERIAL_UNIT || $template->hasField('barcode') || $template->hasField('qr'))) {
            return $template;
        }

        return new LabelTemplate([
            'tenant_id' => $tenantId, 'name' => '内置标签', 'type' => $type,
            'size' => match ($type) {
                LabelTemplate::TYPE_SERIAL_UNIT, LabelTemplate::TYPE_WORKSTATION_STEP => '80x40',
                LabelTemplate::TYPE_CARTON, LabelTemplate::TYPE_PALLET => '100x100',
                default => '100x50',
            },
            'fields_config' => LabelTemplate::defaultFieldsFor($type),
            'barcode_format' => 'code128', 'is_active' => true,
        ]);
    }

    public function pdfForWorkOrders(Collection $workOrders, LabelTemplate $template)
    {
        $labels = $workOrders->map(fn (WorkOrder $wo) => $this->labelDataForWorkOrder($wo))->all();

        return $this->renderPdf('packaging.pdf.labels.work-order', $labels, $template);
    }

    public function pdfForFinishedGoods(Collection $batches, LabelTemplate $template)
    {
        $labels = $batches->map(fn (Batch $batch) => $this->labelDataForFinishedGoods($batch))->all();

        return $this->renderPdf('packaging.pdf.labels.finished-goods', $labels, $template);
    }

    public function pdfForBatchSteps(Collection $steps, LabelTemplate $template)
    {
        $labels = $steps->map(fn (BatchStep $step) => $this->labelDataForBatchStep($step))->all();

        return $this->renderPdf('packaging.pdf.labels.workstation-step', $labels, $template);
    }

    public function pdfForPallets(Collection $pallets, LabelTemplate $template)
    {
        $labels = $pallets->map(fn (Pallet $pallet) => $this->labelDataForPallet($pallet))->all();

        return $this->renderPdf('packaging.pdf.labels.pallet', $labels, $template);
    }

    public function pdfForSerialUnits(Collection $units, LabelTemplate $template)
    {
        $labels = $units->map(fn (SerialUnit $unit) => $this->labelDataForSerialUnit($unit))->all();

        return $this->renderPdf('packaging.pdf.labels.serial-unit', $labels, $template);
    }

    /** The IQC label of received material lots: the lot, its material and the inspection verdict. */
    public function pdfForMaterialLots(Collection $lots, LabelTemplate $template)
    {
        $labels = $lots->map(fn (MaterialLot $lot) => $this->labelDataForMaterialLot($lot))->all();

        return $this->renderPdf('packaging.pdf.labels.material-lot', $labels, $template);
    }

    public function zplForMaterialLots(Collection $lots, LabelTemplate $template): string
    {
        return $lots
            ->map(fn (MaterialLot $lot) => $this->zplLabel($this->labelDataForMaterialLot($lot), $template))
            ->implode("\n");
    }

    /**
     * The lot number is what the barcode and QR carry - the next scan (issue to
     * production, a component bound into a unit) finds the lot by it. The
     * status line is the incoming-inspection verdict the label exists for.
     */
    private function labelDataForMaterialLot(MaterialLot $lot): array
    {
        $lot->loadMissing('material', 'inspection');
        $status = __(match ($lot->status) {
            MaterialLot::STATUS_RELEASED => 'IQC: released',
            MaterialLot::STATUS_QUARANTINE => 'IQC: quarantine',
            MaterialLot::STATUS_REJECTED => 'IQC: rejected',
            default => 'IQC: :status',
        }, ['status' => $lot->status]);
        $inspected = $lot->released_at ?? $lot->inspection?->updated_at;

        return [
            'fields' => [
                'lot' => $lot->lot_number,
                'material' => $lot->material ? trim($lot->material->code.' · '.$lot->material->name) : null,
                'quantity' => $this->formatQty($lot->quantity_received).' '.($lot->unit_of_measure ?? $lot->material?->unit_of_measure ?? ''),
                'status' => $inspected ? $status.' · '.$inspected->format('Y-m-d') : $status,
                'supplier_lot' => $lot->supplier_lot_no ? __('Supplier lot: :lot', ['lot' => $lot->supplier_lot_no]) : null,
                'prod_date' => $lot->received_at?->format('Y-m-d'),
            ],
            'barcode_value' => $lot->lot_number,
            'qr_value' => $lot->lot_number,
        ];
    }

    public function pdfForCartons(Collection $cartons, LabelTemplate $template)
    {
        $labels = $cartons->map(fn (UnitCarton $carton) => $this->labelDataForCarton($carton))->all();

        return $this->renderPdf('packaging.pdf.labels.carton', $labels, $template);
    }

    /**
     * The template on sample data, for checking a layout before anything real
     * exists to print. Every field the template can show gets a plausible
     * value, so what is ticked is what appears.
     */
    public function pdfPreview(LabelTemplate $template)
    {
        [$view, $label] = $this->sampleLabel($template);

        return $this->renderPdf($view, [$label], $template);
    }

    /** @return array{0: string, 1: array<string, mixed>} the view and one label's data */
    private function sampleLabel(LabelTemplate $template): array
    {
        $today = now()->format('Y-m-d');
        [$view, $fields, $code, $qr, $units] = match ($template->type) {
            LabelTemplate::TYPE_SERIAL_UNIT => ['packaging.pdf.labels.serial-unit',
                ['serial_no' => 'SN-000001', 'psn' => 'PSN-000001', 'wo_number' => 'WO-000001', 'product' => __('Sample product'), 'quantity' => null, 'lot' => null, 'prod_date' => $today],
                'SN-000001', 'SN-000001', []],
            LabelTemplate::TYPE_CARTON => ['packaging.pdf.labels.carton',
                ['carton_no' => 'CTN-000001', 'wo_number' => 'WO-000001', 'product' => __('Sample product'), 'quantity' => '6 件', 'lot' => null, 'location' => 'PAL-000001', 'prod_date' => $today],
                'CTN-000001', 'CTN-000001', ['SN-000001', 'SN-000002', 'SN-000003', 'SN-000004', 'SN-000005', 'SN-000006']],
            LabelTemplate::TYPE_MATERIAL_LOT => ['packaging.pdf.labels.material-lot',
                ['lot' => 'LOT-000001', 'material' => 'MAT-001 · '.__('Sample material'), 'quantity' => '500 件', 'status' => __('IQC: released').' · '.$today, 'supplier_lot' => __('Supplier lot: :lot', ['lot' => 'SUP-4711']), 'prod_date' => $today],
                'LOT-000001', 'LOT-000001', []],
            LabelTemplate::TYPE_PALLET => ['packaging.pdf.labels.pallet',
                ['pallet_no' => 'PAL-000001', 'wo_number' => 'WO-000001', 'product' => __('Sample product'), 'quantity' => '48 件', 'location' => 'DOCK-1', 'lot' => 'LOT-000001', 'prod_date' => $today],
                'PAL-000034', 'PAL-000034', []],
            LabelTemplate::TYPE_FINISHED_GOODS => ['packaging.pdf.labels.finished-goods',
                ['wo_number' => 'WO-2026-0142', 'product' => __('Sample product'), 'quantity' => '48 件', 'lot' => 'LOT-2026-091', 'prod_date' => $today],
                'LOT-2026-091', 'LOT-2026-091', []],
            LabelTemplate::TYPE_WORKSTATION_STEP => ['packaging.pdf.labels.workstation-step',
                ['wo_number' => 'WO-2026-0142', 'product' => __('Sample product'), 'quantity' => '48 件', 'lot' => '工序 2：'.__('Assembly'), 'prod_date' => __('Workstation').' 1'],
                'WO-2026-0142-B1-S2', url('/admin/work-orders'), []],
            default => ['packaging.pdf.labels.work-order',
                ['wo_number' => 'WO-2026-0142', 'product' => __('Sample product'), 'quantity' => '48 件', 'lot' => null, 'prod_date' => $today],
                'WO-2026-0142', url('/admin/work-orders'), []],
        };

        return [$view, [
            'fields' => $fields,
            'units' => $units,
            'barcode_value' => $code,
            'qr_value' => $qr,
        ]];
    }

    /**
     * The outer-box label: the carton number as barcode/QR, and the serial of
     * every unit inside - what a warehouse or a customer reads to know which
     * exact units are in the box without opening it.
     */
    private function labelDataForCarton(UnitCarton $carton): array
    {
        $carton->loadMissing('workOrder.productType', 'pallet:id,pallet_no');
        // A unit scrapped after packing was pulled out of the box: it stays
        // linked for the packing list and the trace, but is not contents.
        $units = $carton->units()->where('status', '!=', SerialUnit::STATUS_SCRAPPED)
            ->orderBy('serial_no')->get(['serial_no', 'psn'])->map(fn ($u) => $u->serial_no ?? $u->psn)->all();
        $wo = $carton->workOrder;

        return [
            'fields' => [
                'carton_no' => $carton->carton_no,
                'wo_number' => $wo?->order_no,
                'product' => $wo?->productType?->name,
                'quantity' => count($units).' '.($wo?->productType?->unit_of_measure ?? '件'),
                'lot' => null,
                'location' => $carton->pallet?->pallet_no,
                'prod_date' => ($carton->closed_at ?? $carton->created_at)?->format('Y-m-d'),
            ],
            'units' => $units,
            'barcode_value' => $carton->carton_no,
            'qr_value' => $carton->carton_no,
        ];
    }

    public function zplForCartons(Collection $cartons, LabelTemplate $template): string
    {
        return $cartons->map(fn (UnitCarton $carton) => $this->zplLabel($this->labelDataForCarton($carton), $template))
            ->implode("\n");
    }

    public function zplForPallets(Collection $pallets, LabelTemplate $template): string
    {
        return $pallets
            ->map(fn (Pallet $pallet) => $this->zplLabel($this->labelDataForPallet($pallet), $template))
            ->implode("\n");
    }

    public function zplForWorkOrders(Collection $workOrders, LabelTemplate $template): string
    {
        return $workOrders
            ->map(fn (WorkOrder $wo) => $this->zplLabel($this->labelDataForWorkOrder($wo), $template))
            ->implode("\n");
    }

    public function zplForFinishedGoods(Collection $batches, LabelTemplate $template): string
    {
        return $batches
            ->map(fn (Batch $batch) => $this->zplLabel($this->labelDataForFinishedGoods($batch), $template))
            ->implode("\n");
    }

    public function zplForBatchSteps(Collection $steps, LabelTemplate $template): string
    {
        return $steps
            ->map(fn (BatchStep $step) => $this->zplLabel($this->labelDataForBatchStep($step), $template))
            ->implode("\n");
    }

    public function zplForSerialUnits(Collection $units, LabelTemplate $template): string
    {
        return $units
            ->map(fn (SerialUnit $unit) => $this->zplLabel($this->labelDataForSerialUnit($unit), $template))
            ->implode("\n");
    }

    /**
     * Per-unit carton label: the serial number is the primary value (barcode +
     * QR); the process serial number is also printed so the unit can be
     * re-found at packing by process-serial scan.
     */
    private function labelDataForSerialUnit(SerialUnit $unit): array
    {
        $unit->loadMissing('workOrder.productType');
        $wo = $unit->workOrder;
        // Both codes carry the unit's number itself: the label is read by the
        // next station's scanner, not by a phone - a URL there would be noise.
        // A unit still without its SN is labelled with its PSN.
        $barcodeValue = $unit->serial_no ?? $unit->psn;
        $qrValue = $barcodeValue;

        return [
            'fields' => [
                'serial_no' => $barcodeValue,
                'psn' => $unit->serial_no !== null && $unit->psn !== $unit->serial_no ? $unit->psn : null,
                'wo_number' => $wo?->order_no,
                'product' => $wo?->productType?->name,
                'quantity' => null,
                'lot' => null,
                'prod_date' => ($unit->produced_at ?? $unit->created_at)?->format('Y-m-d'),
            ],
            'barcode_value' => $barcodeValue,
            'qr_value' => $qrValue,
        ];
    }

    private function labelDataForWorkOrder(WorkOrder $wo): array
    {
        $wo->loadMissing('productType', 'line');
        $barcodeValue = $wo->order_no;
        $qrValue = url("/admin/work-orders/{$wo->id}");

        return [
            'fields' => [
                'wo_number' => $wo->order_no,
                'product' => $wo->productType?->name, // null hides the line (no stray "-")
                'quantity' => $this->formatQty($wo->planned_qty).' '.($wo->productType?->unit_of_measure ?? '件'),
                'lot' => null,
                'prod_date' => $wo->created_at?->format('Y-m-d'),
            ],
            'barcode_value' => $barcodeValue,
            'qr_value' => $qrValue,
        ];
    }

    private function labelDataForFinishedGoods(Batch $batch): array
    {
        $batch->loadMissing('workOrder.productType', 'workOrder.line');
        $wo = $batch->workOrder;
        $barcodeValue = $batch->lot_number ?: $wo->order_no.'-B'.$batch->batch_number;
        $qrValue = url("/admin/batches/{$batch->id}/report");

        return [
            'fields' => [
                'wo_number' => $wo->order_no,
                'product' => $wo->productType?->name, // null hides the line (no stray "-")
                'quantity' => $this->formatQty($batch->produced_qty).' '.($wo->productType?->unit_of_measure ?? '件'),
                'lot' => $batch->lot_number ?: null,
                'prod_date' => ($batch->completed_at ?? $batch->released_at)?->format('Y-m-d'),
            ],
            'barcode_value' => $barcodeValue,
            'qr_value' => $qrValue,
        ];
    }

    private function labelDataForPallet(Pallet $pallet): array
    {
        $pallet->loadMissing('workOrder.productType', 'batch');
        $wo = $pallet->workOrder;
        // Both the 1D barcode and the QR encode the pallet number, so scanning the
        // pallet anywhere resolves straight back to it.
        $barcodeValue = $pallet->pallet_no;
        $qrValue = $pallet->pallet_no;

        return [
            'fields' => [
                'pallet_no' => $pallet->pallet_no,
                'wo_number' => $wo?->order_no,
                'product' => $wo?->productType?->name, // null hides the line (no stray "-")
                'quantity' => $this->formatQty($pallet->qty).' '.($wo?->productType?->unit_of_measure ?? '件'),
                'location' => $pallet->location,
                'lot' => $pallet->batch?->lot_number ?: null,
                'prod_date' => $pallet->created_at?->format('Y-m-d'),
            ],
            'barcode_value' => $barcodeValue,
            'qr_value' => $qrValue,
        ];
    }

    private function labelDataForBatchStep(BatchStep $step): array
    {
        $step->loadMissing('batch.workOrder.productType', 'workstation');
        $batch = $step->batch;
        $wo = $batch->workOrder;
        $barcodeValue = $wo->order_no.'-B'.$batch->batch_number.'-S'.$step->step_number;
        $qrValue = url("/admin/work-orders/{$wo->id}");

        return [
            'fields' => [
                'wo_number' => $wo->order_no,
                'product' => $wo->productType?->name ?? '-',
                'quantity' => $this->formatQty($batch->target_qty).' '.($wo->productType?->unit_of_measure ?? '件'),
                'lot' => '工序 '.$step->step_number.'：'.$step->name,
                'prod_date' => optional($step->workstation)->name,
            ],
            'barcode_value' => $barcodeValue,
            'qr_value' => $qrValue,
        ];
    }

    private function renderPdf(string $view, array $labels, LabelTemplate $template)
    {
        $widthMm = $template->widthMm();
        $heightMm = $template->heightMm();

        $labels = array_map(function (array $label) use ($template): array {
            $label['lines'] = $this->textLines($label['fields'], $template);
            $label['barcode_png'] = $template->hasField('barcode')
                ? $this->barcodePng($label['barcode_value'], $template->barcode_format) : null;
            $fallback = $template->hasField('barcode') && $label['barcode_png'] === null;
            $label['qr_png'] = $fallback || $template->hasField('qr')
                ? $this->qrPng($fallback ? $label['barcode_value'] : $label['qr_value']) : null;
            $label['has_qr'] = $label['qr_png'] !== null;
            $label['has_barcode'] = $label['barcode_png'] !== null;

            return $label;
        }, $labels);

        // The serial-unit view reserves the QR area once for the entire run.
        // A barcode-only layout may still need that space for a non-ASCII SN.
        if ($template->type === LabelTemplate::TYPE_SERIAL_UNIT && ! $template->hasField('qr')
            && in_array(true, array_column($labels, 'has_qr'), true)) {
            $template = clone $template;
            $template->fields_config = ['qr' => true] + ($template->fields_config ?? []);
        }

        $pdf = Pdf::loadView($view, [
            'labels' => $labels,
            'template' => $template,
            'widthMm' => $widthMm,
            'heightMm' => $heightMm,
        ])->setPaper([0, 0, $this->mmToPt($widthMm), $this->mmToPt($heightMm)]);

        return SerialUnitPdfFontMetrics::register($pdf);
    }

    private function mmToPt(float $mm): float
    {
        return $mm * 2.834645669;
    }

    /**
     * The 1D barcode as a data URI, or null when the value cannot be encoded.
     * EAN-13 only takes 12-13 digits and CODE 39 a limited character set;
     * an order number or a serial that does not fit falls back to CODE 128
     * rather than failing the whole print.
     */
    public function barcodePng(string $value, string $format): ?string
    {
        if (! $this->canBarcode($value)) {
            return null;
        }
        $type = $this->barcodeType($value, $format);

        try {
            $png = (new BarcodeGeneratorPNG)->getBarcode($value, $type, 2, 60);
        } catch (\Throwable) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($png);
    }

    private function canBarcode(string $value): bool
    {
        // Code 128 FNC4 cannot represent arbitrary UTF-8 bytes on scanners.
        return preg_match('/^[\x20-\x7E]{1,255}$/D', $value) === 1;
    }

    private function barcodeType(string $value, string $format): string
    {
        return match (true) {
            $format === 'ean13' && preg_match('/^\d{12,13}$/D', $value) === 1 => BarcodeGeneratorPNG::TYPE_EAN_13,
            $format === 'code39' && preg_match('/^[0-9A-Z\-. $\/+%]+$/D', $value) === 1 => BarcodeGeneratorPNG::TYPE_CODE_39,
            default => BarcodeGeneratorPNG::TYPE_CODE_128,
        };
    }

    public function qrPng(string $value, int $size = 240): ?string
    {
        if ($value === '' || strlen($value) > 7089) {
            return null;
        }
        try {
            return Builder::create()
                ->writer(new PngWriter)
                ->data($value)
                ->size($size)
                ->margin(0)
                ->build()
                ->getDataUri();
        } catch (WriterException) {
            return null;
        }
    }

    private function formatQty($value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /** @return list<array{key: string, text: string, size: int}> */
    private function textLines(array $fields, LabelTemplate $template): array
    {
        $lines = [];
        foreach ([
            'carton_no' => 32, 'pallet_no' => 32, 'serial_no' => 32, 'psn' => 20,
            'wo_number' => 28, 'product' => 22, 'quantity' => 22, 'material' => 22,
            'status' => 22, 'supplier_lot' => 20, 'lot' => 20, 'location' => 20, 'prod_date' => 20,
        ] as $key => $size) {
            if (! $template->hasField($key) || ($fields[$key] ?? '') === '') {
                continue;
            }
            $prefix = match ($key) {
                'psn' => 'PSN ',
                'quantity' => '数量：',
                'lot' => $template->type === LabelTemplate::TYPE_WORKSTATION_STEP ? '' : '批次：',
                'location' => '库位：',
                default => '',
            };
            $text = $prefix.str_replace(["\r", "\n", "\0"], '', $fields[$key]);
            $lines[] = compact('key', 'text', 'size');
        }

        return $lines;
    }

    private function zplLabel(array $data, LabelTemplate $template): string
    {
        $widthDots = $template->widthMm() * 8;
        $heightDots = $template->heightMm() * 8;
        $value = $data['barcode_value'];
        $barcode = $template->hasField('barcode') && $this->canBarcode($value);
        if ($barcode) {
            // Reserve the left and right quiet zones. Code 128 subset B uses
            // 11 modules per symbol including start/check, and a 13-module stop.
            $type = $this->barcodeType($value, $template->barcode_format);
            $modules = match ($type) {
                BarcodeGeneratorPNG::TYPE_CODE_39 => 16 * (strlen($value) + 2),
                BarcodeGeneratorPNG::TYPE_EAN_13 => 95,
                default => 11 * (strlen($value) + 2) + 13,
            };
            $moduleWidth = min(2, intdiv($widthDots - 40, $modules));
            $barcode = $moduleWidth > 0;
        }
        $fallback = $template->hasField('barcode') && ! $barcode;
        $qr = $fallback ? $value : ($template->hasField('qr') ? $data['qr_value'] : '');
        $qr = $this->zplEscape($qr);
        $qrX = $widthDots - 160;
        $textWidth = ($qr === '' ? $widthDots : $qrX) - 40;
        $lines = $this->textLines($data['fields'], $template);
        $lineHeight = min(36, (int) floor(($heightDots - ($barcode ? 120 : 20)) / max(1, count($lines))));
        $font = (string) config('openmmes.zpl_cjk_font');
        $customFont = preg_match('/^[A-Z]:[A-Z0-9_.-]+\.(?:TTF|TTE|FNT|OTF)$/iD', $font) === 1;
        $zpl = "^XA\n^PW{$widthDots}\n^LL{$heightDots}\n^LH0,0\n^CI28\n";
        $y = 10;
        foreach ($lines as $line) {
            $size = min($line['size'], $lineHeight - 2);
            $face = $customFont ? "^A@N,{$size},{$size},{$font}" : "^A0N,{$size},{$size}";
            $text = mb_strimwidth($this->zplEscape($line['text']), 0, (int) floor($textWidth * 1.6 / $size), '…', 'UTF-8');
            $zpl .= "^FO20,{$y}{$face}^FB{$textWidth},1,0,L,0^FD{$text}^FS\n";
            $y += $lineHeight;
        }

        if ($barcode) {
            $barcodeY = $heightDots - 100;
            $cmd = match ($type) {
                BarcodeGeneratorPNG::TYPE_CODE_39 => '^B3N,N,60,Y,N',
                BarcodeGeneratorPNG::TYPE_EAN_13 => '^BEN,60,Y,N',
                default => '^BCN,60,Y,N,N',
            };
            $zpl .= "^BY{$moduleWidth}^FO20,{$barcodeY}{$cmd}^FD".$this->zplEscape($value)."^FS\n";
        }
        if ($qr !== '') {
            $scale = match (true) {
                strlen($qr) <= 32 => 4,
                strlen($qr) <= 75 && $heightDots >= 320 => 3,
                strlen($qr) <= 180 => 2,
                default => 1,
            };
            $zpl .= "^FO{$qrX},10^BQN,2,{$scale}^FDQA,{$qr}^FS\n";
        }

        return $zpl."^XZ\n";
    }

    private function zplEscape(string $text): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]/', '', $text);

        return str_replace(['^', '~', '\\'], [' ', ' ', '/'], $text);
    }
}
