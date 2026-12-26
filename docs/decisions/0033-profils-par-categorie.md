# 0033 — Mon sommelier : profils aromatiques par catégorie (lot 6c)

Date : 26.12.2026. Statut : proposé. Relecture par Claude, sur accord de Lionel du 26.12, en attendant le retour de ChatGPT.

## Contexte

Le CDC v0.17 (§4.4) et le mandat du 26.12 (point 5) demandent plusieurs choses :
- un profil global ;
- des profils par catégorie, et par sous-catégorie lorsque les évaluations suffisent ;
- des dimensions adaptées à chaque catégorie ;
- des recommandations dans une catégorie fondées d'abord sur les évaluations de cette catégorie ;
- la distinction entre ce que Lionel possède et ce qu'il apprécie ;
- la fiabilité du profil ;
- l'évolution des appréciations.

Le profil du lot 4 (`TasteProfile`) était seulement global.

## Décision

1. **`TasteProfile::build(?Category, ?Category)`** : le même calcul, local et explicable, limité à une catégorie et éventuellement à une sous-catégorie. Les règles du lot 4 ne changent pas : une bouteille est « appréciée » avec une note ≥ 85 ou un favori, « moins appréciée » avec une note ≤ 70 ; une bouteille non évaluée n'est jamais un avis négatif, et une valeur inconnue n'est jamais une valeur faible.
2. **Nouvelles rubriques du profil** :
   - `owned` : disponibles, terminées, évaluées, appréciées (dont disponibles), moins appréciées ;
   - `basis` : nombre d'appréciées et de moins appréciées ;
   - `specific` : dimensions propres à la catégorie, tirées des champs à choix de `CategoryFields` (tourbe, style, matière première, cru…), avec les références qui les justifient ;
   - `evolution` : les références évaluées au moins deux fois, avec leurs notes datées et l'écart entre la première et la dernière.
3. **`TasteProfile::byCategory()`** :
   - une entrée par catégorie principale présente dans la collection, même sans évaluation, pour montrer ce qui est possédé, avec une fiabilité faible ;
   - une sous-catégorie a son profil à partir de **5 évaluations** (`SUBCATEGORY_MIN`).
4. **Conseil fondé sur la catégorie** : `TasteProfile::forAdvice()`, utilisé par `PurchaseAnalysis`.
   - Il retient le profil de la catégorie lorsqu'il compte au moins **3** références appréciées ou moins appréciées (`CATEGORY_BASIS_MIN`).
   - Sinon, il retient le profil global et le dit.
   - L'analyse expose `dimensions.affinite.scope` et `basis`, qui indiquent quel profil a servi et pourquoi.
5. **Interface** : dans Mon sommelier › Profils aromatiques, un sélecteur propose le profil global, chaque catégorie et les sous-catégories éligibles. Chaque profil affiche sa fiabilité, la ligne « possédé / apprécié », les tendances par axe, les dimensions propres, les familles et l'évolution.

## Confidentialité

Tout est strictement administrateur (`auth` + `two-factor-confirmed`). Rien n'est ajouté à `PublicBottleResource` ni au bundle invité. Il n'y a ni appel IA, ni dépense, ni migration.

## Tests

- `PurchaseAdviceTest` : profil par catégorie (possédé / apprécié, tourbe, évolution 90 → 78, absence d'autres catégories, pas de sous-catégorie sous le seuil) ; conseil rhum fondé sur le rhum (3 avis) ; whisky et sans catégorie sur le profil global, avec la raison.
- E2E `conseils-achat` : sélecteur de profil, ligne « possédé / apprécié », dimension Tourbe, pas de débordement horizontal.
