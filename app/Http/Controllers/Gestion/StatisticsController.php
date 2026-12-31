<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\TasteProfile;
use App\Advice\TastingSignals;
use App\Hosts\CurrentHost;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminBottleResource;
use App\Models\AnonymousReview;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\GuestFavorite;
use App\Models\GuestTasting;
use App\Models\Host;
use App\Models\HostBottleNote;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\TastingEvent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Statistiques visuelles (lot 8c, CDC v0.19 §7) : quatre onglets privés, en lecture seule (Ma collection,
 * Mes goûts, Achats, Invités). Chaque chiffre clé et chaque barre renvoie la liste des références
 * concernées (identifiants) pour ouvrir les fiches. Une donnée absente est comptée à part, jamais comme
 * un zéro ; aucun volume consommé n'est déduit. Les fiches à compléter (Contrôle qualité) et les
 * simulations IA ne figurent plus ici ; les simulations restent exclues de tous les chiffres.
 */
class StatisticsController extends Controller
{
    /** Achats listés au plus dans l'historique. */
    private const HISTORY_LIMIT = 300;

    /** Mois affichés dans l'histogramme mensuel des achats. */
    private const MONTHS = 24;

    /** Lignes des palmarès (mieux notées, meilleur rapport qualité-prix, invités). */
    private const TOP = 5;

    /** Références appréciées et décrites nécessaires pour dessiner un axe du radar (décision 0072). */
    private const RADAR_MIN = 3;

