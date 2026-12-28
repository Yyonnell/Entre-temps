@extends('mail.layout')
@section('titre', 'Bienvenue à L’Entre-Temps')
@section('apercu', 'Tes dégustations, tes favoris et tes goûts t’y attendent.')
@section('contenu')
    <p style="margin: 0 0 14px;">Ton carnet est prêt : tes dégustations, tes favoris et tes goûts t’y attendent.</p>
    <p style="margin: 0;">Sur un nouvel appareil, connecte-toi avec ton adresse e-mail et ton mot de passe. La carte s’ouvre avec le QR de tes hôtes.</p>
@endsection
@section('bouton', 'Ouvrir L’Entre-Temps')
@section('note', 'Ce n’est pas toi qui as créé ce carnet ? Choisis « Mot de passe oublié ? » : il est effacé avec tout son contenu, et tu peux repartir d’un carnet vide.')
