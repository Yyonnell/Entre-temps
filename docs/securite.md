# Sécurité (mission 1a et sous-lot 1a+ passkey administrateur)

| Mesure | Mise en œuvre | Test |
|---|---|---|
| Administration non publique | Routes `/gestion/*` sous `auth` + `two-factor-confirmed` ; aucune inscription | `AdminAccessTest`, E2E T1 |
| TOTP obligatoire, configuré en console seulement | `admin:create`, `admin:reset-2fa`. Les routes web Fortify sont désactivées (`Fortify::ignoreRoutes`) ; seules la connexion, le défi TOTP, la déconnexion et la confirmation récente sont déclarées (`routes/gestion-auth.php`). Aucune route n'active, n'affiche, ne régénère ni ne désactive le TOTP ou les codes de secours. Un compte sans TOTP confirmé est déconnecté | `AdminSecurityTest::test_totp_management_routes_do_not_exist_on_the_web`, `AdminAccessTest` |
| Confirmation récente | Mot de passe **et** code TOTP (`/gestion/confirmer`), valable 10 min (`AUTH_PASSWORD_TIMEOUT`), 5 essais / 15 min. Exigée pour créer, révoquer, renouveler un lien, **afficher ou copier son adresse complète** et télécharger un QR. La liste des liens ne montre que leurs métadonnées (nom, état, dates, sessions) | `test_sensitive_actions_require_a_recent_confirmation`, `test_full_link_url_is_revealed_only_after_recent_confirmation`, `test_confirmation_requires_password_and_totp_and_expires`, `test_confirmation_is_throttled` |
| Invalidation des sessions | `admin:reset-2fa` et `admin:password` suppriment toutes les sessions de l'administrateur et renouvellent le jeton « se souvenir de moi » (cookie persistant inutilisable) | `test_invalidation_closes_sessions_and_remember_cookie`, `test_totp_reset_from_console_invalidates_all_sessions` |
| Clé d'accès (passkey) seule pour se connecter | WebAuthn, vérification de l'utilisateur **exigée** (biométrie ou code de l'appareil), clé découvrable, attestation « none », ES256/RS256 (`/gestion/passkeys/login`). Le serveur ne garde que l'identifiant et la clé publique ; aucune donnée biométrique. Défi aléatoire de 32 octets valable 2 minutes côté serveur, consommé une seule fois même en cas de requêtes simultanées (réservation atomique dans le cache) ; origine et domaine (RP ID = hôte de `APP_URL`) contrôlés : une clé TEST est refusée sur un autre domaine. Le compte doit avoir un TOTP confirmé. Routes par défaut de `laravel/passkeys` désactivées | `PasskeyAdminTest` (connexion, rejeu, défi expiré, défi consommé par deux requêtes simultanées, origine, domaine, vérification absente, clé inconnue, compte sans TOTP), E2E `passkey-admin.spec.ts` |
| Inscription d'une clé | Session complète **et** confirmation récente par mot de passe + TOTP (`strong.confirm`) ; une confirmation par clé ne suffit pas (une clé volée ne peut pas en ajouter une autre). 10 clés au maximum, vérifié aussi à l'enregistrement définitif sous verrou de ligne (inscriptions simultanées) | `test_ten_passkey_limit_is_checked_at_final_registration`, `test_registration_requires_full_session_and_strong_recent_confirmation`, `test_strong_confirmation_comes_only_from_password_and_totp` |
| Confirmation récente par clé | Acceptée pour les actions courantes (liens, QR, suppression d'une clé), limitée aux clés de l'administrateur connecté | `test_recent_confirmation_with_passkey_allows_sensitive_actions_but_not_registration`, `test_confirmation_refuses_a_passkey_of_another_account` |
| Reprise après confirmation (0091) | Demandée sur place ; l'action attend dans la mémoire de la page, cinq minutes au plus, et repart une seule fois avec le jeton CSRF renouvelé. Annulation, actualisation, retour, expiration ou changement de session : rien n'est exécuté | `test_confirmation_in_place_answers_in_json_with_the_renewed_csrf_token`, E2E `reprise-confirmation`, `passkey-admin` |
| Révocation d'une clé | Page Sécurité, confirmation récente ; ferme toutes les autres sessions et renouvelle le jeton « se souvenir de moi ». Bouton « Déconnecter tous les autres appareils ». Console : `admin:passkeys:list`, `admin:passkeys:revoke-all` | `test_deleting_a_passkey_requires_confirmation_and_closes_other_sessions`, `test_close_other_sessions_requires_confirmation`, `test_console_revokes_every_passkey_and_session` |
| Mots de passe | Argon2id (64 Mio, 4 itérations, 1 fil), recalcul automatique à la connexion ; 14 caractères minimum, lettres et chiffres | `test_passwords_are_hashed_with_argon2id` |
| Récupération du mot de passe | Console uniquement (`php artisan admin:password`, accès SSH) ; aucune réinitialisation par e-mail ou navigateur ; le TOTP reste exigé ensuite | `test_password_recovery_from_console` |
| Journal des connexions | `audit_log` : connexion (avec sa méthode : clé ou mot de passe + TOTP), clé refusée, clé inscrite ou supprimée, sessions fermées, déconnexion, mot de passe refusé, TOTP demandé/refusé, code de secours utilisé, blocage, confirmation récente ; IP et navigateur ; jamais l'identifiant, le mot de passe ni le code saisis. Conservation configurable (`AUDIT_RETENTION_DAYS`, 90 jours par défaut), purge quotidienne (planificateur et WebCron, une fois par 24 h) | `test_logins_are_journaled_without_typed_credentials`, `test_security_journal_is_kept_90_days_by_default_then_purged`, `test_webcron_triggers_the_daily_purge_at_most_once_a_day` |
| Codes TOTP non rejouables | Fortify (fenêtre ±1) | `test_replayed_totp_code_is_refused` |
| Limitation des essais | 5 tentatives / 15 min (connexion, TOTP, confirmation récente) ; clés d'accès : 30 requêtes / min / IP | `test_passkey_login_is_throttled`, `test_login_is_throttled_after_five_failures`, `test_totp_challenge_is_throttled_after_five_failures` |
| Lien de carte | Jeton 256 bits, forme canonique stricte (43 caractères base64url décodant 32 octets) ; empreinte SHA-256 pour la recherche ; copie chiffrée (APP_KEY) pour réimprimer le QR ; renouvellement sous verrou de ligne (un seul remplaçant même en cas de requêtes simultanées) | `CardAccessTest` |
| Cookie de carte | Échéance identique à celle de la session serveur, réémis à chaque prolongation glissante ; HttpOnly, SameSite=Lax, Secure hors local (API comme images) | `test_cookie_expiry_matches_the_session_and_follows_its_extension`, `test_media_requests_renew_the_cookie_with_the_session` |
| Jeton hors des journaux | Fragment d’URL + POST ; `dontFlash` ; `Referrer-Policy: no-referrer` | `test_token_never_appears_in_logs`, E2E T8 |
| Révocation immédiate | Session rattachée au lien, vérifiée à chaque requête API et média | `CardAccessTest`, E2E T6/T7 |
| Projection publique | `PublicBottleResource` en liste blanche | `PrivacyProjectionTest` (canaris), E2E T9 |
| Avis de Lionel | Deux réglages globaux indépendants, masqués par défaut, sans cache | `test_the_two_settings_are_independent_and_apply_immediately` |
| Médias | Disque privé, jamais servi directement (`serve: false`) ; contrôleur vérifiant session + visibilité + bouteille sur la carte | `CardAccessTest` |
| Bundle invité | Aucun code ni libellé d’administration | `scripts/check-guest-bundle.mjs` (T10) |
| En-têtes | CSP stricte sans `unsafe-inline`, `X-Frame-Options: DENY`, `nosniff`, `no-referrer`, HSTS hors local, `X-Robots-Tag: noindex` | `SecurityHeadersTest` |
| Raccourci installable (gestion) | `public/gestion.webmanifest` (portée `/gestion`), icônes ; aucun service worker, aucune donnée hors ligne (décision 0005) | `test_installable_manifest_is_scoped_to_admin_and_has_no_service_worker` |
| Carte installable | `public/carte.webmanifest` (départ `/`), sans jeton, sans service worker ni donnée hors ligne (décision 0057) | `test_card_manifest_carries_no_access` |
| Cache | `Cache-Control: private, no-store` sur l’API carte, les pages et l’API d’administration, les pages de connexion, les QR et les médias ; aucun service worker | `SecurityHeadersTest`, `test_private_admin_content_is_never_cached` |
| CSRF | Jeton Laravel sur toutes les requêtes modifiantes | `test_post_without_csrf_token_is_refused` |
| Secrets | `.env` hors dépôt, gitleaks en CI | CI |
| Démonstration | `is_demo`, seeders refusés en production | `OperationsTest` |
| WebCron | HTTP Basic (mot de passe ≥ 24 caractères), 404 sinon, hors session | `OperationsTest` |

## Récupération de l'accès administrateur

Aucune récupération par e-mail ni réinitialisation en ligne. Par ordre de préférence :

| Situation | Procédure |
|---|---|
| Nouvel appareil, clé synchronisée (trousseau iCloud, Gestionnaire Google) | La clé est déjà disponible : connexion normale |
| Appareil sans clé | Mot de passe + code TOTP, puis inscrire une clé sur cet appareil (page Sécurité) |
| Téléphone perdu (clé et application TOTP) | Mot de passe + **code de secours** depuis un autre appareil ; page Sécurité : supprimer la clé du téléphone perdu (ferme les autres sessions) ; puis `admin:reset-2fa` en console |
| Doute sur une clé ou un appareil volé, sans accès web | Console SSH : `php artisan admin:passkeys:revoke-all` (supprime toutes les clés et ferme toutes les sessions) |
| Mot de passe oublié | Console SSH : `php artisan admin:password` |
| Tout perdu (mot de passe, TOTP, codes de secours) | Console SSH : `admin:password` puis `admin:reset-2fa` |

Précautions :

- garder les codes de secours imprimés hors ligne, avec la copie de `APP_KEY` ;
- `APP_KEY` ne change jamais : elle dérive aussi l'identifiant anonyme de l'administrateur dans les clés d'accès (`user handle`) ;
- une clé est liée au domaine : les clés de TEST ne fonctionnent pas en PRODUCTION. Inscrire les clés définitives une fois le domaine de PRODUCTION fixé. HTTPS obligatoire hors `localhost`.

## Limites connues

- La copie chiffrée du jeton permet de réimprimer le QR ; une fuite simultanée de la base **et** de `APP_KEY` exposerait les liens actifs. Parade : renouveler les liens.
- Visiter `/` crée une session Laravel (cookie CSRF) pour chaque visiteur ; purge automatique selon `SESSION_LIFETIME`.
- Aucun audit de sécurité externe ni test sur appareil réel à ce stade. Les clés d'accès sont testées avec un authentificateur logiciel (PHPUnit) et l'authentificateur virtuel de Chromium (Playwright) ; les essais iPhone (Face ID), Mac (Touch ID) et Android (empreinte) se feront sur TEST.
- `laravel/passkeys` est en version 0.x : chaque mise à jour est relue avant intégration (les routes et la logique de session sont propres à l'application, seules les vérifications WebAuthn viennent du paquet).
- Revalidation des droits au retour au premier plan de l'application (évènement `visibilitychange`) : prévue au lot 1b avec l'interface de carte complète. Aujourd'hui, chaque requête API ou média revérifie déjà la session.
