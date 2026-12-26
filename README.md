# L’Entre-Temps — L’harmonie des sens

Carte privée des spiritueux de Lionel (≈ 80 références) et outil de gestion de sa collection.

- **Pile :** Laravel 13 (PHP 8.3+, cible 8.5), MariaDB 10.11, React 19 + TypeScript (Vite).
- **Hébergement visé :** Infomaniak Hébergement Web, environnements TEST et PRODUCTION séparés.
- **Cadrage :** [`docs/cadrage/`](docs/cadrage/) (cahier des charges v0.17 (v0.16 et v0.15 pour l’historique), proposition d’architecture, ajustements v1.1, revue de ChatGPT, plan de la mission 1a).
- **Maquette de référence UX** (données fictives, aucune valeur de sécurité) : [`docs/maquette/`](docs/maquette/).

## Règles du projet

- Lionel décide ; ChatGPT tient le référentiel fonctionnel, fait la revue UX et la recette ; Claude propose puis implémente.
- Une branche et une pull request par lot, revue avant fusion. **Aucune fusion automatique, aucune mise en production, aucun service payant sans l’accord explicite de Lionel.**
- Aucun secret dans le dépôt. Aucune donnée réelle dans les environnements de développement ou de test.

## Installation locale

Prérequis : PHP 8.3 ou plus (extensions `pdo_mysql`, `gd`, `intl`, `mbstring`, `sodium`), Composer 2, Node.js 22, MariaDB 10.11.

```bash
composer install
npm ci
cp .env.example .env          # puis renseigner DB_PASSWORD
php artisan key:generate

# Bases locales (adapter l'utilisateur et le mot de passe)
mariadb -uroot -e "CREATE DATABASE entretemps CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE DATABASE entretemps_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE DATABASE entretemps_e2e CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

php artisan migrate --seed --seeder=DemoSeeder   # données fictives de la maquette
php artisan admin:create vous@exemple.ch          # mot de passe + TOTP confirmé en console
php artisan card:link "Lien de test"               # affiche l'URL de la carte

npm run build      # ou `npm run dev` pendant le développement
php artisan serve  # http://localhost:8000 (carte) et /gestion (administration)
```

## Tests

```bash
vendor/bin/pint --test           # style PHP
npm run lint && npm run typecheck
php artisan test                 # PHPUnit (base entretemps_testing)
npm test                         # Vitest
npm run build && node scripts/check-guest-bundle.mjs
npx playwright test              # bout en bout (base entretemps_e2e, Chrome installé en local)
```

## Commandes utiles

| Commande | Rôle |
|---|---|
| `php artisan admin:create <email>` | Crée l’unique administrateur, TOTP obligatoire |
| `php artisan admin:reset-2fa` | Remplace le TOTP (téléphone perdu), ferme toutes les sessions |
| `php artisan admin:password` | Mot de passe oublié : le remplace (console uniquement), ferme toutes les sessions |
| `php artisan admin:passkeys:list` | Liste les clés d’accès (passkeys) de l’administrateur |
| `php artisan admin:passkeys:revoke-all` | Supprime toutes les clés d’accès et ferme toutes les sessions (appareil perdu ou volé) |
| `php artisan app:deploy-check …` | Garde-fou de déploiement (environnement, URL, base, chemin, clé) |
| `php artisan app:backup-db <fichier.sql.gz>` | Sauvegarde vérifiée de la base (0600, empreinte SHA-256) |
| `php artisan app:restore-db <fichier> --into=<base> --compare` | Essai de restauration dans une base distincte (`--live` : incident réel) |
| `php artisan app:smoke` | Contrôle de fonctionnement en lecture seule |
| `php artisan audit:prune` | Purge du journal de sécurité au-delà de `AUDIT_RETENTION_DAYS` (90 j) |
| `php artisan card:link "<nom>"` | Crée un lien d’accès à la carte (secours) |
| `php artisan app:assert-no-demo` | Échoue si des données de démonstration existent (à lancer en PRODUCTION) |
| `php artisan cron:report` | Résultats du prototype WebCron |

Documentation : [`docs/architecture.md`](docs/architecture.md), [`docs/securite.md`](docs/securite.md), [`docs/deploiement.md`](docs/deploiement.md), [`docs/infomaniak-checklist.md`](docs/infomaniak-checklist.md), [`docs/import/format-etif-v1.md`](docs/import/format-etif-v1.md) (format d'import), [`docs/decisions/`](docs/decisions/).
