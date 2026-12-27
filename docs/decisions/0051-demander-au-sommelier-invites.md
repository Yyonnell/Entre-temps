# 0051 — « Demander au sommelier » pour les invités (lot 9D)

Date : 27.12.2026. Statut : proposé, en revue ChatGPT. Mandat lot 9 (issue 26, commentaire 8121582957, volet 9D).

## Décision

1. **Parcours** : dans « Me conseiller », sous les suggestions locales (inchangées), « Demander au sommelier » reçoit une envie en langage naturel et répond par trois références au plus, chacune avec ses raisons, que l'invité ouvre d'un geste. Sans compte : la session de carte suffit.
2. **Limité à la carte autorisée** : les candidats sont les références de la carte (disponibles et publiées), vues à travers `PublicBottleResource` sans aucune donnée d'hôte (ni note, ni commentaire, ni favori), réduites à nom, type, sous-catégorie, pays, région, caractère, mots-clés, familles et axes. Les références d'une dégustation en cours sont écartées ; pendant une dégustation à l'aveugle, le parcours est suspendu (409) sans rien dévoiler.
3. **Minimisation** : le texte est limité à 300 caractères ; adresses e-mail, numéros et liens sont retirés avant tout traitement ; le texte n'est ni conservé ni journalisé. L'invité est prévenu.
4. **Réponse validée** : toute sortie de moteur (simulé aujourd'hui, réel demain) est filtrée côté serveur : seules des références candidates, sans doublon, trois au plus, raisons courtes en texte brut. Le texte de l'invité n'est que donnée : une consigne qu'il contiendrait n'élargit jamais les candidats.
5. **Anti-abus** : 6 demandes par minute, 10 par session de carte et par jour, 100 par jour pour toute la carte (réglables par `.env`). Au-delà, l'invité est renvoyé vers « Me conseiller ».
6. **Désactivé par défaut** (`GUEST_AI_ADVISOR=false` : route 404, rien d'affiché). Moteur simulé déterministe tant que l'IA réelle n'est pas activée ; l'activation réelle (fournisseur, plafond « invités » du budget IA, coût) reste une décision distincte de Lionel.

## Complément (revue 1/2)

- **Exclusions explicites** : « sans », « pas (de) », « aucun », « éviter », « ni », « non », « hors » écartent le mot suivant. Une notion exclue n’est jamais comptée comme envie ni donnée comme raison. Une référence est écartée si la notion figure dans ses termes (nom, type, sous-catégorie, caractère, mots-clés, familles), si l’axe correspondant vaut 2 ou plus ou est inconnu, et, pour « tourbe », si un whisky n’est pas connu « non tourbé ». Dans le doute, le sommelier s’abstient. La réponse indique les exclusions retenues (`excluded`).
- **Quotas atomiques** : vérification et réservation des deux quotas (session et carte) sous un même verrou de cache ; la dernière place n’est donnée qu’une fois, y compris entre deux sessions. Verrou indisponible au-delà de 3 s : 503, rien n’est consommé.
