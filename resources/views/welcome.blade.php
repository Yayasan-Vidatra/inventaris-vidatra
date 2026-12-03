<!DOCTYPE html>
<html lang="id">
    <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">

    <meta name="description" content="Sistem Inventaris Yayasan Vidatra: catat, cari, dan pantau aset setiap unit, lengkap dengan label QR, foto barang, sumber dana, dan laporan.">

    <title>Inventaris Vidatra</title>

    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('favicon-16.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}">

    {{-- Sets data-theme before the app renders (no white flash); external because the CSP forbids inline scripts. --}}
    <script src="{{ asset('theme-init.js') }}?v={{ @filemtime(public_path('theme-init.js')) }}"></script>

    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.jsx'])
</head>
    <body>
    <div id="app"></div>
</body>
</html>
