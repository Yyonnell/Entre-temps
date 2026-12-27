# 0047 — Ajout unitaire ou en série, brouillon, cadrage manuel et fiabilité par champ

Date : 27.12.2026. Statut : proposé, en revue ChatGPT. Mandat ergonomie du 27.12 (issue 26, commentaire 8121999109), volet « Ajouter / médias / qualité ».

## Décision

1. **Deux parcours dans la même saisie** : « Une bouteille » (par défaut) ou « En série ». En série, l'action principale est « Enregistrer et ajouter la suivante » ; la catégorie est gardée et un compteur indique les bouteilles ajoutées. Le contrôle des doublons et le contrôle qualité affiché après chaque ajout sont ceux du lot 5d, sans changement.
2. **Brouillon récupérable sans stockage local** : en quittant une nouvelle saisie nommée, « Garder en brouillon » enregistre la fiche hors carte (`published = false`). Elle apparaît « Non publiée » dans la Collection et se reprend par « Modifier ». Rien n'est gardé dans le navigateur (navigateur partagé, revue de la PR 68).
3. **Histoire** : bloc « Histoire ou anecdote » non replié, juste après l'identification ; la validation avant présentation aux invités (et la revalidation après modification) est inchangée.
4. **Cadrage manuel** (`POST /gestion/api/collection/bottles/{uuid}/photo/cadrage`, administrateur, limité à 30/min) :
   - entrée : rotation 0/90/180/270 et zone retenue en fractions de l'original tourné (≥ 20 % dans chaque sens, sans débordement, clés exactes) ;
   - l'image publiable (trois tailles) est recalculée à partir de l'**original privé, jamais modifié**, avec le cadrage 4:5 « contain » existant : aucune déformation ; les anciennes tailles sont effacées après validation de la transaction ;
   - seule la photo issue de l'original (`processing_method = none`) est concernée : un visuel détouré ou importé suit la bouteille (refus explicite) ;
   - le cadrage appliqué est gardé dans `media.processing.framing` (colonne existante, aucune migration) et renvoyé à la gestion seulement ; journal `bottle.photo_reframed`.
   - L'aperçu est calculé dans le navigateur à partir de l'original déjà accessible à l'hôte ; aucun service tiers.
5. **Fiabilité par champ** : le rapport qualité ajoute `fields` (nom, pays, degré, contenance, marque ou producteur) avec un statut `verified` (vérifié par l'hôte ou sourcé), `estimated` ou `unknown` et la provenance. Gestion seulement : `PublicBottleResource` n'est pas modifié. Les points signalés portent une action (« Corriger » ouvre la saisie ; « Voir la photo »). Aucune action groupée nouvelle.
6. **Boutons** : fond opaque pour les boutons de danger et les listes déroulantes, apparence native neutralisée, pour éviter le contenu visible au travers sur mobile.

## Tests

`PhotoFramingTest` (original intact, zone retenue, 4:5, refus, visuel détouré, accès), `QualityReportTest` (statut et provenance par champ), e2e `ajout-medias.spec.ts` (série, brouillon, histoire visible, cadrage, fiabilité et correction), `ajout-bouteille.spec.ts` mis à jour.
