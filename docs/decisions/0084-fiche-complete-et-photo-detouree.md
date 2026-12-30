# 0084 – Ajout d'une bouteille : fiche complète et photo détourée d'office

Date : 30.12.2026. Mandat : issue 26, commentaire 8215274714. Complète les décisions 0078 et 0079.

## Constat

L'ajout réel sur TEST laissait vides région, âge, histoire, textes de dégustation, familles, classement et mots-clés. Causes trouvées dans le code :

- trois pages demandées au plus, celles aussitôt écartées comprises ;
- une page n'était retenue que si un titre portait tous les mots du nom, au mot près (« Tokay » pour « Tokaj », « Cask Finish » absent) ;
- une rubrique « Notes de dégustation » de même niveau que le titre fermait la lecture ;
- « 20 % de rabais » passait pour un second degré, et la page était écartée ;
- un texte devait être recopié mot pour mot et une valeur traduite (« Scotland », « Écosse ») était jetée ;
- familles, style, mots-clés et détails du type n'étaient pas demandés ;
- rien ne disait à l'hôte pourquoi un champ restait vide, ni si la recherche était active.

## Décision

1. **Recherche.** Partent au moteur : nom, type, marque, expression, édition, âge, millésime et degré connus. Six pages demandées au plus, une par site, quatre utiles au plus, quinze secondes. Le site du producteur passe d'abord, puis des sites spécialisés. La page collée par l'hôte est lue en premier. Toujours une recherche Tavily et un appel Gemini par geste, dans les plafonds existants.
2. **Identité.** La règle « une page ne prête rien d'une autre édition » reste. Elle admet les écritures voisines, et l'absence d'un mot sans portée d'édition si la page porte exactement le degré connu.
3. **Synthèses.** Remplace la règle du mot pour mot pour les pages trouvées : textes courts en français, chacun avec un passage que le serveur retrouve dans la page. Un chiffre absent du passage fait écarter la synthèse ; un texte recopié est limité à 200 caractères.
4. **Classement.** Familles, style, caractéristiques et mots-clés choisis seulement dans les listes existantes, avec un passage. Ils sont « déduits, à vérifier », jamais présentés comme des faits. Seuls les mots-clés déjà montrés sur la carte partent au moteur.
5. **Ce qui manque est dit** : non trouvé, contradictoire (valeurs et sites affichés, rien de posé), sans objet pour le type, sites écartés avec leur motif. « Chercher ce qui manque » relance une recherche sur ces champs seulement, sur d'autres sites, sans relire les photos.
6. **Preuves.** Chaque passage est visible dans le formulaire et gardé dans la provenance du champ, privée. Une saisie n'est jamais remplacée. L'histoire attend toujours la validation de l'hôte pour paraître sur la carte.
7. **Photo (décision de Lionel).** La bouteille détourée sur l'appareil remplace la photo dans le formulaire et s'enregistre avec la fiche, sans confirmation propre. Elle est rognée au cadre de la bouteille ; la marge ne vient que de l'affichage. Refus par une case, mémorisé sur l'appareil. Si le détourage échoue, la photo d'origine sert. L'original reste privé ; la contre-étiquette n'est ni enregistrée ni publiée. Les noms de fichiers ne sont plus affichés.

## Limites

- La fidélité d'une synthèse est tenue par son passage et ses chiffres ; elle ne remplace pas la relecture.
- Un site qui refuse la lecture automatique est respecté.
- Aucun appel réel n'a été fait pendant le développement : qualité à juger sur TEST.
- Image officielle trouvée sur Internet à la place de la photo : non développée, à arbitrer par Lionel.
