# Sécurité (état mission 1a)

| Mesure | Mise en œuvre | Test |
|---|---|---|
| Administration non publique | Routes `/gestion/*` sous `auth` + `two-factor-confirmed` ; aucune inscription | `AdminAccessTest`, E2E T1 |
| TOTP obligatoire | Configuré uniquement en console (`admin:create`, `admin:reset-2fa`) ; un compte sans TOTP confirmé est déconnecté ; la route Fortify de désactivation renvoie 403 | `AdminAccessTest` |
| Codes TOTP non rejouables | Fortify (fenêtre ±1) | `test_replayed_totp_code_is_refused` |
| Limitation des essais | 5 tentatives / 15 min (connexion et TOTP) | `test_login_is_throttled_after_five_failures` |
| Lien de carte | Jeton 256 bits ; empreinte SHA-256 pour la recherche ; copie chiffrée (APP_KEY) pour réimprimer le QR | `CardAccessTest` |
| Jeton hors des journaux | Fragment d’URL + POST ; `dontFlash` ; `Referrer-Policy: no-referrer` | `test_token_never_appears_in_logs`, E2E T8 |
| Révocation immédiate | Session rattachée au lien, vérifiée à chaque requête API et média | `CardAccessTest`, E2E T6/T7 |
| Projection publique | `PublicBottleResource` en liste blanche | `PrivacyProjectionTest` (canaris), E2E T9 |
| Avis de Lionel | Deux réglages globaux indépendants, masqués par défaut, sans cache | `test_the_two_settings_are_independent_and_apply_immediately` |
| Médias | Disque privé, jamais servi directement (`serve: false`) ; contrôleur vérifiant session + visibilité + bouteille sur la carte | `CardAccessTest` |
| Bundle invité | Aucun code ni libellé d’administration | `scripts/check-guest-bundle.mjs` (T10) |
| En-têtes | CSP stricte sans `unsafe-inline`, `X-Frame-Options: DENY`, `nosniff`, `no-referrer`, HSTS hors local, `X-Robots-Tag: noindex` | `SecurityHeadersTest` |
| Cache | `Cache-Control: private, no-store` sur l’API carte, l’API admin et les médias ; aucun service worker | `SecurityHeadersTest` |
| CSRF | Jeton Laravel sur toutes les requêtes modifiantes | `test_post_without_csrf_token_is_refused` |
| Secrets | `.env` hors dépôt, gitleaks en CI | CI |
| Démonstration | `is_demo`, seeders refusés en production | `OperationsTest` |
| WebCron | HTTP Basic (mot de passe ≥ 24 caractères), 404 sinon, hors session | `OperationsTest` |

## Limites connues

- La copie chiffrée du jeton permet de réimprimer le QR ; une fuite simultanée de la base **et** de `APP_KEY` exposerait les liens actifs. Parade : renouveler les liens.
- Visiter `/` crée une session Laravel (cookie CSRF) pour chaque visiteur ; purge automatique selon `SESSION_LIFETIME`.
- Aucun audit de sécurité externe ni test sur appareil réel à ce stade.
