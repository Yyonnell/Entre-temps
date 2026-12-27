<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#19181C">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>L’Entre-Temps — Gestion</title>
    <link rel="manifest" href="/gestion.webmanifest">
    <link rel="apple-touch-icon" href="/icons/gestion-180.png">
    <link rel="icon" href="{{ Vite::asset('resources/images/marque/icone-application.svg') }}" type="image/svg+xml">
    @vite(['resources/css/base.css', 'resources/ts/admin/main.tsx'])
</head>
<body>
    <div id="gestion" data-logout="{{ route('logout') }}"></div>
</body>
</html>
