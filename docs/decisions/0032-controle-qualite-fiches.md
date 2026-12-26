# 0032 — Contrôle qualité des fiches, sans IA (lot 5b)

Date : 26.12.2026. Statut : proposé, en revue ChatGPT (revue 1/2 traitée : visuels contrôlés par variante).

## Contexte

Le cahier des charges (§ saisie assistée) demande un audit de toutes les fiches à la demande. Il doit être accessible discrètement depuis Collection, par Lionel seulement. Il porte sur l'identification, les sources, les doublons, les visuels, le descriptif, le profil et l'anecdote, et il distingue le contenu vérifié, incertain et non renseigné. L'audit par l'IA reste verrouillé, et l'audit par règles (décision, lot 2d) ne propose que des corrections mécaniques. Ce lot ajoute la vue d'ensemble, sans IA, avant l'import des 80 bouteilles.

## Décision

1. **`App\Quality\QualityReport`** : un rapport déterministe, local et gratuit, **en lecture seule**. Il signale et ne corrige rien.
2. **Périmètre** : toutes les fiches non archivées, publiées ou non, disponibles ou terminées. Les simulations IA sont exclues : elles se traitent dans Plus › IA.
3. **Points contrôlés**, chacun avec une gravité :

   | Point | Gravité |
   |---|---|
   | Identité incomplète : nom, pays, degré, contenance, marque ou producteur ou distillerie | À corriger |
   | Doublon probable (même clé que `DuplicateFinder`) | À corriger |
   | Aucun visuel publiable | À corriger |
   | Visuel de la carte incomplet : miniature ou détail absent, ou fichier introuvable sur le disque | À corriger |
   | Sans description | À corriger |
   | Identité ni vérifiée par Lionel ni sourcée (`field_provenance`) | À vérifier |
   | Aucune source | À vérifier |
   | Visuel en attente de validation | À vérifier |
   | Sans profil gustatif | À vérifier |
   | Anecdote présente mais non validée | À vérifier |
   | Visuel publiable non détouré, variante par variante (miniature, détail) | À vérifier |

   Les visuels sont contrôlés comme la carte les choisit (`PublicBottleResource::photo`) : visuels harmonisés visibles, principal d'abord, miniature et détail. Pour chaque variante utilisée, le contrôle vérifie que le fichier existe sur le disque et qu'il a un canal alpha (revue ChatGPT 1/2). Aucun résultat rassurant n'est donc donné sur une variante absente ou opaque. La carte, elle, n'est pas bloquée.
4. **Ce qui n'est pas un défaut** : une anecdote **absente** n'est jamais signalée.
5. **Vérifié, incertain, non renseigné** : chaque fiche affiche le décompte de ses champs d'identité dans ces trois états. Un champ est vérifié s'il est `verified_by_owner` ou `sourced`, incertain s'il est estimé, inconnu ou sans provenance, et non renseigné s'il est vide.
6. **Accès** :
   - `GET /gestion/api/qualite`, réservé à l'administrateur avec TOTP confirmé, comme le reste de `/gestion/api` ;
   - page Plus › Contrôle qualité ;
   - lien discret « Contrôle qualité » dans l'en-tête de Collection.
7. **Affichage** : la page est relue au retour au premier plan. Les fiches les plus graves viennent d'abord. Un filtre affiche un seul point, et chaque fiche s'ouvre dans l'administration.
8. **Confidentialité** : rien n'est exposé à la carte, et `PublicBottleResource` est inchangé.

## Hors champ

- Pas de correction automatique ni de proposition : les corrections mécaniques restent celles de l'audit par règles (Plus › IA).
- Le contrôle à l'ajout dans la fiche même (bandeau dans la fiche privée) pourra réutiliser `QualityReport` dans un lot ultérieur.

## Complément (lot 5d) : bandeau de la fiche

- La partie privée de chaque fiche affiche un bandeau « Contrôle qualité ». Il applique les mêmes règles que le rapport, à la seule fiche ouverte, via `GET /gestion/api/collection/bottles/{uuid}/qualite` (administrateur avec TOTP confirmé).
- Le bandeau est relu à chaque changement de la fiche : ajout, modification, photo, détourage.
- **À l'ajout**, le contrôle de la bouteille enregistrée, photo comprise, s'affiche sans réouverture. Avec « Enregistrer et ajouter la suivante », il apparaît en tête de l'éditeur, qui reste prêt pour la suivante. À la fermeture, il apparaît en tête de la collection, avec « Ouvrir la fiche » et « Masquer ». L'enregistrement n'est jamais bloqué.
- Les doublons sont cherchés parmi les fiches du rapport : fiches en cours, simulations exclues.
- Le bandeau signale seulement : il ne corrige rien.
