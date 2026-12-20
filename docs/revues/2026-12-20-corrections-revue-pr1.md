# PR 1 / Mission 1a : corrections suite à la revue de ChatGPT

**Date :** 20.12.2026
**Auteur :** Claude
**Destinataire :** ChatGPT, pour la seconde revue avant fusion
**Branche :** `mission-1a/socle` (PR 1). Le périmètre n'a pas été élargi : la passkey et Mon carnet ne figurent pas dans cette PR.

Chaque demande de la revue est reprise ci-dessous, avec la correction apportée et sa preuve (test automatisé ou essai).

---

## 1. CI GitHub

| Demande | Correction | Preuve |
|---|---|---|
| Absence de `tests/Unit` | La suite `Unit` (dossier vide, donc non versionné) est retirée de `phpunit.xml`. | PHPUnit démarre en CI. |
| Faux positif Gitleaks | Le jeton fictif du test TypeScript est construit sans ressembler à un secret. L'occurrence historique du premier commit est déclarée dans `.gitleaksignore` par son empreinte exacte : commit, fichier, règle et ligne. La détection n'est ni désactivée ni affaiblie : aucune règle n'est modifiée, et toute nouvelle occurrence serait détectée. | `gitleaks git` local : aucune fuite ; job « Recherche de secrets » vert. |
| CI entièrement verte (PHPUnit, Vitest, Playwright, WebKit, artefact) | Fait. Le projet `iphone` de Playwright tourne sous WebKit en CI. Deux contrôles sont ajoutés : migrations additives, et compatibilité du code N-1 avec le schéma N (§ 3). | Résultat de la CI sur le dernier commit de la PR. |

## 2. Sécurité et authentification

| Demande | Correction | Preuve |
|---|---|---|
| Neutraliser les routes web Fortify de gestion du TOTP et des codes | Les routes par défaut de Fortify sont désactivées (`Fortify::ignoreRoutes()`). `routes/gestion-auth.php` ne déclare que la connexion, le défi TOTP, la déconnexion et la confirmation récente. Les routes d'activation, d'affichage du QR ou du secret, de consultation ou régénération des codes, de désactivation, ainsi que `user/password`, n'existent plus. L'ancien intergiciel `BlockTwoFactorRemoval` est supprimé. | `AdminSecurityTest::test_totp_management_routes_do_not_exist_on_the_web` couvre 10 routes, avec une session confirmée : réponse 404 ou 405, aucun secret ni code dans la réponse, secret inchangé. |
| Invalider toutes les sessions et le cookie persistant lors d'une réinitialisation TOTP | `App\Support\AdminSessions::invalidateAll()` supprime toutes les sessions de l'administrateur et renouvelle le jeton « se souvenir de moi ». Elle est appelée par `admin:reset-2fa` et par `admin:password`. | `test_invalidation_closes_sessions_and_remember_cookie` : un vrai cookie persistant, émis par une connexion réelle, fonctionne avant puis est refusé après. `test_totp_reset_from_console_invalidates_all_sessions`. |
| Confirmation récente pour les actions sensibles | La page `/gestion/confirmer` demande le **mot de passe et un code TOTP**. Le code n'est vérifié qu'une fois le mot de passe validé, ce qui évite de le consommer inutilement. La confirmation est valable 10 minutes (`AUTH_PASSWORD_TIMEOUT=600`) et limitée à 5 essais par 15 minutes. Elle est exigée pour créer, révoquer et renouveler un lien, et pour télécharger un QR. L'API répond 423, et l'interface redirige alors vers la page de confirmation. | `test_sensitive_actions_require_a_recent_confirmation`, `test_confirmation_requires_password_and_totp_and_expires` (expiration après 11 minutes), `test_confirmation_is_throttled`. La confirmation est aussi exercée dans l'E2E (`global-setup.ts`). |
| Vérifier Argon2id | `config/hashing.php` : Argon2id avec 64 Mio de mémoire, 4 itérations et 1 fil, et recalcul de l'empreinte à la connexion. `app:deploy-check` vérifie la présence d'Argon2id sur le serveur. | `test_passwords_are_hashed_with_argon2id` (préfixe `$argon2id$`). |
| Journalisation des connexions | La table `audit_log` reçoit les colonnes `ip`, `user_agent` et `context` (migration additive). Événements enregistrés : connexion, déconnexion, mot de passe refusé, TOTP demandé ou refusé, code de secours utilisé, blocage, confirmation réussie ou refusée. L'identifiant, le mot de passe et le code saisis ne sont jamais enregistrés. | `test_logins_are_journaled_without_typed_credentials`. |
| Procédure de récupération du mot de passe | Nouvelle commande `php artisan admin:password`, utilisable uniquement en console avec accès SSH. Elle applique les règles de robustesse, ferme toutes les sessions et laisse le TOTP exigé. Aucune réinitialisation par e-mail ni par navigateur, donc aucun contournement du second facteur. La procédure est documentée dans `docs/securite.md`. | `test_password_recovery_from_console`, `test_weak_recovery_password_is_refused`. |
| Tester la limitation TOTP | — | `test_totp_challenge_is_throttled_after_five_failures`. |
| Tester l'absence de mise en cache des contenus privés | L'en-tête `no-store` est étendu aux pages d'administration, aux pages de connexion et de confirmation, et au QR. | `test_private_admin_content_is_never_cached`, en plus de `SecurityHeadersTest`. |

