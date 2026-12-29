# 0073 — Évaluations inachevées : gardées, reprises, jamais publiées

Statut : proposée (mandat du 29.12, issue 26, commentaire 8169501773).

## Hôtes

- La saisie du panneau « Évaluer » est gardée à chaque pause dans `rating_drafts` : une ligne par compte, bouteille et évaluation modifiée, contenu chiffré, 60 jours. Côté serveur plutôt que sur l'appareil, où aucune donnée privée n'est conservée ; elle se reprend donc aussi ailleurs.
- Le brouillon n'est lu que par son auteur (compte connecté, jamais un identifiant transmis). Il n'entre dans aucun avis, profil, statistique, conseil, export ou carte. Il disparaît à l'enregistrement, sur « Annuler », et à la restauration d'une sauvegarde.
- « Mes dégustations » liste ce qui reste « À terminer ». La croix et Échap gardent la saisie. Une coupure est dite à l'écran.
- Une saisie s'écrit sans attendre la lecture du brouillon existant. Fermer attend que la saisie soit gardée, « Annuler » que l'abandon soit confirmé ; en cas d'échec le panneau reste ouvert et le dit, et un second geste de fermeture quitte quand même.

## Invités

- Sans carnet ouvert : la saisie en cours survit au rechargement de l'onglet (12 heures au plus) et disparaît à sa fermeture. Sa clé d'envoi est gardée avec elle : pas de doublon. Un verre d'une participation sans compte suit l'appareil, comme la participation elle-même, même sans accès à la carte.
- Carnet ouvert : mémoire de la page seulement, comme avant. Rien d'un carnet identifié n'est gardé sur l'appareil, qui peut être partagé.
