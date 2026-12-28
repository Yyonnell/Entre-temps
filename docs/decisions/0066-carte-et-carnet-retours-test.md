# 0066 — Carte et carnet : retours de Lionel sur TEST

Statut : proposée (mandat du 28.12, issue 26, commentaire 8162655392, point 1). Complète 0012, 0057, 0060 et 0061.

## Comparer

- La rubrique annonce son but (« Comparer des bouteilles »). Quatre emplacements numérotés montrent photo et nom, le prochain à remplir en doré ; les vignettes choisies portent le même numéro. Une ligne dit ce qui manque. « Vider » remplace « Terminer » dès qu'une bouteille est choisie : quitter se fait par la barre, sans perdre la sélection.
- Comparaison : en-tête épinglé réduit sur téléphone, « Remplacer » et « Retirer » en dessous ; le reste est inchangé (lignes alignées, remplacer, retirer, retour sans perte). « Différences seulement » masque les rubriques vides et le dit quand rien ne diffère.

## Me conseiller

- Carnet ouvert et profil actif : le profil est pris en compte d'office, à l'ouverture de la rubrique (remplace « à la demande » de 0060). « Ne plus tenir compte de mon profil » vaut jusqu'à la prochaine connexion. Sans carnet ouvert, aucune requête.
- Choix explicite : **Rester dans mon profil** (inchangé) ou **Découvrir d'autres horizons**. Ce second mode retire les bouteilles déjà au carnet et classe selon l'écart moyen avec les niveaux du profil ; l'écart plafonne, pour dépayser sans chercher l'opposé. Une fiche sans donnée commune n'est jamais présentée comme une découverte. Envies et exclusions explicites gardent la priorité.
- Classement local et instantané : aucune IA, aucun envoi.

## Mon carnet

- La barre ouvre toujours l'accueil personnel, jamais les réglages ou une page quittée plus tôt ; seule exception, une dégustation organisée ouverte.
- « Rejoindre une dégustation » quitte l'accueil : le scan reste dans « Mes dégustations organisées », tuile présente aussi sans compte.

## Mot de passe

- Un seul champ, avec « Afficher le mot de passe », au lieu d'une double saisie.
- L'ancien mot de passe n'est plus demandé pendant 15 minutes après l'avoir saisi sur cette connexion (`guest_sessions.authenticated_at`, migration additive). Une seule fois : le changement referme cette fenêtre et ferme les autres connexions.
- Il reste exigé sur une connexion ancienne, ou ouverte par un lien dont la fenêtre est passée. Récupération par lien et accès des hôtes inchangés.
