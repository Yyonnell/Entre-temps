<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#19181C">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>L’Entre-Temps — La carte des spiritueux</title>
    <link rel="icon" href="{{ Vite::asset('resources/images/marque/icone-application.svg') }}" type="image/svg+xml">
    @vite(['resources/css/base.css', 'resources/ts/guest/main.tsx'])
</head>
<body>
    <div id="carte"@if (config('entretemps.guest.notebook')) data-carnet="1"@endif></div>
    <noscript><p class="notice">La carte nécessite JavaScript.</p></noscript>
</body>
</html>
