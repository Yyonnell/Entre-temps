@extends('mail.layout-text')
@section('titre', 'Bienvenue à L’Entre-Temps')
@section('contenu')
Ton carnet est prêt : tes dégustations, tes favoris et tes goûts t’y attendent. Pour retrouver la carte et ton carnet :

{!! $url !!}

Sur un nouvel appareil, connecte-toi avec ton adresse e-mail et ton mot de passe.

Ce n’est pas toi qui as créé ce carnet ? Choisis « Mot de passe oublié ? » : tu en reprends le contrôle et tu peux l’effacer.
@endsection
