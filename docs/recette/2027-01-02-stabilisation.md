# Stabilisation du 02.01.2027 : retours traités et preuves

Départ : `main` à `744bb87`. Demandes : issue 26, commentaires 8289130569 à 8294191659. Aucune IA réelle, aucune donnée réelle.

| Retour | Traitement | Preuve |
|---|---|---|
| Segments et compteurs de Ma carte (8289130569) | largeur partagée selon le contenu ; bandeau réduit au défilement partout | `ecrans`, `ma-carte` |
| Pages ouvertes en haut (8289159639) | toute navigation ; un retour retrouve sa place | `ecrans`, `navigation-invite`, `retour-fiche` |
| Coûts IA trop grands (8289168569) | « < 0,01 CHF » à la taille du texte | `ecrans`, `ia` |
| Ajout par photos (8289267633) | certitude, deux étiquettes, photo du producteur : 0104, 0105 | `BottleReadingTest`, `ProductPhotoTest`, `labels.test`, `ajout-photos-ia` |
| Comparateur (8289324966, 8289343358) | lignes alignées, rappel compact de hauteur égale, conclusions honnêtes | `comparateur`, `compare.test`, `ecrans` |
| Vignettes rognées (8293029066, 8293862969) | bouteille entière, même échelle ; photo masquée au passage Galerie vers Liste corrigée | `carte-fiche`, `ma-carte`, `ecrans` |
| Assistant de dégustation (8293038924, 8293064917, 8293079131) | boutons sur une ligne, Composition assistée en tête, niveau avec les invités | `degustations`, `ecrans` |
| Avis pendant la dégustation (8293098053, 8293103776) | deux boutons égaux, mention retirée | `degustation-direct`, `glasses.test` |
| Dernier verre (8293147442) | « Terminer la dégustation », confirmé | `degustation-direct` |
| Carnet et ancienne liste (8293749772, 8293758798) | fenêtre au-dessus du carnet, liste retirée | `degustations-invites`, `carnet-degustations` |
| Recette de tous les écrans (8293872914) | voir ci-dessous | `ecrans` |
| Complément du feu vert (8294191659) | histoire dans la fiche de dégustation, doublons, pistes par type peu évalué | `TastingLiveTest`, `HostTasteLevelsTest` |

## Contrôle de tous les écrans

`ecrans.spec.ts` ouvre 28 écrans ou états des hôtes et 9 des invités à 320, 360, 390, 430 et 1280 px, puis à 361 px avec un texte agrandi de 30 %. Il refuse : débordement, texte coupé ou hors de son bouton, commandes superposées, boutons voisins de hauteurs différentes, photo rognée ou déformée, commande cachée sous une barre en bas de page, page qui ne s'ouvre pas en haut.
Il a fait corriger : champs trop larges et étapes de l'assistant avec un texte agrandi, actions de « Gérer mes bouteilles », onglets de la fiche, « Créer mon compte » à 320 px.
Les états de dégustation en cours sont couverts par leurs propres essais et ont été relus sur captures.

## Doublons apparents dans Ma carte

Une ligne affichée correspond à une fiche enregistrée : l'affichage ne répète rien. Causes possibles : avertissement de doublon accepté, import confirmé, ou double envoi simultané, désormais impossible. « Contrôle qualité » les signale. Aucune donnée n'a été touchée ; fusion ou suppression reste à la main de Lionel.

## Écarts restants

- Photos de sites : tous admis par Lionel le 02.01 (0105) ; l'édition exacte reste exigée.
- Fiches déjà enregistrées : leurs champs « estimés » d'après l'étiquette le restent jusqu'à une vérification ou un nouvel ajout.
- Téléphones réels (Safari iOS surtout) : à confirmer en recette.
