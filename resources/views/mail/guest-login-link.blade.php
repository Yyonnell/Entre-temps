@extends('mail.layout')
@section('titre', 'Retrouve ton carnet')
@section('apercu', 'Ton lien personnel, valable une seule fois.')
@section('contenu')
    <p style="margin: 0 0 14px;">Voici ton lien personnel pour ouvrir ton carnet et choisir un nouveau mot de passe. Il fonctionne une seule fois, pendant {{ $minutes }} minutes.</p>
    <p style="margin: 0;">Si tu n’as jamais confirmé ton adresse, ouvre ce lien là où ton carnet est encore ouvert. Sinon, demande plutôt un lien à tes hôtes : tu retrouveras tout ton carnet.</p>
@endsection
@section('bouton', 'Ouvrir mon carnet')
@section('note', 'Tu n’as rien demandé ? Ignore ce message : rien ne change.')
