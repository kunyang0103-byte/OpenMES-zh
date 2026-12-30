<style>
    @page { size: {{ $widthMm }}mm {{ $heightMm }}mm; margin: 0; }
    html, body {
        margin: 0;
        padding: 0;
        font-family: @if (app()->getLocale() === 'zh-CN') OpenMESChinese, @endif 'OpenMES Label Sans', DejaVu Sans, sans-serif;
        color: #000;
    }
    /* Dompdf paginates a flowing table row before clipping it. Keep every
       child out of the page flow and reserve a half-millimetre rounding gap. */
    .label { position: relative; width: {{ $widthMm }}mm; height: {{ $heightMm - 0.5 }}mm; overflow: hidden; }
    .page-break { page-break-before: always; }
    .line, .qr, .barcode, .barcode-value { position: absolute; white-space: nowrap; overflow: hidden; }
    .wo_number, .pallet_no, .product, .material, .status, .quantity { font-weight: bold; }
    .prod_date, .location, .supplier_lot { color: #444; }
    .barcode, .barcode-value { text-align: center; }
    .barcode img { display: block; max-width: 100%; margin: 0 auto; }
    .barcode-value { font-family: DejaVu Sans Mono, 'OpenMES Label Sans', monospace; line-height: 1.1; }
</style>
