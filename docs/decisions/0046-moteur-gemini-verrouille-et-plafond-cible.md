# 0046 — Moteur « API Gemini » verrouillé et plafond cible de 5 CHF (lot 9A)

Date : 27.12.2026. Statut : proposé, en revue ChatGPT. Le moteur **reste verrouillé** (`gemini_unlocked = false`) : aucun appel réel, aucune clé, aucune dépense.

## Contexte

Arbitrage de Lionel du 27.12 : préparer Gemini en premier, facturé à l'usage, avec un plafond cible de 5 CHF par mois, le moteur restant remplaçable. L'activation et toute dépense demandent un accord distinct. Le registre des moteurs (décision 0030) permet d'ajouter un moteur sans toucher à la file, aux plafonds, au registre des coûts ni à la revue champ par champ.

## Décision

1. **Moteur `api_gemini`** (`App\Ai\GeminiApiProvider`), inscrit au registre entre la tâche Claude Code et l'API Anthropic.
   - Verrou `entretemps.ai.gemini_unlocked` **figé à false** dans `config/entretemps.php` (ni variable d'environnement, ni base, ni restauration) ; un test vérifie le texte.
   - Clé lue dans `AI_GEMINI_API_KEY`, passée explicitement au client, envoyée dans l'en-tête `x-goog-api-key` et jamais dans l'URL (test).
   - Client HTTP minimal (`HttpGeminiClient`, point `generateContent` de l'API Generative Language) derrière l'interface `GeminiClient` : les tests n'appellent jamais le réseau. Délai 90 s, **aucun réessai**.
   - Classement des erreurs identique à la décision 0030 : 4xx sauf 408 = refus certain (réservation libérée, demande remise en file) ; 5xx, 408, coupure = issue incertaine (réservation engagée).
   - Fin de réponse : `STOP` → terminée, `MAX_TOKENS` → tronquée, motifs de sécurité ou blocage de la demande → refusée ; tout autre motif est inattendu. Aucune proposition n'est créée hors d'une fin normale.
2. **Lecture d'étiquette** : même consigne, même schéma JSON strict, même photo réduite (`TaskPhoto::jpeg`, partagée avec l'API Anthropic) et même liste blanche `AiPayload` que la décision 0030. La validation et la provenance des propositions sont partagées : toute proposition reste une estimation à relire.
3. **Borne de coût** : tarif le plus élevé de la grille connue appliqué à 6 000 jetons d'entrée et à la sortie maximale (réponse + réflexion), converti en CHF puis majoré d'une marge d'au moins 1,2 (`cost_margin`, 1,25 par défaut), arrondi au centime supérieur. Un modèle inconnu est facturé au tarif le plus élevé. La grille provient de la page publique des tarifs Google et **doit être revérifiée avant toute activation**.
4. **Plafonds par défaut** : plafond mensuel cible 5 CHF, **plafond par demande 0 CHF** (aucun envoi facturable possible tant que Lionel n'a pas activé), plafond de l'usage « invités » 1 CHF (les hôtes passent en priorité). Alerte à 80 % ; à 100 %, arrêt avant tout envoi. Plus › IA affiche le reste du mois et l'état « plafond atteint ».

## Avant une activation (hors de ce lot, accord distinct de Lionel)

- Recette détaillée : `docs/recette-activation-gemini.md`.
- Clé d'un projet Google **facturé** : l'offre gratuite autorise Google à utiliser les contenus pour améliorer ses produits.
- Saisie de la clé hors dépôt par Lionel ; levée du verrou par une PR dédiée ; essai sur TEST avec des photos fictives ; arrêt immédiat possible en remettant le moteur simulé.
