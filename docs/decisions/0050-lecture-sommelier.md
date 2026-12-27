# 0050 — Lecture « sommelier » prudente et contexte minimisé (lot 9C)

Date : 27.12.2026. Statut : proposé, en revue ChatGPT. Mandat lot 9 (issue 26, commentaire 8121582957, volet 9C).

## Décision

1. **Données exploitées**, pour l'hôte connecté seul (`CurrentHost`, jamais de profil commun aux deux hôtes) : conclusions établies du profil (`TasteProfile` : axes, familles, impressions de l'évaluation rapide), mots-clés des fiches appréciées ou moins appréciées, mots de dégustation récurrents de ses commentaires, favoris, intentions de racheter, retours « juste / à corriger ».
2. **Prudence** : aucune conclusion sous 3 bouteilles nettement appréciées ou moins appréciées ; un mot-clé ou un mot de commentaire ne compte que s'il revient sur au moins 2 bouteilles d'un seul côté ; chaque phrase porte sa fiabilité (« nettement », « plutôt », « peut-être ») ; une conclusion marquée « à corriger » est écartée et dite écartée, une conclusion « juste » est marquée confirmée. Posséder n'est pas apprécier.
3. **Contexte minimisé** (`App\Advice\SommelierReading::context`) : ce que le futur moteur recevrait, consultable par l'hôte (« Données qui seraient transmises au moteur »). Ni nom d'hôte ou d'invité, ni identifiant, ni prix, ni texte libre de commentaire (seuls des mots de dégustation d'un vocabulaire fixe en sont extraits, côté serveur).
4. **Lecture** (`GET /gestion/api/conseils/lecture`, 60/min, catégorie et sous-catégorie facultatives et contrôlées) : moteur simulé déterministe, annoncé comme tel, sans IA, sans envoi ni écriture. Le moteur réel (non activé) recevra le même contexte et devra respecter les mêmes règles.

## Sécurité

Route de gestion (administrateur avec TOTP confirmé) ; aucune donnée ajoutée à la carte ; aucune migration.

## Compléments après la revue ChatGPT 1/2

- **Retour lié au sens jugé** : la clé d'une conclusion porte son sens (`famille:fruite:liked`, `axe:fume:disliked`). Après une inversion de tendance, l'ancien verdict ne confirme ni ne masque la conclusion inverse ; un retour antérieur sans sens reste sans effet.
- **Lecture liée au filtre** : changer de profil (global, catégorie, sous-catégorie) efface la lecture, et une réponse arrivée après le changement n'est pas affichée.
- **Avant toute activation réelle** : revoir la minimisation des noms de fiches et des libellés de mots-clés saisis librement (ils peuvent contenir un détail personnel), avec la PR d'activation.
