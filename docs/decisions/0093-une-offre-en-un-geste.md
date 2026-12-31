# 0093 — Conseils d'achat : une offre en un seul geste, les lots en options, la photo du marchand

Date : 31.12.2026. Statut : accepté (issue 26 : 8250518489, 8251906023, 8251934489), sauf la photo du marchand, fermée tant que Lionel ne l'a pas acceptée. Complète 0071, 0074, 0085 à 0087.

## Un seul geste

- « Analyser » lit le lien, reconnaît la bouteille, cherche ses caractéristiques et les prix, puis donne l'avis. L'étape en cours est affichée. Un second geste n'est demandé que si la page présente des bouteilles réellement différentes, ou si aucun nom n'est lisible.
- Un titre exploitable suffit : un candidat de la mémoire à la confiance moyenne n'arrête plus l'analyse, et rien n'en est repris sans preuve.
- Un profil déjà saisi n'empêche plus la recherche : seuls les champs vides se complètent. La contenance connue accompagne la recherche ; une page qui en atteste une autre ne la remplace pas.
- Ce qui manque est dit avec sa cause : page refusée, autre édition, budget, ou information absente des pages. Un type inconnu ne compte pas contre la bouteille.
- L'appel d'IA est compté d'après le serveur (`billed`), non d'après la lecture d'une page. Toujours deux appels au plus par offre, choix d'un candidat et corrections compris ; au-delà, l'avis local continue et l'écran le dit.

## Bouteille et conditionnement

- « 1 bouteille », « 3 × 70 cl » ou « lot de 6 » décrivent un conditionnement, pas une autre bouteille. Les articles de même nom, édition, degré et format sont réunis ; l'offre à l'unité sert de prix, les lots deviennent des options avec leur prix par bouteille.
- Deux éditions, degrés ou formats différents restent deux choix. Un coffret, un lot au contenu non dit, ou deux prix pour la même quantité ne donnent pas de prix unitaire.
- La quantité est gardée même si l'offre n'a qu'une variante. Un lot attesté de bouteilles identiques, au format individuel certain, est comparé dès le premier avis au prix d'une bouteille ; son total reste affiché. Au moindre signe d'un contenu mêlé, rien n'est divisé. Un volume de lot (« 2 bouteilles 140 cl », « 70 cl au total ») n'est jamais pris pour le format d'une bouteille, ni gardé dans le nom relu aux étapes suivantes.

## Photo du marchand

- La photo de la collection passe toujours d'abord. Sinon, celle que la fiche produit de la page publie pour ce seul produit, jamais une image générique.
- L'écran ne reçoit qu'un jeton. Le serveur télécharge l'image avec les protections de la lecture d'une page (HTTPS, adresses publiques, redirections, taille, type), en garde une copie réduite sans métadonnées, réservée aux hôtes et effacée après 24 heures. Elle n'entre jamais dans la collection ni sur la carte.
- `entretemps.advice.merchant_images` est figé à `false` : l'usage d'une photo de tiers est à décider par Lionel. En attendant, l'emplacement affiche une silhouette.
- QoQa ne publie pas d'image dans l'interface que nous lisons : silhouette dans tous les cas.

## Limites

Essais sur pages fictives et IA simulée. Un site qui ne publie ni fiche produit ni quantité lisible peut encore demander un choix.
