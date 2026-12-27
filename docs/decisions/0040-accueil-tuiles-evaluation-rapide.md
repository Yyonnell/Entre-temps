# 0040 — Accueil en tuiles, « Mes dégustations » et évaluation rapide (lot 7b)

Date : 27.12.2026. Source : mandat groupé du 27.12 (issue 26, commentaire 8107301507), confirmé par Lionel. CDC v0.18.

## Décisions

1. **Accueil** : `/gestion` (et `/gestion/accueil`) affiche des tuiles groupées (Ma collection, Dégustations, Partager et conseiller), puis un groupe « Technique » plus discret. C'est l'écran d'arrivée après connexion, et le logo y ramène. Les quatre rubriques restent dans l'en-tête. Les anciens liens `/gestion?fiche=<id>` ouvrent toujours la fiche, et les liens internes visent désormais `/gestion/collection?fiche=<id>`. La tuile « Ajouter » ouvre directement la saisie (`?ajouter=1`).
2. **Mes dégustations** (`/gestion/mes-degustations`, rubrique Dégustations) : la recherche d'une bouteille mène à « Évaluer », puis vient l'historique daté de mes évaluations (200 au plus, `GET /gestion/api/collection/evaluations`). Les dégustations organisées restent à part.
3. **Évaluation rapide** : un panneau dédié (dialogue) s'ouvre de trois façons : depuis Mes dégustations, depuis l'étoile de la liste de la collection, ou par « ★ Évaluer » près du titre de la fiche. Échap ferme le panneau seulement. Champs :
   - plaisir sur 100 ;
   - tags positifs et négatifs, dans une liste fermée côté serveur (`App\Advice\TastingSignals`) ;
   - qualité-prix sur 10 ;
   - racheter (oui, peut-être, non) ;
   - impressions ;
   - date.

   L'intention de racheter reste une donnée de la bouteille. Elle n'est envoyée que si Lionel la choisit dans le panneau. Le détail sur 20 n'est plus demandé : il reste replié et facultatif, et une évaluation historique détaillée se modifie sans perte.
4. **Données** : la migration additive ajoute `owner_ratings.liked_signals` et `disliked_signals` (JSON, nullable). Une liste vide est enregistrée comme absente. Ces champs sont privés : ils ne passent jamais par `PublicBottleResource` (test). Ils sont exportés et restaurés avec `owner_ratings`.
5. **Profil et conseils** : `TasteProfile` expose `signals`, comptés **par bouteille**. Une tendance demande au moins 2 bouteilles, et une absence n'est pas un rejet. `PurchaseAnalysis` ajoute des raisons ou des réserves quand une tendance porte sur un axe connu de la référence (`TastingSignals::AXES`). Il ne change jamais le verdict, et un cas isolé n'a aucun effet. Le profil par catégorie s'applique, ce qui donne les nuances par famille.
