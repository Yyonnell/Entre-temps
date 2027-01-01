<?php

namespace App\Ai;

use App\Models\AiJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Registre des engagements de coût (décision 0017), en ajout seul et indépendant de la file :
 * - reservation : borne de coût engagée AVANT l'appel, sous le verrou des écritures ;
 * - release : libération, seulement après un refus certain ;
 * - actual : ajustement vers le coût réel constaté (facture).
 * - ajustement : après une réponse complète avec son relevé de jetons, réservation ramenée au coût mesuré majoré (0080) ;
 * - mesure : coût mesuré et issue d'un appel, montant engagé nul : indicatif, jamais déduit (décision 0070).
 * Chaque libération et chaque coût réel désigne SA réservation (tentative, `reservation_id`) et en
 * reprend la période (mois) : écrit plus tard, il s'impute à ce mois-là et au jour de cette tentative. Le coût engagé du mois est la somme de sa
 * période ; hors ajustement, il ne baisse jamais par suppression d'une bouteille, restauration, annulation ou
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
        if (! $open || DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where(fn ($q) => $q->where('entry', 'actual')->orWhere(fn ($q) => $q->where('entry', 'ajustement')->where('reservation_id', $open->id)))->exists()) {
            return;
        }
        self::add($job, 'release', -(float) $open->amount_chf, mb_substr($why, 0, 300), substr((string) $open->period, 0, 10), $open->id);
    }

    /** Ramène la réservation en cours à $keep ; jamais au-dessus d'elle, et une seule fois. */
    public static function settle(AiJob $job, float $keep): void
    {
        $open = self::openReservation($job);
        if (! $open || $keep >= (float) $open->amount_chf || DB::table('ai_ledger')->where('reservation_id', $open->id)->whereIn('entry', ['ajustement', 'actual'])->exists()) {
            return;
        }
        self::add($job, 'ajustement', $keep - (float) $open->amount_chf, 'coût mesuré et marge', substr((string) $open->period, 0, 10), $open->id);
    }

    /** Coût réel constaté (facture) : l'écriture ramène le total de la demande à ce montant. */
    public static function actual(AiJob $job, float $amount): void
    {
        $last = DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where('entry', 'reservation')->orderByDesc('id')->first();
        self::add($job, 'actual', $amount - self::totalFor($job), 'coût réel saisi (facture)',
            $last ? substr((string) $last->period, 0, 10) : now()->startOfMonth()->toDateString(), $last?->id);
    }

    /** Issue d'un appel abouti et coût mesuré par ses jetons : une trace, sans effet sur le montant engagé. */
    public static function measured(AiJob $job, float $cost, string $note): void
    {
        $last = DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where('entry', 'reservation')->orderByDesc('id')->first();
        self::add($job, 'mesure', 0.0, self::note($job, $note), $last ? substr((string) $last->period, 0, 10) : now()->startOfMonth()->toDateString(), $last?->id, $cost);
    }

    public static function note(AiJob $job, string $note): string
    {
        return mb_substr((AiUsage::KINDS[$job->kind] ?? 'Fiche').' · '.$note, 0, 300);
    }

    /**
     * Derniers appels au moteur facturable, sans contenu ni identité : usage, issue, réservé, mesuré.
     *
     * @return list<array{at: ?string, usage: string, outcome: string, reserved_chf: float, measured_chf: ?float}>
     */
    public static function recent(int $limit = 8): array
    {
        $calls = DB::table('ai_ledger')->where('entry', 'reservation')->orderByDesc('id')->limit($limit)->get();
        $ends = DB::table('ai_ledger')->whereIn('reservation_id', $calls->pluck('id'))->whereIn('entry', ['release', 'mesure'])->orderBy('id')->get()->keyBy('reservation_id');

        $kept = DB::table('ai_ledger')->whereIn('reservation_id', $calls->pluck('id'))->where('entry', 'ajustement')->pluck('amount_chf', 'reservation_id');

        return $calls->map(fn ($c) => [
            'at' => Carbon::parse($c->created_at, config('app.timezone'))->toIso8601String(),
            'usage' => AiUsage::LABELS[$c->usage] ?? $c->usage,
            'outcome' => $ends->get($c->id)?->note ?? 'Aucune réponse connue : montant gardé par prudence.',
            'reserved_chf' => $ends->get($c->id)?->entry === 'release' ? 0.0 : round((float) $c->amount_chf + (float) $kept->get($c->id, 0), 4),
            'measured_chf' => isset($ends->get($c->id)->measured_chf) ? (float) $ends->get($c->id)->measured_chf : null,
        ])->values()->all();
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

    /** Appels d'un mois : réservations, moins celles rendues après un refus certain. */
    public static function calls(string $period, ?string $usage = null): int
    {
        $q = fn (string $entry) => DB::table('ai_ledger')->where('period', $period)->where('entry', $entry)->when($usage, fn ($q) => $q->where('usage', $usage))->count();

        return max(0, $q('reservation') - $q('release'));
    }

    /** Coût mesuré d'un mois, indicatif. */
    public static function measuredIn(string $period, ?string $usage = null): float
    {
        return round((float) DB::table('ai_ledger')->where('period', $period)->when($usage, fn ($q) => $q->where('usage', $usage))->sum('measured_chf'), 4);
    }

    /**
     * Mois du registre, du plus ancien au plus récent, avec leur ventilation : lecture seule, bornée à douze mois par demande.
     * Un ajustement écrit plus tard compte dans le mois de sa réservation. `measured_calls` dit combien d'appels ont une mesure,
     * `recorded` si le registre a la moindre écriture ce mois-là : rien d'inscrit n'est pas un coût nul constaté.
     *
     * @return list<array{month: string, recorded: bool, reserved_chf: float, measured_chf: float, calls: int, measured_calls: int, usages: list<array{key: string, label: string, reserved_chf: float, measured_chf: float, calls: int, measured_calls: int}>}>
     */
    public static function history(int $months, ?Carbon $last = null): array
    {
        $months = max(1, min(12, $months));
        $last = ($last ?? now())->copy()->startOfMonth();
        $rows = DB::table('ai_ledger')->whereBetween('period', [$last->copy()->subMonths($months - 1)->toDateString(), $last->toDateString()])
            ->groupBy('period', 'usage')->select('period', 'usage')
            ->selectRaw("SUM(amount_chf) AS reserved, COALESCE(SUM(measured_chf), 0) AS measured, COUNT(measured_chf) AS measured_calls, SUM(entry = 'reservation') - SUM(entry = 'release') AS calls")
            ->get()->groupBy(fn ($r) => substr((string) $r->period, 0, 7));

        return array_map(function (int $back) use ($last, $rows) {
            $month = $last->copy()->subMonths($back)->format('Y-m');
            $mine = $rows->get($month, collect());
            $figures = fn ($r) => [
                'reserved_chf' => round((float) $r->sum('reserved'), 4), 'measured_chf' => round((float) $r->sum('measured'), 4),
                'calls' => max(0, (int) $r->sum('calls')), 'measured_calls' => (int) $r->sum('measured_calls'),
            ];

            return ['month' => $month, 'recorded' => $mine->isNotEmpty(), ...$figures($mine), 'usages' => array_map(
                fn (string $key) => ['key' => $key, 'label' => AiUsage::LABELS[$key], ...$figures($mine->where('usage', $key))], array_keys(AiUsage::LABELS))];
        }, range($months - 1, 0));
    }

    /** Premier mois inscrit au registre (AAAA-MM), ou null : rien n'est connu avant lui. */
    public static function firstMonth(): ?string
    {
        $first = DB::table('ai_ledger')->min('period');

        return $first === null ? null : substr((string) $first, 0, 7);
    }

    /** Envois des hôtes tentés aujourd'hui : réservations du jour, moins les libérations de CES réservations. La carte a ses quotas. */
    public static function attemptsToday(): int
    {
        $start = now()->startOfDay();
        $today = DB::table('ai_ledger')->where('entry', 'reservation')->where('usage', '<>', AiUsage::GUESTS)->where('created_at', '>=', $start)->pluck('id');
        $released = DB::table('ai_ledger')->where('entry', 'release')->whereIn('reservation_id', $today)->count();

        return max(0, $today->count() - $released);
    }

    /** Dernière réservation de la demande sans libération. */
    private static function openReservation(AiJob $job): ?object
    {
        $released = DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where('entry', 'release')->whereNotNull('reservation_id')->pluck('reservation_id');

        return DB::table('ai_ledger')->where('job_uuid', $job->uuid)->where('entry', 'reservation')->whereNotIn('id', $released)->orderByDesc('id')->first();
    }

    private static function add(AiJob $job, string $entry, float $amount, ?string $note, string $period, ?int $reservationId, ?float $measured = null): void
    {
        DB::table('ai_ledger')->insert([
            'job_uuid' => $job->uuid, 'provider' => $job->provider, 'usage' => AiUsage::forKind((string) $job->kind), 'entry' => $entry, 'reservation_id' => $reservationId,
            'amount_chf' => round($amount, 4), 'measured_chf' => $measured === null ? null : round($measured, 4), 'period' => $period, 'note' => $note, 'created_at' => now(),
        ]);
    }
}
