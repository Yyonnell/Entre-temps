# 0056 — Invités sans compte : souvenirs locaux, avis anonyme, inscription simple

Statut : proposée (mandat #26, commentaire 8134699621, option B ; avis anonymes avec limitation acceptés par Lionel le 28.12). Complète 0020, 0021 et 0025. Tout reste derrière `GUEST_NOTEBOOK`.

> Depuis le 31.12.2026, la décision 0094 remplace, pour l'avenir seulement, l'envoi volontaire de chaque avis et le choix de montrer une évaluation.

## Sur l'appareil
- Sans compte, dégustations (plusieurs par bouteille, avec leur date) et favoris sont gardés dans le `localStorage` du navigateur. Rien n'est envoyé. L'écran le dit : effacer les données du navigateur les supprime.
- Écart assumé à la règle « rien sur l'appareil » : ce sont les souvenirs de l'invité, pas des données de la collection (identifiant public et nom de la bouteille seulement). Ils survivent à l'expiration de l'accès à la carte.
- Sur un appareil partagé, les souvenirs en attente rejoignent le carnet de la première personne qui s'y connecte.

## Inscription
- Prénom, e-mail, mot de passe, confirmation. Un seul e-mail, avec un seul lien `#acces=…&carnet=…` : il confirme l'adresse (usage unique, 15 minutes) et ouvre la carte ; ensuite il n'ouvre plus que la carte, tant que son lien n'est pas révoqué.
- Rien n'est créé avant l'ouverture. La réponse est la même pour une adresse nouvelle, connue ou limitée ; une adresse déjà munie d'un mot de passe reçoit le lien de connexion habituel.
- Contre l'usurpation, le mot de passe choisi ne s'applique que si le lien est ouvert dans la session de carte qui l'a demandé. Ailleurs, l'adresse est confirmée et le mot de passe se choisit sur place. L'empreinte en attente est effacée à l'ouverture, ou avec le lien expiré.
- Risque accepté : l'e-mail contient l'accès à la carte. Toute personne ayant le QR peut déjà le transmettre ; il se révoque.
- L'envoi passe par le SMTP déjà prévu : aucun coût nouveau.

## Rattachement
- `POST /api/card/moi/carnet/rattachement`, par lots de 50, sous le verrou de l'invité. La clé d'appareil rend l'opération idempotente. L'appareil n'efface qu'après l'accord du serveur.
- **Sauvegarder n'est pas partager** : dégustations et favoris rattachés sont privés (`is_private`). Les hôtes ne les voient ni dans les avis, ni dans le profil, ni dans les statistiques. Le carnet l'indique. Ce que l'invité enregistre ensuite, une fois connecté, suit la règle habituelle : visible des hôtes, comme annoncé dans « Confidentialité ». Une dégustation privée le reste quand il la modifie.
- Une bouteille qui n'est plus à la carte, dégustée ou favorite, est gardée sous le nom connu de l'appareil, sans recherche : un identifiant ne révèle jamais une fiche hors carte.

## Avis anonyme
- Geste explicite par avis. Favoris et carnet ne sont jamais transmis.
- L'avis est rangé à part (`anonymous_reviews`), sans adresse, session ni IP. Un secret de 256 bits gardé par l'appareil, dont le serveur ne conserve que l'empreinte, permet de le modifier ou le retirer.
- Abus : session de carte exigée, bouteille à la carte, limite par minute, 40 avis par appareil et 400 pour la carte par jour (réglables). Un hôte peut retirer un avis abusif.
- **Un avis envoyé anonymement le reste.** Une fois rattaché, la dégustation correspondante est masquée des avis nominatifs et du profil vus par les hôtes ; ils ne voient que l'avis anonyme, une seule fois. Les statistiques le comptent une fois. Modifier ou supprimer la dégustation, ou effacer le carnet, agit aussi sur l'avis.
- Limite : après rattachement, la base relie l'avis au carnet, ce qui permet à l'invité de le supprimer. La gestion ne montre jamais ce lien. L'anonymat vaut pour l'affichage, pas face à quelqu'un qui lirait la base ou une sauvegarde déchiffrée.

## Données
Migration additive : `anonymous_reviews`, `guests.first_name`, colonnes d'inscription en attente sur `guest_login_links`, marqueurs et lien sur `guest_tastings`, marqueur privé et clé d'appareil sur `guest_favorites`. Avis anonymes exportés et restaurés ; une archive antérieure les vide.
