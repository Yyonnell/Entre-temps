<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\TasteProfile;
use App\Hosts\CurrentHost;
use App\Http\Controllers\Controller;
use App\Models\Bottle;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Plus › Statistiques (lot 4d, décision 0027, CDC v0.16 §8) : tableau de bord privé de Lionel, en lecture
 * seule. Valeur d'achat = somme des prix d'achat saisis (jamais une valeur de marché) ; les références sans
 * prix sont comptées à part, jamais estimées. Aucun de ces chiffres n'est exposé à la carte.
 */
class StatisticsController extends Controller
{
    /** Achats listés au plus dans l'historique. */
    private const HISTORY_LIMIT = 300;

    /**
     * Les brouillons de simulation IA (données fictives) sont exclus de tous les chiffres réels,
     * comme dans le profil gustatif ; ils sont seulement comptés à part. Les vrais brouillons restent comptés.
     */
    private static function real(Builder $q, string $table = 'bottles'): Builder
    {
        return $q->where(fn ($w) => $w->whereNull($table.'.draft_source')->orWhere($table.'.draft_source', '<>', Bottle::DRAFT_SIMULATION));
    }

    public function index(): JsonResponse
    {
        $available = Bottle::STATUS_AVAILABLE;

        $counts = self::real(DB::table('bottles'))->selectRaw(
            'SUM(status = ?) AS active, SUM(status <> ?) AS finished, SUM(status = ? AND published_at IS NOT NULL) AS published, SUM(status = ? AND published_at IS NULL) AS drafts',
            [$available, $available, $available, $available],
        )->first();

        $byCategory = self::real(DB::table('bottles'))->join('categories', 'categories.id', '=', 'bottles.category_id')
            ->selectRaw('categories.name AS name, SUM(bottles.status = ?) AS active, SUM(bottles.status <> ?) AS finished', [$available, $available])
            ->groupBy('categories.id', 'categories.name', 'categories.sort_order')->orderBy('categories.sort_order')->orderBy('categories.name')->get()
            ->map(fn ($r) => ['name' => $r->name, 'active' => (int) $r->active, 'finished' => (int) $r->finished])->all();

        // Groupement sur l'expression normalisée : null, vide et espaces forment une seule ligne « Non renseignée ».
        $byCountry = self::real(DB::table('bottles'))->where('status', $available)
            ->selectRaw("COALESCE(NULLIF(TRIM(country), ''), '') AS origin, COUNT(*) AS n")->groupBy('origin')
            ->orderByDesc('n')->orderBy('origin')->get()
            ->map(fn ($r) => ['country' => $r->origin === '' ? null : $r->origin, 'count' => (int) $r->n])->all();

        return response()->json([
            'references' => [
                'active' => (int) $counts->active, 'finished' => (int) $counts->finished,
                'published' => (int) $counts->published, 'drafts' => (int) $counts->drafts,
                'simulations' => Bottle::query()->where('draft_source', Bottle::DRAFT_SIMULATION)->count(),
            ],
            'byCategory' => $byCategory,
            'byCountry' => $byCountry,
            'purchases' => $this->purchases(),
            'ratings' => $this->ratings(),
            'toComplete' => $this->toComplete(),
            'tastes' => TasteProfile::build()['categories'],
        ]);
    }

    /** @return array<string, mixed> */
    private function purchases(): array
    {
        $acq = fn () => self::real(DB::table('acquisitions')->join('bottles', 'bottles.id', '=', 'acquisitions.bottle_id'));
        $priced = fn (bool $activeOnly) => $acq()
            ->whereNotNull('acquisitions.price_chf')->when($activeOnly, fn ($q) => $q->where('bottles.status', Bottle::STATUS_AVAILABLE));

        $byYear = $acq()->whereNotNull('acquisitions.acquired_on')
            ->selectRaw('YEAR(acquisitions.acquired_on) AS year, COUNT(*) AS n, SUM(acquisitions.price_chf) AS total, SUM(acquisitions.price_chf IS NULL) AS unpriced')
            ->groupByRaw('YEAR(acquisitions.acquired_on)')->orderByDesc('year')->get()
            ->map(fn ($r) => ['year' => (int) $r->year, 'count' => (int) $r->n, 'totalChf' => $r->total === null ? null : round((float) $r->total, 2), 'unpriced' => (int) $r->unpriced])->all();

        $history = $acq()
            ->select('bottles.uuid', 'bottles.name', 'bottles.status', 'acquisitions.acquired_on', 'acquisitions.price_chf', 'acquisitions.supplier')
            ->orderByRaw('acquisitions.acquired_on IS NULL')->orderByDesc('acquisitions.acquired_on')->orderByDesc('acquisitions.id')
            ->limit(self::HISTORY_LIMIT)->get()
            ->map(fn ($r) => [
                'bottle' => ['id' => $r->uuid, 'name' => $r->name, 'active' => $r->status === Bottle::STATUS_AVAILABLE],
                'acquiredOn' => $r->acquired_on, 'priceChf' => $r->price_chf === null ? null : (float) $r->price_chf, 'supplier' => $r->supplier,
            ])->all();

        $activeTotal = $priced(true)->sum('acquisitions.price_chf');
        $allTotal = $priced(false)->sum('acquisitions.price_chf');

        return [
            // Somme des prix d'achat saisis : ni une estimation, ni une valeur de marché.
            'activeTotalChf' => round((float) $activeTotal, 2),
            'activePricedBottles' => (int) $priced(true)->distinct()->count('acquisitions.bottle_id'),
            'activeUnpricedBottles' => self::real(Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->toBase())
                ->whereNotExists(fn ($q) => $q->from('acquisitions')->whereColumn('acquisitions.bottle_id', 'bottles.id')->whereNotNull('acquisitions.price_chf'))->count(),
            'allTotalChf' => round((float) $allTotal, 2),
            'count' => $acq()->count(),
            'byYear' => $byYear,
            'history' => $history,
            'historyLimit' => self::HISTORY_LIMIT,
        ];
    }

