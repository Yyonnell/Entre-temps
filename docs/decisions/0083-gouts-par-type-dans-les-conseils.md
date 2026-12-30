# 0083 — Un conseil s'appuie sur les goûts pour le bon type

Statut : demandée par Lionel le 30.12 (issue 26 : 8215951079 § 3).

- **Type en jeu** : celui qui est choisi ; sinon ceux qui sont nommés dans la demande, sans ceux qu'elle écarte (« un rhum, sans whisky ») ni un fût ou une finition.
- **Carte bornée** : les types en jeu limitent aussi les bouteilles envoyées à l'IA, acceptées d'elle et proposées sans elle.
- **Assez d'avis** : trois références appréciées ou moins appréciées, chez l'invité comme chez l'hôte. En dessous, le profil général sert d'indication et l'écran le dit ; rien n'est supposé pour ce type.
- **Plusieurs types** : chaque bouteille est jugée avec le goût pour son type, jamais avec celui d'un autre.
- **Corrections** de l'invité : valables pour tous les types. Un critère réglé pour la demande passe avant tout profil.
- **Un seul calcul** : `GuestTasteProfile::levels` pour la carte, l'IA de la carte et les parcours ; `TasteProfile::forAdvice` et `SommelierReading::forTypes` pour les hôtes, au même seuil.
- **IA de la carte** : pour un seul type, ses niveaux et leur portée. Pour plusieurs, les niveaux ne partent pas : chaque bouteille porte seulement « proche », « moyen » ou « éloigné ». Mêmes accords qu'avant (0081), un seul appel.
- **Suggestion de l'hôte** : avec ou sans IA, les goûts de chaque type cité restent séparés ; pour un type trop peu évalué, le profil général part comme simple indice, étiqueté pour ce type seul.
- **Analyse d'une offre** : inchangée, elle suivait déjà ce principe.
- **Parcours selon les profils** : seulement les profils partagés, sans souvenir privé ; une moyenne par type, sans nommer personne. Les profils restent hors de l'IA (0065) : quand l'hôte demande d'en tenir compte et qu'il y en a, le parcours est composé ici, sans appel.
