@php
    $margin = $heightMm < 40 ? 1.5 : 2.5;
    $innerWidth = $widthMm - 2 * $margin;
    $barHeight = min(14, $heightMm * 0.21);
    $barTop = $heightMm - $margin - $barHeight - 3.6;
    $available = ($label['has_barcode'] ? $barTop - 1 : $heightMm - $margin) - $margin;
    $qr = $label['has_qr'] ? min(18, $available) : 0;
    $textWidth = $innerWidth - ($qr ? $qr + 2 : 0);
    $lineHeight = min(6, $available / max(1, count($label['lines'])));
    $codeSize = min(8, max(5, $innerWidth * 4.4 / max(1, strlen($label['barcode_value']))));
@endphp
<div class="label">
    @foreach($label['lines'] as $line)
        @php
            $top = $margin + $loop->index * $lineHeight;
            $fontPt = min($line['size'] * 0.4, $lineHeight * 2.08);
            $capacity = (int) floor($textWidth * 4.4 / $fontPt);
        @endphp
        <div class="line {{ $line['key'] }}" style="left: {{ $margin }}mm; top: {{ $top }}mm; width: {{ $textWidth }}mm; height: {{ $lineHeight }}mm; line-height: {{ $lineHeight }}mm; font-size: {{ $fontPt }}pt;">{{ mb_strimwidth($line['text'], 0, $capacity, '…', 'UTF-8') }}</div>
    @endforeach
    @if($label['has_qr'])
        <img class="qr" src="{{ $label['qr_png'] }}" style="right: {{ $margin }}mm; top: {{ $margin }}mm; width: {{ $qr }}mm; height: {{ $qr }}mm;" />
    @endif
    @if($label['has_barcode'])
        <div class="barcode" style="left: {{ $margin }}mm; top: {{ $barTop }}mm; width: {{ $innerWidth }}mm; height: {{ $barHeight }}mm; line-height: 0;">
            <img src="{{ $label['barcode_png'] }}" style="height: {{ $barHeight }}mm;" />
        </div>
        <div class="barcode-value" style="left: {{ $margin }}mm; top: {{ $barTop + $barHeight + 0.2 }}mm; width: {{ $innerWidth }}mm; font-size: {{ $codeSize }}pt;">{{ mb_strimwidth($label['barcode_value'], 0, (int) floor($innerWidth * 4.4 / $codeSize), '…', 'UTF-8') }}</div>
    @endif
</div>
