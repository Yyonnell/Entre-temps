@extends('mail.layout-text')
@section('titre', 'Bienvenue à L’Entre-Temps')
@section('contenu')
Ton carnet est prêt : tes dégustations, tes favoris et tes goûts t’y attendent. Pour les retrouver :

{!! $url !!}

Sur un nouvel appareil, connecte-toi avec ton adresse e-mail et ton mot de passe. La carte s’ouvre avec le QR de tes hôtes.

Ce n’est pas toi qui as créé ce carnet ? Dis-le aux hôtes de L’Entre-Temps : ils peuvent l’effacer.
@endsection
