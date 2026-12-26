# 0034 — Mots-clés : vrais synonymes et associations aromatiques (lot 6d)

Date : 26.12.2026. Statut : proposé. Relecture par Claude, sur accord de Lionel du 26.12, en attendant le retour de ChatGPT.

## Contexte

Le CDC v0.17 (§3.1) et le mandat du 26.12 (point 3) demandent de distinguer deux sortes d'équivalents d'un mot-clé :
- les **vrais synonymes**, qui désignent la même notion ;
- les **associations aromatiques**, qui désignent des notions voisines.

L'administration globale doit se trouver dans Paramètres › Avancé.

Jusqu'ici, la table `tag_synonyms` ne connaissait que des synonymes, utilisés à la fois par la recherche et par Me conseiller. Les catégories et sous-catégories sont déjà modifiables (lot 1b-B) et restent inchangées.

## Décision

1. **Migration additive** : colonne `tag_synonyms.kind` (`synonym` | `association`), par défaut `synonym`. Les lignes existantes et les exports déjà faits restent valides, puisqu'une ligne sans `kind` est un synonyme.
2. **Carte** (`CardCatalogController`) :
   - `synonyms` ne contient plus que les vrais synonymes, qui seuls élargissent la recherche et les filtres ;
   - nouvelle clé `associations`, sur le même périmètre (mots-clés des bouteilles présentes sur la carte), avec un terme et un mot-clé, sans donnée privée.
3. **Me conseiller** : les associations s'ajoutent aux synonymes pour les suggestions seulement. Ainsi, « fumé » peut suggérer une référence marquée « tourbé » sans que la recherche les confonde (tourbé ≠ fumé, décision du lot 1b).
4. **Gestion** (Paramètres › Avancé › Mots-clés, synonymes et associations) :
   - le formulaire d'ajout choisit la nature de l'équivalent ;
   - chaque équivalent se requalifie d'un clic (`PUT /gestion/api/collection/synonyms/{id}`, administrateur avec TOTP confirmé) ;
   - les associations sont affichées en pointillé.
5. **Hors lot** : la proposition automatique des mots-clés et de la classification par l'IA relève du lot d'activation, avec un moteur verrouillé.

## Tests

- PHP :
  - `CardCatalogTest` : les associations sont envoyées à part des synonymes ;
  - `CollectionAdminTest` : création, requalification, valeur refusée, accès non authentifié refusé.
- Vitest : une association élargit Me conseiller, mais pas la recherche de la carte.
- E2E `mots-cles` : ajout d'une association, requalification en synonyme, retrait, sans débordement horizontal.
