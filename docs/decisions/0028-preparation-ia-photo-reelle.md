# 0028 — Préparation de l'ajout par photo avec l'IA réelle (lot 2e)

Date : 25.12.2026. Statut : proposé, en revue ChatGPT. Le moteur réel **reste verrouillé** (`task_unlocked = false`) : aucun appel réel, aucune dépense. Étude : `lot-2/LEntre-Temps_Lot_2b_Reel_Proposition.md` (fichiers du projet). Son déverrouillage exige une décision distincte de Lionel (conditions d'usage de l'abonnement, « usage credits » désactivés).

## Décision

1. **Détourage fidèle par masque.**
   - La tâche ne dépose plus d'image. `POST /api/ia/demandes/{id}/visuel` est retiré et remplacé par `POST /api/ia/demandes/{id}/masque`.
   - Ce point reçoit un PNG aux dimensions exactes de la photo servie, avec `photo_sha256` (empreinte servie dans l'en-tête `X-Photo-Sha256` de `GET …/photo`). Si la photo a changé entre-temps, la demande est refusée.
   - `MaskComposite` compose le visuel à partir de la photo originale. Chaque pixel garde la couleur de la photo et seule l'opacité vient du masque, lue dans le canal alpha s'il est utilisé, sinon dans la luminance. Aucune retouche ni génération n'est possible.
   - La suite est inchangée : `VisualCheck`, cadrage 4:5, visuel privé en attente de validation par Lionel.
   - Le moteur simulé passe par le même chemin, avec un masque de la couleur du fond.
   - La photo source est l'original, sinon un visuel publiable **validé**. Un visuel encore en attente n'est jamais servi.
   - La consigne `ai/skills/ajout-bouteille` indique de produire le masque avec rembg en local (logiciel libre), sans service en ligne.
2. **Points reportés de la décision 0017.**
   - Les réponses HTTP 5xx et 408 sont des erreurs **incertaines** : la réservation est maintenue, la demande reste « envoyée » et il n'y a pas de nouvel essai automatique. Seuls les autres refus (4xx, dont 429) libèrent la réservation.
   - `ai_ledger.period` (migration additive, valeurs existantes reprises) rattache chaque écriture au mois de la réservation de sa demande. Une libération ou un coût réel saisi plus tard s'impute à ce mois-là, et le plafond mensuel se calcule par période.
   - Le compte du jour ne retire que les libérations des réservations du jour.
   - Un engagement incertain n'est jamais réduit :
     - tant que la demande est ouverte, un coût réel inférieur au montant engagé est refusé (422) ;
     - l'annulation garde la réservation ;
     - aucune libération n'est écrite après un coût réel.

## Tests

- `AiSocleTest` :
  - 500, 502, 503 et 408 sont incertains ;
  - 429 est un refus certain, avec essais bornés ;
  - période de la réservation (annulation et facture le mois suivant) ;
  - compte du jour ;
  - aucune libération après un coût réel ;
  - coût réel refusé à la baisse sur une demande ouverte.
- `AiPhotoTest` :
  - masque aux mauvaises dimensions refusé ;
  - empreinte d'une autre photo refusée ;
  - masque qui ne détoure rien refusé ;
  - ancien point `/visuel` en 404 ;
  - masque valide accepté, avec trois tailles privées en attente ;
  - fidélité des couleurs ;
  - plus rien d'accepté après une annulation ;
  - `MaskComposite` (alpha ou luminance, pixels de la photo conservés à l'identique).

## Revue ChatGPT 1/2

- **Chaque écriture suit sa tentative.**
  - `ai_ledger.reservation_id` (migration additive) relie chaque libération et chaque coût réel à la réservation concernée.
  - Une libération porte sur la dernière réservation encore ouverte, c'est-à-dire la tentative en cours. Elle reprend sa période et compte pour le jour de cette réservation.
  - Un coût réel est rattaché à la dernière réservation.
  - Reprise des lignes existantes : la n-ième libération correspond à la n-ième réservation, et un coût réel à la dernière réservation qui le précède.
- **Réduction de l'engagement.** Une annulation ou un changement de statut ne prouve pas le coût final. Réduire l'engagement exige deux conditions : une demande close, et une facture définitive confirmée (`final_invoice = true`).
- **Moteur simulé.** Le masque simulé est calculé à une résolution de travail bornée (800 px au plus), avant toute allocation, avec le même compositing. Seul le décodage de l'original reste à pleine taille, comme avant.
- **Laissé au lot d'activation verrouillé** : la validation stricte du PNG du masque et la tenue en mémoire du chemin réel.
- **Tests ajoutés** :
  - refus le 30.11, nouvel envoi refusé le 1.12, puis envoi incertain : compte du jour et périodes exacts ;
  - annulation le mois suivant sans baisse, puis facture définitive imputée au mois de la tentative ;
  - reprise des lignes existantes par la migration ;
  - photo fictive de 24 Mpx en simulation : mémoire de pointe sous 160 Mo.
