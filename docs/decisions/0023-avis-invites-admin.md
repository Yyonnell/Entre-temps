# 0023 — Plus › Avis invités (lot 3e)

Date : 25.12.2026. Statut : proposé (revue ChatGPT). Lecture seule ; Mon carnet reste verrouillé (`GUEST_NOTEBOOK=false`).

## Décision

- **Vue de Lionel** (CDC §5) : `Plus › Avis invités` (`/gestion/avis`, API `GET /gestion/api/avis`), sous la même
  protection que l'administration (session + TOTP confirmé). Elle montre ce que les invités ont **explicitement
  enregistré** : dégustations datées (avis, commentaire), favoris, et les **seuls profils gustatifs activés** par
  l'invité (niveaux retenus, corrections signalées, arômes appréciés, confiance).
- **Filtres** : invité, bouteille (références présentes dans un carnet, archivées comprises), période (`du`/`au`,
  cohérente sinon 422). Au plus 300 dégustations, les plus récentes, avec un avertissement au-delà.
- **Profils** : un profil est global et non daté (indiqué sur la page). Avec un filtre de bouteille ou de période,
  seuls les profils activés des invités concernés par les dégustations ou favoris retenus sont listés.
- **Fraîcheur** : la vue est relue à chaque filtre et au retour au premier plan ; les résultats d'un ancien filtre ne
  sont jamais affichés sous le nouveau. Un profil désactivé ou un invité effacé disparaît à la lecture suivante.
- **Lecture seule** : aucune écriture, aucun bouton d'action sur la page ; l'effacement d'un invité reste dans
  `Plus › Invités` sous confirmation récente.
- **Confidentialité** : aucune statistique publique, rien n'est exposé à la carte ni aux autres invités ; le bundle
  invité est contrôlé (`check-guest-bundle.mjs` refuse `gestion/api/avis` et « Avis invités »). L'invité est prévenu
  dans Mon carnet que Lionel pourra consulter un profil activé (décision 0022).

## Tests

- PHP `GuestReviewTest` : accès administrateur + TOTP exigé ; filtres invité, bouteille, période ; profils activés
  seulement ; dates incohérentes refusées ; lecture sans effet.
- Playwright `avis-invites.spec.ts` (iPhone, Android, ordinateur) : accès depuis Plus, filtres, aucune action
  d'écriture, pas de débordement.
