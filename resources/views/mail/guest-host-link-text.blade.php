@extends('mail.layout-text')
@section('titre', 'Retrouve ton carnet')
@section('contenu')
Tes hôtes t’envoient ce lien pour retrouver ton carnet avec tout son contenu et choisir un nouveau mot de passe. Il fonctionne une seule fois, pendant {{ $hours }} heures :

{!! $url !!}

Tu n’as pas de carnet à L’Entre-Temps ? Ignore ce message : rien ne change.
@endsection
