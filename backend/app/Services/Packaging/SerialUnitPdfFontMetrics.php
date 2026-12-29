<?php

namespace App\Services\Packaging;

use Barryvdh\DomPDF\PDF;
use Dompdf\FontMetrics;

class SerialUnitPdfFontMetrics extends FontMetrics
{
    public static function register(PDF $pdf): PDF
    {
        $dompdf = $pdf->getDomPDF();
        $metrics = new self($dompdf->getCanvas(), $dompdf->getOptions());
        $dompdf->setFontMetrics($metrics);
        $dompdf->getCss()->setFontMetrics($metrics);

        return $pdf;
    }

    public function loadFontFamilies()
    {
        parent::loadFontFamilies();

        // Use the bundled font and metrics directly, without changing the
        // installed font list or allowing template URLs to read local files.
        $this->userFonts['openmes label sans'] = array_fill_keys(
            ['normal', 'bold', 'italic', 'bold_italic'],
            resource_path('fonts/OpenMESLabelSans-Regular'),
        );
    }
}
