# 0006 — Format d'import ETIF v1 et import groupé

- **Date :** 20.12.2026
- **Statut :** proposé (revue ChatGPT, validation Lionel)

## Contexte

Les quelque 80 bouteilles sont préparées hors de l'application par ChatGPT : fiches, recherches, sources, visuels harmonisés. D'autres fiches pourront être préparées plus tard par ChatGPT, Claude ou à la main. Il faut un format d'échange stable, indépendant des fournisseurs d'IA intégrés, qui préserve sources et niveaux de confiance et n'écrase jamais les données existantes.

## Décision

- Format **ETIF** (*Entre-Temps Import Format*) : dossier ou zip `<nom>.etimport` contenant `manifest.json`, une fiche JSON par bouteille dans `records/` et les médias dans `media/<record_id>/`.
- Schémas JSON Schema 2020-12 versionnés dans `docs/import/schema/v1/`, sous versionnement sémantique. Les schémas publiés sont immuables. L'application refuse une version qu'elle ne connaît pas.
- `verified_by_owner` est interdit à l'import. Un axe inconnu vaut `null`, jamais 0. Une anecdote ou une source `sourced` exige une source citée.
- Import en zone d'attente (`import_batches`, `import_items`, `import_changes`), puis aperçu, décision par fiche, validation individuelle ou groupée, rapport et annulation journalisée. Aucun écrasement : un différentiel champ par champ est proposé.
- Fonction livrée dans un **lot 1c**, entre le lot 1b et le lot 2.
- Les dossiers réels ne sont jamais versionnés (`/imports`, `*.etimport.zip` ignorés). Seul l'exemple fictif est dans le dépôt.
- Le validateur hors application `scripts/validate-import.mjs` est testé par Vitest.

## Conséquences

Le modèle de données reçoit, par migrations additives au lot 1c, les tables de sources, de provenance par champ, d'avis externes et d'import. Toute évolution du modèle exposée à l'import passe par une version mineure d'ETIF.

Spécification complète : `docs/import/format-etif-v1.md`.

## Mise à jour 1.1.0 (20.12.2026)

Après vérification du modèle de fiche de la mission 1b-A : catégories Calvados et Eaux-de-vie, caractéristiques propres au type (`identity.type_details`, miroir de `App\Support\CategoryFields`), valeur d'axe 0 = absent, rapport qualité-prix sur 10. Compatible avec 1.0 (détail au § 9.1 de `docs/import/format-etif-v1.md`).

Ajustements après revue ChatGPT et décisions de Lionel (20.12.2026) : dossiers « catalogue » et « notes » séparés (`package_kind`, `schema/v1/notes.schema.json`), notes rattachées aux bouteilles existantes sans création ni écrasement, `private.market_price_chf`, annulation pendant 90 jours qui préserve tout l'historique ultérieur, confirmation récente (passkey ou mot de passe + TOTP) pour valider ou annuler un import, visuels ChatGPT déclarés `generative_edit`, validateur autonome (`scripts/build-validator.sh`).
