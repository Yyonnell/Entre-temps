# 0031 — Essai de restauration à blanc en une commande (lot 5a)

Date : 26.12.2026. Statut : proposé, en revue ChatGPT.

## Contexte

Un essai réel de restauration est un prérequis de la mise en production (cahier des charges, exploitation : « restauration testée »). Jusqu'ici, il demandait plusieurs étapes manuelles : export, préparation d'une base d'essai, `app:restore-export --into`, contrôle, puis nettoyage. Il demandait aussi un mot de passe à saisir puis à oublier. Cet essai doit pouvoir être refait facilement avant le premier import réel sur TEST, puis régulièrement.

## Décision

1. **`php artisan app:restore-drill --into=<base>_essai`** (service `App\Backup\RestoreDrill`) enchaîne :
   - un export chiffré complet, avec un mot de passe aléatoire gardé en mémoire seulement, ni affiché ni écrit ;
   - la préparation de la base d'essai : migrations, puis `migrate:fresh` seulement avec `--reset` si un essai précédent l'a remplie ;
   - la restauration par le `Restorer` habituel, avec tous ses contrôles d'empreintes ;
   - la **comparaison table par table** de la copie avec la base courante (contenu normalisé de `TableDump`), puis des fichiers restaurés avec le stockage courant ;
   - la suppression de l'export et des fichiers d'essai, en cas de réussite comme d'échec.
2. **Garde-fous.**
   - La base d'essai est distincte de la base courante, et son nom finit par `_essai` ou `_restauration`. C'est le cas de la base d'essai de TEST, `mmjm_entretemps_test_essai`.
   - Le dossier de travail est temporaire et se trouve hors du stockage et du code. Les règles sont celles de `Restorer::checkTrialDirectory` ; `--work-dir` permet de choisir l'emplacement.
   - La base courante n'est jamais écrite. Les écritures de l'administration attendent pendant l'essai (verrou des écritures), pour que la comparaison porte sur le même état.
   - Une photo manquante ou une différence fait échouer l'essai, et la raison est enregistrée.
3. **Compte rendu.**
   - Il est gardé dans `storage/app/private/essais/restauration.json` (droits 0600), hors des sauvegardes : une restauration ne le remplace donc pas par un plus ancien.
   - Il contient la date, la réussite, les tables avec leur nombre de lignes, les fichiers et la durée. Il ne contient ni mot de passe ni contenu de fiche.
   - `--status` affiche le dernier essai. Plus › Sauvegarde affiche un résumé : date, réussite, nombre de tables, de lignes et de fichiers.
   - Une entrée `backup.restore_drill` est ajoutée au journal de sécurité.

## Hors champ

- La base d'essai garde la copie restaurée jusqu'au prochain `--reset`, sur le même hébergement que la base courante.
- L'essai ne remplace pas la restauration réelle depuis l'administration (décision 0016), qui reste la voie de retour arrière.
- La planification automatique (WebCron) n'est pas incluse. Elle pourra venir après le premier essai sur TEST.
