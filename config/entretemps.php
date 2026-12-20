<?php

return [
    // Durée glissante d'une session de carte invité, en jours.
    'card_session_days' => (int) env('CARD_SESSION_DAYS', 90),

    // Nom du cookie de session de la carte (distinct du cookie admin).
    'card_cookie' => 'et_carte',

    // Conservation du journal de sécurité (audit_log), en jours ; purge automatique quotidienne.
    'audit_retention_days' => max(1, (int) env('AUDIT_RETENTION_DAYS', 90)),

    // Prototype WebCron (HTTP Basic). Vide = point d'entrée désactivé (404).
    'cron_probe' => [
        'user' => env('CRON_PROBE_USER'),
        'password' => env('CRON_PROBE_PASSWORD'),
    ],
];
