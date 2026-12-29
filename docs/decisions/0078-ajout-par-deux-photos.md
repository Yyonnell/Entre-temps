# 0078 — Ajouter une bouteille : deux photos, une analyse, un détourage

Statut : proposée (retours de Lionel du 29.12, issue 26, commentaires 8181521760 et 8181609968). Complète 0029, 0030 et 0071.

## Parcours, dans « Ajouter une bouteille »

1. Photo de face. 2. Contre-étiquette, facultative : elle sert à l'analyse, n'est ni enregistrée ni publiée. 3. « Analyser avec l'IA » : un seul appel, à la demande. 4. Détourage local, avec aperçu avant l'enregistrement.

- Ni nom ni catégorie à saisir avant l'analyse. Une seule photo suffit. Sans IA, la saisie manuelle est complète et le motif est dit.
- L'analyse préremplit le formulaire et ne crée rien : relancer ne fait pas de doublon. Une saisie de l'hôte n'est jamais remplacée. Le contrôle des doublons se fait avant et à l'enregistrement.
- Identité ambiguë : le nom reste vide et l'hôte choisit parmi les références possibles. Le degré, le fût, l'âge, la contenance et l'anecdote, qui dépendent de l'édition, ne sont alors pas proposés.
- Photo changée après l'analyse : les suggestions tirées des anciennes photos sont retirées, la saisie de l'hôte reste. Une réponse arrivée après le changement est ignorée.
- Prix payé, notes et appréciations restent manuels.

## Origine de chaque valeur

- « Lu sur l'étiquette », « lu sur la page » ou « déduit, à vérifier ». Une valeur dite lue sur la page est recherchée dans son texte par le serveur ; introuvable, elle devient une déduction. Un nez, une bouche ou une description n'est repris que comme extrait exact de la page, retrouvé par le serveur.
- À l'enregistrement, l'origine des champs laissés tels quels est gardée : « sourcé » pour la page, « estimé » sinon. Un champ corrigé n'en a pas ; un champ vérifié n'est pas rabaissé.
- Anecdote : l'extrait exact de la page, avec son lien, jamais un récit rédigé par le modèle ni une citation de l'étiquette, invérifiable ici. Sinon le champ reste vide. Elle n'est montrée aux invités qu'après la validation habituelle.

## Internet

- L'IA ne cherche pas sur Internet, et l'écran le dit. L'hôte peut coller la page d'un producteur ou d'un marchand : elle est lue sous les contrôles de 0074, sans frais, et sert de source.
- La recherche Google par l'API est facturée à chaque recherche après un quota offert, sans moyen documenté d'en limiter le nombre par appel : la réservation ne pourrait plus garantir le plafond. Elle attend un choix de Lionel.

## Coût, photos, détourage

- Même réservation et mêmes plafonds, usage « Enrichissement des fiches ». Photos réencodées sans métadonnées, puis oubliées ; seule la face est enregistrée, original gardé en privé.
- La politique de sécurité de la page refusait d'afficher une photo encore sur l'appareil (aperçu vide depuis l'origine). Les images « blob: » sont admises dans la gestion seulement ; la carte des invités et les autres directives ne changent pas.
- L'aperçu du détourage est calculé sur l'appareil. Accepté, il devient la photo de la fiche dès l'enregistrement, avant la publication. Non accepté, il attend dans « Modifier ». En échec, la photo d'origine reste en place et c'est dit.
