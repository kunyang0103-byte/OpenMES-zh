<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @php
        $assetUrl = static fn ($path) => \App\Http\Middleware\RedirectMesBrowserEntry::browserUrl(request(), asset($path));
        $vite = clone app(\Illuminate\Foundation\Vite::class);
        $vite->createAssetPathsUsing($assetUrl);
    @endphp
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>网络已断开 — AxisOne Skip</title>
    <link rel="icon" href="{{ $assetUrl('favicon.ico') }}" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ $assetUrl('favicon-32.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ $assetUrl('apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ $assetUrl('manifest.json') }}">
    <meta name="theme-color" content="#fe5d02">
    {{ $vite(['resources/css/app.css']) }}
</head>
<body class="bg-gray-100 min-h-screen flex items-center justify-center p-4">
    <div class="text-center max-w-sm">
        <img src="{{ $assetUrl('logo_open_mes.png') }}" alt="AxisOne Skip" class="h-14 mx-auto mb-8 opacity-60">
        <div class="bg-white rounded-xl shadow-md p-8">
            <svg class="w-12 h-12 mx-auto mb-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                      d="M18.364 5.636a9 9 0 010 12.728M15.536 8.464a5 5 0 010 7.072M12 12h.01
                         M6.343 17.657a9 9 0 010-12.728M8.464 15.536a5 5 0 010-7.072"/>
            </svg>
            <h1 class="text-xl font-bold text-gray-800 mb-2">网络已断开</h1>
            <p class="text-gray-500 text-sm mb-6">请检查网络连接，恢复后点击重试。</p>
            <button onclick="if (navigator.onLine !== false) window.location.reload()"
                    class="w-full bg-blue-600 text-white font-medium py-2.5 px-4 rounded-lg hover:bg-blue-700 transition-colors">
                重试
            </button>
        </div>
    </div>
</body>
</html>
