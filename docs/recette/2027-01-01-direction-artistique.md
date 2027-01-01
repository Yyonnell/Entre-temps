# Direction artistique du 01.01.2027 : couverture des 27 rubriques

Départ : `main` à `d1c8e3c` (version livrée le 31.12 pour TEST). Dossier reçu de Lionel, 27 rubriques, images lisibles. Il n'est pas dans ce dépôt public.
« Écart traité » : l'écran s'écartait de la référence et a été repris. « Variante » : état du code que les maquettes ne montrent pas, conservé. Comparaison faite sur captures à données fictives ; les captures ne prouvent pas les règles du serveur, que couvrent les tests.

| N° | Écran | État | Fichiers principaux | Contrôle | Variantes non illustrées, conservées |
|---|---|---|---|---|---|
| 01 | Identité, navigation | écart traité | `base.css`, `shared/Icon.tsx`, manifestes | navigation-mobile, navigation-invite, pwa-gestion | barre sans Mon carnet |
| 02 | Accueil hôtes, Ma carte | écart traité | `accueil/HomePage.tsx`, `collection/CollectionPage.tsx` | qualite, ma-carte | recherche vide, erreurs |
| 03 | Carte et fiche invités | écart traité | `guest/CardView.tsx`, `guest/Fiche.tsx` | carte-fiche, card, retour-fiche | photo absente, histoire non validée |
| 04 | Favoris et évaluations | écart traité | `guest/NotebookZone.tsx`, `guest/Evaluations.tsx` | mes-evaluations, carnet | référence retirée de la carte |
| 05 | Fiche hôtes | écart traité | `collection/AdminFiche.tsx`, `collection/PrivatePanel.tsx` | ergonomie-fiche, deux-hotes | archives, suppression définitive |
| 06 | Comparateur | écart traité | `guest/Compare.tsx` | comparateur | 2 à 4 bouteilles, comparaison complète |
| 07 | Me conseiller | écart traité | `guest/Advisor.tsx` | conseiller | pause à l'aveugle, vérification en échec, IA fermée |
| 08 | Mon carnet | écart traité | `guest/Carnet.tsx` | carnet, sans-compte | données locales, rattachement |
| 09 | Profil gustatif invité | écart traité | `guest/ProfileSection.tsx`, `shared/TasteGauges.tsx` | carnet-profil | profil privé ancien, en construction |
| 10 | Évaluation invitée | écart traité | `guest/TastingForm.tsx` | mes-evaluations, navigation-invite | saisie interrompue |
| 11 | Historique et évaluations hôtes | écart traité | `collection/RatingPanel.tsx`, `mes-degustations/` | mes-degustations, évaluation (vitest) | ancien détail sur 20 |
| 12 | Charles, Mes goûts | écart traité | `conseils/TastesPage.tsx`, `conseils/CharlesPanel.tsx` | conseils-achat, `HostTasteLevelsTest` et voisins | « Juste » et « À corriger » hors axes |
| 13 | Conseils d'achat | écart traité | `conseils/OfferAnalysis.tsx`, `conseils/OfferResult.tsx`, `conseils/SuggestionPanel.tsx` | conseils-achat | lots, capture, panne du marchand |
| 14 | Liste d'envies | écart traité | `conseils/Wish*.tsx`, `app/Advice` | conseils-achat | doublon, envie abandonnée |
| 15 | Dégustations organisées | écart traité | `degustations/`, `guest/Glasses.tsx` | degustations, degustation-direct, degustation-qr, degustations-invites | pas goûté, non servi, accès coupé |
| 16 | Statistiques | écart traité | `statistiques/` | statistiques | données manquantes |
| 17 | IA et budget | écart traité | `ia/IaDashboard.tsx`, `ia/IaHistory.tsx` | ia, ia-directe | moteur verrouillé, mois sans mesure |
| 18 | Gestion et ajout | écart traité | `collection/BottleEditor.tsx`, `collection/LabelAssist.tsx` | ajout-bouteille, ajout-medias, ajout-photos-ia, collection-admin | série, brouillon, doublon |
| 19 | Contrôle qualité | écart traité | `qualite/` | qualite | fiches exclues, estimation périmée |
| 20 | Paramètres, référentiel | écart traité | `parametres/`, `collection/NotionProposal.tsx` | classement, mots-cles | nom ambigu |
| 21 | Comptes et accès invités | écart traité | `AccessPage.tsx`, `invites/GuestsPage.tsx` | access-admin, retouches-2812, sans-compte | aucun accès actif, anciens accès |
| 22 | Avis invités | écart traité | `invites/GuestReviewsPage.tsx` | avis-invites | avis anonymes, privés avant le 31.12 |
| 23 | Sauvegardes | écart traité | `sauvegarde/` | sauvegarde | sauvegarde incomplète, photos absentes |
| 24 | Imports ETIF | écart traité | `imports/` | import-review | dossier refusé, notes personnelles |
| 25 | Connexion, confirmation | écart traité | `views/gestion/auth/`, `ConfirmIdentity.tsx` | passkey-admin, reprise-confirmation | codes de secours |
| 26 | Paramètres invités | écart traité | `guest/CarnetSettings.tsx` | carnet | carnet sans mot de passe |
| 27 | Accès et erreurs | écart traité | `guest/main.tsx`, `guest/Proposals.tsx` | card, navigation-invite | carnet reconnu, dégustation seule |

## Écarts restants et décisions nécessaires

- Aucune décision nouvelle n'est nécessaire pour cette livraison.
- Adresse e-mail de l'invité : affichée masquée dans ses paramètres, alors que la maquette la montre entière. La protection existante est gardée.
- Les réglages de Mes paramètres sont groupés par cartes ; la maquette en montre une par ligne. Même ordre, mêmes fonctions.
- Aucune vraie réponse du moteur n'a été demandée : les écrans de l'IA sont contrôlés sur réponses simulées. Leur contenu réel se juge pendant la recette.
- Les essais sur de vrais iPhone et Android, et avec les vraies photos, restent à faire sur TEST.
