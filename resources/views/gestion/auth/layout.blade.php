<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#181719">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="manifest" href="/gestion.webmanifest">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Gestion">
    <meta name="apple-mobile-web-app-status-bar-style" content="black">
    <link rel="apple-touch-icon" href="/icons/application-180.png">
    <title>L’Entre-Temps — Connexion</title>
    @vite(['resources/css/base.css'])
    @yield('scripts')
</head>
<body>
    <main class="auth">
        <img src="{{ Vite::asset('resources/images/marque/logo-horizontal-C.svg') }}" alt="L’Entre-Temps">
        @yield('content')
    </main>
</body>
</html>
