# 0037 — Actions qualité : compléter, vérifier, améliorer (lot 6g)

Date : 26.12.2026. Statut : proposé, soumis à la revue ChatGPT.

## Contexte

Le CDC v0.17 (§4.2) et le mandat du 26.12 (point 7) demandent trois actions d'enrichissement distinctes : compléter, vérifier et améliorer. Chacune doit pouvoir être individuelle ou groupée, avec une estimation préalable du coût et la validation des modifications. Le contrôle qualité par règles (décision 0032) existe déjà. Il signale sans rien corriger. Le moteur réel reste verrouillé (décision 0030), et les plafonds s'appliquent par usage (décision 0035).

## Décision

1. **Trois nouveaux types de demande** : `completer`, `verifier` et `ameliorer` (`App\Quality\QualityActions`), ajoutés à `AiJob::KINDS`. Ils relèvent de l'usage « enrichissement » et ne peuvent donc échapper à aucun plafond.
2. **Actions conseillées** : le rapport qualité propose pour chaque fiche les actions qui correspondent à ses alertes.
   - Compléter : identité incomplète, description absente, profil absent.
   - Vérifier : identité non vérifiée ni sourcée, aucune source.
   - Améliorer : anecdote non validée.
   - Les alertes sur les visuels et les doublons ne relèvent pas de ces actions : elles restent traitées par l'harmonisation et la fiche.
3. **Deux temps** :
   - `POST /gestion/api/ia/qualite/estimation` ne fait que lire. Il n'appelle aucun moteur et ne crée aucune demande. Il renvoie :
     - le nombre de demandes ;
     - le coût estimé par fiche et au total ;
     - le budget restant, global et par usage ;
     - les avertissements : moteur verrouillé, plafond par demande, budget restant ou limite du jour dépassés ;
     - les fiches écartées, par exemple parce qu'une demande est déjà en file.
   - `POST /gestion/api/ia/qualite/demandes` prépare les demandes, au plus 100 fiches à la fois, seulement pour le total que Lionel a vu (`estimate_chf`). Si le coût a changé, il répond 409 avec la nouvelle estimation et ne crée rien. Les fiches archivées et les brouillons simulés sont exclus. Une seule demande reste ouverte par fiche et par action.
4. **Envoi inchangé** : les demandes restent « en attente ». L'envoi se fait toujours par « Lancer l'envoi » (Paramètres › IA), avec le verrou du moteur, l'arrêt dur aux plafonds et la limite du jour. Chaque proposition reste à valider individuellement ou en série, sans écraser un champ vérifié par Lionel.
5. **Moteurs** :
   - Le moteur simulé répond aux actions qualité par des propositions textuelles fictives, sans identité ni visuel.
   - Le moteur API, encore verrouillé, refuse ces types (seule la lecture d'étiquette est implémentée). Le prompt de chaque action sera défini au lot Activation.

## Conséquences

- Aucune dépense, aucune activation : avec le moteur simulé, l'estimation affiche 0 CHF sans facturation.
- La vue synthétique facultative de la collection reste la page Statistiques existante. Aucun nouvel écran n’est ajouté.
