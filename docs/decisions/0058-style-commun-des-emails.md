# 0058 — Style commun des e-mails et aperçus

Statut : proposée (mandat groupé #26, commentaire 8147683456, point 7).

## Décision

- **Une seule charte** (`resources/views/mail/layout.blade.php` et `layout-text.blade.php`) pour tous les e-mails, présents et futurs : en-tête et pied noirs, corps ivoire, accents et bouton dorés, vrai logo, slogan « L'harmonie des sens », signature de Lionel, un seul bouton principal, adaptation au téléphone et version texte.
- **Logo joint au message** (`logo-email.png`, tiré du logo officiel) : aucune image distante, donc aucun suivi d'ouverture, et le logo s'affiche même quand la messagerie bloque les images externes.
- **Aperçus** : `/gestion/apercus-emails`, administrateur avec TOTP confirmé, lien dans Paramètres › Avancé. Absents en production. Exemples fictifs ; ni envoi, ni jeton, ni donnée d'invité.

## À vérifier lors de la recette TEST

Rendu réel dans la messagerie de Lionel (téléphone et ordinateur, mode sombre compris).
