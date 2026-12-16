<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>物料 SN 追溯标签</title>
    <style>
        @page { size: 80mm 60mm; margin: 0; }
        html, body {
            margin: 0;
            padding: 0;
            font-family: @if (app()->getLocale() === 'zh-CN') OpenMESChinese, @endif DejaVu Sans, 'OpenMES Label Sans', sans-serif;
            font-size: 9pt;
            color: #000;
        }
        /* Leave half a millimetre for DomPDF rounding. Break only between labels. */
        .label { position: relative; width: 80mm; height: 59.5mm; overflow: hidden; }
        .page-break { page-break-before: always; }
        .field { position: absolute; left: 3mm; width: 46mm; line-height: 1.1; word-wrap: break-word; overflow: hidden; }
        .heading { top: 2mm; font-size: 12pt; }
        .part { top: 9.5mm; height: 8mm; }
        .name { top: 18mm; height: 11mm; }
        .identifier {
            font-family: DejaVu Sans Mono, @if (app()->getLocale() === 'zh-CN') OpenMESChinese, @endif 'OpenMES Label Sans', monospace;
            white-space: pre;
            line-height: 1;
        }
        .qr { position: absolute; right: 4.5mm; top: 4.5mm; width: 22mm; height: 22mm; }
        .lot { top: 30.5mm; width: 74mm; height: 7mm; }
        .serial { top: 38mm; width: 74mm; text-align: center; }
        .barcode { position: absolute; top: 45.5mm; left: 5mm; width: 70mm; text-align: center; }
        .barcode img { max-width: 100%; height: 11.5mm; }
    </style>
</head>
<body>
@foreach($labels as $label)
    <div class="label">
        <div class="field heading">物料 SN 追溯标签</div>
        <img class="qr" src="{{ $label['qr_png'] }}" alt="">
        <div class="field name" style="font-size: {{ mb_strwidth($label['material_name']) > 28 ? 7.5 : 9 }}pt;">{{ \Illuminate\Support\Str::limit($label['material_name'], 60) }}</div>
        @foreach(['part', 'lot', 'serial'] as $field)
            @if($label[$field])
                <div class="field identifier {{ $field }}" style="font-size: {{ $label[$field]['size'] }}pt;">{{ $label[$field]['text'] }}</div>
            @endif
        @endforeach
        @if($label['barcode_png'])
            <div class="barcode"><img src="{{ $label['barcode_png'] }}" alt=""></div>
        @endif
    </div>
    @if(!$loop->last)<div class="page-break"></div>@endif
@endforeach
</body>
</html>
