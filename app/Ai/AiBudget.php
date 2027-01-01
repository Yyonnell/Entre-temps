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

    /** Plafond mensuel effectif : le réglage de l'écran, jamais au-delà du plafond figé (décision 0065). */
    public static function monthlyCap(): float
    {
        return min(AiSettings::all()['monthly_cap_chf'], (float) config('entretemps.ai.monthly_ceiling_chf'));
    }

    /** Raison du refus, ou null si l'envoi est permis. */
    public static function refusal(AiProvider $provider, float $bound, string $usage = AiUsage::ENRICHMENT): ?string
    {
        if (! $provider->billable()) {
            return null;
        }
        $s = AiSettings::all();
        if ($bound > $s['job_cap_chf']) {
            return sprintf('Le plafond par demande (%.2f CHF) est inférieur au montant réservé par appel (%.2f CHF).', $s['job_cap_chf'], $bound);
        }
        $month = self::monthlyCap();
        if (self::monthSpent() + $bound > $month) {
            return sprintf('Plafond mensuel atteint (%.2f CHF) : aucun envoi facturable.', $month);
        }
        // Plafond propre à l'usage (lot 6f), en plus du plafond global.
        $cap = $s[AiUsage::settingKey($usage)] ?? null;
        if ($cap !== null && AiLedger::monthCommitted($usage) + $bound > $cap) {
            return sprintf('Plafond « %s » atteint (%.2f CHF) : aucun envoi facturable pour cet usage.', AiUsage::LABELS[$usage] ?? $usage, $cap);
        }

        return null;
    }

    /** @return array{month_spent_chf: float, month_estimated_chf: float, monthly_cap_chf: float, alert: bool, reached: bool, month_measured_chf: float, remaining_chf: float, jobs_today: int, daily_jobs: int, history: list<array<string, mixed>>, first_month: ?string, usages: list<array{key: string, label: string, cap_chf: ?float, spent_chf: float, calls: int, measured_chf: float}>} */
    public static function summary(): array
    {
        $s = AiSettings::all();
        $period = now()->startOfMonth()->toDateString();
        $spent = self::monthSpent();
        $month = self::monthlyCap();

        return [
            'month_spent_chf' => round($spent, 2),
            // Part estimée (réservations moins libérations et régularisations) des appels de ce mois, avant ajustement aux coûts réels saisis.
            'month_estimated_chf' => round((float) DB::table('ai_ledger')->whereIn('entry', ['reservation', 'release', 'ajustement'])->where('period', $period)->sum('amount_chf'), 2),
            'monthly_cap_chf' => $month,
            'alert' => $month > 0 && $spent >= $month * $s['alert_percent'] / 100,
            // Lot 9A : seconde alerte à 100 % ; montant restant jamais négatif.
            'reached' => $spent >= $month,
            // Décision 0070 : coût mesuré des réponses reçues, indicatif ; le montant engagé garde une marge de moitié (0080).
            'month_measured_chf' => AiLedger::measuredIn($period),
            'remaining_chf' => round(max(0.0, $month - $spent), 2),
            'jobs_today' => self::jobsToday(),
            'daily_jobs' => $s['daily_jobs'],
            // Décision 0077 : six derniers mois, celui-ci compris, pour le tableau de bord.
            'history' => AiLedger::history(6),
            'first_month' => AiLedger::firstMonth(),
            'usages' => array_map(fn (string $key) => [
                'key' => $key, 'label' => AiUsage::LABELS[$key],
                'cap_chf' => $s[AiUsage::settingKey($key)], 'spent_chf' => round(AiLedger::monthCommitted($key), 2),
                'calls' => AiLedger::calls($period, $key), 'measured_chf' => AiLedger::measuredIn($period, $key),
            ], array_keys(AiUsage::LABELS)),
        ];
    }

    public static function jobsToday(): int
    {
        return AiLedger::attemptsToday();
    }
}