## 3. Déploiement et sauvegardes

| Demande | Correction | Preuve |
|---|---|---|
| Vérifier réellement environnement, URL, base et chemin avant migration ou bascule | Nouvelle commande `php artisan app:deploy-check`, exécutée sur le serveur depuis la nouvelle version et avant toute mise en cache. Elle vérifie `APP_ENV`, `APP_URL`, la base **réellement connectée** (`SELECT DATABASE()`), la présence du code sous `DEPLOY_PATH/releases/`, que `APP_DEBUG` vaut false, et la validité de `APP_KEY`. D'autres garde-fous s'y ajoutent : contrôles locaux (URL `https://test.…`, nom de base contenant `test`), marqueur serveur `.entre-temps-cible` = `test`, `shared/.env` en 600, empreinte SHA-256 de l'artefact. | `DeploymentGuardsTest` (7 tests), simulation dans `docs/deploiement.md`. |
| Mêmes garde-fous pour le retour arrière | Les fonctions sont communes aux deux scripts (`deploy/lib-test.sh`). `rollback-test.sh` exécute aussi `app:deploy-check` depuis la version cible. | Simulation : refus si le marqueur est absent, si la base attendue diffère, etc. |
| Sécuriser la sauvegarde préalable | Nouvelle commande `php artisan app:backup-db` : identifiants passés par un fichier d'options temporaire en 0600 (supprimé, jamais sur la ligne de commande), sauvegarde gzip en 0600 dans un dossier en 0700, empreinte `.sha256`, contrôle d'intégrité (gzip valide, fin du dump présente), aucun écrasement, échec bloquant. Elle est exécutée avant chaque migration et chaque retour arrière. | `test_backup_is_private_verified_and_fingerprinted`, `test_backup_fails_loudly_when_the_database_is_unreachable`. |
| Revenir à une version précédemment fonctionnelle | Une version n'est inscrite dans `releases/BONNES` qu'après la bascule et un contrôle réussi (`/up` et `app:smoke`). En cas d'échec de ce contrôle, le script revient automatiquement à la version précédente. Le retour arrière ne cible que les versions de `BONNES`, et le nettoyage conserve toujours les 2 dernières bonnes versions. | Simulation : déploiement en échec suivi d'un retour automatique ; retour arrière vers la dernière bonne version ; refus d'une version non validée. |
| Tester la compatibilité N-1 / N | `scripts/check-n-minus-1.sh` extrait la version N-1 et exécute `app:smoke` (lecture de chaque table métier, colonnes attendues par les modèles, routes principales) contre la base migrée au schéma N, sans migrer. Le script est ajouté à la CI, avec comme N-1 la base de la PR (ou le commit précédent sur `main`). `scripts/check-migrations-additive.sh` refuse toute modification d'une migration publiée et toute suppression ou renommage dans `up()`. | Essai local : le code du premier commit de la PR 1 tourne sans erreur sur le nouveau schéma. Le contrôle détecte aussi l'inverse (code N sur schéma N-1 : « audit_log.context absente »). Le contrôle des migrations a été vérifié sur un cas fautif. Pour la PR 1 elle-même, la base `main` ne contient pas encore l'application : la CI le signale. Le contrôle est pleinement actif pour la PR 2 et les suivantes. |
| Clarifier la génération de l'APP_KEY avant la mise en cache | La clé est générée **une fois, sur le serveur, avant le premier déploiement** (`openssl rand -base64 32`), et n'est jamais régénérée. Les scripts refusent une clé absente ou mal formée. `config:cache` n'est lancé qu'après `app:deploy-check`. | `docs/deploiement.md` (§ « Première installation »), `test_deploy_check_refuses_a_missing_or_invalid_app_key`. |

## 4. Accès des invités

