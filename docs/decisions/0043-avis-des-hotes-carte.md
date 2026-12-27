# 0043 — « L'avis des hôtes » sur la carte (lot 8b-2)

Date : 27.12.2026. Statut : proposé (revue ChatGPT). Référence : CDC v0.19 §2.

## Décision

- Chaque hôte règle seul, dans Paramètres › « Ce que voient les invités », la publication de ses notes, de ses commentaires et de ses favoris. Tout est privé par défaut.
- Hôte principal : ses deux réglages existants (`show_owner_scores`, `show_owner_comments`) sont conservés tels quels (aucune republication), plus `show_owner_favorites` (faux par défaut). Second hôte : colonnes `hosts.card_*` (fausses par défaut), sans effet tant que `HOSTS_SECOND_ENABLED` est faux ou que l'hôte n'est relié à aucun compte (désactivation, restauration).
- Une évaluation précise peut être exclue (`owner_ratings.hidden_from_card`), uniquement par son auteur (404 sinon). La carte montre la dernière évaluation non exclue.
- Projection `PublicBottleResource` : clé `hosts`, une entrée par hôte qui a quelque chose à montrer pour la bouteille (`name`, `score`, `comment`, `favorite`), présentées séparément, sans moyenne, sans adresse, sans notes libres. Elle remplace la clé `owner` de la v0.18.
- Nom présenté : nom affiché choisi, sinon « ton hôte » / « ton autre hôte ».
- L'aperçu de la gestion (fiche, comparaison) montre l'avis de chaque hôte relié, ce que les hôtes voient déjà entre eux ; il n'est jamais envoyé aux invités.

## Reporté

- Vue « couple » explicite : avec les statistiques « Mes goûts » (lot 8c), jamais par défaut.
