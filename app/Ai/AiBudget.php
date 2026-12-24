<?php

namespace App\Ai;

use App\Models\AiJob;

/**
 * Garde-fou des coûts (décision 0017) : arrêt dur AVANT tout envoi facturable qui dépasserait
 * le plafond de la demande ou du mois. Coût engagé du mois = coût réel s'il est connu, sinon
 * coût estimé, pour toute demande envoyée ce mois-ci.
 */
final class AiBudget
{
    public static function monthSpent(): float
    {
        return (float) AiJob::query()
            ->whereNotNull('dispatched_at')
            ->where('dispatched_at', '>=', now()->startOfMonth())
            ->selectRaw('COALESCE(SUM(COALESCE(actual_cost_chf, estimated_cost_chf)), 0) AS s')
            ->value('s');
    }

    /** Raison du refus, ou null si l'envoi est permis (les demandes déjà marquées envoyées sont comptées). */
    public static function refusal(AiProvider $provider, float $estimate): ?string
    {
        if (! $provider->billable()) {
            return null;
        }
        $s = AiSettings::all();
        if ($estimate > $s['job_cap_chf']) {
            return sprintf('Coût estimé %.2f CHF supérieur au plafond par demande (%.2f CHF).', $estimate, $s['job_cap_chf']);
        }
        if (self::monthSpent() + $estimate > $s['monthly_cap_chf']) {
            return sprintf('Plafond mensuel atteint (%.2f CHF) : aucun envoi facturable.', $s['monthly_cap_chf']);
        }

        return null;
    }

    /** @return array{month_spent_chf: float, month_estimated_chf: float, month_actual_chf: float, monthly_cap_chf: float, alert: bool, jobs_today: int, daily_jobs: int} */
    public static function summary(): array
    {
        $s = AiSettings::all();
        $month = AiJob::query()->whereNotNull('dispatched_at')->where('dispatched_at', '>=', now()->startOfMonth());
        $spent = self::monthSpent();

        return [
            'month_spent_chf' => round($spent, 2),
            'month_estimated_chf' => round((float) (clone $month)->sum('estimated_cost_chf'), 2),
            'month_actual_chf' => round((float) (clone $month)->sum('actual_cost_chf'), 2),
            'monthly_cap_chf' => $s['monthly_cap_chf'],
            'alert' => $s['monthly_cap_chf'] > 0 && $spent >= $s['monthly_cap_chf'] * $s['alert_percent'] / 100,
            'jobs_today' => self::jobsToday(),
            'daily_jobs' => $s['daily_jobs'],
        ];
    }

    public static function jobsToday(): int
    {
        return AiJob::query()->where('dispatched_at', '>=', now()->startOfDay())->count();
    }
}
