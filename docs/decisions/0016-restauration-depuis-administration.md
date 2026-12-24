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
7. Journal : `restore.uploaded`, `restore.refused`, `restore.failed`, `restore.applied` (source, date de la sauvegarde, sauvegarde préalable). Le journal restauré est celui de la sauvegarde ; le journal d'avant reste dans la sauvegarde préalable.

## Limites connues

- Taille d'un téléversement : plafond PHP de l'hébergement (`upload_max_filesize`, `post_max_size`) et `RESTORE_MAX_BYTES` (2 Go par défaut). Au-delà : déposer l'archive dans `storage/app/private/exports/` ou utiliser la commande.
- Durée : la restauration tourne dans la requête (limite portée à 30 min) ; pour ~80 bouteilles, quelques secondes à une minute.
