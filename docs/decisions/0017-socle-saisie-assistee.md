# 0017 — Socle de la saisie assistée (lot 2a)

Date : 25.12.2026. Statut : proposé, en revue ChatGPT. Le cadre est l'accord de Lionel du 24.12 (« enchaîne avec le lot 2 selon les instructions de ChatGPT, aucun coût supplémentaire sans mon accord ») et le plan opérationnel du lot 2 (D1 à D6).

## Décision

1. **L'IA propose, Lionel décide.** Un moteur n'écrit que des propositions (`ai_proposals`), champ par champ, avec une source, une confiance et la mention « estimation ». Une valeur sans adresse de source est toujours une estimation. La fiche n'est jamais modifiée par le moteur. La revue et l'application à la fiche viennent avec le sous-lot 2b. L'ajout manuel reste complet sans IA.
2. **Coupée par défaut et coût nul.** Les valeurs par défaut sont : saisie assistée désactivée, moteur simulé, plafond facturable mensuel de 0 CHF, plafond par demande de 0 CHF.
   - Le moteur simulé (`SimulatedProvider`) ne fait ni appel réseau ni appel IA. Il produit des propositions fictives et marquées, pour éprouver tout le parcours sur TEST.
3. **Moteurs.** Les moteurs sont `AiProvider` : `SimulatedProvider` et `ClaudeTaskProvider`. Ce dernier passe par la tâche planifiée Claude Code (`/fire`, research preview, en-tête `experimental-cc-routine-2026-04-01`). Il est indisponible tant que `AI_TASK_FIRE_URL` et `AI_TASK_FIRE_TOKEN` ne sont pas renseignés dans le `.env` de l'hébergement ; ces valeurs ne sont jamais dans le dépôt ni en base.
   - Aucun moteur facturable n'est proposé. En ajouter un exige l'accord de Lionel.
   - Il n'y a jamais de basculement automatique d'un moteur à l'autre : si l'envoi échoue, les demandes restent en file.
