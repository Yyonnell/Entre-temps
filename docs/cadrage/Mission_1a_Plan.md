# L’Entre-Temps — Mission 1a : socle technique

**Auteur :** Claude, 20 décembre 2026
**Références :** proposition v1.0, ajustements v1.1, revue de ChatGPT du 20.12.2026, maquette HTML (référence UX uniquement).
**Règles :** une branche et une PR, revue de ChatGPT, validation de Lionel. Aucune fusion automatique, aucun déploiement en production, aucun service payant, aucune donnée réelle.

---

## 1. Objectif

Livrer un socle exécutable et testé qui pose la sécurité avant toute fonctionnalité : rôles et sessions séparés, administration protégée par TOTP, carte privée révocable, schéma de base, jeu de démonstration, CI et procédure de déploiement TEST avec retour arrière. Aucune interface de carte complète à ce stade (c’est le lot 1b) : seulement un écran minimal prouvant les accès.

## 2. Prérequis

| # | Prérequis | Qui | Bloque |
|---|---|---|---|
| P1 | Dépôt GitHub privé (proposé : `Yyonnell/lentre-temps`) accessible à Claude | Lionel | Tout le code |
| P2 | Fichier du cahier des charges renommé v0.15 et versé dans `docs/` | Claude | Non |
| P3 | Vérification de l’offre Infomaniak : type d’hébergement, PHP 8.5 sélectionnable, MariaDB 10.11, `max_execution_time` réglable, `imagick`, racine de site vers `public/`, accès SSH, WebCron | Lionel (je fournis une liste à cocher dans `docs/infomaniak-checklist.md`) | Seulement le déploiement TEST |
| P4 | Sous-domaine TEST (ex. `test.<domaine>`) et base MariaDB TEST | Lionel | Seulement le déploiement TEST |
| P5 | Clé SSH de déploiement ajoutée par Lionel côté Infomaniak et dans les secrets GitHub, **si** le déploiement TEST automatisé est souhaité | Lionel | Optionnel (sinon déploiement manuel documenté) |

Si P3 et P4 ne sont pas prêts, tout est développé et testé en local et en CI ; les points de déploiement sont documentés comme **non exécutés**.

## 3. Périmètre

### Inclus

1. **Squelette** : Laravel 13 (PHP 8.5), MariaDB 10.11 (SQLite en mémoire interdite pour les tests d’intégration : MariaDB en CI pour coller à la production), React 19 + TypeScript + Vite, deux points d’entrée `guest` et `admin`.
2. **Configuration** : `.env.example` complet sans secret, `.gitignore`, détection de secrets en CI (gitleaks), configuration par environnement (`local`, `testing`, `test`, `production`).
3. **Schéma initial et migrations** (§4), avec `is_demo` sur les données de démonstration.
4. **Administration** : compte unique créé par commande artisan (pas d’inscription publique), mot de passe Argon2id, **TOTP obligatoire** (Fortify), codes de secours, limitation de tentatives, ré-authentification récente pour les actions sensibles, déconnexion de toutes les sessions.
5. **Carte privée** : `card_access_links` + `card_sessions` (v1.1 §2), échange du jeton par fragment d’URL et `POST`, vérification du lien source à chaque requête API et média, révocation et renouvellement, génération du QR (SVG/PDF) et commande artisan de secours.
6. **Séparation des rôles** : gardes `admin` et `card` distincts, middleware, politiques ; routes admin sous `/gestion` (nom à confirmer), aucun lien depuis la carte.
7. **Écrans minimaux** : connexion admin + TOTP ; page admin « Accès et QR » (créer, nommer, révoquer, renouveler, avec l’avertissement de réimpression) ; page carte minimale listant les bouteilles DEMO disponibles via la projection publique (sans le design final) ; page « accès refusé / lien expiré ».
8. **Jeu DEMO** : les 8 références fictives de la maquette et leurs illustrations, marquées `is_demo`, chargées uniquement par un seeder interdit en production.
9. **En-têtes de sécurité** : CSP, HSTS (hors local), `Referrer-Policy: no-referrer`, `X-Content-Type-Options`, `Permissions-Policy`, `Cache-Control: private, no-store` sur l’API carte.
10. **Prototype WebCron** : endpoint `/internal/cron` protégé par jeton secret, qui journalise heure, durée et résultat d’une tâche factice ; commande de rapport. Aucune IA.
11. **CI GitHub Actions** : lint PHP (Pint, PHPStan niveau 6), lint TS (ESLint, `tsc`), tests Pest, tests Vitest, tests Playwright (Chromium émulation iPhone 13 et Pixel 7, plus WebKit), build, artefact versionné.
12. **Déploiement TEST et retour arrière** : script `deploy/` qui envoie l’artefact dans `releases/<horodatage>/`, lie `storage/` et `.env` partagés, exécute les migrations (expand uniquement), bascule le lien `current` ; script de retour au release précédent. Production : documentée, **non exécutée**.
13. **Documentation** : `README.md` (installation locale), `docs/architecture.md`, `docs/securite.md`, `docs/deploiement.md`, `docs/infomaniak-checklist.md`, `docs/decisions/` (une note par décision, en commençant par celles de v1.1).

### Exclu (lots suivants)

Design final de la carte, fiche, recherche, comparateur, collection, évaluations (1b) ; IA, photos, harmonisation (2) ; invités identifiés et lien magique (3) ; tout service payant ; toute donnée réelle ; toute mise en production.

## 4. Schéma livré en 1a

