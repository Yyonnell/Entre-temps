@extends('gestion.auth.layout')

@section('content')
    <h1>Confirmez votre identité</h1>
    <p>Cette action est sensible. Saisissez votre mot de passe et le code de votre application d'authentification.</p>
    @if ($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif
    <form method="POST" action="{{ route('password.confirm.store') }}">
        @csrf
        <div class="field">
            <label for="password">Mot de passe</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required autofocus>
        </div>
        <div class="field">
            <label for="code">Code à 6 chiffres</label>
            <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required>
        </div>
        <button class="btn btn-primary" type="submit">Confirmer</button>
    </form>
@endsection
