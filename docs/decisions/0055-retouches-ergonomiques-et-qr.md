# 0055 — Retouches ergonomiques et affichage du QR du bar

Statut : proposée (mandats #26, commentaires 8134296409 et 8134563089 ; affichage du QR sans nouvelle confirmation accepté par Lionel le 28.12).

## Fiche de gestion et saisie
- Évaluer, Modifier et Terminé (ou Disponible) tiennent sur une ligne, téléphone compris. Les règles de publication et l'annulation ne changent pas.
- Ordre après « En bref » : Mes évaluations (l'avis de l'autre hôte y est inclus), Achats, Notes générales, Contrôle qualité, Suppression définitive.
- La photo et le classement se règlent dans « Modifier ». Un remplacement de photo attend « Enregistrer », pour qu'« Annuler » reste vrai ; détourage, validation, cadrage et retrait agissent tout de suite, comme avant. L'original privé n'est jamais modifié. Un classement appliqué rejoint la saisie ouverte : l'enregistrement qui suit ne l'efface pas.
- L'estimation de prix de marché n'est plus affichée ni saisie. La colonne, les valeurs et l'export restent (aucune migration).
- Ajout : une barre basse opaque d'une ligne, l'action principale suit le parcours (seule ou en série), les autres actions sont dans « … ».

## Titres
Un nom de bouteille se coupe aux espaces et aux traits d'union. La taille est réduite juste ce qu'il faut pour le mot le plus long, estimé côté client (`longestWord`) puis borné en CSS. Un mot exceptionnellement long est coupé en dernier recours, sans débordement.

## Analyser une offre
Un champ unique reçoit un nom ou une adresse. Une adresse n'est **jamais** consultée : elle devient un lien de référence et le nom reste à saisir. Le serveur refuse une adresse comme nom. Réseau et IA restent verrouillés.

## QR du bar
- `GET /gestion/api/lien/qr.svg` ne demande plus de confirmation récente. La route garde la session administrateur, le TOTP confirmé et une limite de fréquence.
- Raison : le QR est fait pour être montré à des invités présents, et il ouvre la carte, pas la gestion.
- Risque accepté : une personne qui tient un téléphone où la gestion est ouverte peut lire le QR, donc le lien. Le lien se révoque ou se renouvelle à tout moment.
- Mesures : réponse `no-store`, `Cross-Origin-Resource-Policy: same-origin`, affichage inscrit au journal sans le lien ni le jeton, téléchargement et partage seulement sur geste.
- Créer, renouveler, révoquer et lire l'adresse en clair demandent toujours une confirmation récente.
