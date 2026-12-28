# 0064 — Corriger l'adresse d'un invité et lui renvoyer un lien

Statut : demandé par Lionel le 28.12.2026. Complète 0061.

- Dans Paramètres › Invités de Mon carnet, un hôte corrige l'adresse au besoin et envoie un lien. Administrateur avec TOTP et confirmation récente exigés ; 10 envois par minute au plus ; journalisé sans adresse.
- **L'hôte répond de la personne** : le lien désigne un carnet précis et l'ouvre avec tout son contenu, même si l'adresse n'avait jamais été confirmée. L'écran le rappelle avant l'envoi.
- **Rien ne change avant l'ouverture.** Une faute de frappe se corrige par un nouvel envoi, qui annule le précédent. Lien à usage unique, valable 24 heures.
- À l'ouverture : l'adresse devient celle qui a reçu le lien, vérifiée ; l'ancien mot de passe, toutes les sessions et les liens encore en route vers l'ancienne adresse sont annulés ; l'invité choisit un mot de passe.
- Adresse d'un autre carnet : refus à l'envoi et à l'ouverture, aucune fusion.
- C'est la seule voie quand l'adresse n'a jamais été confirmée et que le carnet n'est ouvert nulle part : « Mot de passe oublié ? » n'ouvre ni n'efface rien dans ce cas (0061) et renvoie vers les hôtes.
- Carnet créé par quelqu'un d'autre à cette adresse : l'hôte l'efface au lieu d'envoyer un lien. L'écran le rappelle.
- Migration additive : `guest_login_links.guest_id`, facultatif. Ces liens restent exclus des sauvegardes.
