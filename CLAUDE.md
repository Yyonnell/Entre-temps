# Consignes pour les assistants (Claude, ChatGPT/Codex)

Projet : L’Entre-Temps, carte privée de spiritueux de Lionel. Langue du projet : français.

- Référentiel fonctionnel : `docs/cadrage/Cahier_des_charges_v0.30.md` (v0.29, v0.28, v0.27, v0.26, v0.25, v0.24, v0.23, v0.22, v0.21, v0.20, v0.19, v0.18, v0.17, v0.16 et v0.15 conservées pour l’historique) ; décisions d’architecture : `docs/cadrage/Mission_0_Ajustements_v1.1.md` (prévaut sur la v1.0) et `docs/decisions/`.
- Une branche et une PR par lot ; pas de fusion automatique ; pas de déploiement PRODUCTION ni de service payant sans accord explicite de Lionel.
- Aucun secret, aucune clé API, aucune donnée réelle dans le dépôt.
- Toute donnée exposée à la carte passe par `App\Http\Resources\PublicBottleResource` (liste blanche). Un nouveau champ est privé par défaut et doit être couvert par un test.
- Un UUID n’est jamais une autorisation : chaque route (API et médias) vérifie la session de carte ou l’administrateur avec TOTP confirmé.
- Migrations additives uniquement (expand/contract) : pas de suppression de colonne dans la même version que le code qui cesse de l’utiliser.
- Tests requis avant PR : `vendor/bin/pint --test`, `npm run lint`, `npm run typecheck`, `php artisan test`, `npm test`, `node scripts/check-guest-bundle.mjs`, `npx playwright test`.
- La maquette `docs/maquette/` est une référence UX à données fictives : ne pas en copier la logique de sécurité.
