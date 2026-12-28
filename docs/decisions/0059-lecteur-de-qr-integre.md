# 0059 — Lecteur de QR intégré

Statut : proposée (mandat groupé #26, commentaire 8147683456, point 5). L'ouverture d'une dégustation sans accès à la carte ni compte n'est pas dans ce lot : elle attend l'accord de Lionel.

## Décision

- **« Rejoindre une dégustation »** dans Mon carnet (accueil et page des dégustations) ouvre la caméra sur ce geste seulement. Le lien lu suit le même chemin que le QR ouvert avec l'appareil photo du téléphone : mêmes routes, mêmes contrôles.
- **Lecture sur l'appareil** avec `jsqr` (Apache-2.0, chargé à la demande), car iPhone ne fournit pas de lecteur aux pages web. L'image n'est ni envoyée ni gardée ; la caméra s'arrête dès la lecture ou la fermeture, même si elle est accordée après coup.
- **Liens de ce site seulement** : un QR étranger ou d'un autre usage est signalé et ignoré ; il n'est jamais ouvert. Le jeton reste en mémoire, jamais dans l'adresse ni dans l'historique.
- **Caméra refusée, absente ou occupée** : message clair, nouvel essai et autre solution (appareil photo du téléphone).
- **États du QR** : terminée, renouvelé ou inconnu donnent chacun leur message. Un participant déjà inscrit retrouve sa dégustation même après la fin ou le renouvellement du lien ; un nouvel arrivant n'y entre pas.
- **Application installée sans session** : l'écran d'accès lit aussi le QR de la carte (0057).

## À vérifier lors de la recette TEST

Lecture réelle sur iPhone (Safari et application installée) et Android (Chrome) ; première autorisation, refus puis autorisation.
