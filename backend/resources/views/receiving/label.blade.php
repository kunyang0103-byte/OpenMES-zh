<!doctype html>
<html lang="{{ app()->getLocale() }}">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('Receiving batch label') }}</title>
<style>
    body { font: 16px system-ui, sans-serif; color: #171717; margin: 24px; }
    main { max-width: 420px; padding: 16px; background: #fff; }
    img { display: block; max-width: 100%; height: auto; }
    @media print { body { margin: 0; } }
</style>
<main>
    <strong>{{ $material }}</strong>
    <p>{{ $delivery }} / {{ $row }}</p>
    @if ($supplierLot)
        <p>{{ $supplierLot }}</p>
    @endif
    <img width="{{ $width }}" height="50" alt="{{ $number }}" src="data:image/png;base64,{{ base64_encode($barcode) }}">
    <p>{{ $number }}</p>
</main>
</html>
