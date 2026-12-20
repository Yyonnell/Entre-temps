<?php

namespace App\Backup;

/**
 * Export complet de L'Entre-Temps (sous-lot 1b-D) : ce qui part dans l'archive et ce qui n'y va jamais.
 *
 * Toute table de la base doit figurer soit dans l'export, soit dans EXCLUDED avec sa raison :
 * un test échoue dès qu'une nouvelle table n'a pas été classée.
 */
final class ExportFormat
{
    public const FORMAT = 'entretemps-export';

    public const VERSION = 1;

    /** Dossiers du disque privé copiés avec la base (chemins relatifs à storage/app/private). */
    public const IMPORT_DIR = 'imports';

    /** Préfixe neutre des chemins absolus de lots d'import (réécrit à la restauration). */
    public const PRIVATE_ROOT = '@private/';

    /** Tables jamais exportées : secrets, sessions, files techniques, schéma. */
    public const EXCLUDED = [
        'users' => 'compte administrateur : mot de passe, secret TOTP et codes de secours (recréé avec app:create-admin)',
        'password_reset_tokens' => 'jetons de réinitialisation',
        'sessions' => 'sessions de connexion',
        'cache' => 'cache applicatif',
        'cache_locks' => 'verrous de cache',
        'jobs' => 'file de tâches',
        'job_batches' => 'file de tâches',
        'failed_jobs' => 'file de tâches',
        'card_access_links' => 'liens et QR codes d\'accès invités (jetons) : à recréer après restauration',
        'card_sessions' => 'sessions invités',
        'cron_probe_runs' => 'mesures techniques du WebCron',
        'migrations' => 'schéma : vérifié par le manifeste, recréé par les migrations',
        'passkeys' => 'clés d\'accès (passkeys) liées au compte administrateur : à réenregistrer',
    ];

    /** Tables dont la présence de lignes rend une base « non vide » (refus de restaurer par-dessus). */
    public const CONTENT_TABLES = ['bottles', 'media', 'owner_ratings', 'acquisitions', 'import_batches'];
}
