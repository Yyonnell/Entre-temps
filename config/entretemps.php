<?php

return [
    // Nom d'affichage du sommelier (décision 0096), partagé avec les écrans : une seule source.
    'sommelier' => json_decode((string) file_get_contents(__DIR__.'/sommelier.json'), true, flags: JSON_THROW_ON_ERROR),

    // Durée glissante d'une session de carte invité, en jours.
    'card_session_days' => (int) env('CARD_SESSION_DAYS', 90),

    // Nom du cookie de session de la carte (distinct du cookie admin).
    'card_cookie' => 'et_carte',
    // Cookie d'un appareil admis à une dégustation par son QR (décision 0062) : n'ouvre jamais la carte.
    'event_cookie' => 'et_degustation',
    // Admissions par minute et par adresse IP : un groupe partage souvent le même réseau.
    'event_joins_per_minute' => (int) env('EVENT_JOINS_PER_MINUTE', 30),

    // Ouvertures de session de carte par minute et par adresse IP (protection contre l'essai de jetons).
    // Seuls les tests de bout en bout relèvent cette limite ; ne pas la modifier ailleurs.
    'card_session_per_minute' => (int) env('CARD_SESSION_PER_MINUTE', 20),

    // Identité invitée pour Mon carnet (lot 3b, décision 0020). Distincte de l'accès à la carte.
    'guest' => [
        // Interface « Mon carnet » visible côté invités : désactivée tant que le carnet (3c) n'est pas livré.
        'notebook' => (bool) env('GUEST_NOTEBOOK', false),
        // Durée glissante d'une identification sur un appareil, en jours.
        'session_days' => max(1, (int) env('GUEST_SESSION_DAYS', 180)),
        // Liens envoyés au plus par adresse e-mail sur 15 minutes.
        'links_per_email' => max(1, (int) env('GUEST_LINKS_PER_EMAIL', 3)),
        // Demandes de lien par minute et par adresse IP (seuls les tests relèvent cette limite).
        'links_per_minute' => (int) env('GUEST_LINKS_PER_MINUTE', 5),
        // Ouvertures de lien et connexions par appareil, par minute et par adresse IP (seuls les e2e la relèvent).
        'logins_per_minute' => (int) env('GUEST_LOGINS_PER_MINUTE', 10),
        // Inscriptions immédiates (décision 0061) : essais par accès et par heure, et total par jour.
        'registrations_per_access' => max(1, (int) env('GUEST_REGISTRATIONS_PER_ACCESS', 5)),
        'registrations_per_day' => max(1, (int) env('GUEST_REGISTRATIONS_PER_DAY', 100)),
        // Avis transmis sans compte (décision 0056) : plafonds par session de carte et pour toute la carte, par jour.
        'anonymous_per_session_per_day' => max(1, (int) env('GUEST_ANONYMOUS_PER_SESSION_PER_DAY', 40)),
        'anonymous_per_day' => max(1, (int) env('GUEST_ANONYMOUS_PER_DAY', 400)),
        'cookie' => 'et_carnet',
    ],

    // Lot 9D (décision 0051) : « Demander au sommelier » côté invités. Désactivé par défaut ; moteur réel
    // seulement si un hôte l'a ouvert aux invités (décision 0081). Quotas anti-abus par session de carte et pour toute la carte, par jour.
    'guest_ai' => [
        'enabled' => (bool) env('GUEST_AI_ADVISOR', false),
        'per_session_per_day' => max(1, (int) env('GUEST_AI_PER_SESSION_PER_DAY', 10)),
        'per_day' => max(1, (int) env('GUEST_AI_PER_DAY', 100)),
    ],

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
    /*
     * Lot 8b : second hôte (compte de gestion individuel, même collection). Fermé par défaut : son
     * activation réelle est une décision distincte de Lionel. Ouvert, la commande admin:add-host
     * crée ou relie AU PLUS un second compte (mot de passe + TOTP, puis sa propre passkey).
     */
    'hosts' => [
        'second_enabled' => (bool) env('HOSTS_SECOND_ENABLED', false),
        'max' => 2,
    ],

    'advice' => [
        // Photo du marchand dans « Conseils d'achat » (décision 0093) : copie privée de 24 heures, acceptée par Lionel le 31.12.2026.
        'merchant_images' => true,
    ],
    // Décision 0105 : sites dont les photos de bouteilles sont admises. « * » : tous, marchands compris (choix de Lionel du
    // 02.01.2027). Une licence publiée qui interdit de modifier l'image demande toujours une confirmation.
    'photos' => ['authorised_sites' => ['*']],
    'ai' => [
        // Verrou du moteur réel : FIGÉ à false (pas de variable d'environnement). Le lever exige
        // une PR revue et la validation explicite de Lionel (décision 0017).
        'task_unlocked' => false,
        'task_fire_url' => env('AI_TASK_FIRE_URL', ''),
        'task_fire_token' => env('AI_TASK_FIRE_TOKEN', ''),
        // API Anthropic (décision 0030) : verrou FIGÉ à false, comme task_unlocked. Clé de la Console
        // dans .env sous un nom propre (jamais ANTHROPIC_API_KEY, que d'autres outils liraient).
        'api_unlocked' => false,
        'api_key' => env('AI_ANTHROPIC_API_KEY', ''),
        // API Gemini (décision 0065) : déverrouillée sur TEST seulement, accord de Lionel du 28.12. Ajouter un
        // environnement exige une PR revue et son nouvel accord. Clé facturée à l'usage dans .env sous un nom
        // propre ; jamais de clé du niveau gratuit (contenus réutilisés par le fournisseur).
        'gemini_unlocked' => true,
        'gemini_environments' => ['test'],
        // Plafond mensuel absolu des moteurs facturés (CHF) : le réglage de l'écran ne peut que l'abaisser.
        'monthly_ceiling_chf' => 5.0,
        // Décision 0077 : l'IA reste ouverte pour l'hôte qui l'a acceptée, jusqu'à ce qu'il la coupe, sans nouvelle
        // confirmation. TEST seulement, accord de Lionel du 29.12. Ailleurs : ouverture de quelques heures (0065).
        'lasting_opening_environments' => ['test'],
        // Décision 0081 : environnements où un hôte peut ouvrir l'IA à ses invités. TEST seulement (Lionel, 29.12).
        'guests_environments' => ['test'],
        'gemini_api_key' => env('AI_GEMINI_API_KEY', ''),
        // Recherche de pages sur une bouteille (décision 0079) : service choisi par Lionel le 29.12. Sans clé, fermée. TEST
        // seulement. Clé d'un compte Tavily gratuit, sans moyen de paiement, dans .env.
        'web_search_unlocked' => true,
        'web_search_environments' => ['test'],
        'web_search_key' => env('AI_WEB_SEARCH_KEY', ''),
        // Attente au plus d'une demande identique déjà partie, avant de dire qu'elle est en cours.
        'in_flight_wait_seconds' => 40,
        'web_search_monthly_max' => 200,
        // Change USD → CHF des bornes de coût, figé et prudent (jamais en dessous de 1).
        'api_usd_chf' => 1.0,
        // Marge appliquée aux coûts Gemini : change, TVA suisse, arrondis du fournisseur (au moins 1,2).
        'cost_margin' => 1.25,
    ],

    // Prototype WebCron (HTTP Basic). Vide = point d'entrée désactivé (404).
    'cron_probe' => [
        'user' => env('CRON_PROBE_USER'),
        'password' => env('CRON_PROBE_PASSWORD'),
    ],
];