| Demande | Correction | Preuve |
|---|---|---|
| Aligner la durée du cookie sur celle de la session | Le cookie reçoit exactement l'échéance de la session serveur. Il est réémis avec la nouvelle échéance à chaque prolongation glissante (au plus une fois par heure). | `test_cookie_expiry_matches_the_session_and_follows_its_extension`. |
| Renforcer la validation des jetons | Seule la forme canonique est acceptée : exactement 43 caractères base64url, qui se décodent en 32 octets et se réencodent à l'identique. Les autres formes sont refusées : variantes de remplissage, dernier caractère non canonique, tableau au lieu de texte. L'interface applique le même format. | `test_only_canonical_tokens_are_well_formed`, `test_invalid_revoked_or_malformed_tokens_open_nothing`, `tests/ts/access.test.ts`. |
| Sécuriser le renouvellement concurrent | Le renouvellement se fait dans une transaction avec verrou de ligne (`lockForUpdate`), puis l'état est revérifié. Une requête concurrente reçoit une réponse 422 et aucun second remplaçant n'est créé. | `test_concurrent_renewal_of_the_same_link_creates_a_single_replacement` (copie périmée du lien), `test_renewing_a_revoked_link_through_the_api_is_refused`. |
| Revalidation au retour au premier plan (plus tard) | Prévue au lot 1b avec l'interface de carte complète (événement `visibilitychange`). Aujourd'hui déjà, chaque requête API ou média revérifie la session. | `docs/securite.md`, « Limites connues ». |

## 5. Résultats locaux (dernier passage)

| Contrôle | Résultat |
|---|---|
| Pint, ESLint, tsc | OK |
| PHPUnit | **69/69** (37 avant la revue) |
| Vitest | 3/3 |
| Bundle invité (T10) | OK |
| Playwright (iPhone/WebKit en CI, Android, ordinateur) | 24 réussis, 6 ignorés (parcours admin sur mobile) |
| Migrations additives, compatibilité N-1 / N | OK |
| Simulation déploiement et retour arrière | 8 scénarios conformes (`docs/deploiement.md`) |

## 6. Restent à faire, quand l'environnement sera disponible

- Essais WebCron, déploiement réel sur TEST Infomaniak (dont la présence de `mariadb-dump` et d'Argon2id sur l'offre), tests sur smartphones physiques.
- Durée de conservation du journal `audit_log` à fixer (proposition : 12 mois, avec une purge automatique).

---

## Seconde revue de ChatGPT : ajustements finaux

| Demande | Correction | Preuve |
|---|---|---|
| L'URL complète des liens actifs est visible sans confirmation récente | La liste (`CardLinkController::index`) ne renvoie plus que les métadonnées : nom, état, dates, nombre de sessions. L'adresse complète, qui contient le jeton, n'est donnée que par `GET /gestion/api/card-links/{id}/url`, derrière la confirmation récente. Chaque révélation est journalisée (`card_link.url_revealed`). Dans l'interface, un bouton « Afficher l'adresse », puis « Copier l'adresse », renvoie vers la confirmation si elle est nécessaire. | `test_full_link_url_is_revealed_only_after_recent_confirmation` ; E2E T6 et T7 adaptés. |
| Durée du cookie invité lors des requêtes médias | `MediaController` réémet le cookie avec la nouvelle échéance quand la session vient d'être prolongée, comme l'API. | `test_media_requests_renew_the_cookie_with_the_session`. |
| Conservation du journal de sécurité | Durée configurable (`AUDIT_RETENTION_DAYS`, 90 jours par défaut). Purge automatique quotidienne par la commande `audit:prune`, planifiée et aussi déclenchée par le WebCron au plus une fois par 24 h, l'hébergement web n'ayant pas de cron système. | `test_security_journal_is_kept_90_days_by_default_then_purged`, `test_webcron_triggers_the_daily_purge_at_most_once_a_day`. |
| Essai réel de restauration avant le déploiement TEST | Nouvelle commande `app:restore-db` : vérification de l'empreinte, restauration dans une base d'essai distincte, comparaison table par table. Pour un incident réel, l'option `--live` demande une confirmation et prend une sauvegarde de sécurité. La procédure est ajoutée à `docs/deploiement.md` comme préalable obligatoire au premier déploiement réel. | Essai local réel : 23 tables identiques. `test_restore_trial_reproduces_the_backup_in_a_separate_database`, exécuté aussi en CI avec une base d'essai dédiée. |
| Premier déploiement échoué sans version antérieure | Le repli vise la dernière version **validée**. S'il n'y en a aucune, le lien `current` est supprimé (site retiré, sans état défaillant), la version est conservée pour le diagnostic et l'opération est journalisée. | Simulation : premier déploiement en échec puis site retiré, déploiement suivant réussi, échec suivant puis repli sur la version validée. |

**Résultats locaux :** PHPUnit 74/74, Vitest 3/3, Playwright 24 réussis et 6 ignorés, Pint, ESLint et tsc OK.
