# 0085 – Offre comparée aux prix suisses, budget vérifié

Date : 30.12.2026. Mandats : issue 26, commentaires 8215555657 et 8215637165. Complète les décisions 0071, 0074 et 0079.

## Analyser une offre

1. **Un seul geste.** « Analyser » lit l'offre, cherche la bouteille nommée sur des sites, donne l'avis, puis relève des prix. Deux appels d'IA au plus : les pages lues, et la reconnaissance de mémoire seulement si les pages n'apprennent rien. Un prix modifié ensuite ne relance ni recherche ni IA. Une bouteille déjà en fiche n'est pas recherchée.
2. **Identité.** Plusieurs bouteilles possibles : seul ce choix est demandé, puis le nom exact est cherché. Plusieurs éditions : le degré est demandé.
3. **Preuves.** Intensités, qualités, vigilance et type viennent des pages, chacun avec un passage que le serveur y retrouve (mêmes règles que 0084). Un point qui cite un prix est écarté. Le profil reste « estimé » : il ne donne jamais « Très pertinent ».
4. **Prix, sans IA.** Au plus cinq pages d'une recherche, marchands suisses d'abord. Le prix vient seulement des données que la page publie, en CHF, pour cette édition. Un titre qui porte un mot étranger au nom (hors mots de boutique), un degré différent, ou absent alors que celui de la bouteille est connu, est écarté. Degré non connu et plusieurs degrés lus sous le même nom : ni fourchette, ni écart, ni budget validé ; le degré est demandé. Un prix sans degré est montré comme tel. Un prix vaut avec les conditions de sa propre offre : si une page publie au même prix des états, disponibilités ou frais différents, ce prix n'est pas retenu. Lot et occasion sont écartés ; une bouteille épuisée est montrée sans compter. Le marchand de l'offre n'est pas son propre repère.
5. **Calculs du serveur**, toujours pour 70 cl : fourchette dès deux vendeurs, écart en CHF et en pour cent, avec sa référence nommée (moyenne de deux prix, médiane au-delà). Un seul prix n'est pas une fourchette ; sans format, pas d'écart. Livraison dite incluse, en plus ou non précisée.
6. **Prix saisi par l'hôte** : il prime toujours ; un prix différent lu sur l'offre est montré à côté.
7. **Un seul résultat** : avis et raison, bouteille, prix, goûts et collection, qualités et vigilance. L'intérêt pour les goûts et celui du prix sont deux conclusions distinctes. Sources, passages et calculs se déplient.
8. **Recherche indisponible ou vaine** : le motif est affiché, et rien n'est présenté comme trouvé sur Internet.

## Demander une suggestion

1. Le budget est un plafond en CHF, dans les deux approches. Les idées de l'IA ne sont montrées qu'après vérification : cinq bouteilles au plus, une recherche chacune.
2. Compte le montant réellement demandé pour la bouteille, livraison comprise quand elle est publiée ; l'équivalent pour 70 cl est donné à part. En dessous de 50 cl, un prix ne répond pas au budget.
3. Les bouteilles au-dessus du budget ou sans prix vérifié sont comptées, et montrées seulement à la demande.
4. Prix invérifiables (recherche fermée) : aucun appel d'IA, et l'écran le dit. Un budget illisible est signalé, jamais ignoré.
5. Sans budget : parcours inchangé.

## Données, coûts et limites

- Partent au moteur de recherche : le nom, le type et le degré. À l'IA : les mêmes, le nom des sites et les textes des pages lues. Ni prix de l'hôte, ni notes, ni collection, ni identité.
- Protections réseau et robots.txt de 0074 et 0079 ; plafond de 5 CHF par mois et frein mensuel des recherches inchangés. Les prix relevés sont gardés douze heures en mémoire, jamais enregistrés dans une fiche.
- Aucune vraie recherche n'a été faite pendant le développement : beaucoup de marchands ne publient pas leur prix de façon lisible. À juger sur TEST.
