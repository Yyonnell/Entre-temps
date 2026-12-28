@extends('mail.layout')
@section('titre', 'Retrouve ton carnet')
@section('apercu', 'Ton lien personnel, valable une seule fois.')
@section('contenu')
    <p style="margin: 0;">Voici ton lien personnel pour ouvrir ton carnet et choisir un nouveau mot de passe. Il fonctionne une seule fois, pendant {{ $minutes }} minutes.</p>
@endsection
@section('bouton', 'Ouvrir mon carnet')
@section('note', 'Tu n’as rien demandé ? Ignore ce message : rien ne change.')
