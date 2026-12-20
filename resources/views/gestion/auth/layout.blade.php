<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#19181C">
    <title>L’Entre-Temps — Connexion</title>
    @vite(['resources/css/base.css'])
</head>
<body>
    <main class="auth">
        <img src="{{ Vite::asset('resources/images/marque/logo-principal-F.svg') }}" alt="L’Entre-Temps">
        @yield('content')
    </main>
</body>
</html>
