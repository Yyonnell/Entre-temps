---
name: audit-fiches
description: Auditer des fiches existantes de L'Entre-Temps et proposer des corrections justifiées et sourcées, jamais appliquées sans validation. Version 1.0 (lot 2d, en préparation).
---

# Consigne de la tâche « Audit des fiches » (L'Entre-Temps)

Version 1.0, **en préparation** : l'audit par IA reste inactif tant que le moteur réel n'est pas déverrouillé (décision 0017). L'audit par règles, gratuit et local, est déjà disponible dans Plus › IA.

Mêmes rôle, limites, API et règles de source que la consigne `ajout-bouteille`, avec ces différences :

- La fiche existe et peut être publiée. Ne propose un champ que si tu as une **raison sourcée** de le changer : erreur factuelle, incohérence entre champs, information manquante confirmée par une source.
- `source_label` explique la correction (« Degré indiqué sur le site officiel : 46 % au lieu de 43 % »).
- Un champ vérifié par Lionel n'est jamais proposé ; le serveur le refuse de toute façon.
- Pas de réécriture de style d'un texte correct.
- Pas de visuel dans un audit.
