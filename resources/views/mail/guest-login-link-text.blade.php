@extends('mail.layout-text')
@section('titre', 'Retrouve ton carnet')
@section('contenu')
Voici ton lien personnel pour ouvrir ton carnet et choisir un nouveau mot de passe. Il fonctionne une seule fois, pendant {{ $minutes }} minutes :

{!! $url !!}

Tu n’as rien demandé ? Ignore ce message : rien ne change.
@endsection
