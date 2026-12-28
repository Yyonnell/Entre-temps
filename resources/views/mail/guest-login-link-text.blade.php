@extends('mail.layout-text')
@section('titre', 'Retrouve ton carnet')
@section('contenu')
Voici ton lien personnel pour ouvrir ton carnet et choisir un nouveau mot de passe. Il fonctionne une seule fois, pendant {{ $minutes }} minutes :

{!! $url !!}

Si ton carnet est encore ouvert sur un appareil, utilise ce lien dans le même navigateur : tu gardes tout son contenu. Ailleurs, un carnet dont l’adresse n’a jamais été confirmée repart de zéro, pour protéger ce qu’il contient : dans ce cas, demande plutôt un lien à tes hôtes, qui te rend tout ton carnet.

Tu n’as rien demandé ? Ignore ce message : rien ne change.
@endsection
