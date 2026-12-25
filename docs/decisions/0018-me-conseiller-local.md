# 0018 — « Me conseiller » sans compte, classement local (lot 3, tranche 1)

Date : 25.12.2026. Statut : proposé (revue ChatGPT), accord de Lionel pour avancer sur les lots 3 et 4 sans dépense ni déploiement.

## Décision

- Nouvelle rubrique invité « Me conseiller », à côté de « La carte » (CDC §3.3 et §5). Aucun compte, aucune adresse e-mail, rien d'enregistré : les préférences restent en mémoire de la page, conservées en passant de la carte au conseil et retour.
- **Classement local** (`resources/ts/guest/advisor.ts`) sur la projection publique déjà chargée (`PublicBottleResource`) : aucune requête au serveur, aucune IA, aucun coût. Seules les références de la carte peuvent être proposées, car le serveur n'envoie que celles-ci (publiées, disponibles, hors brouillon simulé).
- **Saisie** : texte libre, type de spiritueux, trois curseurs visibles (fruité, douceur perçue, intensité) ; les cinq autres axes sont dans « Affiner mes préférences », replié par défaut. Chaque curseur va de « Sans préférence » (défaut, sans effet) à cinq niveaux, de très faible ou absent à très marqué. Réinitialisation. Actualisation à chaque changement, sans bouton.
- **Règles** :
  - Un curseur est une préférence d'intensité. Un niveau faible privilégie un profil réellement faible ; un **profil inconnu** n'est jamais pris pour un profil faible : il reçoit un crédit partiel (0,4) et il est signalé (« profil inconnu »).
  - Le texte réutilise l'analyse de la recherche (notions tourbé ≠ fumé, douceur ≠ sucre, synonymes, négations). Une **exclusion** (« sans tourbe ») écarte les références où la notion est présente, même faiblement ; si elle est inconnue, la référence reste avec la réserve « absence non confirmée ». Revue 1/2 : trois cas distincts pour une exclusion — absence attestée par la fiche (notion structurée), mot simplement non mentionné (« absence non garantie »), mot inconnu de toute la carte (exclusion signalée comme non vérifiable, non appliquée). « Sans âge » suit `ageKind` (décision 0014) : NAS déclaré retenu, âge renseigné écarté (XO compris), âge inconnu signalé. Les mots qui ne correspondent à rien dans la carte sont **signalés comme non pris en compte**, au lieu d'une fausse correspondance.
  - Au plus 5 suggestions au-dessus d'un seuil de correspondance (0,55). Pour chacune : pourquoi, compromis, données inconnues ou estimées, différence avec l'alternative suivante.
  - Sans préférence : quelques bouteilles de la carte, présentées comme telles. Aucune correspondance : un message honnête qui invite à assouplir les critères.
  - Aucune incitation à boire ni quantité : « Des idées, sans obligation ».
- **Mise en page** : préférences et résultats côte à côte sur ordinateur ; sur mobile, préférences compactes (deux colonnes) au-dessus des résultats.

## Hors périmètre de cette tranche

- Recherche en langage naturel par IA distante (CDC §3.3) : elle exigera la temporisation, l'annulation des requêtes, le cache et un moteur, donc l'accord de Lionel sur le coût.
- Profil personnel et appréciations antérieures (Mon carnet, identification invitée) : tranche suivante du lot 3, avec arbitrage de Lionel sur l'identification.

## Tests

- Vitest `tests/ts/advisor.test.ts` : neutre, curseur haut, curseur bas contre profil inconnu, exclusion et incertitude, type, résultat vide, mots non reconnus, compromis et différence.
- Playwright `tests/e2e/conseiller.spec.ts` (iPhone, Android, ordinateur) : exclusions, curseurs, fiche puis retour sans perte, résultat vide, réinitialisation, absence de débordement, **aucune requête `/api/` pendant le conseil**.
