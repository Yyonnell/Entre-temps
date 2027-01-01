# 0098 — Liste d'envies enrichie, niveaux réglés par l'hôte

Date : 01.01.2027. Statut : accepté (issue 26 : 8281824992, 8281208496, 8285525406). Complète 0071, 0087, 0093 et 0096.

## Liste d'envies

- La liste montre des cartes courtes ; chaque envie a sa page, avec l'avis gardé, les goûts, les prix, la note et le passage en collection.
- Ajout par photo, nom ou lien. « Ajouter avec Charles » suit les mêmes limites que Conseils d'achat (deux demandes au plus) ; « Ajouter sans IA » ne demande que le nom.
- Le geste de départ vaut jusqu'à l'enregistrement : choisir une bouteille après « Ajouter sans IA » n'appelle jamais l'IA. Les deux demandes se comptent sur toute l'envie, photo, choix et nom corrigé compris ; une bouteille déjà décrite par une réponse s'enregistre sans nouvel appel. Le compte ne repart qu'avec une autre photo, un autre lien ou un champ vidé.
- Ce qui a été appris est gardé avec l'envie (`purchase_ideas.enrichment`, migration additive) : liste fermée de champs bornés, avec page et passage. Il est repris dans la fiche après achat, sans nouvel appel. La fiche reste non publiée, le prix vu n'est pas recopié.
- La photo de l'hôte est réencodée sans métadonnées et reste privée. Retirer l'envie efface ses fichiers.

## Mes goûts

- Chaque hôte fixe un niveau de 1 à 5 par axe, ou l'ignore, pour tous les spiritueux ou pour un type (`taste_feedback.level`, migration additive). Un réglage vaut pour lui seul et passe avant la déduction ; évaluations et moyennes ne changent pas.
- Un niveau de 3 est une préférence moyenne : il compte dans les conseils comme les autres. Seul « ignorer » écarte l'axe. Le réglage d'un type passe avant celui de tous les spiritueux.
- Les retours « Juste » et « À corriger » déjà donnés gardent leur sens. Ils restent proposés pour les conclusions qui ne sont pas des axes.
