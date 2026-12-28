@extends('mail.layout')
@section('titre', 'Bienvenue à L’Entre-Temps')
@section('apercu', 'Ton carnet est prêt. Retrouve la carte quand tu veux.')
@section('contenu')
    <p style="margin: 0 0 14px;">Ton carnet est prêt : tes dégustations, tes favoris et tes goûts t’y attendent.</p>
    <p style="margin: 0;">Sur un nouvel appareil, connecte-toi avec ton adresse e-mail et ton mot de passe.</p>
@endsection
@section('bouton', 'Ouvrir la carte')
@section('note', 'Ce n’est pas toi qui as créé ce carnet ? Choisis « Mot de passe oublié ? » : tu en reprends le contrôle et tu peux l’effacer.')
