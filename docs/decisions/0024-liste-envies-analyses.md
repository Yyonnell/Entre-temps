# 0024 — Liste d'envies et analyses conservées (lot 4b)

Date : 25.12.2026. Statut : proposé (revue ChatGPT). Local, sans recherche externe, sans IA, sans coût.

## Décision

- **Plus › Conseils d'achat** : après une analyse, « Garder dans ma liste d'envies » (note facultative). La liste
  (`purchase_ideas`) garde le nom, les critères saisis et **l'analyse telle qu'elle a été faite, datée**.
- **Analyse refaite par le serveur** à partir des critères validés (mêmes règles que l'analyse) : rien n'est repris
  du navigateur. « Refaire l'analyse » la recalcule avec le profil du moment (mêmes critères, nouvelle date).
- **Suivi** : statut Envie, Achetée ou Abandonnée ; vue « Envies en cours » par défaut, « Toutes » sinon ; retrait
  sous confirmation (journal d'audit à la création et au retrait).
- **Confidentialité** : administrateur + TOTP ; écritures sérialisées ; jamais exposé à la carte (aucun champ dans
  `PublicBottleResource`) ; inclus dans la sauvegarde (`ExportFormat::TABLES`, hors liste figée v1).
- Le prix vu reste une saisie de Lionel, « non vérifiée ». Les fonctions qui demandent une recherche externe
  (offres, prix livrés, disponibilité, lecture d'un lien) restent hors périmètre (décision 0019).

## Tests

- PHP `PurchaseIdeaTest` : accès administrateur + TOTP ; analyse serveur (jamais celle du client), validation ;
  statut, note, réanalyse datée, retrait ; absence dans la carte ; sauvegarde.
- Playwright `conseils-achat.spec.ts` : garder, note, réanalyse, statut, filtre, retrait (3 navigateurs).
