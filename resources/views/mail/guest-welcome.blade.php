<!DOCTYPE html>
<html lang="fr">
<body style="font-family: Georgia, serif; color: #19181C;">
    <p>Bonjour,</p>
    <p>Bienvenue sur la carte de L’Entre-Temps. Ouvre ce lien pour confirmer ton adresse et retrouver la carte et ton carnet :</p>
    <p><a href="{{ $url }}">Confirmer mon adresse et ouvrir la carte</a></p>
    <p>La confirmation fonctionne une seule fois, pendant {{ $minutes }} minutes, de préférence dans le navigateur où tu as commencé. Ensuite, garde ce message : le même lien continue d’ouvrir la carte, et ton adresse et ton mot de passe ouvrent ton carnet.</p>
    <p style="color: #555;">Si tu n’as rien demandé, ignore simplement ce message : aucun carnet ne sera créé.</p>
</body>
</html>
