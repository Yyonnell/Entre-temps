@extends('gestion.auth.layout')

@section('content')
    <h1>Confirmez votre mot de passe</h1>
    @if ($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif
    <form method="POST" action="{{ route('password.confirm.store') }}">
        @csrf
        <div class="field">
            <label for="password">Mot de passe</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required autofocus>
        </div>
        <button class="btn btn-primary" type="submit">Confirmer</button>
    </form>
@endsection
