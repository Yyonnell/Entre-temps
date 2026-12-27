# 0053 — Qualité et dégustations : corrections sourcées, parcours proposé (lot 9F)

Statut : proposée (mandat lot 9, point 9F). Moteurs simulés ; aucune IA réelle, aucune dépense.

## Corrections sourcées, sans écrasement automatique

- Une proposition d'un moteur réel qui **remplacerait une valeur existante** (non vide et différente) n'est applicable que si elle est **sourcée** (lien et donnée non estimée) et si l'hôte **confirme la valeur remplacée** : la revue fournit un jeton (empreinte SHA-256) de la valeur affichée, renvoyé avec la décision (`replace`). Une valeur modifiée entre-temps invalide le jeton : refus, rien n'est écrit.
- Compléter un champ vide reste possible avec une estimation (certitude « estimée »). Un champ vérifié par l'hôte n'est jamais remplacé (règle existante).
- Le moteur simulé (brouillons photo seulement) et l'audit par règles (contrôle de fraîcheur propre) gardent leurs règles.
- Revue : la colonne « Actuel » signale la valeur existante ; la case devient « Remplacer … » ; une correction non sourcée est affichée sans case (« la valeur actuelle est conservée ») et exclue de « Tout cocher ».

## Parcours de dégustation proposé

- `GET /gestion/api/degustations/{event}/parcours?nombre=3..8` : lecture seule. Références **autorisées** = disponibles et validées, comme l'ajout manuel. Choix réparti sur l'échelle d'intensité, ordre de la plus douce à la plus intense, fumé (3/5 ou plus) en fin de parcours ; mots du thème de l'événement prioritaires. Une intensité inconnue n'est jamais supposée : la référence n'est pas placée et c'est dit. Moins de 3 étapes possibles : aucun parcours.
- `POST …/parcours` : applique la liste vue, dans son ordre, seulement sur une dégustation modifiable **et vide** (409 `parcours_existant` sinon, sélection conservée), toutes les références revérifiées sous verrou. Journalisé.
- Gestion seulement, administrateur avec TOTP ; aucune route invitée.

## Avant activation réelle

Les mêmes règles s'appliqueront au moteur choisi : accord distinct de Lionel pour l'activation et la dépense.

## Complément (revue 1/2)

- **Un seul verrou** : parcours, ajout manuel, retrait, ordre et changement de statut verrouillent la ligne de la dégustation et relisent leurs conditions (modifiable, vide pour un parcours, doublon, limite) après acquisition.
- Un parcours appliqué compte au plus 8 étapes, comme proposé.
- **Progression réelle** : les fumés (3/5 ou plus) ferment le parcours, et seules les références pas plus intenses que le premier fumé les précèdent ; l'intensité ne redescend jamais. Les références écartées pour cette raison sont comptées dans une note. Une étape de même intensité est annoncée « même palier », jamais « montée ».
