<?php

namespace App\Ai;

/**
 * Usages de l'IA (CDC v0.17 §7, mandat du 26.12, point 8), chacun avec un plafond mensuel
 * facultatif en plus du plafond global. Toute demande actuelle relève de l'enrichissement des
 * fiches ; Mon sommelier et les conseils aux invités n'envoient encore rien (moteur verrouillé).
 */
final class AiUsage
{
    public const ENRICHMENT = 'enrichissement';

    public const SOMMELIER = 'sommelier';

    public const GUESTS = 'invites';

    public const LABELS = [
        self::ENRICHMENT => 'Enrichissement des fiches',
        self::SOMMELIER => 'Mon sommelier',
        self::GUESTS => 'Conseils aux invités',
    ];

    /** Réglage du plafond propre à un usage (null : seul le plafond global s'applique). */
    public static function settingKey(string $usage): string
    {
        return 'cap_'.$usage.'_chf';
    }

    /** Usage d'un type de demande. Un type inconnu compte comme de l'enrichissement : jamais hors plafond. */
    public static function forKind(string $kind): string
    {
        return match ($kind) {
            default => self::ENRICHMENT,
        };
    }
}
