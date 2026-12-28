@extends('mail.layout')
@section('titre', 'Retrouve ton carnet')
@section('apercu', 'Ton lien personnel, envoyé par tes hôtes.')
@section('contenu')
    <p style="margin: 0;">Tes hôtes t’envoient ce lien pour retrouver ton carnet avec tout son contenu et choisir un nouveau mot de passe. Il fonctionne une seule fois, pendant {{ $hours }} heures.</p>
@endsection
@section('bouton', 'Ouvrir mon carnet')
@section('note', 'Tu n’as pas de carnet à L’Entre-Temps ? Ignore ce message : rien ne change.')
