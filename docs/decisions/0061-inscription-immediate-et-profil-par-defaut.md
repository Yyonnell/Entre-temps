# 0061 — Inscription immédiate, profil gustatif actif et partagé par défaut

Statut : acceptée sur le fond par Lionel le 28.12.2026 (inscription sans confirmation ; profil partagé par défaut) ; mandat groupé #26, commentaire 8147683456, points 3 et 4. Remplace la partie « Inscription » de 0056 et le caractère facultatif de 0022.

## Inscription
- Prénom, e-mail, mot de passe, confirmation : le carnet est créé et ouvert aussitôt. Une session de carte reste exigée.
- Un e-mail de bienvenue, informatif, part après la réponse. Il rappelle l'accès à la carte (lien de la session d'inscription, révocable). Son échec ne bloque rien.
- **L'adresse n'est pas prouvée** : `guests.email_verified_at` reste vide et la gestion affiche « Adresse non vérifiée ». Seule l'ouverture d'un lien reçu par e-mail la prouve.
- **Adresse d'autrui.** Le propriétaire de la boîte utilise « Mot de passe oublié ? ». À la première preuve de l'adresse, le mot de passe choisi avant est effacé et toutes les sessions sont fermées. Il peut ensuite effacer le carnet. Aucune fusion entre identités.
- **Adresse déjà connue** : refus clair, rien n'est ouvert, modifié ni rattaché, aucun e-mail. Cela révèle qu'une adresse a un carnet. C'est inhérent à l'ouverture immédiate et borné : accès à la carte exigé, 5 essais par accès et par heure (refus compris), 100 par jour en tout.
- Risques acceptés : une faute de frappe laisse les souvenirs à la merci du propriétaire de l'adresse saisie ; l'e-mail de bienvenue transmet l'accès à la carte à cette adresse, comme le fait déjà tout porteur du QR.
- Les souvenirs de l'appareil rejoignent le carnet comme avant (0056) : une fois, avec leur date, leur anonymat et leur caractère privé.

## Profil gustatif
- Créé actif et partagé avec les hôtes à l'inscription, ce que le formulaire annonce. L'invité peut couper le partage seul, corriger, réinitialiser ou désactiver.
- Une désactivation antérieure est respectée. Un carnet antérieur sans réglage a son profil actif pour lui seul : il n'avait pas été informé du partage.
- Les hôtes ne voient jamais dans un profil les souvenirs privés ni les avis anonymes (0056, inchangé).

## Données
Migration additive : `guests.email_verified_at` (renseigné pour les carnets existants, tous ouverts par un lien) et `guest_profiles.shared`. Les colonnes d'inscription en attente de `guest_login_links` ne servent plus et restent.
