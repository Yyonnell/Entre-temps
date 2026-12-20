# Architecture (mission 1a)

## Vue d’ensemble

Application monolithique Laravel servant deux interfaces React distinctes :

| Interface | URL | Point d’entrée | Protection |
|---|---|---|---|
| Carte des invités | `/` | `resources/ts/guest/main.tsx` | Session de carte issue d’un lien révocable |
| Administration | `/gestion` | `resources/ts/admin/main.tsx` | Mot de passe + TOTP obligatoire (Fortify) |

Le bundle invité n’importe aucun module d’administration ; `scripts/check-guest-bundle.mjs` le vérifie en CI.

## Flux d’accès à la carte

```mermaid
sequenceDiagram
  participant QR as QR / lien
  participant N as Navigateur (carte)
  participant S as Serveur Laravel
  QR->>N: https://domaine/#acces=JETON (le fragment n'est pas envoyé au serveur)
  N->>S: GET / (coquille HTML sans données)
  N->>N: lit le fragment puis l'efface de l'URL
  N->>S: POST /api/card/session {token} + CSRF
  S->>S: SHA-256(jeton) → lien actif ? → crée card_session rattachée au lien
  S-->>N: cookie et_carte (HttpOnly, SameSite=Lax, Secure hors local)
  N->>S: GET /api/card/bottles, GET /media/{uuid}
  S->>S: à chaque requête : session valide ET lien source non révoqué
```

## Schéma livré en 1a

```mermaid
erDiagram
  users ||--o{ sessions : "admin"
  card_access_links ||--o{ card_sessions : "ouvre"
  card_access_links |o--o| card_access_links : "remplacé par"
  categories ||--o{ categories : parent
  categories ||--o{ bottles : classe
  bottles ||--o{ bottle_axis_values : profil
  axes ||--o{ bottle_axis_values : axe
  bottles }o--o{ aroma_families : bottle_aroma_family
  bottles }o--o{ tags : bottle_tag
  tags ||--o{ tag_synonyms : synonymes
  bottles ||--o{ media : photos
  bottles ||--o{ acquisitions : "privé"
  bottles ||--o{ owner_ratings : "privé"
  settings
  audit_log
  cron_probe_runs
```

- `users` : uniquement l’administrateur (Lionel). Les invités identifiés arriveront au lot 3 dans leurs propres tables.
- `acquisitions` et `owner_ratings` existent dès 1a pour permettre le test « canari » de non-fuite.
- `is_demo` marque toutes les données fictives ; `app:assert-no-demo` échoue s’il en reste.
- Valeur d’axe `NULL` = inconnue, jamais assimilée à « faible ».

## Choix techniques

| Sujet | Choix | Note |
|---|---|---|
| Framework | Laravel 13 | Correctifs de sécurité jusqu’au 17.03.2028 |
| Base | MariaDB 10.11 | Même moteur en local, CI et Infomaniak |
| Auth admin | Laravel Fortify (TOTP), vues Blade sans JavaScript | Pas d’inscription, pas de réinitialisation par e-mail |
| Tests PHP | PHPUnit 12 | Pest prévu au plan, remplacé : voir `docs/decisions/0004-phpunit.md` |
| Front | React 19, TypeScript strict, Vite 8 | Deux entrées séparées |
| PWA / cache hors ligne | Non activé | Décision v1.1 §2.3 |
| Polices | Georgia + police système | Aucune police externe (CSP, confidentialité) |
