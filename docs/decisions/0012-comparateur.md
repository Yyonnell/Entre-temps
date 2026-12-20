# 0012 — Comparateur (sous-lot 1b-C)

**Statut :** proposé (revue ChatGPT, validation de Lionel)

1. **2 à 4 références**, uniquement celles de la carte (une bouteille terminée ou retirée sort de la comparaison au prochain rafraîchissement).
2. **Entrées** : bouton « Comparer » de la carte (mode sélection, cases sur les vignettes, bandeau de 4 emplacements), bouton « Comparer » de la fiche (la fiche devient la première référence), sélection groupée de la collection de Lionel.
3. **Dans le comparateur** : ajouter, remplacer, retirer ; « Voir la fiche » puis « Retour à la comparaison » ; quitter ramène à la fiche ou à la carte. La sélection est gardée le temps de l'onglet (`sessionStorage`, identifiants seulement), effacée à l'expiration de l'accès.
4. **Contenu** : synthèse « En un coup d'œil » (écarts d'au moins deux niveaux, arômes communs), profil gustatif (0 = absent, « Non renseigné » si inconnu, jamais confondus), arômes, nez, bouche, finale, origine, degré, âge, catégorie ; notes et commentaires de Lionel seulement si les réglages de la carte les montrent. Filtre « Différences seulement ».
5. **Suggestions** au profil proche, calculées localement (axes connus des deux côtés, mots-clés et familles partagés), jamais déjà sélectionnées.
6. **Téléphone** : trois colonnes tiennent sans défilement sur 390 px ; à quatre, le tableau défile horizontalement, l'en-tête des références reste visible et les textes communs restent dans l'écran. Pas de défilement horizontal de la page.

## Corrections après revue ChatGPT

7. **Révocation** : sélection, mode sélection, comparaison, fiche et demande en attente sont remis à zéro ; la clé `sessionStorage` est supprimée. À chaque rafraîchissement, les références retirées de la carte sont purgées de la sélection gardée.
8. **Cinquième référence depuis une fiche** : jamais de remplacement silencieux. La comparaison s'ouvre avec ses quatre références et demande laquelle remplacer, ou de garder la comparaison actuelle.
9. **Collection** : la comparaison reste ouverte derrière une fiche (« ← Retour à la comparaison ») et après une modification (valeurs relues). Toute référence comparée, y compris ajoutée ou remplacée, est lue par la gestion (`card` de `AdminBottleResource`) ; la réserve de la carte ne sert qu'au choix.
10. **« Différences seulement »** masque aussi les textes identiques (nez, bouche, finale, origine, commentaires ; casse, accents et espaces ignorés) et les mots-clés identiques quel que soit leur ordre. Une valeur face à « Non renseigné » reste une différence pour les textes ; pour les axes, seul un écart documenté compte (inchangé).
11. **Intensités estimées** : astérisque et mention « Estimation non confirmée par une source », comme sur la fiche.
