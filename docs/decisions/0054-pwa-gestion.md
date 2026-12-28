# 0054 — Installation de la gestion sur l'écran d'accueil (point 11)

Statut : complétée par 0057 (la carte des invités est installable à son tour) ; proposée (mandats #26, commentaires 8121999109 et 8122210857 : « PWA gestion seule »).

## Décision

- **Gestion seule** : manifeste `/gestion.webmanifest` (portée et départ `/gestion`, affichage autonome, icônes 192, 512 et masquable, icône Apple 180) et balises d'installation iOS/Android (`apple-mobile-web-app-capable`, titre « Gestion », barre d'état noire) sur les pages de gestion et de connexion. La carte des invités n'annonce aucune installation (ni manifeste ni balises), testé.
- **Aucun service worker, aucun cache hors ligne** : les critères d'installation de Chrome n'exigent plus de service worker ; rien de privé n'est donc conservé sur l'appareil. Hors connexion, le navigateur affiche son propre message. Hors-ligne et PWA invités reportés à un besoin futur.
- **Installation par geste explicite** : la proposition du navigateur est captée dès le chargement (pas de bandeau automatique) et offerte dans Paramètres › « Application sur l'écran d'accueil » ; sur iPhone et iPad, l'instruction Safari (Partager › Sur l'écran d'accueil) ; une fois installée, le bloc l'indique.
- Authentification inchangée (clé d'accès, ou mot de passe et code ; les pages restent `no-store`). En-tête protégé de l'encoche (`safe-area-inset-top`). `.htaccess` sert `.webmanifest` en `application/manifest+json`.

## À vérifier lors de la recette TEST

Installation réelle sur un Android (Chrome) et un iPhone (Safari), ouverture autonome, connexion par clé d'accès depuis l'icône, déconnexion.
