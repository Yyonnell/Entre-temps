# L'Entre-Temps : format d'import ETIF v1.2.0 et import groupé

**Destinataires :** Lionel et ChatGPT (préparation des fiches), Claude (implémentation)
**Version du format :** 1.2.0, 20.12.2026 (1.0.0 et 1.1.0 restent lues ; nouveautés aux § 9.1 et 9.2)
**Statut :** proposition de Claude, à revoir par ChatGPT et à valider par Lionel
**Fichiers de référence dans le dépôt :** `docs/import/schema/v1/*.schema.json`, `docs/import/exemple/exemple-fictif.etimport/`, `scripts/validate-import.mjs`

Une version autonome de ce document, avec les schémas et l'exemple reproduits en annexe, est transmise à ChatGPT.

---

## 1. Objet et principes

ETIF (*Entre-Temps Import Format*) est le format standard d'échange des fiches de bouteilles vers l'application. Il sert à la reprise initiale des quelque 80 bouteilles préparées par ChatGPT, puis à toute fiche préparée plus tard hors de l'application, par ChatGPT, Claude, à la main ou par un autre outil. Il ne dépend d'aucun fournisseur d'IA intégré à l'application.

Les principes ci-dessous ne sont pas négociables, car ils découlent du cahier des charges :

1. **Rien n'est inventé.** Un champ inconnu est absent, ou `null` pour un axe gustatif. Une valeur estimée est marquée comme telle. Aucune note externe, anecdote, offre ou caractéristique n'est fabriquée.
2. **Tout est traçable.** Chaque donnée non triviale peut citer ses sources. Chaque source a un type, et si possible une URL et une date de consultation.
3. **Rien n'est publié ni écrasé automatiquement.** L'import alimente une zone d'attente. Lionel valide fiche par fiche ou en groupe. Une fiche existante n'est jamais modifiée sans qu'il valide une proposition champ par champ.
4. **La validation par Lionel reste un acte de l'application.** Le niveau de certitude `verified_by_owner` n'est jamais accepté dans un import. Il est posé par Lionel dans l'interface.
5. **Les données personnelles et les photos ne vont jamais dans le dépôt GitHub.** Les dossiers d'import sont exclus de Git (`/imports`, `*.etimport.zip`). Seul l'exemple fictif y figure.
6. **Le format est versionné**, et l'application refuse clairement un dossier qu'elle ne sait pas lire (§ 9).

---

## 2. Structure d'un dossier d'import

```
<nom>.etimport/                    ← dossier, ou archive <nom>.etimport.zip au même contenu
├── manifest.json                  ← obligatoire, décrit le dossier
├── records/                       ← dossier « catalogue » (package_kind absent ou catalogue)
│   ├── <record_id>.json           ← une fiche par bouteille
│   └── …
├── notes/                         ← dossier « notes » (package_kind = notes, ETIF 1.1) : à la place de records/
│   └── <record_id>.json           ← notes personnelles rattachées à une bouteille existante
└── media/
    └── <record_id>/
        ├── original-1.jpg         ← photo(s) d'origine
        ├── harmonise.webp         ← visuel harmonisé (gabarit et-harmonise-v1)
        └── etiquette.jpg          ← facultatif : étiquette, contre-étiquette
```

**Deux sortes de dossiers (1.1).** Un dossier **catalogue** décrit des bouteilles (faits, sources, visuels) et ne contient **aucune donnée personnelle**. Un dossier **notes** contient uniquement les notes personnelles de Lionel, rattachées à des bouteilles qui existent déjà dans l'application (§ 4.13). Lionel a validé cette séparation le 20.12.2026.

Règles générales :

- **Encodage :** JSON en UTF-8, sans BOM. Les dates sont au format `AAAA-MM-JJ` et les horodatages en ISO 8601 avec fuseau, par exemple `2026-12-20T10:30:00+01:00`.
- **`record_id` :** identifiant stable choisi par le préparateur. Il comporte de 3 à 64 caractères `a-z`, `0-9` et `-`, par exemple `val-ombre-reserve-12`. Il ne doit pas changer d'une version du dossier à l'autre, car l'application s'en sert pour reconnaître une fiche déjà importée depuis le même dossier.
- **Une fiche par fichier**, ce qui permet de constituer le dossier progressivement. Une fiche présente dans `records/` mais absente du manifeste est ignorée, avec un avertissement.
- **Médias :** chaque fichier se trouve sous `media/<record_id>/`. Les noms de fichiers sont en minuscules, sans espaces. Les formats acceptés sont JPEG, PNG, WebP et HEIC.
- **Taille recommandée :** des dossiers de 10 à 20 bouteilles, par exemple un dossier pilote de 5 à 10 bouteilles, puis des lots successifs. Les limites d'envoi de l'hébergement restent à mesurer (§ 11.8).

---

## 3. Le manifeste (`manifest.json`)

