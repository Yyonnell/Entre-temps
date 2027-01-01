@extends('gestion.auth.layout')

@section('content')
    <h1>Double <span>authentification</span></h1>
    <p>Saisissez le code de votre application d’authentification.</p>
    @if ($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif
    <form method="POST" action="{{ route('two-factor.login.store') }}">
        @csrf
        <div class="field">
            <label for="code">Code de l’application d’authentification</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" autofocus>
        </div>
        <details class="auth-fold">
            <summary>Utiliser un code de secours</summary>
            <div class="field">
                <label for="recovery_code">Code de secours</label>
                <input id="recovery_code" name="recovery_code" autocomplete="off">
            </div>
        </details>
        <button class="btn btn-primary btn-block" type="submit">Valider</button>
    </form>
@endsection
