# L’Entre-Temps — Mission 0 : proposition d’architecture et plan de réalisation

**Auteur :** Claude (Opus 5.5), pour Lionel Emery, à relire avec ChatGPT
**Date :** 20 décembre 2026
**Référentiel :** cahier des charges v0.15 (fichier `Cahier_des_charges_Spiritueux_v0.1.md`) et note « Mission 0 » du 20.12.2026
**Statut :** proposition. Aucun code, aucun compte, aucun service acheté, aucun déploiement.

> **Mise à jour du 20.12.2026 :** orientation validée par Lionel. Les ajustements issus de la revue de ChatGPT figurent dans `LEntre-Temps_Mission_0_Ajustements_v1.1.md`, qui prévaut sur ce document pour les points qu’il traite (notamment Laravel 13, absence de cache hors ligne au lancement, sessions de carte rattachées au lien).

---

## 0. Résumé en une page

| Sujet | Proposition |
|---|---|
| **Pile** | Application monolithique **Laravel (PHP 8.5) + MariaDB 10.11**, interface **React + TypeScript** compilée par Vite et servie par Laravel (même domaine). PWA installable. |
| **Hébergement** | **Infomaniak Hébergement Web** (pas l’offre Starter, pas de Serveur Cloud). Deux sites sur le même hébergement : `test.` et production. Coût vérifié : dès **CHF 10.91/mois HT** (facturation annuelle). |
| **Pourquoi PHP plutôt que Node.js** | L’Hébergement Web n’inclut qu’**un seul site Node.js**, alors que l’environnement TEST séparé en exige deux. PHP y est natif (20 sites et plus), sans processus à surveiller. |
| **Sécurité** | Projection invités **filtrée côté serveur** (liste blanche de champs), deux bundles JS distincts (invité / admin), admin par mot de passe et **double authentification TOTP**, lien de carte à jeton révocable, invités par **lien magique e-mail**. |
| **IA** | Fournisseur interchangeable derrière une interface. Proposition par défaut : **Claude Sonnet 5.5** (identification et enrichissement, avec recherche web), **Claude Opus 5.5** (conseils d’achat et analyse d’offre), **Claude Haiku 5.5** (conseil invité en langage naturel), **Photoroom Remove Background** pour le détourage, composition du visuel par notre propre code (aucune régénération de la bouteille). |
| **Coûts IA estimés** | Reprise des 80 bouteilles : **≈ CHF 30 à 50** au total. Usage courant : **≈ CHF 3 à 16 par mois** selon l’intensité, plafond configurable (défaut proposé : CHF 20/mois). Tout fonctionne sans IA, hors fonctions explicitement IA. |
| **Plan** | 7 lots (1a, 1b, 2 à 6), chacun avec branche, PR, tests et captures. **Export et restauration de base avancés au lot 1**, avant l’entrée des vraies données. Comparateur rattaché au lot 1 (absent du découpage initial). |
| **Décisions bloquantes** | Seulement trois : (1) dépôt GitHub privé, (2) validation de la pile, (3) offre Infomaniak et sous-domaines, cette dernière ne bloquant que le premier déploiement TEST. |

**Accès manquant signalé :** la maquette `carte-spiritueux-edition-nocturne…chatgpt.site` affiche « Connexion requise — Continuer avec ChatGPT » (HTTP 401). Je ne l’ai pas consultée et ne me suis pas connecté. Toute l’analyse UX ci-dessous repose sur le cahier des charges et les décisions de la note Mission 0. Le code de la maquette, partagé dans le dépôt, permettra de vérifier l’alignement au lot 1b.

---

## 1. Analyse du cahier des charges

### 1.1 Exigences par lot et par écran

Légende : **I** = impératif, **C** = complémentaire, **O** = optionnel/évolution.

#### Invités

| Écran | Exigence | Prio. | Lot |
|---|---|---|---|
| La carte | Ouverture directe sur la collection, sans écran d’accueil, via lien/QR | I | 1b |
| La carte | Recherche instantanée insensible casse/accents, mots partiels, fautes, synonymes, négations (« sans tourbe ») | I | 1b |
| La carte | Sélecteur dynamique des catégories présentes + bouton « Affiner » (filtres et tris repliés, appliqués sans validation) | I | 1b |
| La carte | Galerie (défaut) / liste compacte, sans menu supplémentaire | I | 1b |
| La carte | Seules les bouteilles Disponibles | I | 1b |
| La carte | En-tête : logo centré au repos (mobile), compactage progressif, logo en haut à gauche, bandeau opaque fixe ; pas de bouteille ni de pressoir dans le bandeau titre | I | 1b |
| La carte | Dernières fiches consultées | C | 1b |
| La carte | Consultation hors connexion de la dernière version synchronisée | O | 6 |
| Fiche | Photo, identité, descriptif, actions ; puis dans cet ordre, tout visible : signature aromatique, nez/bouche/finale, histoire (si vérifiée), profil gustatif à échelles | I | 1b |
| Fiche | Valeurs inconnues masquées, estimations signalées, sources repliables | I | 1b |
| Fiche | Balayage précédent/suivant dans le périmètre d’origine, flèches et clavier, compteur, pas de boucle, retour sans perte de position | I | 1b |
| Fiche | Favori près du titre ; zone d’avis au bas de fiche, l’enregistrement ne ferme pas la fiche, avertissement si avis non enregistré | I | 3 |
| Fiche | Notes et commentaires de Lionel selon deux réglages globaux (masqués par défaut) | I | 1b |
| Fiche | Évaluations externes sourcées, distinctes des faits | C | 2 |
| Comparateur | 2 à 4 références, ajout/retrait/remplacement, tableau aligné, défilement horizontal mobile, filtre « différences seulement », retour sans perte | I | 1b |
| Comparateur | Suggestions de références au profil proche | C | 3 |
| Me conseiller | Saisie libre, type de spiritueux, trois curseurs (fruité, douceur, intensité), « Affiner mes préférences » replié (5 autres axes), résultats auto-actualisés | I | 3 |
| Me conseiller | Classement local instantané sans IA ; explication des correspondances ; résultat honnête si aucune correspondance | I | 3 |
| Me conseiller | Langage naturel par IA (temporisation, annulation, cache) | C | 3 |
| Mes découvertes | Favoris, appréciations (5 niveaux), commentaires, historique, y compris bouteilles archivées associées | I | 3 |
| Mes découvertes | Récupération sur un autre téléphone (lien magique e-mail) | I | 3 |
| Mes découvertes | Empreinte gustative déduite, corrigeable | C | 3 |
| Mes découvertes | Export et suppression de ses données | I | 3 |
| Dégustation (contextuelle) | Accès par lien/QR dédié, fiches de l’événement, mode aveugle garanti côté serveur, récapitulatif | C | 5 |

#### Lionel (admin)

