@extends('mail.layout-text')
@section('titre', 'Bienvenue à L’Entre-Temps')
@section('contenu')
Ce lien confirme ton adresse, puis ouvre la carte et ton carnet. La confirmation fonctionne une seule fois, pendant {{ $minutes }} minutes, de préférence dans le navigateur où tu as commencé :

{!! $url !!}

Garde ce message : le même lien continue d’ouvrir la carte. Tu n’as rien demandé ? Ignore-le : aucun carnet ne sera créé.
@endsection
