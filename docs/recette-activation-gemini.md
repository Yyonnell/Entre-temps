# Recette d'activation de Gemini sur TEST (préparée le 28.12.2026, à ne pas exécuter)

État actuel : verrou `gemini_unlocked = false` figé dans le code, plafond par demande à 0 CHF, aucune clé. Aucun appel réel n'est possible. Chaque étape ci-dessous demande l'accord écrit de Lionel. Cadre : décisions 0046 et 0030.

## 1. Ce que l'accord doit préciser
- Moteur Gemini, sur TEST seulement, usage « lecture d'étiquette » seulement, photos fictives.
- Plafond : 5 CHF par mois dans l'application.
- Achat unique de crédits prépayés chez Google : 5 USD au minimum d'après la page de facturation. C'est la seule dépense, à faire par Lionel.

## 2. Garde-fous, du plus sûr au moins immédiat
| Garde-fou | Où | Valeur |
|---|---|---|
| Verrou du moteur | code, PR dédiée | fermé jusqu'à l'accord |
| Plafond par demande | Paramètres › IA | 0,10 CHF à l'activation (0 aujourd'hui) |
| Plafond mensuel, arrêt avant l'envoi | Paramètres › IA | 5 CHF, alerte à 80 % |
| Demandes par jour | Paramètres › IA | 10 |
| Part des invités | Paramètres › IA | 1 CHF, usage non activé |
| Crédits prépayés, recharge automatique désactivée | Google AI Studio › Billing | 5 USD |
| Plafond de dépense du projet | Google AI Studio › Spend | équivalent de 5 CHF |

Google annonce environ 10 minutes de retard sur ses propres compteurs. L'arrêt qui fait foi est donc celui de l'application, calculé avant l'envoi sur la borne la plus chère.

**Budget** : la borne actuelle est de 0,07 CHF par lecture (6 000 jetons d'entrée, 6 000 de sortie, tarif le plus cher de la grille, marge de 25 %). Le plafond de 5 CHF permet donc au moins 71 lectures par mois. Le coût réel attendu est bien plus bas.

**Tarifs à revérifier le jour même** (USD par million de jetons, entrée puis sortie, niveau payant) : `gemini-3.1-flash-lite` 0,25 et 1,50 ; `gemini-3.5-flash-lite` 0,30 et 2,50 ; `gemini-3.8-flash` 1,50 et 7,50 dès le 1er janvier 2027. Copie de la page publique datée du 27.10.2026, conforme à la grille du code. Sources : https://ai.google.dev/gemini-api/docs/pricing et https://ai.google.dev/gemini-api/docs/billing

## 3. Préparer (après l'accord)
1. Lionel crée un projet Google **facturé** réservé à TEST. Le niveau gratuit est exclu : Google peut y réutiliser les contenus.
2. Il achète les crédits, vérifie que la recharge automatique est désactivée et fixe le plafond du projet.
3. Il crée une clé limitée à l'API Gemini et la saisit lui-même dans `shared/.env` de TEST (`AI_GEMINI_API_KEY`). Elle n'est jamais envoyée dans un message, une capture ou le dépôt.
4. Une PR dédiée lève le verrou, avec tarifs revérifiés et revue ChatGPT. Le moteur reste « simulé » après le déploiement.

## 4. Essai (environ 20 minutes, photos fictives)
- [ ] Moteur simulé : une lecture fonctionne, coût 0.
- [ ] Moteur Gemini, plafond par demande encore à 0 : l'envoi est **refusé** et rien n'apparaît dans Google AI Studio.
- [ ] Plafond par demande à 0,10 CHF : une seule étiquette fictive nette. Propositions marquées estimées, rien n'est appliqué sans validation.
- [ ] Le coût de l'application est supérieur ou égal à celui de Google AI Studio, consulté 15 minutes plus tard.
- [ ] Étiquette illisible : champs « inconnu », aucune invention.
- [ ] Données transmises : photo réduite, sans prix, notes, commentaires ni nom d'hôte.
- [ ] Plafond mensuel abaissé juste au-dessus du coût déjà engagé : l'envoi suivant est refusé avant tout appel. Remettre 5 CHF.
- [ ] Journal et erreurs : ni clé, ni image, ni réponse brute.
- [ ] Cinq étiquettes fictives variées : noter exactitude, durée et coût.

## 5. Réussite, arrêt et retour arrière
- Réussite : aucun dépassement, aucune donnée privée transmise, aucune valeur inventée appliquée, coût moyen noté.
- Arrêt immédiat : Paramètres › IA, moteur « simulé ». En cas de doute, supprimer la clé dans Google AI Studio puis dans `shared/.env`.
- Une issue incertaine (coupure, erreur 5xx) garde la réservation engagée et ne se relance pas seule.
- Hors de cet essai, chacun avec son accord : lecture d'une offre par son adresse, sommelier des hôtes, conseil aux invités, production.
