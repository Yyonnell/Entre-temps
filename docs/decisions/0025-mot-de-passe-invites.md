# 0025 — Connexion des invités par e-mail et mot de passe, sans passkey (lot 3f)

Date : 25.12.2026. Statut : décidé par Lionel dans son fil (25.12, 16h16 « Juste mail + mot de passe pour les invités », confirmé à 16h43 « E-mail + mot de passe qu'il choisit »).
Remplace, pour les invités, la reconnaissance d'appareil (passkey) des décisions 0020 et 0021.

## Décision

- **Connexion** : adresse e-mail + mot de passe, depuis la carte (session de carte exigée, comme avant).
- **Première visite et mot de passe oublié** : lien personnel par e-mail (inchangé : usage unique, 15 minutes).
  Le lien ouvert donne, pendant 15 minutes sur cette session, le droit de choisir un mot de passe sans l'ancien.
  C'est la preuve que l'adresse appartient bien à l'invité.
- **Changement** : hors de cette fenêtre, l'ancien mot de passe est exigé. Tout choix ou changement ferme les
  autres connexions de l'invité et referme la fenêtre ; il est inscrit au journal d'audit.
- **Règles** : 10 caractères au moins (200 au plus), confirmation obligatoire. Aucune vérification externe
  (pas d'appel à un service tiers).
- **Anti-énumération et force brute** : même réponse pour une adresse inconnue, sans mot de passe ou un mauvais
  mot de passe, avec une seule vérification d'empreinte dans tous les cas (empreinte factice calculée une fois
  par algorithme et coût, puis seulement vérifiée). 5 essais par adresse sur 15 minutes, compteur incrémenté
  avant la vérification (tient sous requêtes concurrentes), plus la limite par adresse IP des connexions.
- **Concurrence** : vérification, réécriture de l'empreinte, ouverture et fermeture de sessions se font sous le
  verrou de l'invité, l'état étant relu sous verrou (session encore valide, fenêtre, empreinte). Ouverture de lien,
  connexion et choix du mot de passe sont sérialisés avec la restauration (verrou des écritures, 503 sinon).
- **Stockage** : empreinte Argon2id (pilote `HASH_DRIVER=argon2id` du projet : aucune troncature, secret pris en
  entier, 200 caractères au plus), toujours calculée explicitement (jamais de valeur « déjà hachée » acceptée),
  dans `guest_credentials`, table distincte de `guests`, supprimée
  avec l'invité. **Jamais exportée** ; vidée à la restauration : après une restauration, l'invité choisit un
  nouveau mot de passe par lien e-mail.
- **Passkey des invités retirée** : routes, écrans et liste d'appareils supprimés ; la table `guest_passkeys`
  reste en place (migrations additives) et toujours vidée à la restauration ; suppression dans une version
  ultérieure. Le passkey de l'administrateur n'est pas concerné.
- L'administrateur voit seulement si un invité a choisi un mot de passe, jamais l'empreinte.

## Tests

- PHP `GuestIdentityTest` : choix après lien, empreinte seule stockée, connexion (casse de l'adresse indifférente,
  carte exigée), changement avec l'ancien, fermeture des autres connexions, fenêtre expirée, mot de passe oublié,
  réponses identiques, limite d'essais, secrets longs multioctets et ressemblant à une empreinte, session fermée par un changement, attente de la restauration, onglet d'un autre carnet refusé, routes passkey absentes, sauvegarde.
- Playwright `carnet.spec.ts` : lien, choix du mot de passe, sortie, mauvais puis bon mot de passe, effacement.
