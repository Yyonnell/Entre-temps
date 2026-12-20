# 0008 : carte et fiche invité (mission 1b-A)

**Date :** 20 décembre 2026. **Statut :** proposé (revue ChatGPT, accord de Lionel).

## Décisions

1. **Recherche locale dans le navigateur** (`resources/ts/guest/search.ts`) sur la projection publique déjà chargée. Aucune donnée privée dans l'index, aucun appel serveur par frappe.
2. **Notions distinctes.** Tourbé ≠ fumé (la tourbe est une caractéristique du whisky, `type_details.peat_level` ; la fumée est l'axe « Fumé »). Douceur perçue (axe) ≠ sucre ajouté (`added_sugar`, liqueurs). Axes sur 0 à 5 : 0 = absent, axe non envoyé = inconnu.
3. **Exclusions prudentes.** « sans X » écarte les références où X est présent, même faiblement ; une valeur inconnue n'est pas traitée comme présente, sauf si le texte public la mentionne. Une exclusion ne tolère pas les fautes de frappe.
4. **Caractéristiques par type** décrites dans `App\Support\CategoryFields` (une seule source pour la fiche, la future saisie 1b-B et l'import 1c). Clés et valeurs inconnues ignorées.
5. **Projection publique** : liste blanche exacte testée (`CardCatalogTest::PUBLIC_KEYS`). Notes et extraits de sources, provenance des champs privés, favoris et intentions de rachat de Lionel ne sortent jamais. Seuls les liens http(s) sont publiés.
6. **Aucun bouton factice** : pas de Favori, Comparer, Partager ni « Me conseiller » avant leurs lots ; zone d'appréciation invité absente jusqu'au lot 3.
7. **Appareil de l'invité** : seuls le mode d'affichage et les identifiants des dernières fiches consultées sont mémorisés (jamais leur contenu), effacés quand l'accès expire.
8. **Fraîcheur** : la carte se revalide au retour au premier plan et toutes les 10 minutes ; une fiche dont la référence a quitté la carte se ferme ; un accès retiré affiche « Accès expiré ».
9. **Limite d'ouverture de session de carte** (20 par minute et par adresse) rendue configurable (`CARD_SESSION_PER_MINUTE`), relevée uniquement par la configuration Playwright.
