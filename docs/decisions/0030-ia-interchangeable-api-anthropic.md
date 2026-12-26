# 0030 — Moteurs IA interchangeables et lecture d'étiquette par l'API Anthropic (lot 2g)

Date : 26.12.2026. Statut : proposé, en revue ChatGPT. Le nouveau moteur **reste verrouillé** (`api_unlocked = false`) : aucun appel réel, aucune clé, aucune dépense.

## Contexte

Lionel veut que L'Entre-Temps reste utilisable sans dépendre de son abonnement Claude, et pouvoir brancher plus tard une méthode officiellement autorisée par Anthropic. La voie documentée pour qu'une application appelle Claude est l'**API Claude** avec une clé de la Console, facturée à l'usage. Elle est distincte de l'abonnement Claude Pro et de ses conditions d'usage. La tâche Claude Code (abonnement, décision 0017) reste en attente de la réponse du support d'Anthropic.

## Décision

1. **Registre des moteurs** (`App\Ai\AiProviders`).
   - Un seul endroit déclare les moteurs (simulé, tâche Claude Code, API Anthropic), les construit et les décrit : nom, libellé, facturable, raison d'indisponibilité.
   - `AiDispatcher` choisit le moteur par le registre. `AiSettings::PROVIDERS` est égal à la liste du registre (test).
   - Plus › IA liste tous les moteurs avec leur état. Le moteur par défaut reste le simulé ; il n'y a aucun basculement automatique.
   - Ajouter un moteur revient à écrire une classe `AiProvider` et une ligne du registre. La file, les plafonds, le registre des coûts et la revue champ par champ ne changent pas.
2. **Moteur « API Anthropic »** (`AnthropicApiProvider`, nom `api_anthropic`), verrouillé.
   - Le verrou `entretemps.ai.api_unlocked` est **figé à false** dans `config/entretemps.php`, comme `task_unlocked` : pas de variable d'environnement, ni de base, ni de restauration. Un test vérifie le texte de la configuration.
   - La clé serait lue dans `AI_ANTHROPIC_API_KEY` et passée explicitement au client. Ce n'est jamais `ANTHROPIC_API_KEY` ni un profil local, que d'autres outils (dont Claude Code) liraient et factureraient.
   - Le moteur est facturable. `AiBudget` l'arrête donc avant tout envoi au-delà des plafonds, qui valent 0 CHF par défaut (test : déverrouillé mais plafond nul, aucun appel).
   - Le client est le **SDK PHP officiel** `anthropic-ai/sdk` (Apache-2.0), derrière l'interface `MessagesClient` : les tests n'appellent jamais le réseau. Le délai est de 90 s, sans **aucun réessai automatique**, car un réessai après une issue incertaine pourrait être facturé deux fois.
   - Le classement des erreurs est celui de la décision 0028. Un 4xx (sauf 408) est un refus certain : la réservation est libérée et la demande retourne en file. Un 5xx, un 408 ou une connexion coupée est une issue incertaine : la réservation reste engagée et la demande reste « envoyée ».
   - Les demandes sont traitées une à une. Une demande déjà close par le moteur garde son issue si une suivante échoue : `AiDispatcher` ne surcharge plus que les demandes encore ouvertes.
3. **Lecture d'étiquette** (`App\Ai\Label`).
   - `LabelRequest` construit la demande :
     - modèle `claude-opus-5-5`, effort `low` (extraction courte), sortie plafonnée à 4 000 jetons ;
     - photo réduite à 1 568 px de côté long, en JPEG, après le décodage borné de `BottlePhoto` ;
     - fiche limitée à la liste blanche `AiPayload` ;
     - **sortie structurée stricte** (`json_schema`, `additionalProperties: false`).
   - Les seuls champs demandés sont ceux qu'une étiquette montre : nom, marque, expression, producteur, distillerie, embouteilleur, pays, région, âge, millésime, année d'embouteillage, édition, lot, fût, degré, contenance. Aucune description, aucune note de dégustation, aucun prix.
   - En cas de refus de politique, le serveur réessaie une fois sur `claude-opus-4-8` (paramètre `fallbacks`, en-tête `server-side-fallback-2026-07-01`). Ce repli est compté dans la borne de coût.
   - `LabelResponse` lit la réponse sans rien croire sur parole :
     - un champ hors liste est ignoré ;
     - les nombres sont normalisés (« 46 % vol. », « 70 cl », « 0,7 l », « 12 ans »), puis bornés ;
     - les caractères de contrôle et les textes trop longs sont refusés ;
     - un doublon est réduit à la valeur la plus sûre ;
     - une valeur **déduite** (`seen_on_label = false`) a une confiance plafonnée à 0,5 et un libellé distinct.
   - Toutes les propositions restent des estimations, que Lionel valide champ par champ par `ProposalWriter` puis `IaReview`, sans changement.
   - Un refus du modèle, une réponse tronquée ou une étiquette illisible clôt la demande en échec, sans proposition.
   - Le moteur simulé passe désormais par le même `LabelResponse`, avec le libellé « Moteur simulé » imposé. La recette TEST éprouve donc l'analyseur.
4. **Coûts.**
   - La borne par demande est calculée à la hausse : 6 000 jetons d'entrée et 4 000 de sortie, au tarif le plus cher connu (repli, 5/25 USD par million de jetons), sur deux tentatives, avec un change figé à 1 CHF par USD. Elle vaut **0,26 CHF**.
   - Le coût mesuré d'après les jetons est enregistré sur la demande, à titre indicatif.
   - La réservation n'est relevée que si le coût mesuré la dépasse. Elle n'est jamais abaissée sans facture (décision 0028).

## Pour l'activation (décision distincte de Lionel)

- Lionel crée un compte sur la Console Anthropic. Ce compte est facturé à l'usage et distinct de l'abonnement. Lionel fixe une limite de dépense dans la Console et une clé réservée à l'hébergement TEST.
- Une PR revue lève `api_unlocked`. Lionel fixe ensuite les plafonds dans Plus › IA.
- Reprendre les points de la revue 2/2 de la PR 41 :
  - validation stricte du PNG du masque ;
  - mémoire du chemin réel (aujourd'hui borné par `BottlePhoto::MAX_PIXELS` et la réduction à 1 568 px) ;
  - confirmation de la facture dans l'interface.
- L'appel synchrone dure jusqu'à 90 s par demande, sous le verrou des écritures. À l'activation, envoyer une bouteille par lot (`batch_size = 1`) ou passer l'envoi en tâche WebCron.
- Le détourage reste local (décision 0029). Il n'utilise jamais l'API.

## Hors champ

- Aucun appel réel, aucune clé, aucun compte créé.
- La tâche Claude Code reste telle quelle, verrouillée, en attente de la réponse du support.
