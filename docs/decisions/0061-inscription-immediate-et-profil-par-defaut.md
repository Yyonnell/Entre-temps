# 0061 — Inscription immédiate, profil gustatif actif et partagé par défaut

Statut : acceptée sur le fond par Lionel le 28.12.2026 (inscription sans confirmation ; profil partagé par défaut) ; mandat groupé #26, commentaire 8147683456, points 3 et 4. Remplace la partie « Inscription » de 0056 et le caractère facultatif de 0022.

## Inscription
- Prénom, e-mail, mot de passe, confirmation : le carnet est créé et ouvert aussitôt. Une session de carte reste exigée.
- Un e-mail de bienvenue, informatif, part après la réponse. L'adresse n'étant pas prouvée, il ne contient **aucun jeton** : ni accès à la carte, ni lien personnel. Son bouton mène à l'adresse du site, où la carte garde ses contrôles habituels. Son échec ne bloque rien.
- **L'adresse n'est pas prouvée** : `guests.email_verified_at` reste vide et la gestion affiche « Adresse non vérifiée ». Seule l'ouverture d'un lien reçu par e-mail la prouve.
- **Adresse d'autrui.** Le propriétaire de la boîte utilise « Mot de passe oublié ? ». À la première preuve, rien ne dit que l'auteur du carnet est la même personne : le carnet précédent est effacé en entier (souvenirs, favoris, profil, avis anonymes rattachés, inscriptions aux dégustations, mot de passe, sessions), puis un **carnet vide**, avec un autre identifiant, est ouvert. Rien de l'un n'est transmis à l'autre.
- **Même navigateur.** Si le lien est ouvert là où ce carnet est déjà ouvert, la même personne tient les deux : tout est gardé, l'adresse devient prouvée et les autres sessions sont fermées.
- **Conséquence assumée** : un invité qui n'a jamais confirmé son adresse, oublie son mot de passe et n'a plus aucun appareil connecté repart de zéro. Pour l'éviter, Mon carnet propose, sans obliger, de « Recevoir le lien » de confirmation. L'e-mail du lien et l'écran « Mot de passe oublié ? » l'expliquent avant l'ouverture.
- Une sauvegarde antérieure à cette version, sans `email_verified_at`, est restaurée avec des adresses vérifiées : ces carnets étaient tous nés d'un lien.
- **Adresse déjà connue** : refus clair, rien n'est ouvert, modifié ni rattaché, aucun e-mail. Cela révèle qu'une adresse a un carnet. C'est inhérent à l'ouverture immédiate et borné : accès à la carte exigé, 5 essais par accès et par heure (refus compris), 100 par jour en tout.
- Risques acceptés : après une faute de frappe, le propriétaire de l'adresse saisie peut faire effacer le carnet, jamais le lire.
- Les souvenirs de l'appareil rejoignent le carnet comme avant (0056) : une fois, avec leur date, leur anonymat et leur caractère privé.

## Profil gustatif
- Créé actif et partagé avec les hôtes à l'inscription, ce que le formulaire annonce. L'invité peut couper le partage seul, corriger, réinitialiser ou désactiver.
- Une désactivation antérieure est respectée. Un carnet antérieur sans réglage a son profil actif pour lui seul : il n'avait pas été informé du partage.
- Les hôtes ne voient jamais dans un profil les souvenirs privés ni les avis anonymes (0056, inchangé).

## Données
Migration additive : `guests.email_verified_at` (renseigné pour les carnets existants, tous ouverts par un lien) et `guest_profiles.shared`. Les colonnes d'inscription en attente de `guest_login_links` ne servent plus et restent.
