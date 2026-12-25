<?php

namespace App\Ai;

use App\Models\AiJob;
use Illuminate\Support\Facades\DB;

/**
 * Registre des engagements de coût (décision 0017), en ajout seul et indépendant de la file :
 * - reservation : borne de coût engagée AVANT l'appel, sous le verrou des écritures ;
 * - release : libération, seulement après un refus certain ;
 * - actual : ajustement vers le coût réel constaté (facture).
 * Chaque écriture porte la période (mois) de la réservation de sa demande : une libération ou un
 * coût réel saisi plus tard s'impute à ce mois-là. Le coût engagé du mois est la somme de sa
 * période ; il ne baisse jamais par suppression d'une bouteille, restauration, annulation ou
 * erreur d'envoi incertaine.
 */
final class AiLedger
{
    public static function reserve(AiJob $job, float $bound): void
    {
        self::add($job, 'reservation', $bound, null, now()->startOfMonth()->toDateString());
    }

    public static function release(AiJob $job, string $why): void
    {
        $rows = DB::table('ai_ledger')->where('job_uuid', $job->uuid);
        // Une libération par réservation, même nulle : elle sort aussi l'envoi du compte du jour.
        // Jamais après un coût réel : le total de la demande est alors celui de la facture.
        if (! (clone $rows)->where('entry', 'actual')->exists() && (clone $rows)->where('entry', 'reservation')->count() > (clone $rows)->where('entry', 'release')->count()) {
            self::add($job, 'release', -self::reservedFor($job), mb_substr($why, 0, 300), self::periodOf($job));
        }
    }

    /** Coût réel constaté : l'écriture ramène le total de la demande à ce montant. */
    public static function actual(AiJob $job, float $amount): void
    {
        self::add($job, 'actual', $amount - self::totalFor($job), 'coût réel saisi', self::periodOf($job));
    }

    /** Total engagé pour une demande (réservation, libération, coût réel). */
    public static function totalFor(AiJob $job): float
    {
        return (float) DB::table('ai_ledger')->where('job_uuid', $job->uuid)->sum('amount_chf');
    }

    public static function monthCommitted(): float
    {
        return (float) DB::table('ai_ledger')->where('period', now()->startOfMonth()->toDateString())->sum('amount_chf');
    }

    /** Envois tentés aujourd'hui (réservations du jour), refus certains exclus. */
    public static function attemptsToday(): int
    {
        $start = now()->startOfDay();
        $reserved = DB::table('ai_ledger')->where('entry', 'reservation')->where('created_at', '>=', $start)->count();
        // Une libération compte pour le jour de sa réservation, pas pour le jour où elle est écrite.
        $released = DB::table('ai_ledger as l')->where('l.entry', 'release')
            ->whereExists(fn ($q) => $q->from('ai_ledger as r')->whereColumn('r.job_uuid', 'l.job_uuid')->where('r.entry', 'reservation')->where('r.created_at', '>=', $start))
            ->count();

        return max(0, $reserved - $released);
    }

    /** Mois de la première réservation de la demande ; à défaut, le mois courant. */
    private static function periodOf(AiJob $job): string
    {
        $period = DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where('entry', 'reservation')->orderBy('id')->value('period');

        return $period ? substr((string) $period, 0, 10) : now()->startOfMonth()->toDateString();
    }

    private static function reservedFor(AiJob $job): float
    {
        return (float) DB::table('ai_ledger')->where('job_uuid', $job->uuid)->whereIn('entry', ['reservation', 'release'])->sum('amount_chf');
    }

    private static function add(AiJob $job, string $entry, float $amount, ?string $note, string $period): void
    {
        DB::table('ai_ledger')->insert([
            'job_uuid' => $job->uuid, 'provider' => $job->provider, 'entry' => $entry,
            'amount_chf' => round($amount, 4), 'period' => $period, 'note' => $note, 'created_at' => now(),
        ]);
    }
}
