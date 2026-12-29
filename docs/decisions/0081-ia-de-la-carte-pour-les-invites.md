# 0081 — IA de la carte pour les invités

Statut : acceptée par Lionel le 29.12 (« les invités peuvent aussi utiliser l'IA » ; « on peut envoyer les goûts, sans le nom et l'email »). TEST seulement, fermée par défaut. Remplace « jamais les données des invités » (0065, 0070, 0075) pour la seule carte.

- **Avec ou sans IA** : les suggestions locales s'affichent toujours d'abord ; « Demander au sommelier IA » est un geste en plus, absent quand l'IA est fermée ou le budget atteint.
- **Ouverture** : interrupteur séparé dans « IA et budget », avec accord exprès d'un hôte dont l'IA est allumée. Environnements figés (`guests_environments`). Fermée dès qu'un hôte la coupe, ou que plus aucun hôte n'a l'IA allumée.
- **Envoyé** : envie écrite, type, intensités choisies ; niveaux de goût par axe et approche, seulement si l'invité se sert de son profil et le partage avec ses hôtes (la page n'envoie qu'un signe : le serveur relit le carnet ouvert et son accord à chaque demande) ; carte publique avec des repères temporaires.
- **Jamais envoyé** : nom, e-mail, identifiant, avis, commentaires, dates, historique, bouteilles goûtées. Adresses, liens, numéros, prénoms connus de Mon carnet (toute casse, accents et formes Unicode ; un prénom qui est aussi un mot courant, comme « rose », reste s'il est écrit en minuscules) et noms de qui se présente sont retirés du texte. Un texte libre ne peut pas être garanti sans nom ; l'accord de l'hôte le dit.
- **Pas d'avis aux invités**, ni à côté du bouton ni dans Confidentialité : choix de Lionel du 29.12. Aucun texte existant de la carte n'affirme que ces données restent dans l'application.
- **Coûts** : même plafond mensuel ; au plus CHF 1 pour la carte par défaut ; quotas par session et par jour. Les demandes des invités n'entament pas le nombre quotidien des hôtes, et inversement : un hôte qui a allumé l'IA demande sur la carte au titre de « Mon sommelier ».
- Le motif d'un repli n'est montré qu'à un hôte.
