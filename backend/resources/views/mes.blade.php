<!DOCTYPE html>
<html lang="zh-CN">
<head>
    @php
        $mount = \App\Http\Middleware\RedirectMesBrowserEntry::mount(request());
        $assetUrl = static fn ($path) => \App\Http\Middleware\RedirectMesBrowserEntry::browserUrl(request(), asset($path));
        // Keep the resolver request-local on long-running Octane workers.
        $vite = clone app(\Illuminate\Foundation\Vite::class);
        $vite->createAssetPathsUsing($assetUrl);
    @endphp
    <meta charset="utf-8">
    <meta name="mes-prefix" content="{{ $mount }}">
    <meta name="reverb-key" content="{{ config('reverb.apps.apps.0.key') }}">
    <meta name="mes-realtime" content="{{ in_array(config('broadcasting.default'), ['reverb', 'pusher'], true) ? 'on' : 'off' }}">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <title>AxisOne Skip 生产执行系统</title>
    <link rel="icon" href="{{ $assetUrl('favicon.ico') }}" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ $assetUrl('favicon-32.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ $assetUrl('apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ $assetUrl('manifest.json') }}">
    <meta name="theme-color" content="#0f2740">
    @viteReactRefresh
    {{ $vite(['resources/js/mes/main.jsx', 'resources/js/mes/mes.css']) }}
</head>
<body>
    <div id="mes-root"></div>
</body>
</html>
