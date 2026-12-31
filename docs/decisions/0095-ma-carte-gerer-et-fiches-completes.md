# 0095 — Ma carte, Gérer mes bouteilles, fiches complètes, tri et statistiques par type

Date : 31.12.2026. Statut : accepté (issue 26 : 8250411770, 8250550191, 8250566027, 8251822809, 8252765771). Complète 0062, 0069, 0072, 0090.

## Deux espaces pour les bouteilles

- **Ma carte** (`/gestion/carte`) : consulter toute la collection comme la carte des invités (galerie, liste, recherche, filtres), avec un filtre Disponibles, Terminées, Toutes. Elle remplace Collection dans la barre.
- **Gérer mes bouteilles** (`/gestion/collection`, ancienne Collection) : ajouter, modifier, archiver, actions groupées. Ouverte depuis l'accueil et Paramètres. L'ajout y est en tête et ouvre le même formulaire que l'accueil.
- Les deux partagent données, fiche, comparaison et saisie. Les anciennes adresses restent valables.
- `GET /gestion/api/collection/carte` rend les fiches dans la forme publique et, à part, l'état et la note de l'hôte connecté. Route d'administration ; ni prix ni notes libres n'y figurent. La navigation des invités et l'aperçu ne changent pas.

## Fiche des hôtes

- Une seule fiche : identité, description, arômes, notes, histoire, profil, mes évaluations, celles du second hôte, avis des invités, accord avec mes goûts, bouteilles similaires, puis détails techniques et avis externes repliés, et partie privée.
- Les avis d'invités reprennent la page « Avis des invités » : mêmes règles de visibilité, comptés dans leurs mots, jamais convertis en note sur 100.

## Accord et bouteilles similaires

- Calcul sur l'appareil, sans IA ni appel supplémentaire à un service : trois axes connus des deux côtés au moins, et trois avis marqués (ou un réglage de l'invité). Sinon, la fiche dit qu'il manque des éléments.
- L'invité ne voit l'accord que carnet ouvert et profil actif. Bouteilles similaires : seulement celles de la carte, jamais celles d'une dégustation en cours, aucune pendant une dégustation à l'aveugle.

## Bilan d'une dégustation

- Coup de cœur du groupe, ou ex æquo, et arômes appréciés à partir de deux verres.
- Sous trois notes, moyenne et coups de cœur du groupe sont retenus **même la soirée finie** : à deux, chacun lirait la note de l'autre. Le seuil est celui déjà appliqué pendant la soirée (0069) ; les hôtes voient tout, sans nom.

## Listes et statistiques

- Dégustations organisées : En cours, À venir, Brouillons, Terminées ; date décroissante dans chaque groupe. Un brouillon sans date se range à sa création.
- Statistiques › Mes goûts se limite à un type de spiritueux, vérifié par le serveur. Les autres onglets et la vue d'ensemble ne bougent pas. Un type sans avis reste vide.

## Limites

Deux fiches peu renseignées n'ont pas de voisines. Le seuil de ressemblance est à juger sur la vraie collection.

## Bouteilles similaires des invités pendant une dégustation

- Une fiche ouverte vérifie l'état des dégustations comme « Me conseiller » : à l'ouverture, au retour au premier plan, puis chaque minute. Rien n'est proposé avant la réponse, même tardive (dans « Me conseiller » affiché, une vérification de routine a trois secondes pour répondre avant que la liste se retire), après un échec ou pendant une dégustation à l'aveugle ; les bouteilles d'une dégustation en cours sont écartées.
