<?php

namespace App\Backup;

/**
 * Export complet de L'Entre-Temps (sous-lot 1b-D) : ce qui part dans l'archive et ce qui n'y va jamais.
 *
 * Liste blanche : seules les tables de TABLES sont exportées. Une nouvelle table n'est donc
 * jamais exportée d'office ; un test échoue tant qu'elle n'est classée ni dans TABLES ni dans
 * EXCLUDED (avec sa raison).
 */
final class ExportFormat
{
    public const FORMAT = 'entretemps-export';

    public const VERSION = 1;

    /** Dossiers du disque privé copiés avec la base (chemins relatifs à storage/app/private). */
    public const IMPORT_DIR = 'imports';

    /** Préfixe neutre des chemins absolus de lots d'import (réécrit à la restauration). */
    public const PRIVATE_ROOT = '@private/';

    /** Tables exportées (liste blanche) : collection, données privées de Lionel, sources, imports, réglages, journal. */
    public const TABLES = [
        'acquisitions', 'aroma_families', 'audit_log', 'axes', 'bottle_archive_events', 'bottle_aroma_family',
        'bottle_axis_values', 'bottle_tag', 'bottles', 'categories', 'external_ratings', 'field_provenance',
        'field_provenance_source', 'guest_favorites', 'guest_profiles', 'guest_tastings', 'guests', 'import_batches', 'import_changes', 'import_items', 'media', 'owner_bottle_notes',
        'owner_ratings', 'purchase_ideas', 'settings', 'sources', 'tag_synonyms', 'tags',
        // Dégustations organisées (lot 6e-1) : tables facultatives, vidées si l'archive est antérieure.
        'tasting_event_bottles', 'tasting_events',
        // Participation des invités (lot 6e-2) : vidée si l'archive est antérieure.
        'tasting_event_participants', 'tasting_event_ratings',
        // Participation sans compte (décision 0062) : vidée si l'archive est antérieure.
        'tasting_event_devices', 'tasting_event_device_ratings',
        // Deux hôtes (lot 8b) : vidées si l'archive est antérieure (toutes ses évaluations sont alors celles du propriétaire historique).
        'hosts', 'host_bottle_notes',
        // Retours sur le profil de goûts (mandat du 27.12) : vidés si l'archive est antérieure.
        'taste_feedback',
        // Analyses gardées dans les profils (décision 0096) : vidées si l'archive est antérieure.
        'taste_enrichments',
        // Avis transmis sans compte (décision 0056) : vidés si l'archive est antérieure.
        'anonymous_reviews',
    ];

    /** Tables jamais exportées : secrets, sessions, files techniques, schéma. */
    public const EXCLUDED = [
        'users' => 'compte administrateur : mot de passe, secret TOTP et codes de secours (recréé avec admin:create <email>)',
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
        'ai_tokens' => 'jeton de la tâche IA (empreinte) : à recréer dans Plus › IA',
        'ai_jobs' => 'file des demandes IA, liée à l\'état de la collection : vidée à la restauration',
        'ai_proposals' => 'propositions IA non validées, liées à l\'état de la collection : vidées à la restauration',
        'guest_login_links' => 'liens Mon carnet (empreintes de jetons à usage unique) : vidés à la restauration',
        'guest_sessions' => 'sessions Mon carnet des invités : vidées à la restauration (nouvelle connexion par e-mail)',
        'guest_passkeys' => 'anciennes clés d\'accès des invités (abandonnées, décision 0025) : vidées à la restauration',
        'guest_credentials' => 'mots de passe des invités (empreintes) : vidés à la restauration, à rechoisir par lien e-mail',
        'tasting_event_links' => 'liens de participation aux dégustations (empreintes de jetons) : vidés à la restauration, à recréer',
        'tasting_event_sessions' => 'appareils admis aux dégustations par QR (empreintes) : vidés à la restauration, à rouvrir par un nouveau QR',
        'rating_drafts' => 'évaluations inachevées, liées à un compte et à l\'état de la collection : vidées à la restauration',
        'ai_ledger' => 'registre des coûts IA : conservé tel quel à la restauration (jamais effacé, plafonds durables)',
    ];

    /** Tables vidées lors d'une restauration : elles décrivent l'état remplacé. */
    /**
     * Tables facultatives (absentes de REQUIRED_TABLES_V1) vidées à la restauration quand l'archive ne les
     * contient pas (export antérieur à leur création). Mon carnet : aucune ligne restante ne peut se rattacher à
     * un identifiant d'invité réutilisé par l'archive. Liste d'envies : remplacer la collection la remplace aussi.
     * Une archive qui les contient les remplace comme les autres tables.
     */
    public const CLEARED_WHEN_ABSENT = ['guest_profiles', 'guest_favorites', 'guest_tastings', 'guests', 'purchase_ideas', 'tasting_event_bottles', 'tasting_events', 'tasting_event_participants', 'tasting_event_ratings', 'tasting_event_devices', 'tasting_event_device_ratings', 'host_bottle_notes', 'hosts', 'taste_feedback', 'taste_enrichments', 'anonymous_reviews'];

    public const PURGED_ON_RESTORE = ['ai_proposals', 'ai_jobs', 'guest_passkeys', 'guest_sessions', 'guest_login_links', 'guest_credentials', 'tasting_event_links', 'tasting_event_sessions', 'rating_drafts'];

    /**
     * Tables obligatoires dans un export de version 1 (liste figée) : une archive qui en omet
     * une est refusée. Une table ajoutée plus tard à TABLES ne doit PAS être ajoutée ici.
     */
    public const REQUIRED_TABLES_V1 = [
        'acquisitions', 'aroma_families', 'audit_log', 'axes', 'bottle_archive_events', 'bottle_aroma_family',
        'bottle_axis_values', 'bottle_tag', 'bottles', 'categories', 'external_ratings', 'field_provenance',
        'field_provenance_source', 'import_batches', 'import_changes', 'import_items', 'media', 'owner_bottle_notes',
        'owner_ratings', 'settings', 'sources', 'tag_synonyms', 'tags',
    ];

    /** Dossiers du disque privé autorisés pour les fichiers d'un export : photos, lots d'import. */
    public const FILE_PREFIXES = ['media/', 'imports/'];

    /** Seule entrée de l'archive lisible sans mot de passe. */
    public const PLAIN_ENTRY = 'LISEZMOI.txt';

    /** Tables dont la présence de lignes rend une base « non vide » (refus de restaurer par-dessus). */
    public const CONTENT_TABLES = ['bottles', 'media', 'owner_ratings', 'acquisitions', 'import_batches', 'purchase_ideas'];
}
