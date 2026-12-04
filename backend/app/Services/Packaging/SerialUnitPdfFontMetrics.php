<?php

namespace App\Services\Packaging;

use Dompdf\FontMetrics;

class SerialUnitPdfFontMetrics extends FontMetrics
{
    public function loadFontFamilies()
    {
        parent::loadFontFamilies();

        // Use the bundled font and metrics directly, without changing the
        // installed font list or allowing template URLs to read local files.
        $this->userFonts['openmes label sans'] = [
            'normal' => resource_path('fonts/OpenMESLabelSans-Regular'),
        ];
    }
}
