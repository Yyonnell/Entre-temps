@extends('mail.layout')
@section('titre', 'Retrouve ton carnet')
@section('apercu', 'Ton lien personnel, valable une seule fois.')
@section('contenu')
    <p style="margin: 0 0 14px;">Voici ton lien personnel pour ouvrir ton carnet et choisir un nouveau mot de passe. Il fonctionne une seule fois, pendant {{ $minutes }} minutes.</p>
    <p style="margin: 0;">Si ton carnet est encore ouvert sur un appareil, utilise ce lien dans le même navigateur : tu gardes tout son contenu. Ailleurs, un carnet dont l’adresse n’a jamais été confirmée repart de zéro, pour protéger ce qu’il contient : dans ce cas, demande plutôt un lien à tes hôtes, qui te rend tout ton carnet.</p>
@endsection
@section('bouton', 'Ouvrir mon carnet')
@section('note', 'Tu n’as rien demandé ? Ignore ce message : rien ne change.')
