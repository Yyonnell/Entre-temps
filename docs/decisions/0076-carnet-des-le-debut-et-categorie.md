# 0076 — Dégustations : carnet rempli dès le début, catégorie stricte

Statut : proposée (retours de Lionel du 29.12, issue 26, commentaire 8181417010). Modifie le moment et la portée de 0067 ; complète 0053 et 0063.

## Mon carnet dès le début

- Au passage « en cours », chaque verre entre dans le carnet des participants identifiés qui ont rejoint. Une arrivée tardive ou une invitation ouverte pendant la soirée reçoit les siens aussitôt. Une bouteille ajoutée en cours de route suit ; une bouteille retirée repart.
- L'entrée est « Prévu · pas encore goûté » (`guest_tastings.planned`). Elle ne compte ni comme dégustée, ni dans le profil, ni chez les hôtes. Un avis, « J'ai dégusté » ou « Je l'ai goûté » la transforme, sans doublon : une entrée par personne et par verre.
- À la fin, un verre devient « À évaluer » s'il a été servi (`tasting_event_bottles.served_at`) : verre en cours et précédents, verre révélé par l'hôte, ou avis donné par quelqu'un. Les autres restent prévus, comme ceux d'une personne jamais venue. Une soirée interrompue ne crée donc pas de fausse dégustation.
- Supprimé ou « pas goûté » : l'entrée ne revient pas. Accès coupé, invitation non ouverte ou participation sans compte : rien n'est noté. Aucun compte n'est créé ni relié.
- À l'aveugle ou en révélation progressive : le verre n'entre qu'une fois dévoilé. Aucune entrée masquée ne trahit la sélection. Masqué de nouveau, un verre encore prévu ressort ; un avis reste.
- Dégustations terminées avant cette version : inchangées.

## Catégorie du parcours

- « Tous les spiritueux » ou une catégorie disponible, avec son nombre de bouteilles, pour « Proposer un parcours » comme pour « Composer avec l'IA ».
- Stricte, y compris si l'IA ne répond pas : avec trop peu de bouteilles, le parcours est plus court et le dit. En dessous de trois, l'IA n'est pas appelée. À l'application, le serveur revérifie chaque bouteille.
- Changer la catégorie, le nombre ou les profils retire la proposition affichée et n'appelle rien ; une réponse demandée avant ce changement est ignorée.
