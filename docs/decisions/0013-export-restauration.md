# 0013 — Export complet et restauration (sous-lot 1b-D)

**Statut :** proposé (revue ChatGPT, validation de Lionel)

1. **Contenu** : une archive ZIP par export : `base/<table>.json` (une table par fichier, lignes triées par clé primaire), `fichiers/` (photos et visuels référencés par `media`, dossiers des lots d'import), `tableur/collection.csv` (lecture sans l'application, « ; », UTF-8 avec BOM, formules neutralisées), `manifeste.json` (format `entretemps-export` v1, migrations, lignes, colonnes et SHA-256 de chaque table, SHA-256 de chaque fichier). L'archive elle-même a son `.sha256`.
2. **Chiffrement** : AES-256 (WinZip AES) par un mot de passe de 12 caractères au moins choisi à chaque export ; ouvrable aussi avec 7-Zip ou Keka. Seul `LISEZMOI.txt` reste en clair. Sans le mot de passe, l'export est illisible.
3. **Jamais exporté** (`ExportFormat::EXCLUDED`) : compte administrateur (mot de passe, TOTP, codes de secours), passkeys, sessions, liens et QR invités, files techniques, mesures WebCron, table des migrations. Un test échoue si une nouvelle table n'est ni exportée ni exclue avec sa raison.
4. **Cohérence** : lecture dans une seule transaction ; refus pendant l'application ou l'annulation d'un import (même verrou). L'archive est relue avec le mot de passe et chaque table et fichier contrôlés avant d'être proposée.
5. **Accès** : Plus › Sauvegarde et les routes `gestion/api/exports` exigent l'administrateur, le TOTP et une confirmation récente ; création, téléchargement et suppression sont journalisés. Seuls les noms au format exact des exports sont servis. Console : `app:export`, mot de passe saisi deux fois ou fichier 0600 (`--password-file`), jamais en argument.
6. **Restauration** (`app:restore-export`) : uniquement dans une installation neuve (aucune bouteille, photo, évaluation, achat ni lot d'import), schéma au moins aussi récent que l'export. Tout est contrôlé avant écriture (mot de passe, format, migrations, empreintes, fichiers existants jamais écrasés) ; tables remplacées dans une transaction, fichiers copiés puis retirés en cas d'échec ; empreinte de chaque table recalculée après coup (R12). Les chemins des lots d'import sont réécrits pour le nouvel emplacement. Essai : `--into=<base> --files-dir=<dossier>`.
7. **Après restauration** : recréer le compte (`admin:create <email>`), les passkeys et les liens invités. La copie hors hébergement reste faite par Lionel.

## Corrections après revue ChatGPT

8. **Liste blanche** : seules les tables de `ExportFormat::TABLES` sont exportées ; une table nouvelle n'est jamais exportée d'office (test avec une table créée à la volée), et le test de classement échoue tant qu'elle n'est pas rangée dans `TABLES` ou `EXCLUDED`.
9. **Contrôle final avant le commit** : empreintes et lignes de chaque table, intégrité référentielle (contraintes suspendues pendant l'écriture), empreinte de chaque fichier effectivement en place. Un écart annule la transaction et retire les fichiers copiés.
10. **Isolation de l'essai** : `--files-dir` doit exister, être vide, hors du stockage et du code de l'application (ni dedans, ni les contenant), sans lien symbolique sur son chemin. Pendant la copie, aucun sous-dossier lien symbolique n'est suivi.
11. **Photos manquantes** : l'export complet est refusé avec la liste des fichiers absents. Un export peut être créé quand même sur demande explicite : il est alors marqué durablement « incomplet » (nom de fichier, `manifeste.json` `complete: false`, en tête de `LISEZMOI.txt`, badge dans Plus › Sauvegarde, avertissement à la restauration).
