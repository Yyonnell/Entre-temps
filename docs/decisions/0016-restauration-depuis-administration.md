# 0016 — Restauration d'une sauvegarde depuis l'administration

- Statut : mise en œuvre le 24.12.2026 (clôture du lot 1), à valider en recette TEST.
- Demande de Lionel (24.12) : restaurer une sauvegarde directement depuis l'administration, sans commande sur le serveur ; distinguer clairement l'import ETIF de la restauration ; contrôle d'intégrité, aperçu des conséquences, confirmation renforcée, sauvegarde préalable et retour arrière.
- Écart assumé avec la décision 0013 : la restauration n'est plus réservée à une installation neuve. La commande `app:restore-export` (installation neuve, base d'essai) reste inchangée.

## Décision

1. **Plus › Sauvegarde › Restaurer une sauvegarde** remplace toute la collection (tables de `ExportFormat::TABLES`). Le compte administrateur, les passkeys, les sessions et les liens invités ne sont jamais touchés (tables non exportées). **Plus › Imports (ETIF)** ajoute des fiches et ne remplace rien. Chaque écran renvoie vers l'autre ; une sauvegarde envoyée à l'import, ou un dossier ETIF envoyé à la restauration, est refusé avec un message qui oriente.
2. Source : un export présent sur l'hébergement (nom exact validé) ou une archive téléversée (dossier privé `restaurations/`, nom aléatoire, droits 0600, retirée après la restauration ou au bout d'un jour, jamais listée ni servie).
3. **Contrôle** (sans écriture) : mot de passe, format, schéma, empreinte SHA-256 de chaque table et de chaque fichier, conflits de fichiers ; aperçu « actuellement / après restauration » (bouteilles, photos, évaluations, notes, achats, dossiers d'import), caractère incomplet signalé.
4. **Confirmation renforcée** : mot de passe + code TOTP récents (une passkey seule ne suffit pas), saisie de « RESTAURER », mot de passe de la sauvegarde ; limites de fréquence distinctes pour le contrôle et l'application.
5. **Application** : verrou des imports et sauvegarde SQL vérifiée (`ImportSafety`), puis **sauvegarde préalable complète** de l'état actuel (export chiffré avec le même mot de passe, listé parmi les exports), puis remplacement dans une transaction et contrôle des empreintes après écriture ; le moindre écart annule tout. Aucun fichier existant n'est supprimé ni écrasé.
6. **Retour arrière** : l'écran propose « Revenir à l'état d'avant cette restauration », qui restaure la sauvegarde préalable par le même parcours (avec sa propre sauvegarde préalable).
7. **Après la revue ChatGPT du 24.12 (cycle 1)** :
   - *Intégrité de l'archive* : les 23 tables de la version 1 sont obligatoires (`ExportFormat::REQUIRED_TABLES_V1`) ; chemins de fichiers canoniques, uniques, limités à `media/` et `imports/` ; aucune entrée inattendue ; toutes les entrées chiffrées sauf `LISEZMOI.txt` ; chaque photo référencée par la table `media` est dans l'archive ou déclarée manquante. S'applique aussi à `app:restore-export`.
   - *Retour arrière garanti* : refus si la sauvegarde préalable serait incomplète (photo actuelle absente) ou si la source est incomplète ; aucune procédure dégradée sans décision de Lionel. Le mot de passe est vérifié sur la source avant la sauvegarde préalable.
   - *Cohérence* : l'application exige le jeton de l'aperçu (HMAC sur l'empreinte du fichier source et l'état de la collection, 15 minutes) ; tout changement de l'un ou de l'autre renvoie « contrôlez à nouveau » (409). Toutes les écritures de l'administration sont sérialisées avec la restauration par un verrou MariaDB (`WriteLock`) : pendant une restauration, elles attendent puis sont refusées (503) sans rien écrire. Les étapes postérieures au commit (journal, suppression du téléversement) ne peuvent plus produire un faux « Rien n'a été modifié ».
   - *Revue cycle 2* : l'état de la collection est une empreinte SHA-256 du contenu complet et ordonné de chaque table exportée (`TableDump`, comme l'export ; journal d'audit exclu), et non plus des compteurs : une modification dans la même seconde ou dans une table sans horodatage périme l'aperçu. Le bilan et le jeton sont constitués sous les verrous des écritures et des imports (refus si l'un est détenu), après vérification que le fichier n'a pas changé pendant le contrôle. À l'application, la source est copiée dans un fichier privé figé ; c'est cette copie qui est revalidée (jeton, mot de passe) puis restaurée, sous les mêmes verrous jusqu'au contrôle final.
8. Journal : `restore.uploaded`, `restore.refused`, `restore.failed`, `restore.applied` (source, date de la sauvegarde, sauvegarde préalable). Le journal restauré est celui de la sauvegarde ; le journal d'avant reste dans la sauvegarde préalable.

## Limites connues

- Taille d'un téléversement : plafond PHP de l'hébergement (`upload_max_filesize`, `post_max_size`) et `RESTORE_MAX_BYTES` (2 Go par défaut). Au-delà : déposer l'archive dans `storage/app/private/exports/` ou utiliser la commande.
- Durée : la restauration tourne dans la requête (limite portée à 30 min) ; pour ~80 bouteilles, quelques secondes à une minute.
