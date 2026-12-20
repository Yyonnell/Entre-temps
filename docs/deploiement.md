# Déploiement et retour arrière

## Principes

- **TEST uniquement** dans la mission 1a. PRODUCTION : documentée, jamais exécutée sans l’accord explicite de Lionel.
- L’artefact est construit en CI (`deploy/build-artifact.sh`) : code, `vendor` sans dépendances de développement, assets compilés. Ni `.env`, ni `storage`.
- Structure sur le serveur : `releases/<date>/`, `shared/.env`, `shared/storage/`, lien `current` (racine web = `current/public`).
- Migrations **additives** seulement (expand/contract) : revenir au code précédent ne demande pas d’annuler le schéma.

## Première installation sur TEST (manuelle, une fois)

1. Créer le site `test.<domaine>` dans le Manager, PHP 8.5, racine `…/current/public`, certificat Let’s Encrypt.
2. Créer la base MariaDB TEST et son utilisateur.
3. En SSH : créer `shared/.env` à partir de `.env.example` avec `APP_ENV=test`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `APP_URL=https://test.<domaine>`, les accès à la base, puis `php artisan key:generate` après le premier déploiement.
4. Déployer : `DEPLOY_HOST=… DEPLOY_PATH=… deploy/deploy-test.sh build/entre-temps-<version>.tar.gz`.
5. `php artisan db:seed --class=DemoSeeder --force` (données fictives), `php artisan admin:create <email>`.
6. Prototype WebCron : générer un mot de passe de 32 caractères, le mettre dans `CRON_PROBE_USER` / `CRON_PROBE_PASSWORD`, créer une tâche WebCron toutes les 15 min vers `https://test.<domaine>/internal/cron` avec ces identifiants ; après 24 h, `php artisan cron:report`.

## Retour arrière

`deploy/rollback-test.sh` remet le lien `current` sur la version précédente (5 versions conservées). Le schéma n’est pas modifié.

En cas d’incident de données : restaurer la sauvegarde prise juste avant la publication (sauvegarde quotidienne Infomaniak, 7 jours, ou export manuel `mysqldump` + archive de `shared/storage`). Les écritures faites depuis cette sauvegarde sont perdues : la fenêtre est notée dans la PR de publication.

## Avant toute publication

1. CI verte sur la PR, revue de ChatGPT, accord de Lionel.
2. Export de la base et des fichiers.
3. Déploiement, puis vérification : `/up`, connexion admin, ouverture de la carte par un lien, `php artisan app:assert-no-demo` (PRODUCTION uniquement).
