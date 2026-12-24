<?php

namespace App\Ai;

use Illuminate\Support\Facades\DB;

/**
 * Garde-fou des coûts (décision 0017) : arrêt dur AVANT tout envoi facturable qui dépasserait
 * le plafond de la demande ou du mois. Le coût engagé vient du registre AiLedger (réservations
 * sous verrou, libérées seulement sur refus certain), jamais des lignes de la file.
 */
final class AiBudget
{
    public static function monthSpent(): float
    {
        return AiLedger::monthCommitted();
    }

    /** Raison du refus, ou null si l'envoi est permis. */
    public static function refusal(AiProvider $provider, float $bound): ?string
    {
        if (! $provider->billable()) {
            return null;
        }
        $s = AiSettings::all();
        if ($bound > $s['job_cap_chf']) {
            return sprintf('Coût maximal %.2f CHF supérieur au plafond par demande (%.2f CHF).', $bound, $s['job_cap_chf']);
        }
        if (self::monthSpent() + $bound > $s['monthly_cap_chf']) {
            return sprintf('Plafond mensuel atteint (%.2f CHF) : aucun envoi facturable.', $s['monthly_cap_chf']);
        }

        return null;
    }

    /** @return array{month_spent_chf: float, month_estimated_chf: float, monthly_cap_chf: float, alert: bool, jobs_today: int, daily_jobs: int} */
    public static function summary(): array
    {
        $s = AiSettings::all();
        $spent = self::monthSpent();

        return [
            'month_spent_chf' => round($spent, 2),
            // Part estimée (réservations moins libérations), avant ajustement aux coûts réels saisis.
            'month_estimated_chf' => round((float) DB::table('ai_ledger')->whereIn('entry', ['reservation', 'release'])->where('created_at', '>=', now()->startOfMonth())->sum('amount_chf'), 2),
            'monthly_cap_chf' => $s['monthly_cap_chf'],
            'alert' => $s['monthly_cap_chf'] > 0 && $spent >= $s['monthly_cap_chf'] * $s['alert_percent'] / 100,
            'jobs_today' => self::jobsToday(),
            'daily_jobs' => $s['daily_jobs'],
        ];
    }

    public static function jobsToday(): int
    {
        return AiLedger::attemptsToday();
    }
}