| Champ | Obligatoire | Description |
|---|---|---|
| `format` | oui | Toujours `"entre-temps-import"`. |
| `format_version` | oui | `"1.1.0"` pour cette version (`"1.0.0"` reste lu). |
| `package_kind` | non (1.1) | `catalogue` (par défaut) ou `notes`. |
| `package_id` | oui | UUID v4 du dossier. Il ne change pas quand le dossier est complété. |
| `title` | oui | Titre lisible, par exemple « Reprise collection, lot 2 (whiskies) ». |
| `description` | non | Texte libre. |
| `created_at` / `updated_at` | oui / non | Horodatages. |
| `producer` | oui | `tool` (`chatgpt`, `claude`, `manuel`, `application`, `autre`), `model`, `operator` et `notes` facultatifs. |
| `contains_private_data` | oui | `true` si une fiche contient un bloc `private`. Une incohérence bloque l'import. |
| `records[]` | oui | Liste des fiches : `record_id`, `file` (`records/<record_id>.json`), `sha256` facultatif du fichier de fiche. |

Les clés commençant par `x_` sont libres (extensions) et ignorées par l'application.

---

## 4. La fiche (`records/<record_id>.json`)

### 4.1 En-tête

| Champ | Obligatoire | Description |
|---|---|---|
| `record_id` | oui | Identique au nom du fichier et au manifeste. |
| `format_version` | oui | Même version majeure que le manifeste. |
| `preparation_status` | oui | `draft` : fiche incomplète, visible en aperçu mais non validable. `ready` : le préparateur la juge prête pour la revue de Lionel. |
| `prepared_at`, `prepared_by` | oui | Date et outil de préparation (même structure que `producer`). |

### 4.2 `identification` : comment la bouteille a été reconnue

