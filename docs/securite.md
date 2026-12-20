# Sécurité (état mission 1a, après la revue ChatGPT)

| Mesure | Mise en œuvre | Test |
|---|---|---|
| Administration non publique | Routes `/gestion/*` sous `auth` + `two-factor-confirmed` ; aucune inscription | `AdminAccessTest`, E2E T1 |
| TOTP obligatoire, configuré en console seulement | `admin:create`, `admin:reset-2fa`. Les routes web Fortify sont désactivées (`Fortify::ignoreRoutes`) ; seules la connexion, le défi TOTP, la déconnexion et la confirmation récente sont déclarées (`routes/gestion-auth.php`). Aucune route n'active, n'affiche, ne régénère ni ne désactive le TOTP ou les codes de secours. Un compte sans TOTP confirmé est déconnecté | `AdminSecurityTest::test_totp_management_routes_do_not_exist_on_the_web`, `AdminAccessTest` |
| Confirmation récente | Mot de passe **et** code TOTP (`/gestion/confirmer`), valable 10 min (`AUTH_PASSWORD_TIMEOUT`), 5 essais / 15 min. Exigée pour créer, révoquer, renouveler un lien, **afficher ou copier son adresse complète** et télécharger un QR. La liste des liens ne montre que leurs métadonnées (nom, état, dates, sessions) | `test_sensitive_actions_require_a_recent_confirmation`, `test_full_link_url_is_revealed_only_after_recent_confirmation`, `test_confirmation_requires_password_and_totp_and_expires`, `test_confirmation_is_throttled` |
| Invalidation des sessions | `admin:reset-2fa` et `admin:password` suppriment toutes les sessions de l'administrateur et renouvellent le jeton « se souvenir de moi » (cookie persistant inutilisable) | `test_invalidation_closes_sessions_and_remember_cookie`, `test_totp_reset_from_console_invalidates_all_sessions` |
| Mots de passe | Argon2id (64 Mio, 4 itérations, 1 fil), recalcul automatique à la connexion ; 14 caractères minimum, lettres et chiffres | `test_passwords_are_hashed_with_argon2id` |
| Récupération du mot de passe | Console uniquement (`php artisan admin:password`, accès SSH) ; aucune réinitialisation par e-mail ou navigateur ; le TOTP reste exigé ensuite | `test_password_recovery_from_console` |
| Journal des connexions | `audit_log` : connexion, déconnexion, mot de passe refusé, TOTP demandé/refusé, code de secours utilisé, blocage, confirmation récente ; IP et navigateur ; jamais l'identifiant, le mot de passe ni le code saisis. Conservation configurable (`AUDIT_RETENTION_DAYS`, 90 jours par défaut), purge quotidienne (planificateur et WebCron, une fois par 24 h) | `test_logins_are_journaled_without_typed_credentials`, `test_security_journal_is_kept_90_days_by_default_then_purged`, `test_webcron_triggers_the_daily_purge_at_most_once_a_day` |
| Codes TOTP non rejouables | Fortify (fenêtre ±1) | `test_replayed_totp_code_is_refused` |
| Limitation des essais | 5 tentatives / 15 min (connexion, TOTP, confirmation récente) | `test_login_is_throttled_after_five_failures`, `test_totp_challenge_is_throttled_after_five_failures` |
| Lien de carte | Jeton 256 bits, forme canonique stricte (43 caractères base64url décodant 32 octets) ; empreinte SHA-256 pour la recherche ; copie chiffrée (APP_KEY) pour réimprimer le QR ; renouvellement sous verrou de ligne (un seul remplaçant même en cas de requêtes simultanées) | `CardAccessTest` |
| Cookie de carte | Échéance identique à celle de la session serveur, réémis à chaque prolongation glissante ; HttpOnly, SameSite=Lax, Secure hors local (API comme images) | `test_cookie_expiry_matches_the_session_and_follows_its_extension`, `test_media_requests_renew_the_cookie_with_the_session` |
| Jeton hors des journaux | Fragment d’URL + POST ; `dontFlash` ; `Referrer-Policy: no-referrer` | `test_token_never_appears_in_logs`, E2E T8 |
| Révocation immédiate | Session rattachée au lien, vérifiée à chaque requête API et média | `CardAccessTest`, E2E T6/T7 |
| Projection publique | `PublicBottleResource` en liste blanche | `PrivacyProjectionTest` (canaris), E2E T9 |
| Avis de Lionel | Deux réglages globaux indépendants, masqués par défaut, sans cache | `test_the_two_settings_are_independent_and_apply_immediately` |
| Médias | Disque privé, jamais servi directement (`serve: false`) ; contrôleur vérifiant session + visibilité + bouteille sur la carte | `CardAccessTest` |
| Bundle invité | Aucun code ni libellé d’administration | `scripts/check-guest-bundle.mjs` (T10) |
| En-têtes | CSP stricte sans `unsafe-inline`, `X-Frame-Options: DENY`, `nosniff`, `no-referrer`, HSTS hors local, `X-Robots-Tag: noindex` | `SecurityHeadersTest` |
| Cache | `Cache-Control: private, no-store` sur l’API carte, les pages et l’API d’administration, les pages de connexion, les QR et les médias ; aucun service worker | `SecurityHeadersTest`, `test_private_admin_content_is_never_cached` |
| CSRF | Jeton Laravel sur toutes les requêtes modifiantes | `test_post_without_csrf_token_is_refused` |
| Secrets | `.env` hors dépôt, gitleaks en CI | CI |
| Démonstration | `is_demo`, seeders refusés en production | `OperationsTest` |
| WebCron | HTTP Basic (mot de passe ≥ 24 caractères), 404 sinon, hors session | `OperationsTest` |

## Limites connues

- La copie chiffrée du jeton permet de réimprimer le QR ; une fuite simultanée de la base **et** de `APP_KEY` exposerait les liens actifs. Parade : renouveler les liens.
- Visiter `/` crée une session Laravel (cookie CSRF) pour chaque visiteur ; purge automatique selon `SESSION_LIFETIME`.
- Aucun audit de sécurité externe ni test sur appareil réel à ce stade.
- Revalidation des droits au retour au premier plan de l'application (évènement `visibilitychange`) : prévue au lot 1b avec l'interface de carte complète. Aujourd'hui, chaque requête API ou média revérifie déjà la session.
