# 0087 — Suggestions hors collection, « Compléter ma collection », Mes goûts et envies

Date : 31.12.2026. Statut : accepté (demandes 8234978008, 8234994788, 8235369386 et 8235385806 de l'issue 26). Complète 0071, 0074, 0083 et 0085.

## Suggestions

- Un seul bouton, « Trouver des bouteilles ». Les pistes locales du profil viennent toujours ; si l'IA est ouverte, un appel au plus propose des bouteilles précises, montrées en cartes.
- Une bouteille déjà possédée est écartée après la réponse, sur le serveur (`OwnedReference`), avant la recherche de prix. Rien de la collection n'est envoyé. Pour compenser, trois idées de plus sont demandées dans le même appel.
- La comparaison reprend la règle d'édition des prix : un degré, un âge, un millésime ou une finition qui diffère est une autre bouteille. Un nom moins précis que la fiche n'est pas écarté, il est signalé « proche d'une de vos bouteilles ».
- Une bouteille terminée reste proposée, signalée comme telle. Une demande qui parle de rachat garde aussi celles de la collection.
- « Analyser » reprend le nom exact, le prix, le format et le lien dans l'analyse d'offre. Rien ne part avant un geste de l'hôte.
- Sans budget, les prix se cherchent sur demande. Livraison inconnue : aucun total n'est donné.

## Compléter ma collection

Les lacunes sont calculées ici, dans le type demandé : sous-types et familles peu présents, origine qui dépasse 60 % des bouteilles. Il faut au moins trois bouteilles disponibles. Une famille ne compte comme absente que si la moitié des fiches renseignent leurs familles. Sans lacune établie, l'écran le dit et aucun appel n'est fait.

## Mes goûts

- « Analyse de mes goûts » remplace les deux lectures : synthèse locale affichée d'office, sans appel. « Approfondir avec l'IA » ajoute une interprétation, à la demande ; la même analyse n'est pas payée deux fois.
- Vérifié, sans changement : chaque conseil repart du profil recalculé (`SommelierReading::forTypes`), par type, avec repli global signalé. L'interprétation des goûts se fait dans l'appel de recommandation existant.

## Liste d'envies

« Ajouter une bouteille » : le nom suffit. Un doublon de la liste ou de la collection est dit avant l'ajout, que l'hôte peut confirmer.
