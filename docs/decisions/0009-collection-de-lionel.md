# 0009 — Collection de Lionel (sous-lot 1b-B)

**Statut :** proposé (revue ChatGPT, validation de Lionel)

## Décisions

1. **Deux statuts seulement** : Disponible et Terminée. « Marquer terminée » retire la référence de la carte dès la requête suivante ; « Annuler » reste proposé 10 secondes ; « Restaurer » est toujours possible.
2. **Suppression définitive exceptionnelle** : confirmation récente (mot de passe + TOTP, puis passkey après la PR 10), conséquences affichées, nom exact à saisir. L'historique (`bottle_archive_events`, journal) survit, avec le nom et l'uuid.
3. **Doublons** : même identité normalisée (catégorie, marque ou producteur, nom, expression, âge, millésime, édition, lot, contenance, degré) = refus (409) sauf confirmation explicite. Même nom mais une de ces valeurs différente = « référence voisine », signalée sans bloquer.
4. **Photo manuelle** : JPEG, PNG ou WebP seulement, 40 Mpx maximum. L'original est ré-encodé (toutes métadonnées, dont GPS, supprimées ; orientation appliquée) et reste privé. L'image publiable est un cadrage 4:5 sur fond anthracite, sans retouche (`processing_method = none`), en trois tailles. Harmonisation IA : lot 2.
5. **Évaluations** : note rapide /100, ou détail 5 × /20 au demi-point (la note /100 est alors la somme arrondie), qualité-prix /10 facultative, commentaire. Plusieurs évaluations datées.
6. **Réglages de visibilité** : notes et commentaires de Lionel masqués par défaut, indépendants, appliqués dès la requête suivante de la carte.
7. **Aperçu invité** : l'administration appelle le même contrôleur et la même liste blanche que la carte ; aucune projection parallèle.
8. **Catégories** : la clé (slug) est stable (import ETIF, champs par type) ; seul le nom se renomme. Suppression seulement si inutilisée.
9. **Fiche** : l'administration réutilise la fiche invité et lui ajoute la partie privée (propriété `extra`, jamais utilisée par la carte). Le contrôle du bundle invité vérifie qu'aucun code de gestion n'y entre.

## Corrections après la revue ChatGPT (20.12.2026)

10. **Sources conservées** : à la modification d'une fiche, les sources sont mises à jour sur place par leur identifiant ; seules les sources retirées sont supprimées. Les liens avec les avis externes et la provenance des champs sont ainsi préservés. Un identifiant de source d'une autre bouteille est ignoré.
11. **Axes** : seul un axe dont la valeur ou la certitude change est réécrit ; les autres gardent leur certitude. Un axe absent de la requête n'est plus supprimé ; seul un axe explicitement vidé l'est.
12. **Histoire** : toute modification du titre ou du texte retire la validation. La case restée cochée ne suffit pas : il faut une revalidation explicite (`story_revalidated`), proposée par une case distincte qui n'apparaît qu'après la modification.
13. **Téléphone** : parcours ajout avec photo, modification et évaluation testé sur iPhone et Android, sans débordement horizontal. Saisie rapide possible (photo, catégorie, nom), à compléter plus tard.
14. **Pas de publication automatique** : une nouvelle fiche saisie à la main est créée non publiée ; Lionel coche « Publier » une fois la fiche complète.
