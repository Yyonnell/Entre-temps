<?php

namespace App\Ai;

use App\Models\Setting;

/**
 * Réglages de la saisie assistée (Plus › IA). Valeurs par défaut prudentes : IA coupée,
 * moteur simulé, budget facturable nul (aucune dépense possible sans décision de Lionel).
 */
final class AiSettings
{
    /** Moteurs acceptés : ceux du registre (AiProviders). */
    public const PROVIDERS = [SimulatedProvider::NAME, ClaudeTaskProvider::NAME, GeminiApiProvider::NAME, AnthropicApiProvider::NAME];

    public const DEFAULTS = [
        'enabled' => false,
        'provider' => 'simule',
        // Plafond mensuel des coûts facturables, arrêt dur avant dépense (CHF). Cible validée par Lionel le
        // 27.12 (lot 9A) : 5 CHF, modifiable. Tant que le plafond par demande vaut 0, rien n'est facturable.
        'monthly_cap_chf' => 5.0,
        // Plafond d'une demande facturable (CHF). 0 = aucun envoi facturable : fixé à l'activation seulement.
        'job_cap_chf' => 0.0,
        // Alerte à ce pourcentage du plafond mensuel.
        'alert_percent' => 80,
        // Demandes envoyées au plus par jour, tous moteurs confondus (protège aussi le quota d'abonnement).
        'daily_jobs' => 10,
        // Bouteilles par envoi groupé.
        'batch_size' => 5,
        // Tentatives au plus par demande (réessais plafonnés).
        'max_attempts' => 2,
        // Plafonds mensuels facultatifs par usage (lot 6f) ; null : seul le plafond global s'applique.
        'cap_enrichissement_chf' => null,
        'cap_sommelier_chf' => null,
        // Priorité aux hôtes (lot 9A) : les usages invités ne prennent au plus que cette part du budget.
        'cap_invites_chf' => 1.0,
        // Moteur réel ouvert aux invités de la carte (décision 0081) : choix exprès d'un hôte, jamais par défaut.
        'guests_enabled' => false,
    ];

    /** @return array{enabled: bool, provider: string, monthly_cap_chf: float, job_cap_chf: float, alert_percent: int, daily_jobs: int, batch_size: int, max_attempts: int, cap_enrichissement_chf: ?float, cap_sommelier_chf: ?float, cap_invites_chf: ?float, guests_enabled: bool} */
    public static function all(): array
    {
        $stored = Setting::query()->find('ia')?->value;
        $v = array_merge(self::DEFAULTS, is_array($stored) ? array_intersect_key($stored, self::DEFAULTS) : []);

        return [
            'enabled' => (bool) $v['enabled'],
            'provider' => in_array($v['provider'], self::PROVIDERS, true) ? $v['provider'] : 'simule',
            'monthly_cap_chf' => max(0.0, (float) $v['monthly_cap_chf']),
            'job_cap_chf' => max(0.0, (float) $v['job_cap_chf']),
            'alert_percent' => min(100, max(1, (int) $v['alert_percent'])),
            'daily_jobs' => min(100, max(0, (int) $v['daily_jobs'])),
            'batch_size' => min(10, max(1, (int) $v['batch_size'])),
            'max_attempts' => min(5, max(1, (int) $v['max_attempts'])),
            'cap_enrichissement_chf' => self::optionalCap($v['cap_enrichissement_chf']),
            'cap_sommelier_chf' => self::optionalCap($v['cap_sommelier_chf']),
            'cap_invites_chf' => self::optionalCap($v['cap_invites_chf']),
            'guests_enabled' => (bool) $v['guests_enabled'],
        ];
    }

    private static function optionalCap(mixed $v): ?float
    {
        return $v === null || $v === '' ? null : max(0.0, (float) $v);
    }

    /** @param  array<string, mixed>  $values */
    public static function put(array $values): void
    {
        Setting::put('ia', array_merge(self::all(), array_intersect_key($values, self::DEFAULTS)));
    }
}
