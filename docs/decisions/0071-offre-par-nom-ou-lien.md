# 0071 — Analyser une offre par son nom ou par un lien, idées de bouteilles

Statut : proposée (mandats du 29.12, issue 26, commentaires 8169324045 et 8169348519 ; essais de Lionel sur TEST). Complète 0024, 0052, 0065 et 0070. **Complétée par 0074** : la lecture n'est plus limitée à QoQa, et la reconnaissance fait partie du geste « Analyser ».

## Nom seul

- Sans aucun appel, le serveur lit ce qui est écrit dans le nom (type, degré, format) et cherche les fiches du même nom ou de la même maison. Un élevage (« Cognac cask », « finition Porto ») n'est pas pris pour le type.
- Une coquille plausible (« Rokaj », « Tokaj ») est **proposée**, jamais corrigée d'office. La comparaison se limite aux finitions courantes et aux mots de la collection.
- « Reconnaître la bouteille avec l'IA », sur geste et si le moteur peut répondre (0070) : trois bouteilles plausibles au plus, de mémoire et sans source. L'hôte confirme ; type, degré, familles et intensités deviennent **estimés**. Aucun appel à la frappe.
- Chaque valeur porte son origine : saisie, écrite dans le nom, lue sur l'offre, reprise d'une fiche, estimée. Une saisie n'est jamais remplacée, une estimation ne remplace jamais une valeur lue, et changer de bouteille efface tout ce qui décrivait la précédente. Cela vaut aussi pour la saisie de l'hôte : un autre nom vide tout, et un bouton « C'est la même bouteille » la reprend si seul le nom a été corrigé.
- Un profil estimé ne donne jamais « Très pertinent » et la réserve est écrite dans l'analyse. La fiabilité des goûts de l'hôte n'est plus affichée à côté d'une adéquation inconnue. Si seule la catégorie est connue, la moyenne de l'hôte dans celle-ci sert de repère, sans devenir une adéquation.

## Lien marchand

- **QoQa seulement**, par son interface publique officielle destinée aux assistants (`api.qoqa.ch/v2/agents`, sans clé). Ses conditions autorisent des extraits pour un usage personnel. Aucune page n'est aspirée. Ajouter un marchand demande une PR : conditions relues, accès prévu pour cela.
- L'adresse saisie n'est **jamais appelée** : contrôlée (https, domaine exact, port, sans identifiant), elle est réduite à un numéro d'offre. La requête part vers un domaine figé.
- `PublicFetch` : toutes les adresses IP résolues doivent être publiques, puis sont épinglées ; ni redirection, ni cookie, ni identifiant, ni script ; 8 secondes et 500 ko au plus ; dix lectures par minute, réponse gardée dix minutes. Aucun verrou tenu pendant la lecture.
- Le contenu reçu est du texte non fiable, réduit et sans balise ni lien. Prix ambigu, autre monnaie, deux degrés ou deux formats : inconnu. Plusieurs bouteilles : l'hôte choisit. Un lot est signalé et son montant montré à part : il n'entre ni dans l'analyse ni dans la liste d'envies, le prix d'une bouteille reste inconnu jusqu'à ce que l'hôte l'indique. Un type inattendu dans la réponse vaut « inconnu ».
- Lecture impossible : le motif est dit et la saisie s'ouvre aussitôt, l'adresse restant comme lien de référence. Aucun blocage n'est contourné.

## Capture

- Pour tout autre site, une capture ou une photo peut être lue par le moteur réel, sous les mêmes gardes que les autres appels (0065). Image réencodée sans métadonnées, jamais enregistrée ; seul ce qui y est écrit est repris.

## Idées de bouteilles

- « Demander une suggestion » donne localement des **goûts** à rechercher et le dit : seul le type est compris dans le texte libre. Une bouteille n'est plus répétée.
- « Proposer des bouteilles avec l'IA » : quatre noms au plus, sans prix ni disponibilité. Les bouteilles de l'hôte ne sont pas envoyées ; celles qu'il a déjà sont signalées côté serveur. Une phrase qui cite un montant est retirée.

## Suspendu

Prix comparables et sources vérifiées demandent une recherche web dont le coût n'est pas borné (0065) : toujours fermée. Les relevés manuels datés (0052) demeurent.
