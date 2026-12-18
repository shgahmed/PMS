<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- installable app (PWA) --}}
        <link rel="manifest" href="{{ route('pwa.manifest') }}">
        <meta name="theme-color" content="#9b1c2e">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="PMS - Elegant Properties">
        <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('icons/favicon-32.png') }}?v=ep">
        <link rel="icon" type="image/jpeg" sizes="192x192" href="{{ asset('images/logo-ep.jpg') }}">
        <link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}?v=ep">
        <link rel="shortcut icon" href="{{ asset('icons/favicon-32.png') }}?v=ep">

        <title inertia>PMS - Elegant Properties</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600|libre-baskerville:400,700|noto-sans-bengali:400,500,600,700" rel="stylesheet" />

        @routes
        @vite(['resources/js/app.ts'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