    /** @return array<string, mixed> dernière évaluation de chaque référence, favoris et intentions de rachat. */
    private function ratings(): array
    {
        // Lot 8b : statistiques de l'hôte connecté seulement (aucune moyenne commune par défaut).
        $host = CurrentHost::get();
        $mine = fn (string $alias) => $host->is_owner ? "$alias.host_id IS NULL" : "$alias.host_id = ".(int) $host->id;
        $latest = self::real(DB::table('owner_ratings as r')->join('bottles', 'bottles.id', '=', 'r.bottle_id'))
            ->whereRaw($mine('r'))
            ->whereRaw('r.id = (SELECT r2.id FROM owner_ratings r2 WHERE r2.bottle_id = r.bottle_id AND '.$mine('r2').' ORDER BY r2.rated_on DESC, r2.id DESC LIMIT 1)')
            ->whereNotNull('r.score_100')->pluck('r.score_100');
        $notesTable = $host->is_owner ? DB::table('owner_bottle_notes as n') : DB::table('host_bottle_notes as n')->where('n.host_id', $host->id);
        $notes = self::real($notesTable->join('bottles', 'bottles.id', '=', 'n.bottle_id'))
            ->selectRaw("SUM(n.favorite) AS favorites, SUM(n.repurchase_intent = 'yes') AS yes, SUM(n.repurchase_intent = 'maybe') AS maybe")->first();
        $buckets = ['90 et plus' => 0, '80 à 89' => 0, '70 à 79' => 0, 'moins de 70' => 0];
        foreach ($latest as $s) {
            $buckets[$s >= 90 ? '90 et plus' : ($s >= 80 ? '80 à 89' : ($s >= 70 ? '70 à 79' : 'moins de 70'))]++;
        }

        return [
            'rated' => self::real(DB::table('owner_ratings as r')->join('bottles', 'bottles.id', '=', 'r.bottle_id'))->whereRaw($mine('r'))->distinct()->count('r.bottle_id'),
            'scored' => $latest->count(),
            'mean' => $latest->isEmpty() ? null : round($latest->avg(), 1),
            'buckets' => collect($buckets)->map(fn ($n, $label) => ['label' => $label, 'count' => $n])->values()->all(),
            'favorites' => (int) ($notes->favorites ?? 0),
            'repurchaseYes' => (int) ($notes->yes ?? 0),
            'repurchaseMaybe' => (int) ($notes->maybe ?? 0),
        ];
    }

    /**
     * Fiches à compléter parmi les références disponibles : brouillon, sans photo, sans profil gustatif,
     * sans description, jamais évaluée. Liste limitée, les comptes restent exacts.
     *
     * @return array<string, mixed>
     */
    private function toComplete(): array
    {
        // Les simulations restent à traiter dans Plus › IA, pas ici.
        $rows = Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->where(fn ($w) => $w->whereNull('draft_source')->orWhere('draft_source', '<>', Bottle::DRAFT_SIMULATION))
            ->withCount(['media', 'axisValues', 'ownerRatings'])->orderBy('name')->get(['id', 'uuid', 'name', 'published_at', 'description']);
        $checks = [
            'draft' => ['Non publiée', fn (Bottle $b) => $b->published_at === null],
            'photo' => ['Sans photo', fn (Bottle $b) => $b->media_count === 0],
            'profile' => ['Sans profil gustatif', fn (Bottle $b) => $b->axis_values_count === 0],
            'description' => ['Sans description', fn (Bottle $b) => trim((string) $b->description) === ''],
            'rating' => ['Jamais évaluée', fn (Bottle $b) => $b->owner_ratings_count === 0],
        ];
        $counts = array_fill_keys(array_keys($checks), 0);
        $items = [];
        foreach ($rows as $b) {
            $missing = [];
            foreach ($checks as $key => [, $test]) {
                if ($test($b)) {
                    $missing[] = $key;
                    $counts[$key]++;
                }
            }
            if ($missing && count($items) < 100) {
                $items[] = ['id' => $b->uuid, 'name' => $b->name, 'missing' => $missing];
            }
        }

        return [
            'labels' => array_map(fn ($c) => $c[0], $checks),
            'counts' => $counts,
            'total' => count(array_filter($rows->all(), fn (Bottle $b) => collect($checks)->contains(fn ($c) => $c[1]($b)))),
            'items' => $items,
        ];
    }
}
