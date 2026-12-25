# 0024 — Liste d'envies et analyses conservées (lot 4b)

Date : 25.12.2026. Statut : proposé (revue ChatGPT). Local, sans recherche externe, sans IA, sans coût.

## Décision

- **Plus › Conseils d'achat** : après une analyse, « Garder dans ma liste d'envies » (note facultative). La liste
  (`purchase_ideas`) garde le nom, les critères saisis et **l'analyse telle qu'elle a été faite, datée**.
- **Analyse refaite par le serveur** à partir des critères validés (mêmes règles que l'analyse) : rien n'est repris
  du navigateur. « Refaire l'analyse » la recalcule avec le profil du moment (mêmes critères, nouvelle date).
- **Intégrité** : le résultat affiché et les critères réellement analysés sont figés ensemble ; toute modification
  du formulaire (y compris pendant la requête ou après un échec) efface le résultat, et « Garder » envoie ces
  critères figés. La page affiche ensuite l'analyse renvoyée par le serveur, celle qui a été enregistrée.
- **Consultation** : chaque envie montre son verdict et, sur demande, l'analyse conservée complète (pour, contre,
  dimensions, identité, proches, manques), sans la refaire.
- **Suivi** : statut Envie, Achetée ou Abandonnée ; vue « Envies en cours » par défaut, « Toutes » sinon ; retrait
  sous confirmation (journal d'audit à la création et au retrait).
- **Confidentialité** : administrateur + TOTP ; écritures sérialisées ; jamais exposé à la carte (aucun champ dans
  `PublicBottleResource`) ; inclus dans la sauvegarde (`ExportFormat::TABLES`, hors liste figée v1).
- **Restauration** : `purchase_ideas` compte pour une base « non neuve » ; l'aperçu du remplacement affiche la
  liste d'envies (actuelle / restaurée). Une archive antérieure au lot 4b (sans la table) la vide dans la même
  transaction (`ExportFormat::CLEARED_WHEN_ABSENT`) : remplacer la collection remplace aussi la liste.
- Le prix vu reste une saisie de Lionel, « non vérifiée ». Les fonctions qui demandent une recherche externe
  (offres, prix livrés, disponibilité, lecture d'un lien) restent hors périmètre (décision 0019).

## Tests

- PHP `PurchaseIdeaTest` : accès administrateur + TOTP ; analyse serveur (jamais celle du client), validation ;
  statut, note, réanalyse datée, retrait ; absence dans la carte ; sauvegarde.
- PHP `ExportRestoreTest` : aller-retour réel, refus d'une base qui n'a que des envies, aperçu et remplacement par une
  archive antérieure (liste vidée).
- Playwright `conseils-achat.spec.ts` : modification après analyse (résultat invalidé), garder, analyse conservée consultable, note, réanalyse, statut, filtre, retrait (3 navigateurs).
