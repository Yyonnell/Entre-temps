@extends('gestion.auth.layout')

@section('scripts')
    @vite(['resources/ts/admin/passkey-auth.ts'])
@endsection

@section('content')
    <h1>Espace <span>de gestion</span></h1>
    @if ($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif
    <div class="passkey-block" data-passkey-block hidden>
        <button class="btn btn-primary btn-block" type="button" data-passkey
                data-options="{{ route('passkey.login.options') }}" data-verify="{{ route('passkey.login') }}">
            Se connecter avec une clé d’accès
        </button>
        <p class="error" role="alert" data-passkey-error></p>
        <p class="separator muted">ou</p>
    </div>
    <form method="POST" action="{{ route('login.store') }}">
        @csrf
        <h2>Mot de passe et code de sécurité</h2>
        <div class="field">
            <label for="email">Adresse e-mail</label>
            <input id="email" name="email" type="email" autocomplete="username" required autofocus value="{{ old('email') }}">
        </div>
        <div class="field">
            <label for="password">Mot de passe</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
        </div>
        <button class="btn btn-primary btn-block" type="submit">Continuer</button>
    </form>
@endsection