Seules les tables nécessaires au socle et au catalogue de base. Les autres arrivent par migrations additives dans leurs lots.

| Table | Contenu |
|---|---|
| `admin_users` | email, mot de passe haché, secret TOTP chiffré, codes de secours hachés, dernière connexion |
| `sessions` | sessions Laravel en base (admin) |
| `card_access_links` | uuid, libellé, `token_hash`, `created_at`, `revoked_at`, `replaced_by_id` |
| `card_sessions` | id aléatoire haché, `card_access_link_id`, créée le, vue le, expire le |
| `categories` | catégories et sous-catégories du CDC, `relevant_fields` |
| `bottles` | champs catalogue de la v1.0 §3.3, `status` (`available`/`finished`), `archived_at`, `is_demo` |
| `axes`, `bottle_axis_values` | 8 axes, valeur 1–5 ou NULL, `certainty` |
| `aroma_families`, `bottle_aroma_family`, `tags`, `bottle_tag`, `tag_synonyms` | taxonomie (alimentée en 1b) |
| `media` | uuid, bouteille, type, variante, chemin hors webroot, mime, dimensions, sha256, `is_demo` |
| `settings` | `show_owner_scores=false`, `show_owner_comments=false` |
| `audit_log` | actions admin (connexion, création/révocation de lien), sans données personnelles |
| `cron_probe_runs` | prototype WebCron |

Diagramme Mermaid du schéma 1a dans `docs/architecture.md`, généré à partir des migrations.

## 5. Tests de la mission 1a

| # | Test | Type |
|---|---|---|
| T1 | Toute route `/gestion/*` et `/api/admin/*` répond 302/401 sans session admin | Intégration |
| T2 | Connexion sans TOTP valide impossible ; code TOTP rejoué refusé ; 6 échecs → blocage temporaire | Intégration |
| T3 | Code de secours utilisable une seule fois | Intégration |
| T4 | `/api/card/*` et `/media/*` refusés sans session de carte | Intégration |
| T5 | Jeton invalide, révoqué ou remplacé → refus, aucune session créée | Intégration |
| T6 | **Révocation après ouverture** : session active, lien révoqué → requête suivante refusée (API et média) | Intégration + E2E |
| T7 | Renouvellement : ancien QR refusé, nouveau accepté | E2E |
| T8 | Le jeton n’apparaît ni dans les journaux applicatifs ni dans l’URL après échange ; `Referer` absent | Intégration + E2E |
| T9 | **Canari** : valeurs privées uniques dans la base (prix, commentaire Lionel) absentes de toutes les réponses réseau et de tous les fichiers servis à la carte | E2E |
| T10 | Bundle invité sans code ni chaîne admin (recherche de marqueurs dans `public/build/guest-*`) | CI |
| T11 | `?admin=1` et variantes sans effet ; aucun bouton admin sur la carte | E2E |
| T12 | Réglages globaux par défaut à « masqué » ; changement visible à la requête suivante sans cache | Intégration |
| T13 | Bouteille archivée absente de la projection, même pour une session ouverte avant l’archivage | Intégration |
| T14 | CSRF : `POST` sans jeton refusé (admin et échange de jeton) | Intégration |
| T15 | En-têtes de sécurité présents ; `no-store` sur l’API carte | Intégration |
| T16 | Seeder DEMO refusé en environnement `production` ; test qui échoue si `is_demo` existe en PROD | Intégration |
| T17 | Migrations : `migrate:fresh` puis réexécution idempotente ; compatibilité du code N-1 avec le schéma N | CI |
| T18 | Prototype WebCron : jeton absent ou faux → 404 ; exécution journalisée | Intégration (local) ; **mesure réelle sur TEST** |
| T19 | Déploiement et retour arrière sur TEST | **Manuel, sur TEST** |
| T20 | Affichage de l’écran carte minimal à 360, 390, 768 et 1280 px sans débordement | E2E |

Les résultats observés seront listés dans la PR avec captures ; les tests non exécutés (notamment T18 réel, T19 et les appareils réels) seront nommés comme tels.

## 6. Critères d’acceptation

1. CI verte (lint, analyse statique, Pest, Vitest, Playwright, build, gitleaks).
2. T1 à T17 et T20 passent en CI.
3. Installation locale reproductible en suivant le README sur une machine vierge (vérifiée par la CI).
4. Aucun secret dans le dépôt ; `.env.example` documenté.
5. Documentation livrée (§3, point 13).
6. Si TEST est disponible : T18 et T19 exécutés et documentés ; sinon, liste des points bloquants.
7. Revue de ChatGPT traitée (réponses dans la PR) et validation de Lionel avant fusion.

## 7. Livraison

- Branche `mission-1a/socle`, PR vers `main`, découpée en commits lisibles (squelette, schéma, auth admin, carte, CI, déploiement, docs).
- Description de PR : critères couverts, résultats de tests, captures mobile et ordinateur, écarts, tests non exécutés, questions.
- Je suis la PR (CI, commentaires) et corrige jusqu’à validation. Pas de fusion sans l’accord de Lionel.

## 8. Questions encore ouvertes (non bloquantes)

| # | Question | Défaut |
|---|---|---|
| Q1 | Chemin de l’administration | `/gestion` |
| Q2 | Déploiement TEST automatisé (GitHub Actions + clé SSH) ou manuel | Manuel documenté, automatisation ensuite si Lionel ajoute la clé |
| Q3 | Adresse e-mail du compte admin | Saisie par Lionel lors de la commande de création, jamais dans le dépôt |
