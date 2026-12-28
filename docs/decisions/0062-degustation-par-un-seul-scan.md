# 0062 — Dégustation ouverte par un seul scan, accès révocable

Statut : acceptée sur le fond par Lionel le 28.12.2026 (QR sans compte ni accès à la carte, révocable pour tous ou par personne ; invités choisis à la création, facultatif) ; mandat groupé #26, commentaire 8147683456, point 5. Remplace l'accès du point 1 de 0038.

## Accès par le QR
- Le jeton du QR, vérifié une fois, inscrit l'appareil à **ce seul événement** et lui remet un cookie propre (`et_degustation`, `HttpOnly`, 30 jours). Seule son empreinte est gardée (`tasting_event_sessions`, jamais exportée, vidée à la restauration). Un cookie choisi par le client n'est jamais adopté.
- Ce cookie n'ouvre ni la carte, ni « Me conseiller », ni les médias, ni un carnet, ni la gestion. Un autre événement répond 404.
- Il permet aussi de s'inscrire ou de se connecter à Mon carnet, dont le contenu demande toujours l'accès à la carte..
- Chaque appareil est un participant distinct, avec un prénom facultatif vu des seuls hôtes. Recharger ou rescanner retrouve la même participation.
- Abus : 30 admissions par minute et par adresse IP (un groupe partage souvent le même réseau), 60 participants sans compte par événement. Un même porteur du QR peut s'inscrire depuis plusieurs navigateurs : l'hôte voit la liste et peut couper.
- Règles de 0038 inchangées : un verre masqué ne livre que son numéro, les résultats du groupe attendent la fin. Le nom d'un verre dévoilé est montré, l'identifiant de sa fiche seulement si l'appareil a accès à la carte.
- QR inconnu, renouvelé, révoqué, complet ou d'un événement terminé : refus expliqué. Un participant déjà inscrit garde sa lecture après la fin.

## Accès coupé par l'hôte
- Par personne ou pour tous, réversible, appliqué à la requête suivante, en lecture comme en écriture. Couper pour tous révoque aussi le QR ; il en faut un nouveau après réouverture.
- Une personne coupée ne revient ni par le même appareil, ni par le même compte. Un autre navigateur sans compte reste un nouvel inconnu : dans ce cas, renouveler le QR.
- La gestion montre les participants, jamais qui a donné quelle appréciation.

## Enregistrer dans Mon carnet
- Proposé explicitement à la fin. Après inscription ou connexion, la participation est rattachée au compte, puis les verres dévoilés et appréciés entrent dans le carnet, une seule fois.
- Déjà inscrit avec son compte, ses propres appréciations sont gardées et complétées, jamais écrasées.
- Ces souvenirs sont **privés** : ni avis montré aux hôtes, ni profil partagé.
- Une participation rattachée n'est lisible sur l'appareil que si ce compte y est ouvert.

## Invités choisis
- À la création ou plus tard, l'hôte peut cocher des invités ayant Mon carnet ; une dégustation sans invité reste possible.
- L'invité trouve l'événement dans son carnet, sans QR ni e-mail. L'ouvrir vaut participation. Une invitation jamais ouverte peut être retirée.

## Données
Migration additive : `guest_id` et `joined_at` deviennent facultatifs, colonnes `display_name`, `invited_at`, `revoked_at`, `from_device`, `tasting_event_ratings.participant_id`, `tasting_events.access_closed_at`, table `tasting_event_sessions`.
