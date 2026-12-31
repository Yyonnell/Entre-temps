# 0091 — Reprise de l'action après la confirmation d'identité, retour depuis une fiche, doublons possibles

Date : 31.12.2026. Statut : accepté (issue 26 : 8235552090 et 8238812950). Complète 0055.

## Confirmation sur place

- Quand le serveur répond 423, une fenêtre demande la clé d'accès, ou le mot de passe et le code, sans quitter la page. La même demande repart ensuite une seule fois et son résultat réel s'affiche.
- L'intention reste dans la mémoire de la page : ni adresse, ni journal, ni stockage du navigateur, ni serveur. Annuler, actualiser, revenir en arrière ou attendre plus de cinq minutes l'abandonne. C'est pourquoi aucun jeton de reprise n'est créé : il n'y a rien à rejouer.
- Le 423 est rendu avant l'exécution : la première demande n'a rien fait. La seconde repasse par la session, le jeton CSRF, les droits et l'état courant. Si la session ou le compte a changé entre-temps, le jeton ne correspond plus et rien ne part.
- Une écriture qui arrive pendant une confirmation est refusée ; seules les lectures du même chargement de page la partagent.
- Inchangé : durée de la confirmation (10 minutes), limites d'essais, mot de passe et code exigés pour inscrire une clé et restaurer. Les confirmations propres à une action (supprimer, révoquer, « RESTAURER », accord IA) restent demandées, avant et à part.
- La page `/gestion/confirmer` reste pour les liens directs, comme le téléchargement d'un export.

## Retour depuis une fiche

Une fiche ouverte depuis une autre page y ramène : la page reste en place, masquée, avec ses filtres, sa recherche, ses résultats et sa position. Ses données sont relues au retour.

## Doublons à l'ajout

En plus de la référence identique, une saisie incomplète que rien ne contredit (contenance, édition, degré… non précisés) est signalée comme « peut-être déjà présente », avec ce qui manque. L'hôte confirme ou complète ; rien n'est fusionné ni supprimé. Une seule valeur contraire en fait une autre bouteille.

## Après la revue de la PR 110

- L'intention est liée à la page où elle est née, relevée avant l'envoi. Page quittée avant le refus du serveur, pendant la confirmation ou juste après : aucune fenêtre ne s'ouvre et rien ne repart.
- Chaque confirmation est isolée et ne répond qu'une fois. Une preuve revenue après une annulation renouvelle seulement le jeton de la page, puisque la session a changé ; elle ne ferme ni n'accepte la confirmation suivante, qui attend sa fin avant d'envoyer la sienne.
