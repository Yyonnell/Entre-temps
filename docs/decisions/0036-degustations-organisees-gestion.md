# 0036 — Dégustations organisées, côté gestion (lot 6e-1)

Date : 26.12.2026. Statut : proposé. Relecture par Claude, sur accord de Lionel du 26.12, en attendant le retour de ChatGPT.

## Contexte

Le CDC v0.17 (§6) et le mandat du 26.12 (point 6) demandent plusieurs choses :
- un événement avec sa sélection de bouteilles ;
- trois modes : classique, à l'aveugle et à révélation progressive ;
- la gestion de l'ordre et de la révélation ;
- les appréciations des participants, les résultats du groupe et l'historique ;
- la création manuelle d'abord, l'IA ensuite.

Le lot 6e est découpé en deux :
- **6e-1 (ce lot)** : la gestion ;
- **6e-2** : la participation des invités par un lien ou un QR dédié, les appréciations, les résultats du groupe, le rattachement à Mon carnet et l'exclusion des suggestions pendant l'événement.

## Décision

1. **Tables** :
   - `tasting_events` : titre, date facultative, thème, niveau (initiation, amateur, connaisseur, expert), mode, état (brouillon, en cours, terminée), notes privées ;
   - `tasting_event_bottles` : position, `revealed_at`, et nom figé de la bouteille. La clé étrangère vers la bouteille devient `null` si la bouteille est supprimée, si bien que l'historique reste lisible.
2. **Sélection** :
   - seules les références disponibles et validées peuvent être choisies, sans doublon, 12 au plus (un programme de découverte, pas une quantité) ;
   - un nouvel ordre doit être une permutation exacte de la sélection ;
   - un retrait renumérote les positions.
3. **Révélation** :
   - `TastingEvent::isRevealed()` est l'unique source de vérité pour le lot invité ;
   - mode classique : tout est visible, et la révélation est refusée ;
   - modes à l'aveugle et à révélation progressive : chaque référence est masquée jusqu'à ce que Lionel la dévoile (une par une, ou « Dévoiler la suivante » dans l'ordre) ; elle peut être masquée à nouveau ;
   - terminer l'événement dévoile tout et fige la sélection.
4. **Accès** : routes `/gestion/api/degustations/*`, réservées à l'administrateur avec TOTP confirmé. Un numéro d'élément n'est accepté que dans son propre événement. Ce lot n'ajoute aucune route invitée, aucun champ dans `PublicBottleResource` et rien dans le bundle invité.
5. **Sauvegarde** : les deux tables entrent dans l'export. Une archive antérieure qui ne les contient pas les vide à la restauration (`CLEARED_WHEN_ABSENT`), comme pour Mon carnet.
6. **Interface** : la rubrique Dégustations contient le panneau « Dégustations organisées » (création, historique, éditeur). La suppression demande une confirmation dans la page, sans boîte de dialogue du navigateur.

## Tests

- `TastingEventTest` :
  - accès refusé sans administrateur, et aucune route sur la carte ;
  - création, sélection, ordre (permutation exacte), retrait ;
  - noms conservés après qu'une bouteille est terminée ou supprimée ;
  - modes classique et progressif, numéro d'élément d'un autre événement refusé, fin qui dévoile et fige ;
  - validations et historique.
- E2E `degustations` : création en révélation progressive, ordre, « Dévoiler la suivante », fin, historique, sans débordement horizontal.
