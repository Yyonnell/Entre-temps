<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#181719">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>L’Entre-Temps — Gestion</title>
    <link rel="manifest" href="/gestion.webmanifest">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Gestion">
    <meta name="apple-mobile-web-app-status-bar-style" content="black">
    <link rel="apple-touch-icon" href="/icons/application-180.png">
    <link rel="icon" href="{{ Vite::asset('resources/images/marque/icone-application.svg') }}" type="image/svg+xml">
    @vite(['resources/css/base.css', 'resources/ts/admin/main.tsx'])
</head>
<body>
    <div id="gestion" data-logout="{{ route('logout') }}"@unless (app()->isProduction()) data-apercus-emails="{{ route('gestion.apercus-emails') }}"@endunless></div>
</body>
</html>
