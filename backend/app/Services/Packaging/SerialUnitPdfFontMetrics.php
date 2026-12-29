<?php

namespace App\Services\Packaging;

use Barryvdh\DomPDF\PDF;
use Dompdf\FontMetrics;

class SerialUnitPdfFontMetrics extends FontMetrics
{
    private const CHINESE_FAMILIES = ['openmes label sans', 'openmeschinese'];

    public static function register(PDF $pdf): PDF
    {
        $dompdf = $pdf->getDomPDF();
        $metrics = new self($dompdf->getCanvas(), $dompdf->getOptions());
        $dompdf->setFontMetrics($metrics);
        $dompdf->getCss()->setFontMetrics($metrics);

        return $pdf;
    }

    public function setFontFamilies()
    {
        parent::setFontFamilies();

        // Extend only this document's lookup table. Keep installed Chinese
        // faces where available. The bundled font ships a single regular face.
        foreach (self::CHINESE_FAMILIES as $family) {
            $faces = $this->fontFamilies[$family] ?? [];
            $faces['normal'] ??= resource_path('fonts/OpenMESLabelSans-Regular');
            $faces['bold'] ??= $faces['normal'];
            $faces['italic'] ??= $faces['normal'];
            $faces['bold_italic'] ??= $faces['bold'];

            // Dompdf only converts 400 and 700 to named weights in getType().
            foreach (range(100, 900, 100) as $weight) {
                $faces[$weight] = $faces[$weight >= 600 ? 'bold' : 'normal'];
                $faces[$weight.'_italic'] = $faces[$weight >= 600 ? 'bold_italic' : 'italic'];
            }
            $this->fontFamilies[$family] = $faces;
        }
    }

    public function getFont($familyRaw, $subtypeRaw = 'normal')
    {
        $family = strtolower(trim((string) $familyRaw, " '\""));
        if (! in_array($family, self::CHINESE_FAMILIES, true)) {
            return parent::getFont($familyRaw, $subtypeRaw);
        }

        // The parent caches lookups across documents, even with different font directories.
        $faces = $this->getFontFamilies()[$family];
        $subtype = strtolower((string) ($subtypeRaw ?: 'normal'));
        if (! isset($faces[$subtype]) && preg_match('/^(\d+)(?:[_ -](italic|oblique))?$/D', $subtype, $match)) {
            $subtype = $this->getType(((int) $match[1] >= 600 ? 'bold' : 'normal').' '.($match[2] ?? ''));
        }

        return $faces[$subtype] ?? null;
    }
}
