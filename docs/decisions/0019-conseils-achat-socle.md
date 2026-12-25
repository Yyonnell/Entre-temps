# 0019 — Conseils d'achat, socle local (lot 4, tranche 1) et découpage proposé de Mon carnet

Date : 25.12.2026. Statut : proposé (revue ChatGPT). Accord de Lionel pour avancer sur les lots 3 et 4, sans dépense ni déploiement.

## Décision : socle privé du conseiller d'acquisition (CDC §4.4)

- Écran **Plus › Conseils d'achat**, administrateur seulement (`gestion/api/conseils/*`, session admin avec TOTP confirmé). Aucune donnée n'est exposée à la carte ni au bundle invité.
- **Profil explicable** (`App\Advice\TasteProfile`), calculé à la demande et jamais stocké :
  - sources : dernière évaluation datée par bouteille, favoris et intentions de rachat, **références terminées comprises** ;
  - références appréciées (note ≥ 85, ou favori sans note basse) et moins appréciées (note ≤ 70) ; une référence **non évaluée n'est jamais un avis négatif** ;
  - tendance par axe seulement si l'écart entre appréciées et moins appréciées atteint 1 point, avec la liste des bouteilles qui la justifient ; une valeur inconnue n'entre pas dans les moyennes ;
  - familles aromatiques appréciées, moins appréciées ou partagées, catégories, données manquantes et degré de confiance (faible, moyenne, élevée selon le nombre d'évaluations).
- **Analyse critique d'une référence renseignée** (`App\Advice\PurchaseAnalysis`), sans écriture :
  - entrée : nom, catégorie, profil connu facultatif (0 à 5, « inconnu » par défaut), familles, prix vu facultatif ;
  - comparaison aux références de la collection, actives et terminées : **alerte de redondance** si très semblable à une référence active ; **réserve motivée** si proche d'une référence moins appréciée ; mention d'une intention de rachat sur une référence terminée proche ;
  - verdict nuancé parmi les cinq du CDC, avec raisons, contre-arguments, références proches et ce qui manque ; objectif « choix rassurant » ou « diversification » distingué ;
  - dimensions séparées : affinité, complémentarité, qualité documentée, prix.
- **Revue 1/2 — fiabilité du verdict** : une proximité forte exige au moins 3 axes connus en commun (une famille commune seule ne suffit jamais). La **redondance** exige en plus la même catégorie, connue des deux côtés ; sinon c'est une « proximité aromatique, pas un doublon établi ». Sans comparaison possible, la complémentarité est « indéterminée » (jamais « sans doublon » ni « diversifie ») et aucun objectif n'est affirmé. « Très pertinent » exige au moins deux preuves locales concordantes, aucun contre-argument et une comparaison possible, pas la seule confiance globale du profil.
- **Rien d'inventé** : aucune recherche externe dans cette tranche. La qualité est « non documentée », l'identité « non vérifiée » (ou « à confirmer » si le nom existe déjà dans la collection). Sans prix, pas de verdict financier ; avec un prix vu, il reste « non vérifié » et sans conclusion sur le rapport qualité-prix. Aucun pourcentage de compatibilité affiché.

## Hors périmètre (activation ultérieure, accord de Lionel)

Recherche externe effective (offres, prix livrés en Suisse, disponibilité, sources datées), suggestions de références externes, lecture d'un lien ou d'une capture. (Conservation de l'analyse et liste d'envies, en local : décision 0024.) Elles passeront par le moteur IA du lot 2, verrouillé tant que Lionel n'a pas validé son activation et son coût.

## Proposition : découpage de Mon carnet (lot 3, suite) — à arbitrer par Lionel

1. **3b — Identité invitée** (CDC §2) : lien personnel par e-mail, à usage unique et à durée limitée ; passkey facultative ensuite ; récupération par e-mail. Distincte de l'accès à la carte, qui reste sans compte. **À arbitrer** : envoi d'e-mail (le service d'Infomaniak inclus dans l'hébergement suffit-il, sans coût ?), durée de validité du lien, conservation des données.
2. **3c — Mon carnet** : « J'ai dégusté », favoris, appréciations et commentaires facultatifs, historique, isolation stricte entre invités (API et médias), brouillon conservé pendant l'identification.
3. **3d — Profil invité facultatif** dans « Me conseiller » (références proches de ses goûts contre découvertes), seulement si l'invité le souhaite.

Chaque tranche aura sa PR, ses tests d'isolation et sa revue ; rien de 3b ne sera commencé sans arbitrage de Lionel sur l'identification et l'e-mail.

## Tests

`tests/Feature/PurchaseAdviceTest.php` (profil avec archives et non-évaluées, réserve, redondance, rachat souhaité, informations insuffisantes, identité à confirmer, prix sans conclusion, accès administrateur, validation stricte, aucune requête HTTP sortante) et `tests/e2e/conseils-achat.spec.ts`.
