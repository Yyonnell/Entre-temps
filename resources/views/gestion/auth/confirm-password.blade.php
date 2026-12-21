@extends('gestion.auth.layout')

@if ($passkeyAvailable)
    @section('scripts')
        @vite(['resources/ts/admin/passkey-auth.ts'])
    @endsection
@endif

@section('content')
    <h1>Confirmez votre identité</h1>
    @if ($strong)
        <p>L’inscription d’une clé d’accès exige votre mot de passe et le code de votre application d’authentification.</p>
    @else
        <p>Cette action est sensible. Confirmez avec une clé d’accès, ou avec votre mot de passe et le code de votre application d’authentification.</p>
    @endif
    @if ($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif
    @if ($passkeyAvailable)
        <div class="passkey-block" data-passkey-block hidden>
            <button class="btn btn-primary btn-block" type="button" data-passkey
                    data-options="{{ route('passkey.confirm.options') }}" data-verify="{{ route('passkey.confirm') }}">
                Confirmer avec une clé d’accès
            </button>
            <p class="error" role="alert" data-passkey-error></p>
            <p class="separator muted">ou avec le mot de passe et le code</p>
        </div>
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