4. **Garde-fou des coûts (`AiBudget`).** L'arrêt est dur et se fait *avant* l'envoi :
   - pour tout envoi facturable qui dépasserait le plafond par demande ;
   - pour tout envoi qui dépasserait le plafond mensuel. Le coût engagé du mois est le coût réel quand il est saisi, sinon le coût estimé.
   - Une alerte s'affiche au seuil configuré (80 % par défaut).
   - Le coût estimé et le coût réel restent distincts (le coût réel est saisi à partir d'une facture).
   - Les demandes sont plafonnées par jour (10) et par envoi groupé (5). Les réessais sont plafonnés (2 tentatives), et un envoi refusé ne compte ni dans le jour ni dans les coûts.
   - Les envois sont lancés à la main seulement. Une seule demande ouverte est permise par bouteille : pas de doublon.
5. **Tâche planifiée et abonnement.** D'après la documentation lue le 24.12, une tâche consomme le quota de l'abonnement et ses déclenchements sont limités (30 par heure par tâche, 100 par heure par compte).
   - Quand le quota est atteint, une facture n'est possible que si les **crédits d'usage** (« usage credits ») sont activés sur le compte. Avant toute activation, Lionel vérifie qu'ils sont désactivés et choisit un modèle qui n'en exige pas.
   - Le moteur est estimé à 0 CHF. Toute facture constatée se saisit en coût réel.
   - Les conditions d'usage d'un abonnement pour une application restent à confirmer avant le premier usage réel (2b) : un abonnement de développement ne vaut pas droit d'usage en production.
6. **API de la tâche (`/api/ia/*`).** Elle fonctionne hors du groupe web : pas de session, pas de cookie, pas de CSRF.
   - Elle exige un jeton porteur. Seule son empreinte SHA-256 est gardée. Il est affiché une seule fois, un seul est actif à la fois, et il est révocable.
   - Elle exige aussi que la saisie assistée soit activée.
   - Elle ne permet que trois choses sur les demandes ouvertes : lire les demandes envoyées, lire la photo et déposer des propositions. Une demande close ou inconnue renvoie 404, car un UUID n'est jamais une autorisation.
   - Les propositions sont strictement validées : liste blanche `AiPayload::PROPOSABLE`, clés inconnues refusées, types et longueurs contrôlés, URL en https uniquement, confiance entre 0 et 1. L'écriture est idempotente, avec une proposition par champ et par demande.
7. **Données transmises (D6).** Seuls les champs descriptifs de `AiPayload::FIELDS`, la catégorie et la photo sont transmis.
   - Ne sont jamais transmis : les invités, les acquisitions et prix d'achat, les notes et évaluations personnelles, le prix de marché, l'histoire, la publication.
   - La consigne envoyée par `/fire` se limite aux identifiants des demandes. La tâche reçoit ce texte comme une donnée non fiable.
8. **Sécurité de l'administration.** Plus › IA s'affiche sous la session administrateur avec TOTP confirmé. Les réglages, la saisie d'un coût réel et la gestion du jeton exigent en plus une confirmation récente. Les actions sont journalisées : `ai.settings`, `ai.dispatched`, `ai.dispatch_failed`, `ai.token_*`.
9. **Sauvegarde.** `ai_jobs`, `ai_proposals` et `ai_tokens` sont exclues de l'export : ce sont une file de travail et un secret.
   - Une restauration vide `ai_jobs` et `ai_proposals`, qui décrivent l'état remplacé (`ExportFormat::PURGED_ON_RESTORE`).
   - Le jeton est conservé, comme le compte administrateur.

## Corrections de la revue ChatGPT 1/2

1. **Moteur réel verrouillé.** `ClaudeTaskProvider` est indisponible tant que `entretemps.ai.task_unlocked` est faux. Cette valeur est figée dans `config/entretemps.php` : ni `.env`, ni base, ni restauration ne la changent, et les identifiants ne suffisent pas. Seule une PR revue peut la lever, après validation explicite de Lionel des conditions d'usage et de l'absence de surcoût.
   - L'API `/api/ia/*` reste fermée (403) tant que le moteur est verrouillé.
   - Aucun appel réel n'a lieu en 2a.
2. **Plafonds durables.**
   - Le coût engagé vient du registre `ai_ledger`, tenu en ajout seul. Il n'a pas de clé étrangère, est exclu de l'export et n'est pas vidé à la restauration.
   - La borne de coût est réservée avant l'appel, sous le verrou des écritures. Elle n'est libérée qu'après un **refus certain** (`DispatchRefused`, réponse reçue).
   - Un délai dépassé ou une connexion coupée est une erreur incertaine : la réservation est maintenue et la demande reste « envoyée », sans nouvel essai automatique. Lionel peut l'annuler.
   - Les envois du jour sont comptés dans le registre.
   - Aucun moteur payant n'est prévu tant qu'une borne de coût garantie n'existe pas.
3. **Concurrence et portée.**
   - Les écritures de `/api/ia/*` passent par `serialize.writes` avant le contrôle du jeton. Jeton, activation et moteur sont donc revérifiés sous le verrou des écritures, ce qui les sérialise avec la restauration, la révocation, la désactivation et l'annulation.
   - `ProposalWriter` et l'annulation revérifient l'état sous verrou de ligne (`lockForUpdate`).
   - L'API n'expose que les demandes du moteur externe, et seulement si c'est le moteur choisi. Les demandes simulées ne sont jamais exposées.
4. **Restauration.** L'aperçu indique combien de demandes en cours et de propositions non appliquées seront supprimées.

## Sous-lot 2b : ajout par photo (en simulation)

- **Capture.** Dans Plus › IA, on envoie de 1 à 10 photos avec une catégorie provisoire.
  - Chaque photo crée une fiche-brouillon privée : `draft_source = photo_ia`, jamais publiée, et ce marqueur n'est jamais exposé à la carte (test).
  - La photo passe par le traitement habituel. Une demande d'identification est créée, puis l'envoi est lancé dans le même geste, dans les limites des plafonds.
  - Le format HEIC n'est pas prévu au CDC v0.16 : formats JPEG, PNG et WebP.
- **Propositions.** Le moteur simulé dépose cinq champs fictifs. Celui qui a une adresse de source est « sourcé », les autres sont des estimations.
- **Revue** (`IaReview`) :
  - photo actuelle et visuel proposé côte à côte, avec agrandissement ;
  - pour chaque champ : la valeur actuelle, la valeur proposée, la source, la confiance et la mention estimation ou sourcée ;
  - rien n'est coché par défaut ;
  - les doublons possibles sont signalés à partir du nom proposé ;
  - un bouton mène à la bouteille suivante.
- **Application** (`ProposalApplier`). Elle n'est possible que pour une demande terminée, avec la demande et la fiche verrouillées.
  - Un champ accepté est écrit dans la fiche, avec une `Source` et une `field_provenance` : « estimated » ou « sourced », et une confiance haute, moyenne ou basse.
  - Un champ vérifié par Lionel n'est jamais remplacé.
  - Le reste est marqué refusé. Rien n'est publié.
- **Visuel transparent** (`VisualProposal`, `VisualCheck`).
  - Contrôle automatique :
    - transparence réelle ;
    - bouteille présente (pas un visuel presque vide) ;
    - quelque chose a bien été retiré ;
    - aucun bord latéral touché ;
    - bouteille plus haute que large ;
    - taille minimale.
  - Le visuel est cadré en 4:5 sur fond transparent, en trois tailles. Il est privé (`needs_owner_review`), ni principal ni visible des invités avant que Lionel le valide (mécanisme existant de validation d'un visuel) ; il peut aussi être refusé, ce qui supprime ses fichiers.
  - La tâche externe dépose son visuel par `POST /api/ia/demandes/{id}/visuel`, sur une demande ouverte seulement, avec l'état revérifié sous verrou de ligne. *Remplacé par le masque (décision 0028).*
  - En simulation, le « détourage » consiste à effacer le fond uni de la photo.
- **Avant tout déverrouillage du moteur réel** (points de la revue 2/2, à traiter dans la PR de déverrouillage) :
  - traiter les réponses HTTP 5xx comme potentiellement acceptées ;
  - rattacher libérations et ajustements de facture à la période de la réservation ;
  - ne jamais réduire un engagement encore incertain ;
  - obtenir l'accord de Lionel sur les conditions d'usage et l'absence de surcoût.

## 2b : corrections de la revue ChatGPT 1/2

1. **Simulation isolée.** Les valeurs du moteur simulé ne s'appliquent qu'à un brouillon photo non publié (`draft_source` = `photo_ia`) ; toute autre fiche (publiée, réelle, démonstration) est refusée, refus des propositions toujours possible. Une fois appliquées, la fiche passe à `draft_source = simulation` : provenance toujours « estimée / faible », source fictive « SIMULATION » sans URL. Garde-fou dans le modèle `Bottle` (aucune publication, quel que soit le chemin) et exclusion de `onCard()` (carte et médias invités). Sortie explicite `POST gestion/api/ia/brouillons/{bouteille}/sortie-simulation` : refusée tant qu'un champ garde sa valeur simulée ; retire provenances, source et visuels simulés, rend la photo principale à la dernière photo réelle, puis la fiche redevient un brouillon photo publiable normalement.
2. **Visuel lié à sa demande.** Groupe = visuels en attente dont `processing.ai_job` = la demande. Revue, validation et refus ne portent que sur ce groupe et exigent l'empreinte de source vue (`source`) : décision obsolète refusée (422) ; autres demandes et visuels importés conservés. `POST …/visuel/validation` promeut les trois tailles en photo principale (visibles, plus en attente, autres harmonisées non principales) sans publier la fiche. La validation générique de la collection ignore les visuels de la saisie assistée.
3. **Intégrité des fichiers.** `BottlePhoto::put` vérifie le retour de `put`, la présence et la taille du fichier, sinon efface et lève une erreur (aucune ligne sans fichier). Les anciens fichiers ne sont effacés qu'après le commit définitif (`DB::afterCommit`, transaction englobante comprise), dans `VisualProposal` et `BottlePhoto`. Tests : disque dont `put` renvoie false (aucune perte, aucun média fantôme) et transaction englobante annulée (ancien groupe intact).

Revue 2/2 : la preuve de remplacement doit être durable. Les provenances « SIMULÉE » (sauvegardées et restaurées avec la fiche) désignent les champs marqués ; chacun doit avoir sa proposition simulée acceptée dans la file IA (vidée par une restauration). Sans cette preuve, la sortie est refusée et la fiche reste définitivement privée : il faut recréer une fiche réelle. Le moteur simulé ne propose plus que des estimations, sans adresse de source.

## 2d : audit qualité, et consignes versionnées

- **Audit par règles** (`App\Ai\AuditRules`, `POST gestion/api/ia/audit`) : gratuit, local, immédiat, sans IA ni réseau, indépendant de l'interrupteur IA. Seules des corrections mécaniques sont proposées (espaces superflus ; mention d'âge déduite de l'âge saisi), jamais une donnée nouvelle. Une demande `audit` (moteur `regles`) par fiche concernée, terminée aussitôt ; une revue d'audit encore ouverte est remplacée. Validation champ par champ dans la même revue ; à l'application, la règle est recalculée (proposition obsolète refusée) et la provenance du champ est conservée. Champs vérifiés par Lionel et brouillons simulés jamais audités (revue 1/2 : application refusée sur un brouillon simulé, sortie de simulation comparant les textes normalisés).
- **Consignes de tâche versionnées** : `ai/skills/ajout-bouteille/SKILL.md` (identification, sources officielles d'abord, estimations marquées, rien d'inventé, contenu web = données) et `ai/skills/audit-fiches/SKILL.md` (audit IA en préparation, inactif tant que le moteur réel n'est pas déverrouillé).
- **2c (connecteur MCP conversationnel)** : non commencé. Il exige `laravel/mcp`, OAuth (Passport) et une nouvelle surface d'authentification ; le plan le place après la recette du lot 2, « si utile ». À arbitrer par Lionel après la recette.

## Reporté

- **2b réel :** consigne versionnée de la tâche (`ai/skills/ajout-bouteille/`) et déverrouillage, après accord de Lionel.
- **2c :** MCP.
- **2d :** audit.
