# 0042 — Deux hôtes : fondations (lot 8b-1)

Date : 27.12.2026. Statut : proposé (revue ChatGPT), principe accepté par Lionel le 27.12 (« ok pour les 2 points »).

## Décision

- Table `hosts` (au plus deux) : un hôte principal (`is_owner`, rattaché au compte historique) et un second hôte facultatif. Collection, fiches, photos, achats, prix de marché et dégustations organisées restent communs.
- Données personnelles par auteur : `owner_ratings.host_id` (NULL = hôte principal, aucune réécriture de l'historique), `host_bottle_notes` pour favori, intention de racheter et notes libres du second hôte ; celles de l'hôte principal restent dans `owner_bottle_notes`. L'auteur est toujours déduit du compte authentifié (`CurrentHost`), jamais du corps de la requête ; modifier ou supprimer l'évaluation d'un autre hôte répond 404.
- Chaque hôte voit en lecture l'avis de l'autre (évaluations, favori, intention), jamais ses notes libres ni son adresse.
- Profil, conseils d'achat et statistiques « Mes goûts » sont calculés pour l'hôte connecté. Pas de moyenne commune.
- La carte n'affiche, en 8b-1, que les évaluations de l'hôte principal selon les réglages existants ; « L'avis des hôtes » et la visibilité par hôte viennent en 8b-2.
- Second compte : commande `admin:add-host`, refusée tant que `HOSTS_SECOND_ENABLED` est faux (défaut). Aucun compte réel créé. Les commandes d'administration exigent `--email` dès qu'il existe plusieurs comptes.
- Sauvegarde : `hosts` et `host_bottle_notes` exportés ; les liens vers les comptes sont neutralisés. Après restauration, l'hôte principal se rattache au compte le plus ancien ; le second se rattache par `admin:add-host`.

## Arbitrages de Lionel (27.12)

- Le second hôte a les mêmes droits de gestion que l'hôte principal (paramètres, sauvegardes, restauration, IA, comptes invités).
- L'export CSV porte aussi la dernière évaluation, le favori et l'intention de racheter du second hôte (colonnes ajoutées en fin de ligne, lot 8b-2) ; ses notes libres restent dans l'export chiffré complet.
