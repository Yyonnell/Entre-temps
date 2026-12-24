<?php

return [
    // Durée glissante d'une session de carte invité, en jours.
    'card_session_days' => (int) env('CARD_SESSION_DAYS', 90),

    // Nom du cookie de session de la carte (distinct du cookie admin).
    'card_cookie' => 'et_carte',

    // Ouvertures de session de carte par minute et par adresse IP (protection contre l'essai de jetons).
    // Seuls les tests de bout en bout relèvent cette limite ; ne pas la modifier ailleurs.
    'card_session_per_minute' => (int) env('CARD_SESSION_PER_MINUTE', 20),

    // Import groupé ETIF (lot 1c) : plafonds de l'archive et durée d'annulation (décision de Lionel : 90 jours).
    'import_max_files' => (int) env('IMPORT_MAX_FILES', 2000),
    'import_max_bytes' => (int) env('IMPORT_MAX_BYTES', 600 * 1024 * 1024),
    // Restauration depuis l'administration : taille maximale d'une sauvegarde téléversée.
    'restore_max_bytes' => (int) env('RESTORE_MAX_BYTES', 2048 * 1024 * 1024),
    // Attente maximale d'une écriture de l'administration pendant une restauration (secondes).
    'write_lock_wait' => (int) env('WRITE_LOCK_WAIT', 10),
    'import_revert_days' => (int) env('IMPORT_REVERT_DAYS', 90),

    // Conservation du journal de sécurité (audit_log), en jours ; purge automatique quotidienne.
    'audit_retention_days' => max(1, (int) env('AUDIT_RETENTION_DAYS', 90)),

    // Saisie assistée (lot 2a) : tâche planifiée Claude Code déclenchée par /fire. Secrets dans .env
    // uniquement (jamais dans le dépôt ni en base). Vides = moteur « tâche Claude » indisponible.
    'ai' => [
        // Verrou du moteur réel : FIGÉ à false (pas de variable d'environnement). Le lever exige
        // une PR revue et la validation explicite de Lionel (décision 0017).
        'task_unlocked' => false,
        'task_fire_url' => env('AI_TASK_FIRE_URL', ''),
        'task_fire_token' => env('AI_TASK_FIRE_TOKEN', ''),
    ],

    // Prototype WebCron (HTTP Basic). Vide = point d'entrée désactivé (404).
    'cron_probe' => [
        'user' => env('CRON_PROBE_USER'),
        'password' => env('CRON_PROBE_PASSWORD'),
    ],
];
