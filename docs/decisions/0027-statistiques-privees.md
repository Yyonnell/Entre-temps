# 0027 — Plus › Statistiques : tableau de bord privé (lot 4d)

Date : 25.12.2026. Statut : proposé (revue ChatGPT). Lecture seule, locale, sans IA ni coût.
Référence : CDC v0.16 §8 (historique des acquisitions, tendances par type, tableau de bord de Lionel) et §9
(« pas de statistiques encombrantes » dans la collection : tout est regroupé dans Plus).

## Décision

`GET /gestion/api/statistiques` (administrateur avec TOTP), page **Plus › Statistiques**, relue à chaque
retour sur la page. La page contient :

- **Références** :
  - disponibles, dont celles publiées sur la carte et les non publiées ;
  - terminées ;
  - répartition par catégorie (disponibles et terminées) et par origine (disponibles ; « Non renseignée »).
- **Achats** :
  - **valeur d'achat** = somme des prix d'achat **saisis** des références disponibles ;
  - les références sans prix sont comptées à part, jamais estimées ;
  - total tous achats confondus, terminées comprises ;
  - répartition par année d'achat, avec les achats sans prix ;
  - historique (300 plus récents ; date inconnue en dernier), avec un lien vers chaque fiche.
  - La page précise que ce n'est **pas une valeur de marché**. Le prix de marché facultatif (`market_price_chf`) n'est pas utilisé.
- **Notes et favoris** :
  - références évaluées ;
  - moyenne de la **dernière** note de chaque référence, et sa répartition (90 et plus, 80–89, 70–79, moins de 70) ;
  - favoris et intentions de rachat (oui, peut-être) ;
  - tendances par type, reprises du profil de « Conseils d'achat ».
- **Fiches à compléter** (références disponibles) : non publiée, sans photo, sans profil gustatif, sans
  description, jamais évaluée. Les comptes sont exacts ; 100 fiches au plus sont listées, chacune ouvrable directement.

**Confidentialité** : aucune de ces données n'est exposée à la carte (test sur `/api/card/bottles`). Le bundle
invité refuse la route et les libellés de la page.

## Tests

- PHP `StatisticsTest` :
  - accès réservé ;
  - comptes et répartitions cohérents ;
  - valeur d'achat limitée aux prix saisis des références disponibles ;
  - références sans prix comptées à part ;
  - années, ordre de l'historique ;
  - dernière note seulement ;
  - favoris et intentions de rachat ;
  - fiches à compléter ;
  - rien sur la carte.
- Playwright `statistiques.spec.ts` (3 navigateurs) : page, mentions, ouverture d'une fiche à compléter, pas de débordement horizontal.

## Revue 1/2 (ChatGPT)

- Les brouillons de simulation IA (`draft_source=simulation`, données fictives) sont exclus de tous les chiffres
  (références, catégories, origines, achats, notes, fiches à compléter), comme dans le profil gustatif. Ils sont
  seulement comptés à part (« simulation(s) IA non comptée(s), à traiter dans Plus › IA »). Les vrais brouillons
  restent comptés.
- Origines groupées sur l'expression normalisée : null, vide et espaces donnent une seule ligne « Non renseignée ».
- Test `StatisticsTest` : une simulation avec achat, note et favori, et un vrai brouillon ; les chiffres réels ne
  sont pas gonflés.
