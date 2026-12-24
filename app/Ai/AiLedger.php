<?php

namespace App\Ai;

use App\Models\AiJob;
use Illuminate\Support\Facades\DB;

/**
 * Registre des engagements de coût (décision 0017), en ajout seul et indépendant de la file :
 * - reservation : borne de coût engagée AVANT l'appel, sous le verrou des écritures ;
 * - release : libération, seulement après un refus certain ;
 * - actual : ajustement vers le coût réel constaté (facture).
 * Le coût engagé du mois est la somme du mois ; il ne baisse jamais par suppression d'une
 * bouteille, restauration ou erreur d'envoi incertaine.
 */
final class AiLedger
{
    public static function reserve(AiJob $job, float $bound): void
    {
        self::add($job, 'reservation', $bound, null);
    }

    public static function release(AiJob $job, string $why): void
    {
        $rows = DB::table('ai_ledger')->where('job_uuid', $job->uuid);
        // Une libération par réservation, même nulle : elle sort aussi l'envoi du compte du jour.
        if ((clone $rows)->where('entry', 'reservation')->count() > (clone $rows)->where('entry', 'release')->count()) {
            self::add($job, 'release', -self::reservedFor($job), mb_substr($why, 0, 300));
        }
    }

    /** Coût réel constaté : l'écriture ramène le total de la demande à ce montant. */
    public static function actual(AiJob $job, float $amount): void
    {
        $total = (float) DB::table('ai_ledger')->where('job_uuid', $job->uuid)->sum('amount_chf');
        self::add($job, 'actual', $amount - $total, 'coût réel saisi');
    }

    public static function monthCommitted(): float
    {
        return (float) DB::table('ai_ledger')->where('created_at', '>=', now()->startOfMonth())->sum('amount_chf');
    }

    /** Envois tentés aujourd'hui (réservations), refus certains exclus. */
    public static function attemptsToday(): int
    {
        $start = now()->startOfDay();
        $reserved = DB::table('ai_ledger')->where('entry', 'reservation')->where('created_at', '>=', $start)->count();
        $released = DB::table('ai_ledger')->where('entry', 'release')->where('created_at', '>=', $start)->count();

        return max(0, $reserved - $released);
    }

    private static function reservedFor(AiJob $job): float
    {
        return (float) DB::table('ai_ledger')->where('job_uuid', $job->uuid)->whereIn('entry', ['reservation', 'release'])->sum('amount_chf');
    }

    private static function add(AiJob $job, string $entry, float $amount, ?string $note): void
    {
        DB::table('ai_ledger')->insert([
            'job_uuid' => $job->uuid, 'provider' => $job->provider, 'entry' => $entry,
            'amount_chf' => round($amount, 4), 'note' => $note, 'created_at' => now(),
        ]);
    }
}