`method` (`photo`, `nom`, `code_barres`, `manuel`), `confidence` (`haute`, `moyenne`, `faible`), `barcode` (EAN ou UPC, de 8 à 14 chiffres), `alternatives[]` (jusqu'à 5 expressions plausibles, chacune avec `label` et `reason`) et `notes`. Une identification de confiance `faible` est mise en évidence dans l'aperçu.

### 4.3 `identity` : faits techniques

| Champ | Type | Remarque |
|---|---|---|
| `category` | **obligatoire**, liste fermée | `whisky`, `rhum`, `gin`, `cognac`, `armagnac`, `calvados`, `eaux-de-vie`, `tequila`, `mezcal`, `vodka`, `autres-spiritueux`, `liqueurs`, `vermouths-et-aperitifs`. `calvados` et `eaux-de-vie` depuis 1.1 ; `vermouths-et-aperitifs` (vermouths et autres apéritifs à base de vin) depuis 1.2. |
| `name` | **obligatoire** | Nom affiché sur la carte. |
| `subcategory` | texte | Libre, par exemple « Single malt » ou « Rhum agricole ». |
| `brand`, `expression`, `producer`, `distillery`, `bottler` | texte | |
| `bottler_type` | `officiel`, `independant`, `inconnu` | |
| `country_code` | ISO 3166-1 alpha-2 | `CH`, `GB`, `FR`, `MQ`, etc. |
| `region` | texte | |
| `abv` | nombre, 1 décimale | Degré en % vol. |
| `age_years` | entier | Âge numérique s'il est connu. |
| `age_statement` | texte | Mention imprimée : « 12 ans », « XO », « NAS »… |
| `vintage`, `bottled_year` | entier | Millésime de distillation, année de mise en bouteille. |
| `edition`, `batch`, `cask` | texte | Édition, lot, fût ou finition. |
| `volume_ml` | entier | Contenance (format), et non une quantité restante. |
| `type_details` | objet (1.1) | Caractéristiques propres au type, voir le tableau ci-dessous. Une clé absente signifie « inconnu ». |

**`type_details` (1.1).** Chaque clé n'est admise que pour sa catégorie (le validateur refuse les autres) :

| Catégorie | Clés et valeurs |
|---|---|
| whisky | `whisky_style` (`single_malt`, `blended_malt`, `blend`, `single_grain`, `bourbon`, `rye`, `other`) ; `peat_level` (`none`, `light`, `medium`, `heavy`) ; `cask_strength`, `non_chill_filtered`, `natural_colour` (oui/non) ; `still_type` (`pot`, `column`, `mixed`) |
| rhum | `raw_material` (`molasses`, `cane_juice`, `cane_honey`, `cane_syrup`) ; `still_type` ; `added_sugar` (`none`, `added`) |
| gin | `gin_style` (`london_dry`, `distilled`, `compound`, `old_tom`, `navy_strength`, `other`) ; `botanicals` (liste) |
| tequila | `tequila_class` (`blanco`, `joven`, `reposado`, `anejo`, `extra_anejo`, `cristalino`) ; `agave_species` (liste) ; `agave_cooking` (`earth_pit`, `masonry_oven`, `autoclave`, `diffuser`) ; `additive_free` (oui/non) |
| mezcal | `mezcal_category` (`mezcal`, `artesanal`, `ancestral`) ; `agave_species` ; `agave_cooking` |
| cognac | `cru` (`grande_champagne`, `petite_champagne`, `fine_champagne`, `borderies`, `fins_bois`, `bons_bois`, `bois_ordinaires`) |
| armagnac | `appellation` (`bas_armagnac`, `tenareze`, `haut_armagnac`, `armagnac`) ; `still_type` (`column` = alambic armagnacais, `pot` = double distillation) |
| calvados | `appellation` (`calvados`, `pays_d_auge`, `domfrontais`) |
| eaux-de-vie | `fruit` (texte) |
| vodka | `base_material` (texte) |
| liqueurs | `base_spirit` (texte) |
| vermouths-et-aperitifs (1.2) | `vermouth_style` (`rosso`, `bianco`, `extra_dry`, `rose`, `ambre`, `quinquina`, `americano`, `bitter`, `other`), `base_wine` (texte), `botanicals` (liste), `bitterness` (`none`, `light`, `marked`, `intense`), `sweetness` (douceur perçue : `dry`, `off_dry`, `medium`, `sweet`) |

**Tourbé ≠ fumé.** La tourbe se décrit par `peat_level` (whisky) ; la fumée perçue par l'axe `fume`. Un mezcal fumé n'est pas tourbé. **Douceur ≠ sucre.** Le sucre ajouté se décrit par `added_sugar` ; la douceur perçue par l'axe `douceur`. Chaque caractéristique peut avoir sa provenance : `identity.type_details.peat_level`, etc.

Aucun champ de quantité, de niveau de remplissage ni d'emplacement physique n'existe, ni n'est accepté.

### 4.4 `collection`

`status` est obligatoire : `available` (sur la carte une fois publiée) ou `finished` (archivée). `publish_on_validation` vaut `true` par défaut : publier dès que Lionel valide, si la bouteille est disponible.

### 4.5 `tasting` : descriptif gustatif

`description` (court descriptif), `character` (quelques mots-clés de caractère pour la carte), `nose`, `palate`, `finish`. Ces textes sont des **descriptions**, distinctes des faits. Leur origine est indiquée dans `provenance` (§ 5). Un texte repris d'une source doit être reformulé, et non copié.

### 4.6 `aromas`

- `families` : liste fermée correspondant aux pictogrammes : `fruite`, `boise`, `gourmand`, `epice`, `fume`, `floral`, `vegetal`, `mineral` (« Minéral / agave »).
- `tags` : mots-clés libres en minuscules, par exemple `poire`, `miel` ou `tourbe iodée`. L'application les rapproche de sa liste de tags et de leurs synonymes.

### 4.7 `axes` : profil gustatif (8 axes)

Clés : `fruite`, `boise`, `douceur` (douceur perçue, pas le sucre ajouté), `epices`, `fume` (fumée perçue, pas la tourbe), `intensite`, `complexite`, `fraicheur` (fraîcheur ou végétal). Chaque axe est un objet :

| Champ | Règle |
|---|---|
| `value` | **1.1 :** entier de **0** (absent) à **5** (intense), ou **`null`** si inconnu. Absent (0), faible (1) et inconnu (`null`) sont trois informations différentes. **1.0 :** de 1 (très faible ou absent) à 5, 0 refusé. |
| `certainty` | `unknown`, `estimated` ou `sourced`. `null` impose `unknown`. `sourced` impose au moins une source. |
| `confidence` | `haute`, `moyenne` ou `faible`. |
| `source_ids`, `note` | Sources citées, courte justification. |

Ces valeurs signalent une intensité perçue, pas une note de qualité. Un axe omis équivaut à un axe inconnu.

### 4.8 `story` : « L'histoire de cette bouteille »

`text` (2 à 4 phrases, de 40 à 900 caractères), `title` facultatif, `source_ids` (**au moins une source obligatoire**) et `confidence`. L'anecdote reste masquée sur la carte tant que Lionel ne l'a pas validée. S'il n'existe pas d'histoire fiable et intéressante, le bloc est omis. Ce n'est pas un défaut.

### 4.9 `external_ratings` : avis externes

Chaque entrée comporte `score`, `scale_max` (échelle d'origine, par exemple 100 ou 20), `reviewer`, `publication`, `rated_on` et `source_id` (obligatoire). Ces avis restent identifiés comme subjectifs et distincts des faits. Ils ne sont affichés qu'après validation par Lionel. En l'absence d'avis, le bloc est omis.

### 4.10 `private` : données personnelles de Lionel

Ce bloc n'est jamais exposé aux invités. **Depuis 1.1, il n'apparaît que dans un dossier de notes** (§ 4.13) ; une fiche de catalogue 1.1 qui le contient est refusée. Dans une ancienne fiche 1.0, il est encore lu, avec un avertissement.

- `acquisitions[]` : `acquired_on`, `acquired_on_precision` (`jour`, `mois`, `annee` ; une date approximative s'écrit au 1er du mois ou au 1er janvier), `price_chf`, `supplier`, `comment`.
- `ratings[]` : évaluations datées, avec `rated_on` (obligatoire), `score_100`, `detail_20` (`nez`, `bouche`, `finale`, `equilibre`, `plaisir`, chacun noté sur 20 par pas de 0,5), `value_for_money_10` (rapport qualité-prix sur 10, 1.1) et `comment`. L'ancien `value_for_money` (de 1 à 5) reste lu, converti en multipliant par 2, et signalé comme obsolète ; une évaluation ne peut pas contenir les deux. L'outil signale un écart entre la somme du détail et la note sur 100.
- `market_price_chf` (1.1) : **une seule** estimation représentative du prix du marché suisse, réservée à l'administration et distincte du prix réellement payé (`acquisitions[].price_chf`). Sans date de recherche ni source associée.
- `favorite` (booléen), `repurchase_intent` (`oui`, `peut_etre`, `non`), `notes`.

ChatGPT ne doit **jamais déduire** une note, un prix ou un avis de Lionel. Ces champs ne sont remplis qu'à partir de ce que Lionel a lui-même fourni.

### 4.13 Fiche de notes (dossier `notes`, ETIF 1.1)

Schéma : `schema/v1/notes.schema.json`. Exemple : `exemple/exemple-fictif-notes.etimport/`.

| Champ | Obligatoire | Description |
|---|---|---|
| `record_id`, `format_version` (≥ 1.1), `prepared_at`, `prepared_by` | oui | Comme pour une fiche de catalogue. |
| `target.catalogue_record_id` ou `target.bottle_id` | au moins un | Bouteille visée : `record_id` de la fiche de catalogue déjà importée (recommandé), ou identifiant de la bouteille dans l'application. |
| `target.expected_name`, `target.expected_category` | oui | Contrôle de rattachement : si la bouteille trouvée ne porte pas ce nom (comparaison normalisée) ou pas cette catégorie, la fiche est bloquée. |
| `private` | oui | Bloc du § 4.10, non vide. |

Une fiche de notes ne contient ni identité, ni sources, ni médias. Une seule fiche de notes par bouteille dans un même dossier. Elle ne crée jamais de bouteille : sans bouteille trouvée, elle est bloquée.

### 4.11 `quality` : contrôle qualité du préparateur

`missing_fields[]` (champs pertinents non trouvés), `warnings[]` (doutes, incohérences) et `notes_for_lionel`. Ces éléments sont affichés dans l'aperçu.

### 4.12 Extensions

Toute clé non prévue est refusée (`additionalProperties: false`), sauf les clés `x_…`, conservées dans le rapport mais non importées. Ce choix évite qu'une faute de frappe fasse disparaître silencieusement une donnée.

Une extension ne doit jamais porter une donnée privée : une clé `x_…` évoquant un prix, un achat ou un fournisseur est **refusée** dans une fiche de catalogue. Le prix du marché va dans un dossier de notes (`private.market_price_chf`, § 4.13).

Les nombres décimaux sont contrôlés à 10⁻⁹ près : `44.4` est bien un multiple de `0.1`, malgré la représentation binaire des nombres.

---

## 5. Sources, certitude et confiance

### 5.1 `sources[]`

| Champ | Obligatoire | Description |
|---|---|---|
| `id` | oui | `s1`, `s2`… unique dans la fiche. |
| `type` | oui | `officielle` (producteur ou distillerie), `specialisee` (presse, guide, site reconnu), `marchand`, `base_de_donnees`, `etiquette` (lue sur la bouteille), `lionel` (information donnée par Lionel), `autre`. |
| `title` | oui | Titre de la page ou du document. |
| `url` | non | `http(s)://` uniquement. |
| `publisher`, `language`, `retrieved_at` | non | Éditeur, langue (`fr`, `en`…), date de consultation. |
| `excerpt` | non | **300 caractères au maximum** : un court extrait justificatif, jamais une reproduction longue. |

Ordre de préférence, selon le cahier des charges : sources officielles, puis sources spécialisées identifiées et recoupées. Une source `marchand` ne suffit pas, seule, à établir un fait technique avec une confiance `haute`.

### 5.2 `provenance` : origine champ par champ

C'est une table dont la clé est le chemin du champ (`identity.abv`, `identity.cask`, `tasting.nose`, `aromas.families`…) et la valeur un objet `{certainty, confidence, source_ids, note}`. Les mêmes règles que pour les axes s'appliquent : `sourced` impose une source, et `verified_by_owner` est interdit.

Un champ rempli sans entrée de provenance est considéré comme `estimated`, de confiance `moyenne`, et l'aperçu le signale. La bonne pratique consiste à documenter au minimum le degré, l'âge, le fût, la région et les trois textes de dégustation.

### 5.3 Signification des niveaux

| Certitude | Sens |
|---|---|
| `unknown` | Non déterminé. |
| `estimated` | Déduit, interprété ou estimé par le préparateur. |
| `sourced` | Repris d'au moins une source citée. |
| `verified_by_owner` | Confirmé par Lionel dans l'application (jamais à l'import). |

| Confiance | Sens |
|---|---|
| `haute` | Source officielle, ou étiquette lisible, ou au moins deux sources concordantes. |
| `moyenne` | Une source spécialisée, ou une déduction solide. |
| `faible` | Source isolée ou fragile, déduction incertaine. |

---

## 6. Médias

### 6.1 Description d'un média

| Champ | Obligatoire | Description |
|---|---|---|
| `id` | oui | `m1`, `m2`… unique dans la fiche. |
| `file` | oui | `media/<record_id>/<nom>.<ext>`. |
| `kind` | oui | `original` (photo d'origine), `harmonized` (visuel harmonisé), `label`, `back_label`. |
| `primary` | non | Visuel principal proposé. Un seul par fiche, et uniquement de type `harmonized`. |
| `sha256` | oui | Empreinte SHA-256 du fichier, en hexadécimal minuscule. |
| `mime` | oui | `image/jpeg`, `image/png`, `image/webp`, `image/heic`. Contrôlé sur le contenu réel. |
| `bytes`, `width`, `height` | non (recommandés) | Taille et dimensions. |
| `origin` | oui | `photo_lionel`, `source_externe`, `derive`. |
| `rights` | si `source_externe` | `holder`, `license`, `source_id` (obligatoire), `notes`. Une image externe n'est utilisée que si son origine et ses droits sont appropriés. |
| `derived_from` | si `harmonized` | `id` de l'original dont le visuel est issu. |
| `processing` | si `harmonized` | `method`, `tool`, `template`, `checks`, `notes` (voir § 6.2). |
| `captured_at`, `notes` | non | |

### 6.2 Visuels harmonisés

- **Gabarit `et-transparent-v1` (préféré, décision 0015) :** bouteille détourée sur fond réellement transparent, WebP (ou PNG) avec canal alpha, portrait 4:5, bouteille à environ 85 % de la hauteur, centrée, sans fond, halo ni ombre incrustés (l'application les apporte), contours nets, proportions, couleurs et étiquette intactes. `processing.method` = `segmentation_composite`.
- **Gabarit `et-harmonise-v1` :** portrait 4:5, fond anthracite mat, halo ambré discret, ombre douce, bouteille à environ 80 % de la hauteur du cadre, jamais étirée ni coupée. Définition recommandée : au moins 1600 × 2000 px, en WebP ou JPEG de qualité élevée. L'application génère elle-même la miniature et l'image détaillée à partir de ce master.
- **`processing.method` :**
  - `segmentation_composite` : détourage de la photo d'origine puis composition sur fond standard. C'est la méthode préférée.
  - `generative_edit` : image produite ou retouchée par un modèle génératif. **Les visuels harmonisés par ChatGPT sont déclarés `generative_edit`** (décision du 20.12.2026) ; le validateur avertit sinon. **Elle est admise mais signalée.** Le cahier des charges interdit de régénérer la bouteille, d'inventer du texte ou de modifier l'étiquette, la forme ou les couleurs. L'aperçu impose alors une comparaison côte à côte avec l'original, et une validation explicite de l'image par Lionel, même lors d'une validation groupée.
  - `retouche_manuelle`, `aucun`.
- **`processing.checks`**, déclarés par le préparateur et vérifiés visuellement par Lionel : `label_text_preserved`, `shape_and_proportions_preserved`, `liquid_color_preserved`, `no_invented_elements`, `not_cropped_or_stretched`. Un contrôle à `false` produit un avertissement.
- Le niveau de remplissage n'est jamais inféré ni corrigé.

### 6.3 Originaux et confidentialité

- L'original reste **privé** et n'est accessible qu'à Lionel. Seul le visuel harmonisé validé peut être montré aux invités.
- À l'import, l'application **supprime les métadonnées EXIF de localisation** de toute image servie, et conserve l'original intact dans le stockage privé. Elle convertit le HEIC si nécessaire, corrige l'orientation et ré-encode les images servies.
- Les photos ne transitent jamais par le dépôt GitHub.

---

## 7. Données personnelles et circulation des dossiers

- Un dossier contenant des blocs `private` ou des photos de Lionel est une **donnée personnelle**. Il circule uniquement entre Lionel, ChatGPT (son espace) et l'application (envoi par l'espace d'administration). Il n'est jamais déposé dans GitHub.
- **Séparation obligatoire en 1.1** : un dossier « catalogue » sans donnée personnelle, puis un dossier « notes » (§ 4.13), importé après le catalogue et rattaché aux bouteilles existantes.
- L'application journalise l'import (qui, quand, quel dossier, empreintes), mais jamais le contenu des blocs `private` dans les journaux techniques.

---

## 8. Consignes de préparation pour ChatGPT ou Claude

1. Créer un `record_id` stable par bouteille, et ne plus le changer.
2. Commencer en `draft`, puis passer à `ready` seulement quand l'identification est sûre, les champs disponibles sont remplis, les sources citées et le visuel harmonisé contrôlé.
3. Remplir uniquement ce qui est établi. En cas de doute, laisser vide, mettre `null` (axe inconnu ; 0 signifie « absent » et doit être établi) ou baisser la confiance, et l'expliquer dans `quality.warnings`.
4. Toujours citer au moins une source pour un fait technique non lu sur l'étiquette. L'étiquette elle-même est une source de type `etiquette`.
5. Reformuler les descriptions. L'extrait de source reste court (300 caractères au maximum).
6. Ne remplir `private` qu'avec des informations données par Lionel, et uniquement dans un **dossier de notes** séparé (§ 4.13), rattaché par `target.catalogue_record_id`.
7. Calculer les SHA-256 des images après leur dernier enregistrement.
8. Vérifier le dossier avec le validateur (§ 10) avant de le transmettre. La version autonome `validateur-etif.mjs` ne demande aucune installation.
9. Ne jamais utiliser `verified_by_owner`, ni ajouter de champ de quantité.
10. Déclarer `generative_edit` pour tout visuel harmonisé produit par ChatGPT ; Lionel le valide individuellement.

---

## 9. Versionnement

- Le format suit le versionnement sémantique `MAJEUR.MINEUR.CORRECTIF`.
  - **CORRECTIF** : précision documentaire, aucun changement de schéma.
  - **MINEUR** : ajout de champs facultatifs ou de valeurs de liste. Un dossier 1.0 reste valide en 1.1.
  - **MAJEUR** : changement incompatible, avec un nouveau dossier de schémas `schema/v2/` et un convertisseur fourni.
- L'application déclare les versions qu'elle lit, par exemple « 1.0 à 1.2 ». Un dossier d'une version mineure plus récente, ou d'une autre version majeure, est **refusé avec un message clair** plutôt que lu partiellement.
- Les schémas publiés ne sont jamais modifiés après coup. Toute évolution donne une nouvelle version.
- Le format évolue avec le modèle de données : un nouveau champ en base n'entre dans ETIF que par une version mineure documentée.

### 9.1 Version 1.1.0 (modèle de fiche de la mission 1b-A)

| Ajout | Détail |
|---|---|
| Catégories | `calvados`, `eaux-de-vie` |
| `identity.type_details` | Caractéristiques propres au type (§ 4.3), contrôlées par catégorie |
| Axes : valeur 0 | 0 = absent ; 1 = très léger ; `null` = inconnu |
| `private.ratings[].value_for_money_10` | Rapport qualité-prix sur 10 (décision du plan 1b) ; l'ancien champ sur 5 devient obsolète |
| `private.market_price_chf` | Estimation du prix du marché suisse, administration seulement |
| Dossiers `catalogue` / `notes` (`package_kind`) | Données personnelles uniquement dans un dossier de notes rattaché (§ 4.13) |
| Visuels ChatGPT | Déclarés `generative_edit`, validation visuelle individuelle |

Compatibilité : une fiche 1.0 reste valide dans un dossier 1.1, mais ne peut pas utiliser ces ajouts (le validateur le signale). À l'import d'une fiche 1.0, la valeur d'axe 1 est conservée telle quelle (« très léger ») : elle n'est jamais convertie en « absent ».

### 9.2 Version 1.2.0 (revue ChatGPT du 20.12.2026)

| Ajout | Détail |
|---|---|
| Catégorie `vermouths-et-aperitifs` | « Vermouths et apéritifs » : vermouths et apéritifs à base de vin (un vermouth est un vin aromatisé, pas un spiritueux distillé). Aucune caractéristique par type pour l'instant. |

Compatibilité : une fiche 1.0 ou 1.1 reste valide dans un dossier 1.2 ; seule une fiche déclarée 1.2 peut utiliser cette catégorie (le validateur le signale). L'application et le validateur lisent 1.0 à 1.2 ; une version 1.3 ou plus est refusée.

---

## 10. Validation hors application

```
node scripts/validate-import.mjs chemin/vers/dossier.etimport     # dans le dépôt
node validateur-etif.mjs chemin/vers/dossier.etimport             # version autonome
```

La **version autonome** `validateur-etif.mjs` est un seul fichier qui contient les schémas et ses dépendances : elle fonctionne avec Node.js 18 ou plus, sans `npm install` (utile dans l'environnement d'analyse de ChatGPT). Elle se reconstruit avec `sh scripts/build-validator.sh` et n'est pas versionnée dans le dépôt.

Le script vérifie :

- les schémas JSON du manifeste et des fiches ;
- la concordance entre le manifeste et les fiches ;
- les empreintes SHA-256 ;
- le type réel des images ;
- les références aux sources et aux médias d'origine ;
- l'unicité du visuel principal ;
- la cohérence de la déclaration de données privées et la séparation catalogue / notes ;
- les caractéristiques par type et les valeurs propres à 1.1 et 1.2 ;
- pour un dossier de notes : bouteille visée unique et contrôle de rattachement ;
- les doublons internes au dossier, par identité normalisée ou image identique.

Il distingue les **erreurs** (dossier non conforme) et les **avertissements** (à examiner). Les mêmes contrôles sont refaits par l'application, qui ajoute la comparaison avec la collection existante.

---

## 11. Fonction d'import groupé dans l'application

### 11.1 Parcours de Lionel (Collection › Importer)

1. **Envoi** du dossier `.etimport.zip`, par envoi découpé en morceaux depuis l'administration, ou par dépôt SFTP dans un dossier privé s'il est trop volumineux.
2. **Analyse** en arrière-plan : décompression sécurisée, contrôles, détection des doublons. Une barre de progression s'affiche et l'analyse peut reprendre en cas d'interruption.
3. **Aperçu** : liste des fiches avec un état (✔ conforme, ⚠ avertissements, ✖ bloquée, ◌ brouillon), des filtres, et pour chaque fiche une vue fidèle à la future fiche de la carte. On y voit l'original et le visuel harmonisé côte à côte, les incertitudes, les sources, les champs manquants et les doublons possibles.
4. **Décision par fiche** : *créer une nouvelle bouteille*, *compléter ou mettre à jour une bouteille existante* (proposition champ par champ, § 11.4), *ignorer*. Lionel peut corriger un champ dans l'aperçu avant validation. Pour un dossier de notes, la seule décision est *rattacher* (à la bouteille trouvée et contrôlée) ou *ignorer*.
5. **Validation individuelle ou groupée** : on coche, puis on valide. La validation groupée exclut d'office les fiches bloquées, les brouillons, les doublons non tranchés et les visuels `generative_edit` non validés individuellement.
6. **Publication** : les bouteilles disponibles validées sont publiées si `publish_on_validation` le demande. L'anecdote et les avis externes demandent chacun une validation explicite (case dédiée, cochable en groupe).
7. **Rapport** consultable et exportable (JSON ou CSV), et **annulation** possible (§ 11.6).

### 11.2 Contrôles automatiques

| Niveau | Exemples |
|---|---|
| **Bloquant** (la fiche ne peut pas être validée) | Schéma non respecté. Version non prise en charge. Fichier manquant ou empreinte fausse. Type d'image falsifié. Image illisible. Source citée inexistante. `verified_by_owner`. Données privées non déclarées. |
| **Avertissement** (validation possible après examen) | Identification de confiance faible. Champ sans provenance. Retouche générative. Contrôle visuel à `false`. Doublon possible. Visuel hors gabarit (ratio, définition). Écart entre note sur 100 et détail. Source jamais citée. Fiche `ready` sans original. |
| **Information** | Champs manquants déclarés. Tags inconnus qui seront créés. Sous-catégorie libre. |

### 11.3 Détection des doublons

- **Dans le dossier**, et **contre la collection**, archives comprises.
- **Correspondance certaine :** même `package_id` et même `record_id` déjà importés (réimport d'une fiche), ou image identique (même SHA-256).
- **Correspondance probable :** clé d'identité normalisée (minuscules, sans accents ni ponctuation), composée de la catégorie, de la marque, producteur ou distillerie, du nom, de l'expression, de l'âge ou de la mention d'âge, du millésime, de l'édition, du lot, du volume et du degré. S'y ajoute une similarité approchée sur le nom et la marque. Le code-barres peut confirmer.
- **Variantes à ne pas confondre :** même nom mais âge, édition, lot, degré ou volume différents. Elles sont proposées comme « référence voisine », et non comme doublon.
- Un doublon non tranché bloque la validation groupée de la fiche, sans bloquer les autres.

### 11.4 Pas d'écrasement automatique : périmètre des mises à jour autorisées

| Import | Peut faire | Ne fait jamais |
|---|---|---|
| Catalogue, nouvelle bouteille | Créer la bouteille et tout ce qu'elle contient | — |
| Catalogue, bouteille existante (même `record_id` déjà importé ou doublon confirmé) | Compléter un champ vide (proposé coché) ; remplacer un champ rempli (proposé **non coché**, choix champ par champ) ; ajouter sources, médias, avis externes | Changer le statut Disponible / Terminée ; dépublier ou publier une bouteille déjà importée ; supprimer quoi que ce soit ; toucher aux données personnelles ; modifier un champ `verified_by_owner` sans confirmation supplémentaire |
| Notes, bouteille rattachée | Ajouter des évaluations et des acquisitions (doublons exacts ignorés) ; renseigner favori, intention de racheter, notes et prix de marché **s'ils sont vides** | Créer une bouteille ; remplacer une évaluation ou une acquisition existante ; remplacer une valeur déjà renseignée sans que Lionel coche ce champ ; modifier les faits de la bouteille |

Règles détaillées :

- Une fiche reconnue comme existante n'est **jamais appliquée directement**. L'application calcule un **différentiel champ par champ** (valeur actuelle, valeur proposée, sources), où chaque champ est accepté ou refusé.
- Par défaut, un champ vide en base peut être *complété*. Un champ déjà rempli n'est *remplacé* que si Lionel coche ce champ. Un champ marqué `verified_by_owner` est verrouillé et exige une confirmation supplémentaire.
- Les éléments additifs (évaluations, acquisitions, sources, médias) sont **ajoutés**, jamais substitués, avec détection des doublons exacts : même date, même note, même image.
- La valeur remplacée est conservée dans le journal d'import, pour l'annulation.

### 11.5 Ce que crée une fiche validée

Elle crée la bouteille, ses médias, ses axes, familles et tags, ses sources et la provenance par champ, son anecdote et ses avis externes (en attente de validation propre, si non cochés), et ses données privées. La certitude importée est conservée telle quelle. Lionel peut ensuite marquer un champ `verified_by_owner` depuis la fiche.

### 11.6 Rapport et annulation

- **Rapport :** dossier, version, empreinte, date, nombre de fiches créées, complétées, ignorées ou bloquées, avertissements acceptés, liens vers chaque bouteille, décisions prises sur les doublons.
- **Annulation d'un import entier ou d'une fiche :** l'application retire uniquement ce que l'import a écrit, d'après le journal `import_changes` : bouteilles créées, médias, sources, évaluations et acquisitions ajoutés, valeurs remplacées (restaurées).
- **Historique ultérieur toujours préservé :** les évaluations, commentaires, acquisitions, dégustations, notes d'invités et modifications faites **après** l'import ne sont jamais supprimés ni modifiés par une annulation. Une bouteille créée par l'import qui a reçu un tel historique n'est pas supprimée : elle est dépubliée et signalée « issue d'un import annulé », et Lionel décide ensuite. Un champ modifié par Lionel après l'import garde sa valeur actuelle ; le rapport d'annulation le mentionne.
- L'annulation montre d'abord ce qui sera retiré et ce qui sera conservé, puis demande confirmation. Elle est elle-même journalisée et possible pendant **90 jours** (décision de Lionel du 20.12.2026), puis seul le rapport est conservé. Une sauvegarde automatique est prise avant toute validation d'import.

### 11.7 Modèle de données ajouté (migrations additives)

| Table | Rôle |
|---|---|
| `import_batches` | Un envoi : `package_id`, version, titre, producteur, empreinte de l'archive, statut (`uploaded` → `analyzing` → `ready_for_review` → `partially_applied`/`applied` → `reverted`), auteur, dates, chemin privé du dossier. |
| `import_items` | Une fiche du lot : `record_id`, JSON validé, statut (`blocked`, `draft`, `pending`, `validated`, `skipped`, `reverted`), décision (`create`, `update`, `skip`), bouteille cible, résultats de contrôle, différentiel. |
| `import_changes` | Journal des écritures appliquées (table, ligne, champ, ancienne et nouvelle valeur), pour l'annulation. |
| `sources`, `field_provenance`, `external_ratings`, `owner_bottle_notes` | **Déjà créées au sous-lot 1b-A** (PR 11). |
| `bottles` | Ajout au lot 1c : `import_package_id`, `import_record_id` (rattachement des notes), `barcode`. Les autres colonnes ETIF existent depuis 1b-A. |
| `owner_bottle_notes` | Ajout au lot 1c : `market_price_chf` (privé, administration seulement). |
| `media` | Ajout au lot 1c : `processing` (JSON), `needs_owner_review`. |

Correspondance principale : `identity.*` → `bottles` ; `axes.*` → `bottle_axis_values` ; `aromas.families` → `bottle_aroma_family` ; `aromas.tags` → `tags`/`tag_synonyms` ; `story` → `bottles.story_text` plus sources, avec `story_validated_at` posé par Lionel ; `private.acquisitions` → `acquisitions` ; `private.ratings` → `owner_ratings` ; `media` → `media`, avec variantes générées par l'application.

### 11.8 Sécurité et exploitation

- **Authentification, alignée sur les décisions passkey :** envoi, analyse et aperçu réservés à l'administrateur connecté (passkey, ou mot de passe et TOTP). **Validation d'un import, import d'un dossier de notes et annulation** exigent une **confirmation récente** (15 minutes) par passkey ou par mot de passe et TOTP, comme les accès invités. L'ajout d'une passkey reste la seule opération qui exige le mot de passe et le TOTP. Taille maximale configurable. Envoi découpé en morceaux, car les limites PHP d'Infomaniak (`upload_max_filesize`, `post_max_size`, `max_execution_time`) sont **à mesurer sur TEST**.
- Décompression défensive : aucun chemin absolu ni `..` (zip-slip), pas de liens symboliques, plafond du nombre de fichiers et de la taille décompressée (bombe zip), extensions et types autorisés seulement.
- Images décodées et ré-encodées côté serveur. Les métadonnées de localisation sont supprimées des images servies.
- Traitement par étapes courtes, compatibles avec le WebCron (15 minutes) ou pilotées par le navigateur, avec reprise des erreurs.
- Les dossiers envoyés sont stockés dans le disque privé, hors dossier public, et supprimés après la fin de la durée de conservation de l'annulation.
- Les fichiers `.etimport` et le dossier `/imports` sont ignorés par Git.

### 11.9 Place dans le planning

L'import groupé devient un **lot 1c** inséré après le lot 1b (carte, fiche, collection, évaluations) et avant le lot 2 (IA et harmonisation intégrées). La préparation par ChatGPT se fait hors de l'application, donc la reprise des bouteilles n'attend pas les fonctions d'IA. Le lot pilote de 5 à 10 bouteilles peut être importé en TEST dès la fin du lot 1c, après le test de sauvegarde et restauration.

Le modèle de fiche est stabilisé par le sous-lot 1b-A et ETIF 1.1 en est le miroir. Découpage et prérequis : plan du lot 1c.

Tests prévus : dossiers d'exemple (catalogue et notes) valides ; rattachement des notes (bouteille introuvable, nom ou catégorie différents, aucun écrasement) ; annulation préservant l'historique ultérieur ; chaque règle bloquante (un cas par règle) ; doublon certain, probable et variante ; réimport du même dossier sans création de doublon ; mise à jour champ par champ sans écrasement ; validation groupée excluant les cas à risque ; annulation complète et partielle, y compris après modification ; zip-slip et bombe zip ; suppression GPS ; absence de toute donnée privée dans la projection invitée et dans les journaux.

---

## 12. Questions ouvertes

1. **ChatGPT :** peut-il calculer les SHA-256 et exécuter le validateur dans son environnement d'analyse ? Si ce n'est pas le cas, Lionel, ou Claude sur demande, lance la validation avant l'import.
2. **ChatGPT :** son outil d'image produit-il un détourage fidèle (`segmentation_composite`) ou une image régénérée (`generative_edit`) ? La réponse détermine le niveau de contrôle demandé à Lionel.
3. **Lionel :** préférez-vous des dossiers mélangeant catalogue et notes personnelles, ou deux dossiers séparés (recommandé) ?
4. **Lionel :** durée de conservation de l'annulation (90 jours proposés).
5. ~~Catégories Calvados et Eau-de-vie~~ : **décidé** (plan 1b validé), ajoutées en 1.1.

---

## Annexes

Les schémas et l'exemple font foi dans le dépôt :

- Manifeste : [`schema/v1/manifest.schema.json`](schema/v1/manifest.schema.json)
- Fiche : [`schema/v1/record.schema.json`](schema/v1/record.schema.json)
- Exemple fictif : [`exemple/exemple-fictif.etimport/`](exemple/exemple-fictif.etimport/)

La version autonome transmise à ChatGPT reproduit ces fichiers en annexe.
