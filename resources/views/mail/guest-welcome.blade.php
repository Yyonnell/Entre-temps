@extends('mail.layout')
@section('titre', 'Bienvenue à L’Entre-Temps')
@section('apercu', 'Confirme ton adresse et retrouve la carte et ton carnet.')
@section('contenu')
    <p style="margin: 0;">Ce lien confirme ton adresse, puis ouvre la carte et ton carnet. La confirmation fonctionne une seule fois, pendant {{ $minutes }} minutes, de préférence dans le navigateur où tu as commencé.</p>
@endsection
@section('bouton', 'Confirmer et ouvrir la carte')
@section('note', 'Garde ce message : le même bouton continue d’ouvrir la carte. Tu n’as rien demandé ? Ignore-le : aucun carnet ne sera créé.')
