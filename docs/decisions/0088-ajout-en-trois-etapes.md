# 0088 — Ajout d'une bouteille en trois étapes

Date : 31.12.2026. Statut : accepté (demande 8237321016 de l'issue 26). Complète 0078, 0079, 0084 et 0086.

## Parcours

1. **Photo** : photo de face, contre-étiquette facultative, puis « Identifier et compléter ». « Saisir à la main » reste toujours proposé. La page à lire et le choix de ne pas chercher sur Internet sont dans « Options ».
2. **Recherche** : l'avancement montre les étapes réelles (reconnaissance, sites, seconde recherche, détourage). « Arrêter » garde ce qui est déjà obtenu. Une identité incertaine se tranche avant toute recherche.
3. **Fiche** : photo, identité et état en tête, un bloc « À vérifier » (désaccords, estimations, éléments non trouvés, histoire à relire), puis cinq rubriques repliées avec leur remplissage. « Enregistrer la bouteille » reste accessible en bas.

IA fermée, ou fiche existante : le formulaire s'ouvre directement, avec les mêmes rubriques. Une fiche existante a en plus « Compléter ce qui manque » : ce qui est rempli n'est jamais remplacé.

## Recherche

- Cause probable des fiches vides : la recherche utilisait la même structure trop contrainte que l'analyse d'offre, refusée par le moteur (0086). À confirmer à la recette, sur un appel réel.
- Une seconde recherche part seule, une fois, sur d'autres sites et pour les seuls champs manquants. Trois appels d'IA au plus par ajout. Elle ne part pas si le moteur a refusé ou si les pages décrivent plusieurs éditions.
- La même demande (mêmes photos, ou même bouteille et mêmes pages) reprend la réponse pendant quatre heures, sans nouvel appel.
- Les intensités (0 à 5) sont tirées des notes de dégustation lues, avec leur passage. Elles entrent dans la fiche comme estimations, seulement si l'hôte n'en a saisi aucune.
- Rien n'est enregistré avant le geste de l'hôte. L'histoire garde sa validation explicite avant d'être montrée aux invités.

## Après la revue de la PR 107

- Sur une fiche existante, la contenance enregistrée compte comme choisie : elle part avec la recherche et n'est jamais remplacée.
- « Arrêter » n'interrompt pas le serveur. Reprendre la même demande attend la réponse déjà en route ; entre deux pages, le serveur tient un verrou par demande identique, 40 secondes au plus, puis le dit. Aucun second envoi ni seconde réservation.
- Chaque intensité estimée garde son propre passage et son propre site, dans la provenance (`axes.<clé>`). Vérifiée ou corrigée par l'hôte, elle n'en a pas ou la perd.
