@extends('mail.layout-text')
@section('titre', 'Retrouve ton carnet')
@section('contenu')
Voici ton lien personnel pour ouvrir ton carnet et choisir un nouveau mot de passe. Il fonctionne une seule fois, pendant {{ $minutes }} minutes :

{!! $url !!}

Si tu n’as jamais confirmé ton adresse, ouvre ce lien là où ton carnet est encore ouvert. Sinon, demande plutôt un lien à tes hôtes : tu retrouveras tout ton carnet.

Tu n’as rien demandé ? Ignore ce message : rien ne change.
@endsection
