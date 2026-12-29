# 0077 — Page IA : piloter et suivre ; ouverture jusqu'à la coupure ; réservation à étudier

Statut : proposée (retours de Lionel du 29.12, issue 26, commentaire 8181123289). Modifie 0065 (durée d'ouverture) et 0070 (page IA).

## La page

- Ordre : état et interrupteur, tableau de bord, réglages techniques repliés, « Ce qui est envoyé au moteur », « Jeton de la tâche ».
- Tableau de bord : mesuré, réservé, disponible, plafond ; appels par fonctionnalité ; six derniers mois ; derniers appels. Aucun contenu ni identité.
- La rubrique « Demandes » disparaît. Envoi, suivi, revue et annulation sont dans leur parcours : la fiche, l'ajout en série et le contrôle qualité, qui liste aussi toutes les demandes encore ouvertes ou à revoir, page par page, sans limite d'ancienneté et à part des demandes closes. Un geste qui crée ses demandes n'envoie qu'elles : photos d'une série, lecture d'une étiquette. L'envoi global reste une action distincte, et son bouton annonce le nombre qui partira vraiment.
- Les corrections mécaniques (`AuditRules`) se lancent dans le contrôle qualité. L'ajout de plusieurs photos passe par « Ajouter › En série ».
- Validations, estimations, plafonds et réservations : inchangés. Aucun envoi automatique.

## Ouverture jusqu'à la coupure

- Accord de Lionel du 29.12, par carte, pour TEST seulement : `lasting_opening_environments` est figé à `['test']`. Ailleurs, l'ouverture reste limitée à quatre heures avec confirmation récente.
- L'accord est propre à chaque hôte (`users.ai_opened_at`, jamais exporté) et donné explicitement. Il ne demande pas d'autre code dans une session de gestion, donc avec double authentification.
- L'interrupteur ne touche que l'accord de l'hôte. Le réglage commun aux deux hôtes, quand il est coupé, est dit à part ; le rétablir garde sa confirmation récente.
- La coupure est immédiate, relue en base avant chaque appel, et ne touche pas l'autre hôte.
- Inchangés : aucun appel pour un invité, aucune donnée d'invité, clé et environnement contrôlés par le serveur, arrêt au plafond de CHF 5 par mois, aucun appel sans geste.

## Réservation de CHF 0.45 : proposition (acceptée par Lionel le 29.12, voir 0080)

La réservation couvre les limites absolues du modèle (1 048 576 jetons lus, 65 536 écrits). Elle permet onze appels par mois, alors qu'un appel mesuré coûte moins de CHF 0.01.

| Étape | Calcul | Réservé par appel | Appels pour CHF 5 |
|---|---|---|---|
| Aujourd'hui | limites absolues | 0.451 | 11 |
| 1. Entrée bornée | au plus 60 000 octets de texte, donc 60 000 jetons, et une marge de 10 000 par image ; sortie à la limite absolue | 0.15 environ | 33 |
| 2. Régularisation | après une réponse complète avec son relevé de jetons, ramener la réservation au coût mesuré, majoré de moitié | 0.15 pendant l'appel, puis 0.01 environ | plusieurs centaines |

Garanties proposées : une réponse sans relevé, incertaine ou interrompue garde toute sa réservation ; un coût mesuré au-dessus de la borne coupe l'IA, comme aujourd'hui ; le plafond ne bouge pas ; le registre reste en ajout seul. À vérifier avant de décider : que le relevé du fournisseur compte bien toute la réflexion, et qu'il correspond à la facture d'un mois réel. La sortie n'est pas bornée par `maxOutputTokens` tant que ce point n'est pas confirmé.
