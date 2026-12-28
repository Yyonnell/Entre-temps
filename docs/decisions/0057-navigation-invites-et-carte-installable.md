# 0057 — Navigation des invités, Mon carnet en tuiles, carte installable

Statut : proposée (mandat groupé #26, commentaire 8147683456, points 1, 2 et 6). Complète 0054 et 0056.

## Décision

- **Barre des invités** : La carte, Comparer, Me conseiller, Mon carnet. Fixe en bas sous 720 px (comme la gestion), collante sous l'en-tête au-delà. « Comparer » est un mode de la carte : la sélection se pose au-dessus de la barre et l'ancien bouton de la carte disparaît. Chaque rubrique garde sa recherche, ses filtres et sa position.
- **Mon carnet** : accueil en tuiles et cinq pages (`carnetView.ts`). Une page ouverte ajoute une seule étape d'historique, sans identifiant dans l'adresse ; le retour du navigateur ramène à l'accueil du carnet. Changer d'invité ramène à l'accueil et oublie les saisies en cours.
- **Sans compte** : seules les dégustations et favoris de l'appareil et l'installation sont accessibles ; aucune route ni règle d'accès n'a changé.
- **Évaluation en cours** (`unfinished.ts`) : gardée en mémoire de la page, avec sa clé d'enregistrement (pas de doublon après une réponse perdue). Rien d'un carnet identifié n'est écrit sur l'appareil ; un rechargement l'efface.
- **Profil** : le radar ne montre que les niveaux connus (trois au moins) ; un axe inconnu n'est jamais dessiné à zéro. Les échelles donnent les mêmes valeurs en clair.
- **Bandeau de compte** : une seule proposition de compte à la fois ; « Sauvegarder mes dégustations » passe avant. Le choix de fermeture (compte, installation) est gardé sur l'appareil.
- **Carte installable** : manifeste public `/carte.webmanifest` (départ et portée `/`), sans jeton, lien d'accès ni mention de la gestion. Ni service worker ni cache hors ligne, comme 0054.
- **Reprise d'accès** : une application installée peut ne pas retrouver la session du navigateur (iPhone). L'écran d'accès y propose de coller le lien reçu ; seul un lien de ce site est accepté, le jeton est échangé par la route et la limite habituelles, puis oublié.

## À vérifier lors de la recette TEST

Installation réelle sur Android (Chrome) et iPhone (Safari), ouverture autonome, reprise d'accès par lien collé, barre et zone sûre sur un iPhone à encoche.
