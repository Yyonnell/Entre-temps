@extends('mail.layout-text')
@section('titre', 'Retrouve ton carnet')
@section('contenu')
Voici ton lien personnel pour ouvrir ton carnet et choisir un nouveau mot de passe. Il fonctionne une seule fois, pendant {{ $minutes }} minutes :

{!! $url !!}

Ouvre-le de préférence là où ton carnet est encore ouvert. S’il ne l’ouvre pas, demande un lien à tes hôtes : tu retrouveras tout ton carnet.

Tu n’as rien demandé ? Ignore ce message : rien ne change.
@endsection
