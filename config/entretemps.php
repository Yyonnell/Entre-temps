<?php

return [
    // Durée glissante d'une session de carte invité, en jours.
    'card_session_days' => (int) env('CARD_SESSION_DAYS', 90),

    // Nom du cookie de session de la carte (distinct du cookie admin).
    'card_cookie' => 'et_carte',

    // Ouvertures de session de carte par minute et par adresse IP (protection contre l'essai de jetons).
    // Seuls les tests de bout en bout relèvent cette limite ; ne pas la modifier ailleurs.
    'card_session_per_minute' => (int) env('CARD_SESSION_PER_MINUTE', 20),

    // Conservation du journal de sécurité (audit_log), en jours ; purge automatique quotidienne.
    'audit_retention_days' => max(1, (int) env('AUDIT_RETENTION_DAYS', 90)),

    // Prototype WebCron (HTTP Basic). Vide = point d'entrée désactivé (404).
    'cron_probe' => [
        'user' => env('CRON_PROBE_USER'),
        'password' => env('CRON_PROBE_PASSWORD'),
    ],
];