    private static function real(Builder $q, string $table = 'bottles'): Builder
    {
        return $q->where(fn ($w) => $w->whereNull($table.'.draft_source')->orWhere($table.'.draft_source', '<>', Bottle::DRAFT_SIMULATION));
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vue' => ['nullable', 'in:moi,couple'],
            // « Mes goûts » par type de spiritueux : une catégorie racine du référentiel, jamais une sous-catégorie.
            'type' => ['nullable', 'string', Rule::exists('categories', 'slug')->whereNull('parent_id')],
        ]);
        $scope = $data['vue'] ?? 'moi';
        $type = isset($data['type']) ? Category::query()->whereNull('parent_id')->where('slug', $data['type'])->first() : null;

        /** @var Collection<int, Bottle> $bottles */
        $bottles = Bottle::query()->where(fn ($w) => $w->whereNull('draft_source')->orWhere('draft_source', '<>', Bottle::DRAFT_SIMULATION))
            ->with(['category:id,name,sort_order', 'aromaFamilies:id,key,label,sort_order', 'media'])
            ->orderBy('name')->get(['id', 'uuid', 'name', 'status', 'published_at', 'category_id', 'country', 'age_years', 'age_statement']);

        $tastes = $this->tastes($type ? $bottles->where('category_id', $type->id)->values() : $bottles, $scope, $type);
        // Vue d'ensemble : toujours les chiffres de l'hôte connecté, tous types réunis, même si « Mes goûts » montre autre chose.
        $mine = $tastes['scope'] === 'moi' && ! $type ? $tastes : $this->tastes($bottles, 'moi');

        return response()->json([
            'bottles' => $bottles->mapWithKeys(fn (Bottle $b) => [$b->uuid => [
                'name' => $b->name, 'active' => $b->status === Bottle::STATUS_AVAILABLE, 'onCard' => $b->isOnCard(),
                'thumb' => AdminBottleResource::thumb($b),
            ]]),
            'collection' => $this->collection($bottles),
            'overview' => ['mean' => $mine['mean'], 'scored' => $mine['scored'], 'rated' => $mine['kpis']['rated'], 'favorites' => $mine['kpis']['favorites']],
            'tastes' => $tastes + ['types' => Category::query()->whereNull('parent_id')->whereIn('id', $bottles->pluck('category_id')->unique())->orderBy('sort_order')->orderBy('name')
                ->get(['slug', 'name'])->map(fn (Category $c) => ['key' => $c->slug, 'label' => $c->name])->all()],
            'purchases' => $this->purchases(),
            'guests' => $this->guests($bottles),
        ]);
    }

    /**
     * @param  iterable<Bottle>  $bottles
     * @return list<array{label: string, count: int, ids: list<string>, unknown?: bool}>
     */
    private static function groups(iterable $bottles, callable $key, ?callable $order = null): array
    {
        $out = [];
        foreach ($bottles as $b) {
            $keys = $key($b);
            foreach (is_array($keys) ? $keys : [$keys] as $k) {
                $label = $k ?? '';
                $out[$label] ??= ['label' => $k ?? 'Non renseigné', 'count' => 0, 'ids' => []] + ($k === null ? ['unknown' => true] : []);
                $out[$label]['count']++;
                $out[$label]['ids'][] = $b->uuid;
            }
        }
        $rows = array_values($out);
        usort($rows, $order ?? fn ($a, $b) => [isset($a['unknown']), -$a['count'], $a['label']] <=> [isset($b['unknown']), -$b['count'], $b['label']]);

        return $rows;
    }

    /** @param  Collection<int, Bottle>  $bottles */
    private function collection(Collection $bottles): array
    {
        $active = $bottles->where('status', Bottle::STATUS_AVAILABLE);
        $ids = fn ($list) => $list->pluck('uuid')->values()->all();

        // Date d'entrée = premier achat daté ; sans achat daté, la référence est comptée à part.
        $firstYear = DB::table('acquisitions')->whereNotNull('acquired_on')->groupBy('bottle_id')
            ->selectRaw('bottle_id, MIN(YEAR(acquired_on)) AS y')->pluck('y', 'bottle_id');

        $age = function (Bottle $b) {
            if ($b->age_years === null) {
                return null;
            }

            return $b->age_years < 10 ? 'Moins de 10 ans' : ($b->age_years < 15 ? '10 à 14 ans' : ($b->age_years <= 20 ? '15 à 20 ans' : 'Plus de 20 ans'));
        };
        $ageOrder = ['Moins de 10 ans', '10 à 14 ans', '15 à 20 ans', 'Plus de 20 ans'];

        return [
            'kpis' => [
                'active' => ['count' => $active->count(), 'ids' => $ids($active)],
                'finished' => ['count' => $bottles->count() - $active->count(), 'ids' => $ids($bottles->where('status', '<>', Bottle::STATUS_AVAILABLE))],
                'onCard' => ['count' => $active->filter->isOnCard()->count(), 'ids' => $ids($active->filter->isOnCard())],
                'unpublished' => ['count' => $active->whereNull('published_at')->count(), 'ids' => $ids($active->whereNull('published_at'))],
            ],
            'byCategory' => self::groups($active, fn (Bottle $b) => $b->category?->name),
            'byCountry' => self::groups($active, fn (Bottle $b) => trim((string) $b->country) ?: null),
            'byAge' => self::groups($active, $age, fn ($a, $b) => [isset($a['unknown']), array_search($a['label'], $ageOrder)] <=> [isset($b['unknown']), array_search($b['label'], $ageOrder)]),
            'byFamily' => self::groups($active, fn (Bottle $b) => $b->aromaFamilies->isEmpty() ? [null] : $b->aromaFamilies->pluck('label')->all()),
            'byYear' => self::groups($bottles, fn (Bottle $b) => isset($firstYear[$b->id]) ? (string) $firstYear[$b->id] : null,
                fn ($a, $b) => [isset($a['unknown']), $a['label']] <=> [isset($b['unknown']), $b['label']]),
        ];
    }

    /**
     * « Mes goûts » : dernière évaluation de chaque référence pour l'hôte connecté, ou, sur demande explicite,
     * pour les deux hôtes (vue couple). Moyenne = moyenne des dernières notes sur 100 (une par référence et
     * par hôte) ; les références sans note n'y entrent pas.
     *
     * @param  Collection<int, Bottle>  $bottles  toutes les références, ou celles d'un seul type
     */
    private function tastes(Collection $bottles, string $scope, ?Category $type = null): array
    {
        $me = CurrentHost::get();
        $linked = Host::query()->where(fn ($q) => $q->where('is_owner', true)->orWhereNotNull('user_id'))->orderByDesc('is_owner')->orderBy('id')->get();
        $coupleAvailable = $linked->count() > 1 && (bool) config('entretemps.hosts.second_enabled');
        $hosts = $scope === 'couple' && $coupleAvailable ? $linked : collect([$me]);
        $byId = $bottles->keyBy('id');

        $ratings = OwnerRating::query()->whereIn('bottle_id', $byId->keys())
            ->where(function ($q) use ($hosts) {
                foreach ($hosts as $h) {
                    $h->is_owner ? $q->orWhereNull('host_id') : $q->orWhere('host_id', $h->id);
                }
            })->orderByDesc('rated_on')->orderByDesc('id')->get();
        // Une seule évaluation (la plus récente) par hôte et par référence.
        $latest = $ratings->unique(fn (OwnerRating $r) => ($r->host_id ?? 0).'-'.$r->bottle_id)->values();
        $scored = $latest->whereNotNull('score_100');

        $notes = collect();
        foreach ($hosts as $h) {
            $rows = $h->is_owner ? OwnerBottleNote::query()->whereIn('bottle_id', $byId->keys())->get()
                : HostBottleNote::query()->where('host_id', $h->id)->whereIn('bottle_id', $byId->keys())->get();
            $notes = $notes->merge($rows);
        }
        $uuids = fn ($list) => $list->map(fn ($x) => $byId[$x->bottle_id]->uuid)->unique()->values()->all();

        $buckets = ['90 et plus' => [90, 101], '80 à 89' => [80, 90], '70 à 79' => [70, 80], 'Moins de 70' => [0, 70]];
        $signals = function (string $field, array $catalogue) use ($latest, $uuids) {
            $rows = [];
            foreach ($catalogue as $key => $label) {
                $with = $latest->filter(fn (OwnerRating $r) => in_array($key, $r->{$field} ?? [], true));
                if ($with->isNotEmpty()) {
                    $rows[] = ['key' => $key, 'label' => $label, 'count' => $with->count(), 'ids' => $uuids($with)];
                }
            }
            usort($rows, fn ($a, $b) => $b['count'] <=> $a['count']);

            return $rows;
        };
        $top = fn ($list, string $field) => $list->sortByDesc($field)->take(self::TOP)->map(fn (OwnerRating $r) => [
            'id' => $byId[$r->bottle_id]->uuid, 'name' => $byId[$r->bottle_id]->name, 'value' => (int) $r->{$field},
            'host' => $hosts->count() > 1 ? $hosts->first(fn (Host $h) => $h->owns($r))?->label() : null,
        ])->values()->all();

        $byCategory = $scored->groupBy(fn (OwnerRating $r) => $byId[$r->bottle_id]->category?->name ?? 'Sans catégorie')
            ->map(fn ($g, $name) => ['label' => $name, 'rated' => $g->count(), 'mean' => round($g->avg('score_100'), 1), 'ids' => $uuids($g)])
            ->sortByDesc('mean')->values()->all();

        return [
            'type' => $type?->slug,
            'scope' => $hosts->count() > 1 ? 'couple' : 'moi',
            'coupleAvailable' => $coupleAvailable,
            'hosts' => $hosts->map(fn (Host $h) => $h->label())->values()->all(),
            'kpis' => [
                'rated' => ['count' => count($uuids($latest)), 'ids' => $uuids($latest)],
                'favorites' => ['count' => count($uuids($notes->where('favorite', true))), 'ids' => $uuids($notes->where('favorite', true))],
                'repurchaseYes' => ['count' => count($uuids($notes->where('repurchase_intent', 'yes'))), 'ids' => $uuids($notes->where('repurchase_intent', 'yes'))],
                'repurchaseMaybe' => ['count' => count($uuids($notes->where('repurchase_intent', 'maybe'))), 'ids' => $uuids($notes->where('repurchase_intent', 'maybe'))],
                'repurchaseNo' => ['count' => count($uuids($notes->where('repurchase_intent', 'no'))), 'ids' => $uuids($notes->where('repurchase_intent', 'no'))],
            ],
            'mean' => $scored->isEmpty() ? null : round($scored->avg('score_100'), 1),
            'scored' => $scored->count(),
            'buckets' => collect($buckets)->map(function ($range, $label) use ($scored, $uuids) {
                $in = $scored->filter(fn (OwnerRating $r) => $r->score_100 >= $range[0] && $r->score_100 < $range[1]);

                return ['label' => $label, 'count' => $in->count(), 'ids' => $uuids($in)];
            })->values()->all(),
            'radar' => $hosts->count() > 1 ? null : self::radar($type),
            'liked' => $signals('liked_signals', TastingSignals::POSITIVE),
            'disliked' => $signals('disliked_signals', TastingSignals::NEGATIVE),
            'byCategory' => $byCategory,
            'topRated' => $top($scored, 'score_100'),
            'bestValue' => $top($latest->whereNotNull('value_for_money'), 'value_for_money'),
        ];
    }

    /**
     * Profil des références appréciées par l'hôte connecté : même calcul que « Mes goûts » du sommelier. Un axe n'y
     * figure qu'à partir de trois références qui le décrivent ; les autres sont comptés, jamais dessinés à zéro.
     *
     * @return array{min: int, axes: list<array{key: string, label: string, value: float, count: int}>, missing: int}
     */
    private static function radar(?Category $type): array
    {
        $axes = collect(TasteProfile::build($type)['axes']);
        $known = $axes->filter(fn ($a) => count($a['liked']) >= self::RADAR_MIN);

        return [
            'min' => self::RADAR_MIN,
            'axes' => $known->map(fn ($a) => ['key' => $a['key'], 'label' => $a['label'], 'value' => $a['liked_mean'], 'count' => count($a['liked'])])->values()->all(),
            'missing' => Axis::query()->count() - $known->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function purchases(): array
    {
        $acq = fn () => self::real(DB::table('acquisitions')->join('bottles', 'bottles.id', '=', 'acquisitions.bottle_id'));
        $priced = fn (bool $activeOnly) => $acq()
            ->whereNotNull('acquisitions.price_chf')->when($activeOnly, fn ($q) => $q->where('bottles.status', Bottle::STATUS_AVAILABLE));

        $period = fn (string $expr, string $alias) => $acq()->whereNotNull('acquisitions.acquired_on')
            ->selectRaw("$expr AS $alias, COUNT(*) AS n, SUM(acquisitions.price_chf) AS total, SUM(acquisitions.price_chf IS NULL) AS unpriced, GROUP_CONCAT(DISTINCT bottles.uuid) AS ids")
            ->groupByRaw($expr)->orderByDesc($alias)->get();
        $shape = fn ($r, string $alias) => [
            $alias => is_numeric($r->{$alias}) ? (int) $r->{$alias} : $r->{$alias}, 'count' => (int) $r->n,
            'totalChf' => $r->total === null ? null : round((float) $r->total, 2), 'unpriced' => (int) $r->unpriced,
            'ids' => $r->ids ? explode(',', $r->ids) : [],
        ];

        $history = $acq()
            ->select('bottles.uuid', 'bottles.name', 'bottles.status', 'acquisitions.acquired_on', 'acquisitions.price_chf', 'acquisitions.supplier')
            ->orderByRaw('acquisitions.acquired_on IS NULL')->orderByDesc('acquisitions.acquired_on')->orderByDesc('acquisitions.id')
            ->limit(self::HISTORY_LIMIT)->get()
            ->map(fn ($r) => [
                'bottle' => ['id' => $r->uuid, 'name' => $r->name, 'active' => $r->status === Bottle::STATUS_AVAILABLE],
                'acquiredOn' => $r->acquired_on, 'priceChf' => $r->price_chf === null ? null : (float) $r->price_chf, 'supplier' => $r->supplier,
            ])->all();

        $pricedCount = $priced(false)->count();
        $allTotal = (float) $priced(false)->sum('acquisitions.price_chf');
        $activePriced = $priced(true)->count();
        $count = $acq()->count();

        return [
            // Somme des prix d'achat saisis : ni une estimation, ni une valeur de marché. Null (inconnu, jamais
            // 0) sans aucun prix saisi ; un prix réellement nul reste compté. Les achats sans prix rendent la
            // somme partielle, y compris pour une référence qui a aussi un achat chiffré.
            'activeTotalChf' => $activePriced === 0 ? null : round((float) $priced(true)->sum('acquisitions.price_chf'), 2),
            'activePricedBottles' => (int) $priced(true)->distinct()->count('acquisitions.bottle_id'),
            'activeUnpricedBottles' => self::real(Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->toBase())
                ->whereNotExists(fn ($q) => $q->from('acquisitions')->whereColumn('acquisitions.bottle_id', 'bottles.id')->whereNotNull('acquisitions.price_chf'))->count(),
            'activeUnpricedPurchases' => $acq()->whereNull('acquisitions.price_chf')->where('bottles.status', Bottle::STATUS_AVAILABLE)->count(),
            'allTotalChf' => $pricedCount === 0 ? null : round($allTotal, 2),
            'unpricedCount' => $count - $pricedCount,
            'count' => $count,
            'pricedCount' => $pricedCount,
            'undated' => $acq()->whereNull('acquisitions.acquired_on')->count(),
            // Prix moyen des seuls achats dont le prix est saisi ; null sans aucun prix.
            'meanPriceChf' => $pricedCount === 0 ? null : round($allTotal / $pricedCount, 2),
            'byYear' => $period('YEAR(acquisitions.acquired_on)', 'year')->map(fn ($r) => $shape($r, 'year'))->all(),
            'byMonth' => $period("DATE_FORMAT(acquisitions.acquired_on, '%Y-%m')", 'month')->take(self::MONTHS)->map(fn ($r) => $shape($r, 'month'))->all(),
            'history' => $history,
            'historyLimit' => self::HISTORY_LIMIT,
        ];
    }

    /**
     * Onglet Invités : ce que les invités ont explicitement enregistré (Mon carnet, dégustations
     * organisées). Jamais d'identité d'invité ici ; le détail reste dans Avis des invités.
     *
     * @param  Collection<int, Bottle>  $bottles
     */
    private function guests(Collection $bottles): array
    {
        $byId = $bottles->keyBy('id');
        $tastings = GuestTasting::query()->whereIn('bottle_id', $byId->keys())->visibleToHosts()->get(['id', 'guest_id', 'bottle_id', 'rating', 'tasted_on'])
            // Avis transmis sans compte : comptés une fois, sans invité.
            ->concat(AnonymousReview::query()->whereIn('bottle_id', $byId->keys())->get(['id', 'bottle_id', 'rating', 'tasted_on']));
        $rated = $tastings->whereNotNull('rating');
        $per = $tastings->groupBy('bottle_id');

        $mostTasted = $per->map(fn ($g, $id) => ['id' => $byId[$id]->uuid, 'name' => $byId[$id]->name, 'value' => $g->count()])
            ->sortByDesc('value')->take(self::TOP)->values()->all();
        // Appréciation moyenne (1 à 5) seulement à partir de deux appréciations d'invités : une seule ne fait pas une tendance.
        $mostLiked = $rated->groupBy('bottle_id')->filter(fn ($g) => $g->count() >= 2)
            ->map(fn ($g, $id) => ['id' => $byId[$id]->uuid, 'name' => $byId[$id]->name, 'value' => round($g->avg('rating'), 1), 'count' => $g->count()])
            ->sortByDesc('value')->take(self::TOP)->values()->all();

        // Comparaison prudente : au moins trois appréciations d'invités et une note de l'hôte connecté. Échelles
        // différentes (1 à 5 / 100), présentées côte à côte sans conversion.
        $me = CurrentHost::get();
        $myLatest = $me->restrict(OwnerRating::query())->whereNotNull('score_100')->orderByDesc('rated_on')->orderByDesc('id')->get()->unique('bottle_id')->keyBy('bottle_id');
        $comparison = $rated->groupBy('bottle_id')->filter(fn ($g, $id) => $g->count() >= 3 && $myLatest->has($id))
            ->map(fn ($g, $id) => ['id' => $byId[$id]->uuid, 'name' => $byId[$id]->name, 'guestMean' => round($g->avg('rating'), 1), 'guestCount' => $g->count(), 'hostScore' => (int) $myLatest[$id]->score_100])
            ->sortByDesc('guestCount')->take(self::TOP)->values()->all();

        return [
            'notebookEnabled' => (bool) config('entretemps.guest.notebook'),
            'kpis' => [
                'tastings' => ['count' => $tastings->count(), 'ids' => $per->keys()->map(fn ($id) => $byId[$id]->uuid)->values()->all()],
                'guests' => ['count' => $tastings->pluck('guest_id')->filter()->unique()->count()],
                'favorites' => ['count' => GuestFavorite::query()->visibleToHosts()->whereIn('bottle_id', $byId->keys())->count()],
                'events' => ['count' => TastingEvent::query()->where('status', 'terminee')->count()],
            ],
            'ratings' => collect(GuestTasting::RATINGS)->map(fn ($label, $value) => ['label' => $label, 'count' => $rated->where('rating', $value)->count(),
                'ids' => $rated->where('rating', $value)->pluck('bottle_id')->unique()->map(fn ($id) => $byId[$id]->uuid)->values()->all()])->reverse()->values()->all(),
            'unrated' => $tastings->whereNull('rating')->count(),
            'mostTasted' => $mostTasted,
            'mostLiked' => $mostLiked,
            'comparison' => $comparison,
        ];
    }
}