| Écran | Exigence | Prio. | Lot |
|---|---|---|---|
| Connexion | Authentification réelle, sans paramètre d’URL ; aucun bouton admin côté invité | I | 1a |
| Collection | Onglets Disponible / Terminée, recherche, « Ajouter » toujours accessible, menu Modifier / Évaluer / Marquer terminée / Restaurer | I | 1b |
| Collection | Création/modification manuelle complète sans IA | I | 1b |
| Collection | Archivage avec annulation rapide, réactivation, suppression définitive exceptionnelle confirmée | I | 1b |
| Collection | Actions groupées simples (catégorie, statut) | C | 1b |
| Collection | Détection de doublons (expression, millésime, édition) | I | 2 |
| Ajout | Photo → identification → enrichissement sourcé → harmonisation → aperçu original/résultat → validation | I | 2 |
| Ajout | Mode série (plusieurs photos, arrière-plan, reprise de brouillon, « Enregistrer et ajouter la suivante ») | I | 2 |
| Ajout | Contrôle qualité automatique ; audit global à la demande | C | 2 |
| Ajout | Code-barres | O | — |
| Fiche admin | Même fiche enrichie des données privées (prix, achat, notes) | I | 1b |
| Évaluer | Note rapide /100 ou détaillée (5 × /20), rapport qualité-prix séparé, évaluations multiples datées | I | 1b |
| Achats | Mon profil, Suggestions, Analyser une offre, Liste d’envies | C | 4 |
| Dégustations | Création manuelle/IA, exclusions propres, niveau d’exigence, aveugle, historique | C | 5 |
| Plus | Réglages notes/commentaires, avis invités (filtres), accès et QR de la carte, aperçu invité, paramètres (catégories, tags, IA, e-mail), sauvegardes | I | 1b à 4 |
| Plus | Statistiques (actives/archivées, catégories, valeur d’achat agrégée) | C | 4 |
| Plus | Export CSV/JSON + photos, restauration testée | I | 1b (base), 4 (complet) |

### 1.2 Contradictions, ambiguïtés et manques

| # | Constat | Proposition par défaut | Bloquant ? |
|---|---|---|---|
| A1 | **Signature aromatique** et **profil gustatif** utilisent tous deux des « échelles horizontales ». Risque de doublon visuel. | Signature = pictogrammes des familles présentes + 3 axes clés (fruité, douceur, intensité) en mini-jauges. Profil = les 8 axes complets avec niveau de certitude. | Non |
| A2 | Balayage « gauche = suivante, droite = précédente » : le sens du geste ou le côté de l’écran ? | Geste vers la gauche = fiche suivante (convention des galeries mobiles). | Non |
| A3 | Le **comparateur** est décrit en 3.2 (fiche, P0) mais n’apparaît dans aucun lot. | Le rattacher au lot 1b. | Non |
| A4 | **Export/restauration** au lot 4, alors que les vraies bouteilles entrent dès le lot 2. | Export complet et restauration de base au lot 1b, enrichissement au lot 4. | Non |
| A5 | **Hors ligne** + **lien révocable** : une carte en cache reste lisible sur un téléphone après révocation. | Cache limité à la projection publique, expiration 7 jours, purge à la prochaine connexion si le jeton est révoqué. À accepter comme limite connue. | Non |
| A6 | « Mutualisé » et « Node.js » : l’Hébergement Web n’inclut qu’1 site Node.js. | Pile PHP (voir §2). | Oui (validation de pile) |
| A7 | Envoi d’e-mail : sans offre mail, l’hébergement est limité à 50 e-mails non authentifiés via `mail()`. | Utiliser l’adresse e-mail incluse dans l’Hébergement Web, en SMTP authentifié (quota du service mail, 200 à 500 par 24 h). Largement suffisant. | Non (lot 3) |
| A8 | « Bibliothèques de profils proches » (4.4) : notion non définie. | Interpréter comme « références de la collection au profil proche ». À confirmer par ChatGPT. | Non |
| A9 | Archivées invisibles pour les invités, mais visibles dans l’historique de l’invité qui les a goûtées. | Règle serveur : une bouteille archivée n’est servie à un invité que s’il possède une appréciation, un favori ou une participation à un événement qui la référence. | Non |
| A10 | Évaluations externes : reprise de notes de sites tiers (droits, conditions d’utilisation). | Ne stocker que la note, l’échelle, l’auteur/publication, la date et le lien. Aucune copie de critique. | Non |
| A11 | Nom de fichier « v0.1 » mais version interne 0.15. | Renommer le fichier en v0.15 dans le dépôt pour éviter les confusions. | Non |
| A12 | Le paramètre `?admin=1` de la maquette ne doit exister sous aucune forme en production. | Test E2E dédié (§6). | Non |
| A13 | Photos iPhone en HEIC. | Conversion et réduction côté navigateur (canvas → JPEG/WebP) avant envoi, conversion serveur en secours si ImageMagick le permet (à vérifier). | Non |
| A14 | Lot 3 : « aide au choix IA ». Le classement local (sans IA) n’est rattaché à aucun lot. | Classement local et IA tous deux au lot 3. Le menu « Me conseiller » reste visible dès le lot 1b avec un état « bientôt » en TEST seulement. | Non |

### 1.3 Valeurs par défaut proposées (modifiables)

| Sujet | Défaut | Justification |
|---|---|---|
| Verrouillage carte | Lien à jeton aléatoire (128 bits) sans code, révocable et renouvelable depuis Plus ; code à 4–6 chiffres activable | Simplicité pour les invités ; le jeton n’est pas devinable ; le code reste possible. |
| Échelle de Lionel | Note rapide /100 ; mode détaillé facultatif 5 × /20 (nez, bouche, finale, équilibre, plaisir) ; qualité-prix 1–5 séparé | Conforme au CDC ; somme du détail = note globale. |
| Échelle invités | 5 niveaux libellés du CDC | Validé. |
| Statuts | Disponible, Terminée | Validé. |
| Catégories initiales | Whisky, Rhum, Gin, Cognac, Armagnac, Tequila, Mezcal, Vodka, Autres spiritueux, Liqueurs ; sous-catégories libres | Liste du CDC. |
| Axes gustatifs | Fruité, Boisé, Douceur perçue, Épices, Fumé/tourbé, Intensité, Complexité, Fraîcheur/végétal ; 5 niveaux + inconnu | Liste du CDC. |
| Familles aromatiques | Fruité, Boisé, Gourmand, Épicé, Fumé, Floral, Végétal, Minéral, Marin, Céréalier | CDC + deux familles fréquentes pour whisky et rhum. |
| Plafond IA | CHF 20/mois, blocage doux à 80 % (alerte), dur à 100 % | Ordre de grandeur des scénarios (§4.6). |
| Session admin | 12 h d’inactivité, 30 jours max avec TOTP sur appareil de confiance | Confort sans affaiblir. |
| Session invité | 180 jours glissants ; lien magique valable 15 minutes, usage unique | Retour d’une visite à l’autre. |
| Sauvegardes | Quotidienne Infomaniak (7 jours) + export applicatif hebdomadaire conservé 8 semaines + export manuel avant chaque mise en production | Double niveau, restauration testée. |

---

