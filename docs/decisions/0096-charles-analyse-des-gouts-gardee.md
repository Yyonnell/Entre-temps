# 0096 — Charles, l'analyse des goûts et ce qu'elle garde

Date : 31.12.2026. Statut : accepté (issue 26 : 8251885675, 8251983325, 8252094359, 8252146240, 8252765771, 8252780445). Complète 0050, 0061, 0081, 0083, 0087, 0094.

## Le nom

- Le sommelier s'appelle Charles : « L'analyse de Charles », « L'avis de Charles », « Les suggestions de Charles », « Demander conseil à Charles ». La navigation garde « Sommelier » et « Me conseiller ».
- Nom et titre sont écrits une fois, dans `config/sommelier.json`, lu par le serveur et par les écrans. Ni réglage, ni migration, ni adresse changée.
- Charles signe les écrans, pas la provenance. Un calcul de l'application est dit « sans IA » ; une réponse du moteur est dite « IA Gemini » et datée ; un moteur coupé reste annoncé.

## La page

- Un seul sélecteur, en haut, change toute la page. D'abord fiabilité et intensités ; ensuite « L'analyse de Charles » : signature en pictogrammes, « À privilégier », « Points de vigilance », une phrase calculée, puis les gestes. Même structure dans Mon carnet, au tutoiement.
- Rien n'est affirmé sans données : cadre vide dit tel quel, aucun goût global prêté à un type peu évalué.
- « Découvrir selon mes goûts » ouvre les suggestions sur le type regardé, sans rien demander. « Dans ma collection, ce qui correspond » est un calcul local.
- Le bloc technique des données transmises disparaît ; une phrase dit ce qui part. Le détail complet reste décrit dans Saisie assistée (IA).

## L'analyse gardée

- « Approfondir avec Charles » est toujours un geste. La réponse est gardée par personne et par périmètre (`taste_enrichments`, migration additive) et sert ensuite aux conseils.
- Partent seulement des constats déjà calculés : axe ou famille, sens, niveau et fiabilité, sans ce que l'hôte a marqué « à corriger ». Jamais un nom, une bouteille, une note, une date ni un commentaire.
- Le serveur ne garde que des constats envoyés, dans leur sens, à un niveau d'écart au plus. L'IA nuance ; elle n'ajoute aucun goût. Une correction de la personne passe toujours avant.
- À chaque lecture, l'analyse est comparée aux avis du moment : à jour, à actualiser (nouveaux avis) ou dépassée (avis changés ou retirés). Dépassée, seuls les constats encore vrais restent montrés et utilisés.
- La comparaison porte sur les constats envoyés (sens, niveau, fiabilité, correction) et sur une empreinte de chaque avis : ressentis de l'invité ; mots-clés, mots des commentaires et rachat de l'hôte. Une fiabilité en baisse, un ressenti modifié ou une correction retire la synthèse et les pistes. Un constat gardé porte la fiabilité du jour. Aucun de ces changements ne rouvre un appel à un invité.
- Une réponse n'est gardée que si elle nuance au moins un constat envoyé. Une phrase seule ne compte pas : l'analyse précédente et le droit de l'invité restent.
- Invités : une analyse par nouvelle évaluation marquée, avec un profil actif et validé, sur les mêmes quotas que « Me conseiller » ; une analyse valide déjà gardée est rendue sans appel. L'IA des invités reste fermée tant que l'hôte ne l'ouvre pas. Désactiver le profil efface l'analyse ; l'export du carnet la contient. Elle n'est pas montrée aux hôtes.

## Les conseils

- Chaque suggestion dit « Dans mes goûts » ou « À découvrir », et si la bouteille a déjà été goûtée, avec la dernière appréciation de cette personne.
- Redemander des bouteilles à acheter en propose d'autres : les idées déjà montrées pour les mêmes critères sont écartées. C'est un nouvel appel, sur un nouveau geste.

## Limites

Aucune vraie réponse du moteur n'a encore été vue pour cette analyse : à juger à la recette. Une analyse demandée avant un changement de nom garde ses mots.
