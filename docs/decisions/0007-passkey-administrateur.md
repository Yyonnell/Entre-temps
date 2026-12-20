# 0007 — Clé d'accès (passkey) seule pour l'administrateur

Date : 20.12.2026. Statut : décidé par Lionel (« Passkey seule »), sous-lot 1a+.

## Décision

- L'administrateur se connecte avec une clé d'accès WebAuthn seule. La vérification de l'utilisateur (biométrie ou code de l'appareil) est exigée : la clé vaut deux facteurs (possession + vérification) et résiste à l'hameçonnage.
- Le parcours mot de passe + TOTP et les codes de secours restent la voie de secours permanente. Le compte doit toujours avoir un TOTP confirmé, configuré en console (décision 0003).
- Inscription d'une clé : session complète et confirmation récente par **mot de passe + TOTP** (10 min). Une confirmation par clé ne suffit pas.
- Confirmation récente des actions courantes : par clé ou par mot de passe + TOTP.
- Révocation d'une clé : ferme toutes les autres sessions. Console : `admin:passkeys:revoke-all`.
- Aucune récupération par e-mail. Récupération : mot de passe + TOTP, code de secours, console (voir `docs/securite.md`).
- Raccourci installable (`/gestion.webmanifest`), sans service worker ni donnée hors ligne (décision 0005).

## Mise en œuvre

- `laravel/passkeys` (0.3, déjà présent via Fortify, désormais déclaré directement) fournit les vérifications WebAuthn (`web-auth/webauthn-lib`). Ses routes sont désactivées ; les routes, la session, le journal et les règles de confirmation sont propres à l'application (`routes/gestion-auth.php`, `app/Http/Controllers/Gestion/Passkey*`).
- Table `passkeys` (migration additive) : identifiant de la clé, clé publique et compteur, nom, dates. Aucune donnée biométrique.
- Clés liées au domaine (`APP_URL`) : clés TEST et PRODUCTION distinctes.
- Les passkeys des invités (lot 3) utiliseront une table séparée et ne donneront jamais accès à `/gestion`.

## Alternatives écartées

- Passkey + code TOTP à chaque connexion : plus lourd, gain de sécurité faible.
- Récupération par lien e-mail : contournerait le second facteur.
