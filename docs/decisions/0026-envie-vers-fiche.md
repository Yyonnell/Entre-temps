# 0026 — Liste d'envies : lien de référence et transformation en fiche de collection (lot 4c)

Date : 25.12.2026. Statut : proposé (revue ChatGPT). Local, sans recherche externe, sans IA, sans coût.
Référence : CDC v0.16 §8 (« liste d'envies privée : […] lien de référence, prix observé, commentaires […] ;
possibilité de transformer un souhait en fiche collection »).

## Décision

- **Lien de référence** : facultatif, saisi par Lionel à la conservation ou par « Modifier ». Seuls les liens
  `http(s)` de 500 caractères au plus sont acceptés (`javascript:` et autres refusés). Le lien est enregistré
  tel quel et n'est **jamais consulté** par l'application (pas d'aperçu, pas de lecture, pas de prix tiré du
  lien). Il est affiché dans la liste avec `rel="noopener noreferrer nofollow"`.
- **« Ajouter à ma collection »** : action explicite, avec choix de la catégorie. Elle crée une fiche
  **non publiée** (brouillon) dans la collection :
  - nom, catégorie, familles et intensités repris des critères, intensités marquées « estimées » ;
  - le lien de référence **reste privé** dans la liste d'envies. Il n'est ajouté aux sources de la fiche (titre
    neutre « Référence », sans mention de la liste) que si Lionel coche la case, non cochée par défaut, qui
    précise qu'il sera visible des invités une fois la fiche publiée ;
  - **le prix vu n'est pas recopié** comme prix d'achat : Lionel saisit son achat réel dans la fiche.
- **Suivi de l'envie** : elle passe à « Achetée », garde son analyse et pointe vers sa fiche (« Fiche créée :
  … », lien `/gestion?fiche=<id>`, qui ouvre directement la fiche).
- **Une seule fiche par envie**, même sous requêtes concurrentes (verrou sur l'envie). Une seconde demande
  renvoie 409 avec la fiche existante. Si la fiche est supprimée ensuite, l'envie reste, sans lien, et peut
  être convertie à nouveau.
- **Sécurité et données** : administrateur avec TOTP ; écritures sérialisées avec la restauration ; journal
  d'audit. La fiche suit les règles habituelles : invisible à la carte tant qu'elle n'est pas publiée. Les
  colonnes ajoutées (`reference_url`, `bottle_id` en `nullOnDelete`) sont additives et incluses dans la
  sauvegarde. Une archive antérieure (sans ces colonnes) reste restaurable : valeurs nulles.

## Tests

- PHP `PurchaseIdeaTest` :
  - liens acceptés et refusés, jamais consultés ;
  - modification et effacement du lien ;
  - fiche non publiée avec nom, catégorie, familles et intensités estimées, sans source par défaut ;
  - après publication, lien absent de la carte par défaut, présent seulement s'il a été ajouté explicitement ;
  - aucun achat créé, carte inchangée, envie « Achetée », audit ;
  - 409 à la seconde demande, fiche supprimée puis reconversion ;
  - catégorie exigée si l'envie n'en a pas.
- PHP `ExportRestoreTest` : aller-retour d'une envie convertie (lien et fiche conservés), archive sans les
  nouvelles colonnes restaurée avec des valeurs nulles.
- Playwright `conseils-achat.spec.ts` : lien, Modifier, Ajouter à ma collection, ouverture de la fiche.
