<?php

namespace App\Services\Execution;

use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Services\Packaging\LabelGenerator;
use App\Services\Packaging\SerialUnitPdfFontMetrics;
use App\Support\DownloadName;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class MaterialSerialLabelService
{
    public function __construct(private LabelGenerator $generator) {}

    /** @param  Collection|array  $units  SerialUnit models, label rows, or plain SNs with a shared lot. */
    public function renderPdf(Collection|array $units, ?MaterialLot $lot = null): string
    {
        $units = collect($units);
        Execution::require($units->isNotEmpty(), '请选择需要打印标签的核心件。');
        $lot?->loadMissing('material');
        $lots = $lot ? collect() : $this->receivedLots($units);

        $labels = $units->map(function ($unit) use ($lot, $lots) {
            $serial = is_string($unit) ? $unit : data_get($unit, 'serial_no');
            Execution::require(is_string($serial) && filled($serial), '核心件缺少序列号，无法打印标签。');
            $lotId = $unit instanceof SerialUnit ? ($unit->extra_data['received_lot_id'] ?? null) : null;
            $source = $lot ?? $lots->get($lotId);
            if ($unit instanceof SerialUnit && ($source || $lotId !== null)) {
                Execution::require($source && $source->tenant_id === $unit->tenant_id
                    && ($unit->material_id === null || (int) $source->material_id === (int) $unit->material_id)
                    && ($lotId === null || (int) $lotId === (int) $source->id), '核心件与所选物料批次不匹配。');
            }

            $material = $lot?->material ?? data_get($unit, 'material');
            $code = data_get($material, 'code') ?? data_get($unit, 'material_code');
            $name = data_get($material, 'name') ?? data_get($unit, 'material_name');
            Execution::require(filled($code) && filled($name), '核心件缺少物料编码或名称，无法打印标签。');

            $lotNumber = $source?->lot_number ?? data_get($unit, 'lot_number');

            return [
                'serial' => $this->identifier('S/N: '.$serial, 74, 13, 8, 4),
                'part' => $this->identifier('P/N: '.$code, 46, 11, 7, 2),
                'material_name' => $name,
                'lot' => filled($lotNumber) ? $this->identifier('批次: '.$lotNumber, 74, 8.5, 6, 2) : null,
                // 22 printable characters keep Code 128 modules at least 0.25 mm wide in a 70 mm band.
                'qr_png' => $this->generator->qrPng($serial, 360),
                'barcode_png' => preg_match('/\A[ -~]{1,22}\z/', $serial)
                    ? $this->generator->barcodePng($serial, 'code128') : null,
            ];
        });

        $pdf = Pdf::loadView('execution.pdf.material-serial-label', ['labels' => $labels])
            ->setPaper([0, 0, 226.77, 170.08]);
        $dompdf = $pdf->getDomPDF();
        $metrics = new SerialUnitPdfFontMetrics($dompdf->getCanvas(), $dompdf->getOptions());
        $dompdf->setFontMetrics($metrics);
        $dompdf->getCss()->setFontMetrics($metrics);

        return $pdf->output();
    }

    public function filename(?MaterialLot $lot = null): string
    {
        return 'material-serial-labels-'.DownloadName::safe($lot?->lot_number, now()->format('Ymd-His')).'.pdf';
    }

    /** Resolve received lots in one query when printing components from multiple receipts. */
    private function receivedLots(Collection $units): Collection
    {
        $models = new EloquentCollection($units->whereInstanceOf(SerialUnit::class)->all());
        $tenantId = $models->first()?->tenant_id;
        Execution::require($models->every(fn (SerialUnit $unit) => $unit->tenant_id === $tenantId), '不能跨租户打印核心件标签。');
        $models->loadMissing('material');
        $ids = $models->pluck('extra_data.received_lot_id')->filter(fn ($id) => $id !== null)->unique();
        if ($ids->isEmpty()) {
            return collect();
        }
        Execution::require($ids->every(fn ($id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false),
            '核心件的收货批次无效。');

        return MaterialLot::where('tenant_id', $tenantId)->whereIn('id', $ids)
            ->get(['id', 'tenant_id', 'material_id', 'lot_number'])->keyBy('id');
    }

    /** Keep the prefix on the first line and every digit visible, even for unbroken identifiers. */
    private function identifier(string $text, int $widthMm, float $normalPt, float $wrappedPt, int $maxLines): array
    {
        // DejaVu Sans Mono occupies 0.602 em per column. Reserve a little space for rounding.
        $capacity = $widthMm * 72 / 25.4 / 0.62;
        $width = mb_strwidth($text);
        $size = min($normalPt, $capacity / $width);
        if ($size >= $wrappedPt) {
            return ['text' => $text, 'size' => $size];
        }

        // Allow one spare column at a break before a double-width Chinese character.
        $columns = max((int) floor($capacity / $wrappedPt), (int) ceil($width / $maxLines) + 1);
        $lines = [];
        while ($text !== '') {
            $line = mb_strimwidth($text, 0, $columns);
            $lines[] = $line;
            $text = mb_substr($text, mb_strlen($line));
        }

        return ['text' => implode("\n", $lines), 'size' => min($wrappedPt, $capacity / $columns)];
    }
}
