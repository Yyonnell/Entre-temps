# 0010 — Moteur d'import ETIF (sous-lot 1c-1)

**Statut :** proposé (revue ChatGPT, validation de Lionel)

Le sous-lot 1c-1 livre le moteur côté serveur et des commandes console. Les écrans (téléversement, revue fiche par fiche, validation des visuels, annulation) arrivent en 1c-2.

## Décisions

1. **Deux dossiers distincts** (décidé par Lionel le 20.12.2026) : un dossier `catalogue` crée ou complète des fiches ; un dossier `notes` ne fait que se rattacher à des bouteilles existantes. Un dossier de notes ne crée jamais de fiche.
2. **Lecture sûre de l'archive** (`App\Import\PackageReader`) : chemins absolus, `..`, barres obliques inverses, lettres de lecteur et liens symboliques refusés ; extensions limitées à json, jpg, jpeg, png, webp (heic signalé, traité au lot 2) ; nombre de fichiers et taille décompressée plafonnés (`import_max_files`, `import_max_bytes`), comptés sur les octets réellement écrits. Extraction dans `storage/app/private/imports/<uuid>`, jamais dans `public`.
3. **Validation serveur identique au validateur Node** (`App\Import\EtifValidator`, schémas JSON de `docs/import/schema/v1/` via opis/json-schema) : mêmes erreurs bloquantes, mêmes avertissements, mêmes clés `x_` (prix, fournisseur, achat refusés dans un catalogue).
4. **Analyse sans écriture de contenu** (`ImportAnalyzer`) : chaque fiche reçoit un statut (bloquée, brouillon, validable) et des correspondances : *certaine* (même dossier et même `record_id`, ou même image par SHA-256), *probable* (même identité normalisée que le contrôle des doublons de 1b-B), *voisine* (même nom, variante différente). Pour une mise à jour, l'écart est calculé champ par champ : *compléter* (champ vide), *remplacer* (valeur différente), *verrouillé* (`verified_by_owner`).
5. **Jamais d'écrasement implicite** (`ImportApplier`) : une correspondance certaine ou probable exige une décision explicite (créer, mettre à jour, ignorer). En mise à jour, seuls les champs vides sont complétés par défaut ; un remplacement doit être accepté champ par champ. Le statut et la publication d'une bouteille existante ne changent jamais.
6. **Données privées** : les notes (évaluations, achats, favori, intention de rachat, notes, `market_price_chf`) sont ajoutées sans doublon et ne remplissent que les valeurs vides. `market_price_chf` est une estimation facultative du marché suisse, sans date ni source, visible seulement dans la gestion.
7. **Visuels** : les photos non harmonisées restent privées. Les visuels déclarés `generative_edit` sont stockés invisibles avec `needs_owner_review` tant que Lionel ne les a pas validés un par un. Les avis externes et l'histoire ne sont repris que s'ils sont acceptés explicitement.
8. **Traçabilité** : chaque écriture est consignée dans `import_changes` (table, ligne, champ, ancienne et nouvelle valeur) ; une transaction par fiche ; sauvegarde de la base (`app:backup-db`) avant toute application.
9. **Annulation pendant 90 jours** (décidé par Lionel) (`ImportReverter`) : un aperçu précède l'annulation. Les lignes créées par l'import sont retirées ; une valeur mise à jour n'est restaurée que si elle n'a pas changé depuis. Une bouteille créée par l'import qui a reçu ensuite une évaluation, un achat, une note ou une modification est **conservée**, dépubliée et signalée (`from_reverted_import`) : l'historique ultérieur n'est jamais perdu.
10. **Authentification** : en 1c-1, seules les commandes console existent (accès serveur). En 1c-2, l'application et l'annulation depuis la gestion exigeront une confirmation récente, par passkey ou par mot de passe + TOTP, comme la suppression définitive.

## Commandes (TEST uniquement)

```
php artisan import:run check   <dossier|zip>
php artisan import:run analyse <dossier|zip>
php artisan import:run apply   <uuid-du-lot> [--records=…] [--decide=id=create|update|skip]
                                [--approve-media=id:m3] [--validate-story=id]
                                [--accept-external=id] [--no-publish]
php artisan import:run revert  <uuid-du-lot> [--preview]
```

Les données réelles (lot pilote) ne sont importées que sur l'environnement TEST, jamais dans le dépôt.
