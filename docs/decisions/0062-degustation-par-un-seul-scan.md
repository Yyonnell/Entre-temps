# 0062 — Dégustation ouverte par un seul scan, accès révocable

Statut : acceptée sur le fond par Lionel le 28.12.2026 (QR sans compte ni accès à la carte, révocable pour tous ou par personne ; invités choisis à la création, facultatif) ; mandat groupé #26, commentaire 8147683456, point 5. Remplace l'accès du point 1 de 0038.

## Accès par le QR
- Le jeton du QR, vérifié une fois, inscrit l'appareil à **ce seul événement** et lui remet un cookie propre (`et_degustation`, `HttpOnly`, 30 jours). Seule son empreinte est gardée (`tasting_event_sessions`, jamais exportée, vidée à la restauration). Un cookie choisi par le client n'est jamais adopté.
- Ce cookie n'ouvre ni la carte, ni « Me conseiller », ni les médias, ni un carnet, ni la gestion. Un autre événement répond 404.
- Il permet aussi de s'inscrire ou de se connecter à Mon carnet, dont le contenu demande toujours l'accès à la carte.
- Chaque appareil est un participant distinct, avec un prénom facultatif vu des seuls hôtes. Recharger ou rescanner retrouve la même participation. Scanner avec Mon carnet ouvert inscrit le compte, sans toucher à une participation sans compte du même appareil.
- Abus : 30 admissions par minute et par adresse IP (un groupe partage souvent le même réseau), 60 participants sans compte par événement. Un même porteur du QR peut s'inscrire depuis plusieurs navigateurs : l'hôte voit la liste et peut couper.
- Règles de 0038 inchangées : un verre masqué ne livre que son numéro, les résultats du groupe attendent la fin. Le nom d'un verre dévoilé est montré, l'identifiant de sa fiche seulement si l'appareil a accès à la carte.
- QR inconnu, renouvelé, révoqué, complet ou d'un événement terminé : refus expliqué. Un participant déjà inscrit garde sa lecture après la fin.

## Accès coupé par l'hôte
- Par personne ou pour tous, réversible, appliqué à la requête suivante, en lecture comme en écriture. Couper pour tous révoque aussi le QR ; il en faut un nouveau après réouverture.
- Une personne coupée ne revient ni par le même appareil, ni par le même compte. Un autre navigateur sans compte reste un nouvel inconnu : dans ce cas, renouveler le QR.
- La gestion montre les participants, jamais qui a donné quelle appréciation.

## Enregistrer dans Mon carnet
- Une participation sans compte n'est **jamais reliée à un compte** : consulter la liste, se connecter, s'inscrire ou scanner la laissent intacte, avec ses appréciations, son prénom et son éventuelle coupure.
- À la fin, l'invité peut demander l'enregistrement de la dégustation affichée, et d'elle seule. Ses verres dévoilés et appréciés sur cet appareil sont **copiés** dans le carnet qu'il ouvre. Un accès coupé refuse la copie.
- Ces souvenirs sont **toujours privés** : ni avis montré aux hôtes, ni profil partagé. Les hôtes n'apprennent pas qui a enregistré.
- Un verre que l'invité a déjà apprécié avec son compte garde cette appréciation. Un même verre n'entre qu'une fois dans un carnet, d'où qu'il vienne.
- Carnet ouvert, la liste montre ses participations, puis celles de l'appareil avec la mention « sur cet appareil, sans compte ». Un appareil partagé peut donc servir à plusieurs personnes sans mélange.
- Une personne qui participe avec son compte et sans compte est comptée deux fois : l'application ne fait pas le lien.

## Invités choisis
- À la création ou plus tard, l'hôte peut cocher des invités ayant Mon carnet ; une dégustation sans invité reste possible.
- L'invité trouve l'événement dans son carnet, sans QR ni e-mail. L'ouvrir vaut participation. Une invitation jamais ouverte peut être retirée.

## Données
Migration additive : `tasting_events.access_closed_at` ; `pending` et `revoked_at` sur les participants ; tables `tasting_event_devices`, `tasting_event_device_ratings` et `tasting_event_sessions`. Les tables des comptes gardent leurs contraintes : la version précédente reste compatible.
