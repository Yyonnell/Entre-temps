@extends('gestion.auth.layout')

@section('content')
    <h1>Aperçus des e-mails</h1>
    <p class="muted">Exemples fictifs : rien n’est envoyé et les liens n’ouvrent aucun accès.</p>
    <ul class="plain-list">
        @foreach ($models as $key => $model)
            <li>
                <strong>{{ $model['label'] }}</strong> :
                <a href="{{ route('gestion.apercus-emails.modele', [$key, 'html']) }}">e-mail</a>,
                <a href="{{ route('gestion.apercus-emails.modele', [$key, 'texte']) }}">version texte</a>
            </li>
        @endforeach
    </ul>
    <p><a href="/gestion/parametres">← Paramètres</a></p>
@endsection
