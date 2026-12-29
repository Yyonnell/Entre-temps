# 0079 — Ajout d'une bouteille : recherche sur plusieurs sites

Statut : acceptée. Lionel a choisi Tavily, formule gratuite, le 29.12. TEST seulement, fermée tant que la clé n'est pas saisie. Complète 0078.

## Besoin

Lionel, 29.12 : l'IA reconnaît la bouteille exacte d'après les deux photos, puis cherche des informations sur différents sites.

## Fournisseur

| | Google, par l'API Gemini | Tavily, formule gratuite |
|---|---|---|
| Prix | 5 000 requêtes offertes par mois, puis 14 $ les 1 000, sans limite par appel | 1 000 crédits par mois, un par recherche, sans moyen de paiement |
| Reprise dans la fiche | exclue par les conditions du 23.03.2026 : résultats montrés à la seule personne qui a demandé, ni modifiés ni conservés hors cas limités, liens interdits pour trouver des pages à lire | seules les adresses servent ; les pages sont lues par l'application |
| Ce qui part | toute la demande | le nom et le type de la bouteille |

Sources, lues le 29.12 : ai.google.dev/gemini-api/terms, /docs/pricing, /docs/grounding ; docs.tavily.com (api-credits, search) ; tavily.com/terms. Tavily peut réutiliser les requêtes reçues : d'où le nom et le type seulement.

## Parcours

1. Un premier appel lit la face et la contre-étiquette. Identité ambiguë : l'hôte choisit d'abord.
2. « Chercher aussi la bouteille sur plusieurs sites », cochée, peut être décochée. « Compléter avec Internet » la lance plus tard.
3. Une recherche, puis trois pages au plus, une par site, lues sous les contrôles de 0074 (robots.txt, adresses publiques, tailles). Une page qui ne porte pas tous les mots distinctifs du nom, ou qui donne d'autres degrés que le sien, est ignorée : ce serait une édition voisine. Un site qui refuse n'est pas lu.
4. Un second appel tire les faits écrits. Le serveur retrouve chaque valeur dans la page citée, et ne reprend un nez, une bouche, une présentation ou l'anecdote que comme extrait exact, avec l'adresse de sa page. Sinon la valeur est écartée.
5. Seuls les champs vides ou simplement déduits sont complétés. L'étiquette et la saisie de l'hôte priment. L'anecdote attend la validation habituelle.

## Coût et garde-fous

- Deux appels au plus par bouteille, chacun réservé comme les autres sous le plafond de CHF 5. Sans page lisible, le second n'a pas lieu. Avec CHF 0.451 réservés par appel, cela fait cinq bouteilles par mois : la proposition de 0077 devient utile.
- Au plus 200 recherches par mois, comptées ici. Quota atteint, clé refusée ou panne : message clair, la fiche garde ce qui vient des photos.
- Clé `AI_WEB_SEARCH_KEY` dans `.env`, saisie par Lionel. TEST seulement.
- Chaque champ garde l'adresse de sa page. Le contenu des pages n'est pas conservé.
