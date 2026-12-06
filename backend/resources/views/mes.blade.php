<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <title>OpenMES 生产执行系统</title>
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png">
    @viteReactRefresh
    @vite(['resources/js/mes/main.jsx', 'resources/js/mes/mes.css'])
</head>
<body>
    <div id="mes-root"></div>
</body>
</html>
