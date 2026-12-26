# 0035 — Budget IA par usage et données envoyées au moteur (lot 6f)

Date : 26.12.2026. Statut : proposé. Relecture par Claude, avec l'accord de Lionel du 26.12, en attendant le retour de ChatGPT.

## Contexte

Le CDC v0.17 (§7) et le mandat du 26.12 (point 8) demandent :
- un plafond mensuel global ;
- des plafonds facultatifs par usage (enrichissement, Mon sommelier, invités) ;
- le suivi du réel et de l'estimé ;
- le blocage au plafond ;
- la maîtrise des données envoyées.

Le plafond global, le plafond par demande, l'arrêt dur avant envoi et le registre des coûts existent déjà (décision 0017). Le moteur réel reste verrouillé (décision 0030).

## Décision

1. **Usages** (`App\Ai\AiUsage`) : `enrichissement`, `sommelier`, `invites`. Toute demande actuelle (`identification`) relève de l'enrichissement. Un type de demande inconnu compte aussi comme de l'enrichissement, pour qu'aucune demande n'échappe aux plafonds.
2. **Registre** : nouvelle colonne additive `ai_ledger.usage`, valeur par défaut `enrichissement`, renseignée à chaque écriture (réservation, libération, coût réel). Le registre reste en ajout seul.
3. **Plafonds par usage** :
   - réglages `cap_<usage>_chf`, facultatifs ; `null` signifie que seul le plafond global s'applique ;
   - `AiBudget::refusal()` vérifie d'abord le plafond par demande, puis le plafond global, puis le plafond de l'usage ;
   - un plafond par usage ne peut donc que restreindre : il ne lève jamais le plafond global, qui reste à 0 CHF par défaut ;
   - un moteur non facturable n'est jamais bloqué par l'argent ; la limite quotidienne de demandes reste inchangée.
4. **Suivi** : le résumé (`usage.usages`) donne, pour chaque usage, le montant engagé ce mois et son plafond. Les montants global, engagé et estimé restent inchangés.
5. **Ce qui est envoyé au moteur** :
   - `AiPayload::describe()` décrit la liste blanche réelle : l'identifiant, la catégorie et `AiPayload::FIELDS` ;
   - elle décrit aussi la photo (original privé ou visuel validé, réencodé sans métadonnées dès le téléversement) ;
   - et ce qui n'est jamais envoyé : invités, acquisitions, notes, profils, liste d'envies, prix de marché, réglages de la carte ;
   - l'écran replié apparaît dans Paramètres › IA et budget.
6. **Hors lot** : les actions qualité « compléter, vérifier, améliorer » avec estimation du coût seront un sous-lot séparé (6g). Les envies en langage naturel et Mon sommelier par IA appartiennent au lot d'activation.

## Tests

- `AiUsageCapsTest` :
  - l'usage est enregistré dans le registre ;
  - un plafond d'usage refuse l'envoi, l'usage voisin reste indépendant, et un plafond d'usage élevé ne lève pas le global ;
  - réglages valides ou refusés, résumé par usage ;
  - l'écran correspond exactement à `AiPayload::FIELDS`.
- E2E `ia` : suivi par usage, champ de plafond vide par défaut, écran des données envoyées.
