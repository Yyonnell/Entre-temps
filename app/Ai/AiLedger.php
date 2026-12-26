<?php

namespace App\Ai;

use App\Models\AiJob;
use Illuminate\Support\Facades\DB;

/**
 * Registre des engagements de coût (décision 0017), en ajout seul et indépendant de la file :
 * - reservation : borne de coût engagée AVANT l'appel, sous le verrou des écritures ;
 * - release : libération, seulement après un refus certain ;
 * - actual : ajustement vers le coût réel constaté (facture).
 * Chaque libération et chaque coût réel désigne SA réservation (tentative, `reservation_id`) et en
 * reprend la période (mois) : écrit plus tard, il s'impute à ce mois-là et au jour de cette tentative. Le coût engagé du mois est la somme de sa
 * période ; il ne baisse jamais par suppression d'une bouteille, restauration, annulation ou
 * erreur d'envoi incertaine.
 */
final class AiLedger
{
    public static function reserve(AiJob $job, float $bound): void
    {
        self::add($job, 'reservation', $bound, null, now()->startOfMonth()->toDateString(), null);
    }

    /** Libère la réservation encore ouverte de la tentative en cours (refus certain seulement). */
    public static function release(AiJob $job, string $why): void
    {
        $open = self::openReservation($job);
        // Une libération par réservation, même nulle : elle sort aussi l'envoi du compte de son jour.
        // Jamais après un coût réel : le total de la demande est alors celui de la facture.
        if (! $open || DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where('entry', 'actual')->exists()) {
            return;
        }
        self::add($job, 'release', -(float) $open->amount_chf, mb_substr($why, 0, 300), substr((string) $open->period, 0, 10), $open->id);
    }

    /** Coût réel constaté (facture) : l'écriture ramène le total de la demande à ce montant. */
    public static function actual(AiJob $job, float $amount): void
    {
        $last = DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where('entry', 'reservation')->orderByDesc('id')->first();
        self::add($job, 'actual', $amount - self::totalFor($job), 'coût réel saisi (facture)',
            $last ? substr((string) $last->period, 0, 10) : now()->startOfMonth()->toDateString(), $last?->id);
    }

    /** Total engagé pour une demande (réservations, libérations, coût réel). */
    public static function totalFor(AiJob $job): float
    {
        return (float) DB::table('ai_ledger')->where('job_uuid', $job->uuid)->sum('amount_chf');
    }

    public static function monthCommitted(?string $usage = null): float
    {
        return (float) DB::table('ai_ledger')->where('period', now()->startOfMonth()->toDateString())
            ->when($usage, fn ($q) => $q->where('usage', $usage))->sum('amount_chf');
    }

    /** Envois tentés aujourd'hui : réservations du jour, moins les libérations de CES réservations. */
    public static function attemptsToday(): int
    {
        $start = now()->startOfDay();
        $today = DB::table('ai_ledger')->where('entry', 'reservation')->where('created_at', '>=', $start)->pluck('id');
        $released = DB::table('ai_ledger')->where('entry', 'release')->whereIn('reservation_id', $today)->count();

        return max(0, $today->count() - $released);
    }

    /** Dernière réservation de la demande sans libération. */
    private static function openReservation(AiJob $job): ?object
    {
        $released = DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where('entry', 'release')->whereNotNull('reservation_id')->pluck('reservation_id');

        return DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where('entry', 'reservation')->whereNotIn('id', $released)->orderByDesc('id')->first();
    }

    private static function add(AiJob $job, string $entry, float $amount, ?string $note, string $period, ?int $reservationId): void
    {
        DB::table('ai_ledger')->insert([
            'job_uuid' => $job->uuid, 'provider' => $job->provider, 'usage' => AiUsage::forKind((string) $job->kind), 'entry' => $entry, 'reservation_id' => $reservationId,
            'amount_chf' => round($amount, 4), 'period' => $period, 'note' => $note, 'created_at' => now(),
        ]);
    }
}
