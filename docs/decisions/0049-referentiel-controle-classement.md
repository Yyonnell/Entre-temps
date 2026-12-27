# 0049 — Référentiel contrôlé et classement proposé (lot 9B)

Date : 27.12.2026. Statut : proposé, en revue ChatGPT. Mandat lot 9 (issue 26, commentaire 8121582957, volet 9B) et précisions (commentaire 8122210857, référentiel des catégories).

## Décision

1. **Vocabulaire** : la catégorie est le type de spiritueux (whisky, rhum…) ; la sous-catégorie est une classification à l'intérieur de ce type (single malt, agricole…) ; les mots-clés décrivent le caractère ; les synonymes déclarés mènent à un mot-clé existant. Ces notions ne se confondent pas.
2. **Correspondance contrôlée** (`App\Reference\ReferenceMatcher`, serveur) : un libellé proposé est normalisé (casse, accents, ponctuation, pluriel simple) puis classé : *existe déjà*, *synonyme déclaré*, *notion voisine* (associations connues, p. ex. fumé / tourbé, gourmand / sucré : jamais fusionnées), *même nom dans un autre type*, *type de spiritueux* (refusé comme sous-catégorie), *incertain* (plusieurs correspondances) ou *nouvelle*.
3. **Application seulement par geste de l'hôte** (`POST /gestion/api/collection/bottles/{id}/classement`, 60/min, écritures sérialisées, journal d'audit) : *réutiliser* exige une correspondance exacte ou un synonyme ; *créer* exige une justification (10 caractères au moins), est refusé si la notion existe déjà, et demande de confirmer qu'une notion voisine est bien distincte. Une sous-catégorie appliquée doit appartenir au type de la fiche. Le serveur refait toujours la correspondance ; le navigateur n'est pas cru.
4. **Propositions simulées** : `ClassificationSuggester` lit la fiche (nom, descriptif, notes) avec un vocabulaire fixe et déterministe, sans IA ni service en ligne, et l'affiche comme tel. Le moteur IA (9C et suivants, non activé) passera par la même correspondance et la même application.
5. **Création manuelle** : l'ajout d'une catégorie ou sous-catégorie dans Paramètres refuse aussi un nom déjà présent au même niveau, à la normalisation près.
6. **Incohérences signalées, jamais corrigées automatiquement** (`GET /gestion/api/collection/referentiel/incoherences`, Contrôle qualité › Référentiel) : mots-clés en double à la normalisation, synonyme identique à un mot-clé, synonyme ambigu, sous-catégorie portant le nom d'un type, sous-catégorie en double dans un type. Les doublons fictifs existants ne sont pas nettoyés.

## Confidentialité et sécurité

Routes de gestion seulement (administrateur avec TOTP confirmé) ; rien n'est ajouté à `PublicBottleResource` ; aucune nouvelle table ni migration ; aucun appel externe.

## Ajout intelligent (rappel et complément)

L'ajout par photo existe depuis le lot 2b (brouillon `photo_ia`, revue champ par champ, rien n'est coché par défaut, fiche non publiée ; décision 0030 pour la lecture d'étiquette). 9B y ajoute la nature de chaque proposition, affichée en clair : *Lu sur l'étiquette*, *Déduit* (confiance plafonnée à 50 %), *Sourcé* (adresse de source) ou *Estimé* ; et la liste des champs d'identité *inconnus* (ni lus ni proposés), qui restent vides plutôt qu'inventés. Les données existantes de la fiche ne sont jamais écrasées sans acceptation explicite.

## Compléments après la revue ChatGPT 1/2

- **Ambiguïtés refusées côté serveur** : un libellé qui désigne un type racine est *incompatible* même s'il existe à tort comme sous-catégorie ; plusieurs sous-catégories presque identiques dans un type, ou un mot-clé qui est aussi le synonyme d'un autre, rendent la correspondance *incertaine* ; rien n'est alors réutilisé ni créé. La création manuelle d'une sous-catégorie portant le nom d'un type est refusée.
- **Pendant l'ajout** : la revue d'un ajout par photo propose aussi le classement (type, sous-catégorie, mots-clés, synonymes déclarés, associations). Le type n'est proposé que s'il diffère et qu'un seul est reconnu ; il se choisit parmi les types existants (jamais créé), seulement sur une fiche en cours d'ajout.
- **Valeurs existantes conservées** : un type ou une sous-catégorie déjà présents ne sont remplacés que sur choix explicite (« Remplacer par… ») ; sinon le serveur répond 409 et annule toute création associée. Changer de type retire une sous-catégorie qui n'appartient pas au nouveau type.
- **Créations concurrentes** : les écritures de gestion sont sérialisées ; la seconde création d'une même notion voit la première et est refusée (409), puis la notion se réutilise.
