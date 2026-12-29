# Contrôle global du 29.12.2026

Mandats : issue 26, commentaires 8169437175, 8169458461 et 8169501773. **Contrôlé ici** : code, essais automatiques et moteurs fictifs. **Non contrôlé** : le site TEST, que l'environnement de développement ne peut pas joindre, et une réponse réelle de Gemini. Seul prérequis : la recette de Lionel après le déploiement, avec la recette IA ouverte (Paramètres › IA).

## Usages de l'IA

« Réel » : appel Gemini codé, sur TEST, sur geste de l'hôte, dans les plafonds (0065, 0070). « Local » : calcul sans IA.

| Parcours | Prévu (CDC) | Codé | Utilisable avec Gemini | Sans IA |
|---|---|---|---|---|
| Fiche depuis une photo d'étiquette | oui | oui | oui, demande par demande ; validation de l'hôte | saisie à la main |
| Compléter une fiche (contrôle qualité) | oui | oui | oui ; champs vides seulement, marqués « estimés » | saisie à la main |
| Vérifier une information avec des sources | oui | non | **bloqué** : recherche web au coût non borné | saisie à la main |
| Classement et mots-clés | oui | oui | non : local, par choix (0049) | local |
| Offre : nom seul, capture | oui | oui (0071) | oui | nom lu localement |
| Offre : lien QoQa | oui | oui (0071) | sans objet : aucune IA | lecture directe |
| Avis sur une envie | oui | oui | oui | analyse locale |
| Suggestion d'achat | oui | oui (0071) | oui ; noms à vérifier, sans prix | goûts à rechercher |
| Recherche de prix suisses | oui | simulée | **bloqué** : même raison | relevés manuels datés |
| Lecture de mon profil | oui | oui | oui, dès trois évaluations | lecture locale |
| Composer une dégustation | oui | oui | oui ; jamais les goûts des invités | parcours local |
| « Demander au sommelier » (carte) | oui | oui | oui, pour l'hôte connecté seulement | suggestions locales |
| IA pour les invités eux-mêmes | oui | oui | **verrouillé** : décision distincte | suggestions locales |

## Dégustations

| Point | Constat | Essais |
|---|---|---|
| Duplication | conforme : brouillon neuf, sans date, invités, avis, QR ni accès | `TastingEventTest` |
| Classement final | conforme : bilan du groupe, « Sans note » à part | `degustation-direct` |
| Mon avis et le groupe | conforme : même échelle, seuil de trois avis pendant la soirée | `TastingLiveTest` |
| Hôte et invités | conforme : /100 et /5 côte à côte, sans conversion | `StatisticsTest` |
| Récapitulatif ensuite | conforme : « Mes dégustations organisées » et entrées du carnet | `TastingHistoryTest` |
| Bouteilles goûtées au carnet | conforme : à la fin de la soirée avec un carnet ; sur demande sans compte | `TastingHistoryTest` |

## Trois parcours

| Parcours | Essais de bout en bout (iPhone, Android, ordinateur) | Échecs couverts |
|---|---|---|
| Hôte | ajout, offre, dégustation, statistiques, évaluation reprise | réseau coupé pendant une saisie, IA indisponible, budget atteint, lien illisible |
| Invité avec carnet | carte, conseil, historique, avis | session fermée, changement d'invité, pause à l'aveugle |
| Invité sans compte | carte, participation, avis, sauvegarde volontaire | QR révoqué, accès coupé, rechargement en cours de saisie |

## Restent à décider

Recherche web (sources, prix), IA pour les invités, compte réel du second hôte, PROD.
