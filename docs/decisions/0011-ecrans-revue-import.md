# 0011 — Écrans de revue des imports (sous-lot 1c-2)

**Statut :** proposé (revue ChatGPT, validation de Lionel)

Le sous-lot 1c-2 ajoute l'interface d'administration au moteur 1c-1 (décision 0010). Accès : **Plus › Imports** (`/gestion/imports`, puis `/gestion/imports/<uuid>` pour un dossier).

## Décisions

1. **Sécurité** : toutes les routes `/gestion/api/imports` exigent l'administrateur avec TOTP confirmé. **Appliquer** et **annuler** exigent en plus une confirmation récente (passkey une fois la PR 10 fusionnée, sinon mot de passe + code) ; le retour se fait sur le dossier en cours et les choix de revue sont gardés le temps de la session du navigateur (`sessionStorage`, aucune donnée de fiche, seulement les choix).
2. **TOTP vérifié avant la résolution des UUID** (priorité du middleware) : sans double facteur, une adresse de lot ou de bouteille ne permet pas de savoir si elle existe.
3. **Images du dossier en attente** servies à l'administrateur seulement, et seulement si elles sont déclarées dans la fiche (`id` de média) ; type contrôlé sur les octets ; `no-store`, `nosniff`, CSP `default-src 'none'`.
4. **Regroupement** : *À vérifier* (brouillon, avertissements, décision de doublon manquante, visuel retouché à valider), *Validables*, *Bloquées*, *Traitées*. Les validables sont présélectionnées à la première ouverture.
5. **Visuels côte à côte** : photo d'origine et visuel harmonisé, agrandissement plein écran avec zoom pour les petits caractères. Un visuel `generative_edit` se valide **individuellement** ; non validé, il est importé mais reste masqué aux invités.
6. **Correction directe** d'une liste fermée de champs (identité, dégustation, histoire, statut de préparation) : le serveur recontrôle la fiche (`ImportAnalyzer::revise`) ; une correction invalide est refusée sans toucher la fiche enregistrée. Aucun champ privé n'est modifiable à cet endroit.
7. **Navigation rapide** : liste latérale, boutons précédent/suivant, flèches du clavier.
8. **Application groupée** après un **récapitulatif** (créations, compléments, rattachements, visuels validés ou masqués, valeurs remplacées, publication). La publication des nouvelles fiches est une case explicite.
9. **Notes personnelles** : l'écran n'affiche que des compteurs (évaluations, achats, favori, prix marché) ; elles sont rattachées sans ressaisie ni écrasement.
10. **Annulation** précédée d'un **aperçu** (bouteilles retirées ou conservées et pourquoi, valeurs restaurées ou gardées). Un dossier jamais appliqué peut être abandonné (fichiers reçus supprimés).
11. **Bundle invité** : le contrôle interdit aussi les chaînes de l'écran d'import.

## Tests

- `ImportScreensTest` (27 cas) : authentification et TOTP sur chaque route, pages, envoi, refus d'un fichier non zip, images déclarées seulement, correction recontrôlée, 423 avant confirmation pour appliquer et annuler, sauvegardes comptées, notes sans valeurs privées, abandon.
- `tests/e2e/import-review.spec.ts` sur iPhone, Android et ordinateur, avec le dossier d'exemple fictif : envoi, comparaison et zoom, correction d'un brouillon, navigation, récapitulatif, application, aperçu puis annulation, sans défilement horizontal.

## Compléments après revue ChatGPT (20.12)

12. **Bouteille cible explicite** : en cas de correspondance certaine, probable, voisine ou multiple, Lionel choisit la bouteille à compléter (`PUT …/items/{record}/target`, seulement parmi les correspondances proposées). Le choix est gardé lors des réexamens.
13. **Empreinte de revue** : chaque fiche porte une empreinte (fiche, cible, valeurs actuelles et proposées, décision). L'écran l'envoie à l'application ; si quelque chose a changé depuis la revue, la fiche n'est pas appliquée et doit être revue puis confirmée à nouveau.
14. **Validations obsolètes** : après une correction ou un changement de cible, les validations de la fiche (histoire, remplacements, visuels, avis externes, décision) sont remises à zéro.
15. **Visuel retouché validé plus tard** dans Collection › fiche › Photo (`POST …/visuals/{media}/approve`).
16. **Réanalyse** des fiches en attente ou bloquées (`POST …/refresh`), par exemple les notes après l'import du catalogue.
17. **Zéro, null et chaîne vide** sont distincts dans toutes les comparaisons (différentiel, empreintes, annulation).
18. **Annulation** : une source créée par l'import mais citée ailleurs (provenance ou avis externe d'un import ultérieur) est conservée.
19. **Vermouths et apéritifs** (ETIF 1.2, facultatif) : `vermouth_style`, `base_wine`, `botanicals`, `bitterness`, `sweetness` (douceur perçue).