## 2. Architecture recommandée et alternatives

### 2.1 Ce qui a été vérifié chez Infomaniak (pages consultées le 19–20.12.2026)

| Élément | Hébergement Web | Source |
|---|---|---|
| Prix | dès CHF 10.91/mois HT, facturation annuelle par défaut, 30 jours d’essai | [Tarifs et caractéristiques](https://www.infomaniak.com/fr/hebergement/tarifs-et-caracteristiques) |
| Espace | dès 250 Go SSD, trafic illimité | idem |
| Sites | 20 à 100 sites ; **1 site Node.js** | idem, [Hébergement Node.js](https://www.infomaniak.com/fr/hebergement/hebergement-nodejs) |
| Langages | PHP 8.5, Node.js, Python | idem |
| `max_execution_time` | 60 à 300 s | idem |
| `memory_limit` | 640 à 1280 Mo | idem |
| Base de données | MariaDB 10.11, nombre et taille illimités | idem |
| SSH | Oui (WebSSH) | idem |
| Tâches planifiées | WebCron (appel d’URL), **toutes les 15 minutes au minimum** sur mutualisé | [FAQ 2161](https://www.infomaniak.com/fr/support/faq/2161/planifier-des-taches-sur-hebergement-web) |
| Sauvegardes | Quotidiennes, 7 jours de rétention | Tarifs |
| SSL | Let’s Encrypt inclus | Tarifs |
| E-mail | 1 adresse incluse ; quotas 200 à 500 envois/24 h selon l’offre mail ; 50 via `mail()` sans offre | [FAQ 2065](https://www.infomaniak.com/fr/support/faq/2065/comprendre-les-limites-de-mails-sortants) |
| Images | ImageMagick « installé de manière standard » ; GD « souvent pré-installée » ; extension PHP `imagick` installable | [FAQ 322](https://www.infomaniak.com/fr/support/faq/322/installer-imagemagick-et-alternatives) |
| Ports | Sortants uniquement (suffit pour appeler les API IA) | Tarifs |
| Serveur Cloud Managé | dès CHF 38.41/mois, CRON à la minute, ressources garanties | Tarifs |

**Reste à vérifier sur le compte réel de Lionel** (aucun de ces points ne bloque le démarrage du développement) :
1. Lionel dispose-t-il déjà d’un Hébergement Web (et non du Starter gratuit, qui n’a ni PHP ni base de données) ?
2. Valeur réglable de `max_execution_time` (on vise 300 s sur TEST et PROD).
3. Présence effective de l’extension PHP `imagick` et du support HEIC/WebP ; sinon GD suffit pour la composition (WebP pris en charge par GD).
4. Possibilité de faire pointer la racine d’un site vers le sous-dossier `public/` de Laravel (pratique standard chez Infomaniak, à confirmer dans le Manager).
5. Accès SSH avec `composer` disponible, ou déploiement d’un artefact déjà construit (prévu par défaut, voir §2.4).
6. Domaine : existant ou à acheter ; prix non vérifié dans cette mission.

### 2.2 Options comparées

| Critère | **A. Laravel + React sur Hébergement Web** (recommandé) | B. Node.js (Fastify ou SvelteKit) sur Hébergement Web | C. Serveur Cloud Managé (PHP ou Node) | D. Front statique + services tiers (Supabase, Vercel…) |
|---|---|---|---|---|
| TEST + PROD | Oui, 2 sites PHP inclus | **Non vérifié** : 1 site Node inclus, un 2e nécessite un autre hébergement ou une option dont le prix est inconnu | Oui | Oui |
| Tâches longues (IA 20–120 s) | Dans la requête (≤ 300 s) ou par étapes pilotées par le navigateur | Processus persistant, plus naturel | Idéal | Fonctions serverless à durée limitée |
| Tâches planifiées | WebCron 15 min | Processus interne | CRON 1 min | Service tiers |
| Sécurité intégrée | CSRF, sessions, hachage, validation, limitation de débit, chiffrement : natifs Laravel | À assembler | Selon pile | Répartie entre services |
| Maintenance | Très faible, aucun processus à surveiller | Moyenne (redémarrages, versions Node) | Plus élevée | Plusieurs comptes et facturations |
| Coût fixe | dès CHF 10.91/mois | idem (+ 2e site ?) | dès CHF 38.41/mois | Variable, souvent gratuit puis payant |
| Données en Suisse | Oui | Oui | Oui | Non garanti |
| Adéquation à 80 références | Excellente | Bonne | Surdimensionné | Dispersé |

**Recommandation : option A.** Elle respecte l’hébergement envisagé, garantit TEST et PROD sans surcoût et réduit au minimum ce que Lionel aura à maintenir. Le seul point faible, l’absence de processus permanent, est compensé par le découpage des traitements IA en étapes courtes (§2.5). L’option B redeviendrait intéressante si Infomaniak confirme un 2e site Node.js à coût faible.

### 2.3 Vue d’ensemble

```mermaid
flowchart LR
  subgraph Navigateur
    G[Bundle invité React<br/>PWA, cache public seulement]
    A[Bundle admin React<br/>chargé après authentification]
  end
  subgraph Infomaniak["Infomaniak Hébergement Web"]
    L[Laravel 12<br/>routes web + API JSON]
    Q[(MariaDB 10.11<br/>données + file de tâches)]
    S[/stockage privé hors webroot<br/>originaux, masters/]
    P[/médias publics de carte<br/>servis par contrôleur/]
    C[WebCron 15 min<br/>file, sauvegardes, purge]
  end
  subgraph Externes["Services externes (optionnels)"]
    IA[Fournisseur LLM<br/>vision + recherche web]
    BG[Détourage<br/>Photoroom]
    M[SMTP Infomaniak]
  end
  G -- jeton carte / session invité --> L
  A -- session admin + TOTP + CSRF --> L
  L --> Q
  L --> S
  L --> P
  C --> L
  L -- appels serveur uniquement --> IA
  L --> BG
  L --> M
```

### 2.4 Composants et dépendances

| Couche | Choix | Rôle |
|---|---|---|
| Langage serveur | PHP 8.5 | Natif sur l’hébergement |
| Framework | Laravel 12 (version stable au démarrage, à confirmer) | Routage, ORM, migrations, auth, file de tâches (pilote `database`), mail, chiffrement, limitation de débit |
| Auth SPA | Laravel Sanctum (mode cookie, même domaine) | Sessions + jeton CSRF |
| 2FA | Laravel Fortify (TOTP) | Double authentification admin |
| Images | Intervention Image (pilote Imagick ou GD) | Rotation EXIF, recadrage, composition, miniatures, suppression des métadonnées |
| Client IA | Interface `AiProvider` maison + SDK officiel PHP du fournisseur retenu | Fournisseur interchangeable |
| Frontend | React 19 + TypeScript + Vite, React Router | Deux points d’entrée : `guest` et `admin` |
| Recherche invité | Index local (MiniSearch ou équivalent) sur la projection publique + taxonomie de synonymes servie par l’API | Instantané, hors ligne, sans IA |
| PWA | Service worker (Workbox via plugin Vite) | Cache de la projection publique et des miniatures seulement |
| Styles | CSS modules ou Tailwind avec jetons de la charte (anthracite #19181C, ardoise #38363B, chêne #D1A16B, ambre #D6AD67, violet #9563D7) | Repris de la maquette quand son code sera disponible |
| Tests | Pest (unitaires et intégration PHP), Vitest (front), Playwright (E2E, émulation iPhone/Android) | §6 |
| CI | GitHub Actions : lint, tests, build, artefact | Pas de déploiement automatique en PROD |
| Déploiement | Artefact construit en CI (vendor + assets), envoyé par SFTP/rsync sur TEST ; PROD par commande manuelle après validation | Pas besoin de Node sur le serveur |

Choix du frontend : React est proposé parce que les maquettes générées par ChatGPT le sont très souvent, ce qui faciliterait la reprise de composants. **Si le code de la maquette est en Vue ou en Svelte, j’aligne le choix sur la maquette.** Ce point n’est pas bloquant.

### 2.5 Traitements longs sans processus permanent

- **Ajout assisté interactif :** le navigateur de Lionel enchaîne des étapes courtes (`identifier`, `enrichir`, `détourer`, `composer`, `contrôler`). Chaque étape est un appel serveur qui reste sous 60 à 300 s et enregistre son résultat dans `ai_jobs`. Si l’onglet est fermé, le brouillon reste en base et reprend à l’étape suivante.
- **Mode série (80 bouteilles) :** les photos sont téléversées d’abord, puis traitées une par une par le même mécanisme tant que la page est ouverte. WebCron reprend les étapes en attente toutes les 15 minutes en cas d’abandon.
- **Lots non interactifs** (audit global) : possibilité d’utiliser l’API Batch du fournisseur (−50 % sur les jetons chez Anthropic), relevée par WebCron.
- **Conseil invité :** classement local instantané dans le navigateur ; l’appel IA éventuel est temporisé (≈ 600 ms après la dernière frappe), annulable et mis en cache par empreinte de requête.

### 2.6 Coûts récurrents hors IA

| Poste | Montant | Statut |
|---|---|---|
| Infomaniak Hébergement Web | dès CHF 10.91/mois HT, soit ≈ CHF 131/an HT | Vérifié (page tarifs) |
| Domaine | Non chiffré | À vérifier (peut-être déjà détenu) |
| E-mail transactionnel | Adresse incluse dans l’hébergement | Vérifié, quotas à confirmer selon l’offre |
| GitHub privé | Gratuit pour un dépôt personnel (à confirmer selon le compte) | À vérifier |
| Photoroom | Uniquement les mois d’utilisation (voir §4) | Vérifié partiellement |

---

## 3. Modèle de données

### 3.1 Principes

1. **Catalogue public** (`bottles` et tables descriptives) séparé des **données privées de Lionel** (`acquisitions`, `owner_ratings`, `owner_bottle_flags`, `wishlist_items`, analyses) et des **données des invités** (`guest_*`). Aucune jointure vers une table privée dans les requêtes invités.
2. **Projection publique explicite :** une classe `PublicBottleResource` liste les champs autorisés. Tout nouveau champ est privé par défaut.
3. **Identifiants :** UUID v7 pour les entités exposées (bouteilles, médias, invités, événements), afin d’éviter l’énumération. Entiers internes pour les tables de liaison.
4. **Archivage, pas suppression :** `status = finished` et `archived_at`. Les historiques référencent toujours la bouteille. La suppression définitive est exceptionnelle et confirmée ; elle anonymise d’abord les références d’historique.
5. **Données sourcées :** chaque valeur importée peut être reliée à une source, avec une certitude (`verified`, `sourced`, `estimated`, `unknown`).
6. **Migrations versionnées** (migrations Laravel), jamais de modification manuelle du schéma en PROD ; chaque migration a son retour arrière testé en TEST.

### 3.2 Diagramme relationnel (simplifié)

```mermaid
erDiagram
  categories ||--o{ categories : "parent"
  categories ||--o{ bottles : classe
  bottles ||--o{ media : illustre
  bottles ||--o{ bottle_axis_values : profil
  axes ||--o{ bottle_axis_values : axe
  bottles }o--o{ aroma_families : "bottle_aroma_family"
  bottles }o--o{ tags : "bottle_tag"
  tags ||--o{ tag_synonyms : synonymes
  sources ||--o{ field_sources : justifie
  bottles ||--o{ field_sources : champ
  bottles ||--o{ external_ratings : evaluations
  sources ||--o{ external_ratings : provenance
  bottles ||--o{ acquisitions : "achat (privé)"
  bottles ||--o{ owner_ratings : "note Lionel (privé)"
  bottles ||--o| owner_bottle_flags : "favori, rachat (privé)"
  guests ||--o{ guest_sessions : appareils
  guests ||--o{ magic_links : connexion
  guests ||--o{ guest_ratings : apprecie
  bottles ||--o{ guest_ratings : "est appréciée"
  guests ||--o{ guest_favorites : favoris
  guests ||--o{ guest_views : historique
  guests ||--o| guest_taste_profiles : empreinte
  events ||--o{ event_steps : parcours
  bottles ||--o{ event_steps : etape
  events ||--o{ event_exclusions : exclut
  bottles ||--o{ event_exclusions : "exclue"
  events ||--o{ event_participants : participants
  guests ||--o{ event_participants : participe
  wishlist_items }o--o| bottles : "converti en"
  purchase_analyses ||--o{ offers : offres
  acquisition_searches ||--o{ offers : propositions
  bottle_drafts ||--o{ ai_jobs : etapes
  card_access_links
  settings
  ai_usage_ledger
  audit_log
```

### 3.3 Tables principales

| Table | Champs clés | Visibilité |
|---|---|---|
| `categories` | id, parent_id, nom, slug, ordre, `relevant_fields` (JSON : champs pertinents pour la catégorie) | Publique |
| `bottles` | uuid, category_id, status (`available`/`finished`), nom, marque, expression, producteur, distillerie, embouteilleur, pays, région, abv, âge, mention sans âge, millésime, édition, batch, fût/maturation, contenance, descriptif, caractère, nez, bouche, finale, `story_text`, `story_source_id`, `story_validated_at`, `published_at`, `archived_at` | Publique (champs listés), sauf brouillons |
| `axes` / `bottle_axis_values` | axe, valeur 1–5 ou NULL (inconnu), certitude, source_id | Publique |
| `aroma_families`, `tags`, `tag_synonyms` | libellés, synonymes, abréviations, termes de négation associés | Publique |
| `sources`, `field_sources` | url, titre, éditeur, type (`official`, `specialist`, `retailer`), date de consultation, champ justifié, confiance | Admin ; seules les références validées apparaissent sur la fiche |
| `external_ratings` | note, échelle, auteur/publication, date, source_id | Publique (si validée) |
| `media` | uuid, bottle_id, type (`original`, `harmonized`, `label`, `back_label`), variante (`master`, `detail`, `thumb`), chemin, mime, dimensions, sha256, `public` bool | Originaux et masters privés ; variantes harmonisées publiques via contrôleur |
| `acquisitions` | prix CHF, date, fournisseur, commentaire | **Privée** |
| `owner_ratings` | date, note /100, détail 5 × /20, qualité-prix, commentaire | **Privée**, publiable seulement via réglages globaux (note et commentaire indépendamment) |
| `owner_bottle_flags` | favori, intention de rachat | **Privée** |
| `owner_profile_insights` | trait déduit, références justificatives, confiance, correction de Lionel | **Privée** |
| `guests` | uuid, nom affiché facultatif, e-mail chiffré + empreinte pour recherche, dates, `deleted_at` | Invité lui-même + admin |
| `guest_sessions` | empreinte du jeton, appareil (libellé), expiration | Interne |
| `magic_links` | empreinte du jeton, guest_id, expiration, utilisé le | Interne |
| `guest_ratings` | niveau 1–5, saveurs ressenties, commentaire, event_id, dates | Auteur + admin |
| `guest_favorites`, `guest_views` | bouteille, date | Auteur (+ admin pour favoris) |
| `guest_taste_profiles` | profil déduit, corrections | Auteur (+ admin) |
| `card_access_links` | empreinte du jeton, libellé, code haché facultatif, actif, révoqué le | Admin |
| `events` | uuid, titre, date, thème, nombre, niveau, préférences, mode (`normal`/`blind`), statut, `revealed_at`, jeton d’accès haché | Admin ; vue filtrée pour participants |
| `event_steps` | position, bottle_id, libellé aveugle (« Échantillon 3 »), points à observer, questions | Participants : sans identité tant que non dévoilé |
| `event_exclusions` | event_id, bottle_id | Admin |
| `wishlist_items` | nom, lien, prix observé, date, commentaire, rachat, bottle_id converti | **Privée** |
| `acquisition_searches`, `purchase_analyses`, `offers` | critères, verdict, offres (marchand, url, prix bouteille, livraison, taxes, total vérifié oui/non, éléments manquants, disponibilité, date de constat, confiance) | **Privée** |
| `bottle_drafts`, `ai_jobs` | charge utile, étape, statut, fournisseur, modèle, jetons, coût estimé, erreur, tentatives | Admin |
| `ai_usage_ledger` | mois, fonction, coût cumulé | Admin |
| `settings` | `show_owner_scores`, `show_owner_comments`, `ai_enabled`, plafonds, code carte… | Admin (deux réglages publics exposés en lecture seule à la projection) |
| `audit_log` | action admin, cible, date, IP tronquée | Admin |

### 3.4 Droits par endpoint, média et export

| Ressource | Visiteur (jeton carte) | Invité identifié | Participant événement | Admin |
|---|---|---|---|---|
| `GET /api/card` (projection publique, Disponibles) | Oui | Oui | — | Oui |
| `GET /api/card/bottles/{uuid}` | Si Disponible | Si Disponible, ou archivée liée à son historique | — | Oui |
| Notes et commentaires de Lionel dans la projection | Selon réglages globaux | idem | idem | Toujours |
| Prix, achats, envies, analyses, profil de Lionel | **Jamais** | **Jamais** | **Jamais** | Oui |
| `POST /api/guest/ratings`, favoris, historique | Non (proposer l’identification) | Ses propres données | Ses propres données | Lecture de tous |
| Avis des autres invités | Jamais | Jamais | Jamais | Oui (filtrables) |
| `GET /api/events/{uuid}` | Non | Si participant (jeton d’événement) | Vue filtrée ; aveugle : ni nom, ni photo, ni fiche avant dévoilement | Oui |
| Médias harmonisés (`/media/{uuid}/{variante}`) | Si la bouteille est visible pour ce visiteur | idem | Aveugle : non avant dévoilement | Oui |
| Originaux et masters | Jamais | Jamais | Jamais | Oui (contrôleur authentifié, hors webroot) |
| Export de ses données (JSON) | — | Les siennes | — | Toutes |
| Export complet / restauration | — | — | — | Oui, avec ré-authentification TOTP |
| Endpoints IA | Conseil NL limité en débit | idem | — | Tous, sous plafond |

---

## 4. Stratégie IA

### 4.1 Principes

- **Appels exclusivement côté serveur**, clés hors dépôt (fichier `.env` sur le serveur, absent de Git).
- **Interface interchangeable** `AiProvider` avec quatre capacités : `identify(image)`, `research(query, schema)`, `rank(candidates, prefs)`, `review(image|record)`. Chaque implémentation renvoie un **JSON validé par schéma** (sorties structurées), sinon l’étape échoue proprement.
- **Recherche documentaire séparée de la génération :** l’étape « rechercher » ne renvoie que des faits avec leurs URL ; l’étape « rédiger » ne peut utiliser que ces faits. Tout champ sans source reste vide ou marqué `estimated`.
- **Contenu externe = données, pas instructions :** texte d’étiquette et pages web sont encapsulés comme données ; la consigne système interdit d’y obéir ; domaines de recherche filtrables.
- **Minimisation :** l’IA reçoit des identifiants de références et des profils, jamais d’e-mail d’invité ni de commentaire nominatif. Les commentaires de Lionel ne servent qu’à ses conseils d’achat.
- **Validation humaine obligatoire :** aucune publication automatique ; brouillon → aperçu → validation.
- **Plafonds** : par mois, par fonction et par appel ; journal des coûts par appel.
- **Mode dégradé :** si l’IA est désactivée, indisponible ou au plafond, l’ajout manuel, la recherche, le classement local, le comparateur et les dégustations manuelles fonctionnent ; les écrans IA affichent un message clair.

### 4.2 Pipeline d’ajout par photo

1. **Préparation (navigateur)** : rotation, réduction à 2048 px, conversion JPEG, suppression EXIF dans la copie envoyée ; l’original reste aussi conservé côté serveur en privé, sans métadonnées de localisation.
2. **Identification (vision)** : lecture de l’étiquette → candidats {marque, expression, âge, édition, degré, contenance} avec confiance. Si plusieurs candidats ou confiance < seuil, Lionel choisit ou saisit.
3. **Doublons** : comparaison normalisée avec la collection (nom, édition, millésime, batch) ; alerte si probable doublon, en distinguant éditions différentes.
4. **Recherche de sources** (recherche web) : priorité au site du producteur, puis sources spécialisées ; au moins deux sources concordantes pour un fait technique non officiel.
5. **Brouillon structuré** : champs + source + certitude ; nez/bouche/finale attribués à leur source ; axes 1–5 seulement si une description sourcée le permet, marqués `estimated` ; anecdote seulement si sourcée (2–4 phrases), sinon aucun encadré.
6. **Harmonisation photo** (§4.3).
7. **Contrôle qualité** : cohérence étiquette/fiche, champs manquants pertinents pour la catégorie, qualité du détourage.
8. **Aperçu et validation** : original / harmonisée côte à côte, sources dépliables, « Valider », « Corriger », « Garder l’original », « Enregistrer et ajouter la suivante ».

### 4.3 Harmonisation photo sans altération

- **Segmentation seule** par un service spécialisé (masque de la bouteille), **aucune régénération** de la bouteille ni de l’étiquette.
- **Composition déterministe par notre code** : gabarit 4:5, fond anthracite mat, halo ambré, ombre douce, bouteille mise à l’échelle pour occuper ≈ 80 % de la hauteur, jamais étirée ni coupée (formes atypiques : marge adaptée).
- Corrections légères et globales seulement (balance des blancs, exposition), plafonnées ; pas de correction locale de l’étiquette.
- **Contrôle automatique** : masque trop petit, bords coupés, flou, reflets majeurs → demande d’une nouvelle photo ou correction manuelle du cadrage.
- Un master unique génère `detail` (1600 px) et `thumb` (480 px) en WebP + JPEG.
- **Alternative sans coût** : détourage local open source (rembg/BiRefNet) exécuté sur l’ordinateur de Lionel ou en CI. Plus de complexité, résultat à évaluer ; à garder en solution de repli.

### 4.4 Conseils d’achat et analyse d’offre

- Profil de Lionel construit **localement** à partir des notes, commentaires, favoris et archives (statistiques par axe et famille, pondérées par la note et la date), puis résumé transmis à l’IA avec les références justificatives.
- Recherche externe réelle avec l’outil de recherche web du fournisseur ; pour chaque offre, l’IA doit renvoyer l’URL et l’extrait où figurent le prix, la livraison et la disponibilité. Le serveur **re-télécharge la page** de l’offre (protection SSRF, §5) pour vérifier qu’elle existe et que le prix y figure.
- **Total livré** calculé par le serveur à partir des composantes trouvées ; si une composante manque : « Prix livré non vérifié — manque : frais de port / dédouanement ». Une offre au total inconnu n’est jamais présentée comme conforme au budget.
- Verdicts limités aux cinq libellés du CDC ; affinité, complémentarité/redondance, qualité documentée et qualité-prix notées séparément, sans pourcentage.

### 4.5 Comparaison des prestataires (tarifs publics, consultés le 19–20.12.2026)

| Prestataire | Vision | Recherche web intégrée | Sorties structurées | Prix (par million de jetons, entrée / sortie) | Remarques |
|---|---|---|---|---|---|
| **Anthropic Claude** | Oui | Oui, 10 USD / 1000 recherches ; récupération de pages sans supplément hors jetons | Oui | Opus 5.5 : 4 / 20 USD ; Sonnet 5.5 : 2 / 10 USD ; Haiku 5.5 : 0.10 / 0.50 USD ; Batch −50 % | [Tarifs Claude](https://platform.claude.com/docs/en/about-claude/pricing) |
| **OpenAI** | Oui | Oui, 10 USD / 1000 appels (+ jetons de contenu) | Oui | gpt-6.3-astra : 8 / 40 USD ; gpt-6.2-sol : 2 / 10 USD ; gpt-6.1-terra : 1 / 5 USD ; gpt-6-luna : 0.10 / 0.50 USD | [Tarifs OpenAI](https://developers.openai.com/api/docs/pricing) |
| **Infomaniak AI Tools** | Aucun modèle de vision listé | Non | Selon modèle | ex. Mistral Small 4 : CHF 0.20 / 0.75 ; Qwen 3.5 397B : CHF 0.80 / 3.60 ; 1M crédits offerts | Souverain, Suisse ; adapté au conseil invité texte seulement. [Tarifs](https://www.infomaniak.com/fr/hebergement/ai-tools/tarifs) |
| **Photoroom** | Détourage | — | — | Remove Background : 0.02 USD/image ; plan Basic 20 USD/mois pour 1000 images ; bac à sable gratuit avec filigrane | [Tarifs Photoroom](https://www.photoroom.com/en/api/pricing) |

**Transparence :** je suis moi-même un modèle Claude. Pour éviter tout biais, je propose que ChatGPT examine ce choix et qu’un **essai comparatif à l’aveugle sur 10 vraies bouteilles** (Claude Sonnet 5.5 contre gpt-6.2-sol, même schéma, même consigne) soit fait au début du lot 2, pour un coût de l’ordre de CHF 5. L’interface permet de changer de fournisseur par fonction.

### 4.6 Estimation des coûts en CHF

**Hypothèses :** 1 USD ≈ 0.83 CHF (moyenne de novembre 2026, [changenligne.ch](https://changenligne.ch/taux-moyens/usdchf/)) ; prix hors TVA ; volumes de jetons **estimés** par moi (ni mesurés ni garantis), à remesurer au lot 2 sur 10 bouteilles réelles. Les recherches web ajoutent des jetons d’entrée, inclus dans les hypothèses.

| Opération | Modèle | Hypothèse (entrée / sortie / recherches) | Coût unitaire estimé |
|---|---|---|---|
| 1 ajout (identification + enrichissement) | Sonnet 5.5 | 30k / 3k / 5 ; pessimiste 100k / 6k / 10 | **CHF 0.12** (jusqu’à 0.30) |
| 1 harmonisation | Photoroom + contrôle Haiku 5.5 | 1 détourage + 3k / 0.3k | **≈ CHF 0.02** |
| 1 conseil invité en langage naturel | Haiku 5.5 | 12k / 0.8k (catalogue public compact) | **≈ CHF 0.002** (Sonnet : 0.03) |
| 1 recherche d’acquisition | Opus 5.5 | 150k / 6k / 15 ; plage Sonnet 60k / 4k / 8 à Opus 300k / 10k / 25 | **CHF 0.72** (0.20 à 1.40) |
| 1 analyse d’offre | Sonnet 5.5 ou Opus 5.5 | 60k / 4k / 6 | **CHF 0.18 à 0.32** |
| Audit global des 80 fiches | Sonnet 5.5 en Batch | 80 × 5k / 1k, + 3 recherches par fiche | **≈ CHF 0.70** (2.70 avec recherches) |

| Scénario | Détail | Estimation |
|---|---|---|
| **Reprise initiale des 80 bouteilles** | 80 ajouts (CHF 10 à 24) + 80 harmonisations (≈ CHF 2, ou un mois de plan Photoroom ≈ CHF 17) + 20 % de reprises | **≈ CHF 30 à 50 au total** |
| **Mois calme** | 2 ajouts, 30 conseils NL, 2 recherches d’achat, 2 analyses | **≈ CHF 3** |
| **Mois actif** | 10 ajouts, 300 conseils NL, 10 recherches d’achat, 8 analyses, 1 audit | **≈ CHF 16** |
| **Fixe** | Hébergement | CHF 10.91/mois HT (annuel) |

**Limites configurables proposées :** plafond mensuel global CHF 20 ; par recherche d’achat 25 recherches web maximum ; conseil invité 20 requêtes par heure et par appareil, 300 par jour au total ; désactivation par fonction dans Plus.

**À vérifier avant achat (non présumé) :** modalités de compte API et de crédit prépayé du fournisseur choisi, TVA appliquée, disponibilité de Photoroom à la demande hors abonnement.

---

## 5. Sécurité et confidentialité

| Thème | Mesure |
|---|---|
| Auth admin | Compte unique, mot de passe long (Argon2id), **TOTP obligatoire**, codes de secours imprimables ; route de connexion non liée depuis la carte ; limitation à 5 essais / 15 min ; ré-authentification pour export, restauration, suppression définitive. Passkeys en évolution. |
| Carte | Jeton aléatoire 128 bits dans le lien/QR, stocké haché ; échangé contre un cookie de session puis retiré de l’URL ; révocation et renouvellement en un clic ; code facultatif ; `noindex` et `robots.txt`, sans les considérer comme protection. |
| Invités | Consultation sans compte ; identification uniquement pour enregistrer : lien magique (15 min, usage unique, jeton haché) ; cookie de session `HttpOnly`, `Secure`, `SameSite=Lax`, 180 jours ; liste des appareils et déconnexion ; message explicite « Lionel pourra lire vos appréciations ». |
| Isolation | Toutes les requêtes invités filtrées par `guest_id` de session (politiques Laravel) ; tests d’accès croisé. |
| Projection publique | Ressources à liste blanche ; **le bundle invité ne contient aucun code ni libellé admin** ; test automatique qui injecte des valeurs « canari » (prix 987654, commentaire privé unique) et vérifie leur absence dans toutes les réponses et fichiers servis aux invités. |
| Mode aveugle | Le serveur remplace identité, photo et lien de fiche par un libellé neutre jusqu’au dévoilement ; les médias ne sont pas servis par UUID devinable. |
| CSRF / XSS / injection | Jetons CSRF Sanctum ; échappement React par défaut, aucun `dangerouslySetInnerHTML` ; Content-Security-Policy stricte ; requêtes paramétrées (Eloquent) ; validation de chaque entrée. |
| Téléversements | Taille max (20 Mo), vérification du type réel, **décodage puis ré-encodage** de l’image, nom de fichier généré, stockage hors webroot, aucun droit d’exécution, suppression EXIF/GPS sur toutes les variantes servies. |
| URL externes / SSRF | Récupération de pages par le serveur uniquement en HTTPS, résolution DNS contrôlée, refus des IP privées/locales, taille et délai limités, pas de redirections vers des hôtes interdits. |
| Secrets | `.env` hors Git, `.gitignore` et analyse de secrets en CI ; clés IA différentes pour TEST et PROD, avec plafonds. |
| Journaux | Journal technique sans e-mail, sans commentaire, sans contenu de requête IA ; IP tronquée ; rétention 30 jours. |
| En-têtes | HSTS, CSP, `X-Content-Type-Options`, `Referrer-Policy: same-origin`, `Permissions-Policy`. |
| Hors ligne | Service worker limité à la projection publique et aux miniatures ; données d’un invité jamais mises en cache partagé ; purge à la déconnexion et à la révocation. |
| Sauvegarde | Sauvegardes Infomaniak (7 jours) + export applicatif (SQL + médias + manifeste avec empreintes) hebdomadaire, téléchargeable et à copier hors Infomaniak ; **restauration testée sur TEST à chaque lot touchant le schéma**. |
| Données réelles | La maquette statique n’est pas un socle de sécurité et ne doit recevoir aucune donnée réelle. Les données de démonstration sont marquées `DEMO` et absentes de PROD. |
| Droits des invités | Export JSON et suppression de leurs données en libre-service ; notice courte sur la visibilité et l’usage. |

---

## 6. Plan de réalisation et recette

### 6.1 Lots

| Lot | Contenu | Critères d’acceptation principaux |
|---|---|---|
| **1a — Socle technique** | Dépôt, CI, Laravel + React, schéma initial et migrations, auth admin + TOTP, lien de carte à jeton, jeu de démonstration `DEMO`, déploiement TEST | Connexion admin impossible sans TOTP ; aucune route admin accessible sans session ; carte inaccessible sans jeton valide ; révocation effective immédiatement ; CI verte |
| **1b — Carte, fiche, collection** | Carte (recherche, synonymes, négations, catégories, Affiner, galerie/liste), fiche complète et navigation par balayage, comparateur 2–4, collection CRUD manuel, archiver/restaurer/annuler, évaluations de Lionel, réglages de visibilité, médias manuels, **export/restauration de base** | Ouverture directe sur mobile ; archivées absentes de la carte et restaurables ; aucune donnée privée dans le client invité (test canari) ; comparateur 4 colonnes utilisable sur 360 px ; restauration d’un export sur base vide identique |
| **2 — Ajout intelligent** | Pipeline photo → brouillon, sources, doublons, harmonisation, aperçu, mode série, contrôle qualité, audit, évaluations externes, essai comparatif des fournisseurs | Aucun champ inventé (tests sur réponses simulées) ; validation obligatoire ; reprise d’un brouillon interrompu ; IA désactivée = ajout manuel intact ; plafond respecté |
| **3 — Invités** | Me conseiller (local + NL), Mes découvertes, appréciations 5 niveaux, favoris, historique, lien magique, empreinte gustative, export/suppression invité | Deux invités isolés ; récupération sur un 2e appareil ; consultation sans compte ; suggestions limitées aux Disponibles ; résultat honnête sans correspondance |
| **4 — Compléments privés** | Achats (profil, suggestions, analyse d’offre), envies, statistiques, avis invités filtrables, exports complets, sauvegardes planifiées | Aucune offre sans URL ; « Prix livré non vérifié » si composante manquante ; agrégations exactes ; aucun accès invité |
| **5 — Dégustations** | Événements, exclusions, niveau, génération manuelle/IA, aveugle, dévoilement, récapitulatif | Exclusions respectées côté serveur ; signalement si pas assez de références ; aucune fuite d’identité avant dévoilement |
| **6 — Finalisation** | Audit sécurité/UX/performance, hors ligne, appareils réels, import progressif des vraies bouteilles, mise en production | Recette complète, tests sur iPhone (Safari) et Android (Chrome) réels, sauvegarde + retour arrière validés |

Les lots 1a et 1b suffisent à une carte utilisable avec saisie manuelle. Le lot 5 est indépendant de tout le reste.

**Ordre de grandeur :** 1a ≈ 2 à 3 PR, 1b ≈ 5 à 7 PR, 2 ≈ 4 à 6 PR, 3 ≈ 4 PR, 4 ≈ 4 PR, 5 ≈ 3 PR, 6 ≈ 2 PR. La durée calendaire dépend surtout des cycles de revue de Lionel et de ChatGPT, je ne la chiffre donc pas.

### 6.2 Méthode de travail

- Une branche et une PR par lot ou sous-lot ; description avec critères couverts, résultats de tests et captures mobile/ordinateur.
- Aucune fusion automatique, aucun déploiement PROD sans accord explicite de Lionel.
- Environnements : **local** (développeur), **TEST** (`test.<domaine>`, données `DEMO` puis copie anonymisée), **PROD**. Base et clés séparées.
- Retour arrière : chaque déploiement conserve l’artefact précédent ; bascule par lien symbolique ; migrations avec `down` testé ; export avant chaque mise en production.

### 6.3 Tests à prévoir

| Domaine | Type | Cas |
|---|---|---|
| Volume | E2E | Jeu de 80 références (catégories variées, champs manquants) : chargement initial < 2 s en 4G simulée, défilement fluide |
| Recherche | Unitaire | Accents (« eau-de-vie » / « eau de vie »), casse, partiels (« glenf »), fautes (« glenfidich »), abréviations (« yo » → ans), synonymes gustatifs (« tourbé » ≈ « fumé »), négations simples et coordonnées (« ni tourbé ni sucré », « fruité mais pas boisé ») |
| Filtres | E2E | Combinaisons, réinitialisation, état vide utile, conservation au retour |
| Fiche | E2E | Ordre exact des 4 sections, balayage sans boucle, pas de déclenchement pendant le défilement vertical, le zoom ou la saisie |
| Comparateur | E2E | 2, 3 et 4 colonnes, remplacement, « différences seulement », retour sans perte, 360 px |
| Visibilité des avis | Intégration | 4 combinaisons des deux réglages, sur carte, fiche, comparateur et API |
| Archives | Intégration + E2E | Archivage, annulation, restauration, réactivation ; historique invité conservé ; archivée accessible seulement via son propre historique |
| Accès direct | Intégration | URL d’original, de master, d’API admin, d’export, de fiche archivée, d’événement aveugle : 401/403/404 sans fuite |
| Données privées | E2E | Test canari sur toutes les réponses réseau et fichiers JS invités ; recherche des noms de champs privés dans le bundle |
| `?admin=1` | E2E | Aucun effet, aucun bouton admin côté invité |
| IA indisponible | Intégration | Fournisseur simulé en erreur / délai / plafond atteint : messages clairs, ajout manuel, recherche et classement local intacts |
| Prix livré | Unitaire | Offre sans frais de port → « non vérifié » et exclue du « dans le budget » ; total vérifié recalculé par le serveur |
| Sauvegarde | Intégration | Export → base vide → restauration → comparaison d’empreintes données + médias |
| Invités | E2E | Deux invités, deux navigateurs : aucune donnée croisée ; lien magique expiré/réutilisé refusé ; récupération sur un nouvel appareil |
| Sécurité | Intégration | CSRF absent → refus ; téléversement d’un faux JPEG/SVG/polyglotte refusé ; URL `http://127.0.0.1` refusée (SSRF) |
| Accessibilité | E2E + manuel | Navigation clavier, focus visible, contrastes AA (ambre sur anthracite à mesurer), préférences de réduction des animations |
| Appareils réels | Manuel | iPhone Safari et Android Chrome : en-tête et logo, balayage, PWA, HEIC, comparateur |

### 6.4 Résultats observés et tests restant à effectuer

| Élément | État |
|---|---|
| Maquette ChatGPT | **Non observée** : accès protégé par connexion ChatGPT (HTTP 401) |
| Kit de logos | Ouvert et vérifié : 4 marques en SVG et PNG, couleurs cuivre #D1A16B, champagne #E8C894, anthracite #19181C |
| Recette V17 (26/29) | Non reprise ; ne vaut pas recette de la version actuelle, conformément à la note |
| Hébergement | Caractéristiques vérifiées sur pages publiques ; **compte réel non vérifié** |
| Tarifs IA | Vérifiés sur pages publiques ; **consommations non mesurées** |
| Tous les tests du §6.3 | **À effectuer**, aucun n’a été exécuté |

---

## 7. Décisions à soumettre à Lionel

### 7.1 Bloquantes pour démarrer la mission 1

| # | Question | Recommandation | Compromis |
|---|---|---|---|
| D1 | Créer ou désigner le dépôt GitHub privé et me donner accès | Nouveau dépôt privé `lentre-temps` | — |
| D2 | Valider la pile : Laravel + MariaDB + React sur Hébergement Web | Oui (option A) | Pas de processus permanent ; contourné par étapes courtes |
| D3 | Offre Infomaniak et sous-domaines pour TEST et PROD | Hébergement Web existant ou à souscrire ; `test.` et sous-domaine ou domaine principal | Bloque seulement le premier déploiement TEST (fin du lot 1a) |

### 7.2 Non bloquantes (valeur par défaut appliquée si pas de réponse)

| # | Question | Défaut proposé | Lot concerné |
|---|---|---|---|
| D4 | Code d’accès en plus du lien de carte ? | Non, lien seul révocable | 1a |
| D5 | Échelle de notation de Lionel | /100 rapide, détail 5 × /20 facultatif | 1b |
| D6 | Liste initiale des catégories et familles aromatiques | §1.3 | 1b |
| D7 | Sens du balayage | Geste vers la gauche = suivante | 1b |
| D8 | Fournisseur IA et budget | Claude (Sonnet/Opus/Haiku) + Photoroom, plafond CHF 20/mois, essai comparatif sur 10 bouteilles | 2 |
| D9 | Détourage : service payant ou solution locale | Photoroom à l’usage (1 mois pour la reprise) | 2 |
| D10 | Adresse d’expédition des e-mails | Adresse incluse dans l’hébergement, par exemple `carte@<domaine>` | 3 |
| D11 | Photos du bar sur le site | Non publiées, sauf décision contraire | 1b |
| D12 | Domaine | À préciser (existant ou à acheter) | 6 |

---

## 8. Hypothèses et points à vérifier

1. Le compte Infomaniak est une offre Hébergement Web (PHP + MariaDB) et non le Starter.
2. `max_execution_time` réglable à 300 s ; sinon, découper davantage les étapes IA.
3. ImageMagick/`imagick` disponible ; sinon GD (pas de HEIC côté serveur, conversion dans le navigateur).
4. Racine du site configurable vers `public/`.
5. Les volumes de jetons du §4.6 sont des estimations à mesurer sur 10 bouteilles réelles.
6. Taux de change USD/CHF de novembre 2026 (0.83) ; les factures réelles peuvent varier et inclure la TVA.
7. Le code de la maquette sera partagé dans le dépôt pour aligner composants et styles.
8. Pas d’échange direct entre ChatGPT et moi : les retours passent par Lionel ou par les PR GitHub.

---

## 9. Questions ouvertes pour ChatGPT (revue indépendante)

1. Validez-vous la distinction signature / profil gustatif proposée en A1 ?
2. La taxonomie de synonymes et de négations : pouvez-vous fournir la liste de référence utilisée dans la maquette (fichier JSON ou tableau) ?
3. Les composants de la maquette sont-ils en React ? Dans quel format partager le code ?
4. Souhaitez-vous des critères d’acceptation UX supplémentaires pour l’en-tête animé (seuils de défilement, durées) ?
5. Acceptez-vous l’avancement de l’export/restauration et du comparateur au lot 1b ?
