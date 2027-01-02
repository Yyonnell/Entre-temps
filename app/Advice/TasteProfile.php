<?php

namespace App\Advice;

use App\Hosts\CurrentHost;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Host;
use App\Models\OwnerRating;
use App\Support\CategoryFields;
use App\Support\Perceptions;
use Illuminate\Support\Facades\DB;

/**
 * Profil gustatif explicable de Lionel (lot 4, CDC §4.4) : calculé localement à partir de ses
 * évaluations datées, favoris et intentions de rachat, références archivées comprises.
 * Chaque déduction cite les bouteilles qui la justifient. Une référence non évaluée n'est
 * jamais un avis négatif ; une donnée inconnue n'est jamais une valeur faible.
 * Strictement privé (administrateur) : rien n'est exposé à la carte.
 */
final class TasteProfile
{
    /** Note (sur 100) à partir de laquelle une référence est « appréciée ». */
    public const LIKED_MIN = 85;

    /** Note au plus de laquelle une référence est « moins appréciée ». */
    public const DISLIKED_MAX = 70;

    /** Écart minimal (sur 5) entre appréciées et moins appréciées pour parler de tendance. */
    private const TREND_GAP = 1.0;

    /** Évaluations nécessaires pour qu'une sous-catégorie ait son propre profil (mandat du 26.12, point 5). */
    public const SUBCATEGORY_MIN = 5;

    /** Appréciées et moins appréciées nécessaires pour fonder un conseil sur le profil d'une catégorie plutôt que sur le profil global. */
    public const CATEGORY_BASIS_MIN = 3;

    /**
     * @return array{
     *   liked: list<array<string, mixed>>, disliked: list<array<string, mixed>>,
     *   axes: list<array<string, mixed>>, families: list<array<string, mixed>>, categories: list<array<string, mixed>>,
     *   missing: array<string, int>, confidence: string
     * }
     */
    public static function build(?Category $category = null, ?Category $subcategory = null): array
    {
        $axes = Axis::query()->orderBy('sort_order')->get(['id', 'key', 'label'])->keyBy('id');
        $bottles = Bottle::query()->whereNull('draft_source')
            ->when($category, fn ($q) => $q->where('category_id', $category->id))
            ->when($subcategory, fn ($q) => $q->where('subcategory_id', $subcategory->id))
            ->with(['category:id,slug,name', 'axisValues', 'aromaFamilies:id,key,label', 'ownerNote', 'hostNotes'])
            ->get()->keyBy('id');
        // Lot 8b : profil individuel de l'hôte connecté, jamais une moyenne des deux.
        $host = CurrentHost::get();
        $history = $host->restrict(OwnerRating::query())->whereNotNull('score_100')->whereIn('bottle_id', $bottles->keys())
            ->orderBy('rated_on')->orderBy('id')->get()->groupBy('bottle_id');
        $latest = $history->map(fn ($r) => $r->last());

        $liked = [];
        $disliked = [];
        foreach ($bottles as $b) {
            $r = $latest->get($b->id);
            $fav = (bool) $host->noteFor($b)?->favorite;
            if (($r && $r->score_100 >= self::LIKED_MIN) || ($fav && (! $r || $r->score_100 > self::DISLIKED_MAX))) {
                $liked[] = self::evidence($b, $r, 'liked');
            } elseif ($r && $r->score_100 <= self::DISLIKED_MAX) {
                $disliked[] = self::evidence($b, $r, 'disliked');
            }
        }

        $scope = $category ? $category->slug.($subcategory ? '/'.$subcategory->slug : '') : 'global';
        $manual = self::corrections($host, $scope);
        $axisRows = [];
        foreach ($axes as $axis) {
            $l = self::axisValues($bottles, $liked, $axis->id);
            $d = self::axisValues($bottles, $disliked, $axis->id);
            $correction = $manual[$axis->key] ?? null;
            if (! $l && ! $d && $correction === null) {
                continue;
            }
            $ml = $l ? array_sum(array_column($l, 'value')) / count($l) : null;
            $md = $d ? array_sum(array_column($d, 'value')) / count($d) : null;
            $trend = null;
            if ($ml !== null && $md !== null && abs($ml - $md) >= self::TREND_GAP) {
                $trend = $ml > $md ? 'plutôt marqué' : 'plutôt discret';
            }
            $axisRows[] = [
                'key' => $axis->key, 'label' => $axis->label,
                'liked_mean' => $ml === null ? null : round($ml, 1), 'disliked_mean' => $md === null ? null : round($md, 1),
                'trend' => $trend, 'confidence' => self::confidence(min(count($l), max(1, count($d)))),
                'liked' => $l, 'disliked' => $d, 'correction' => $correction,
                // Ce que les conseils retiennent : le réglage de l'hôte d'abord, sinon la tendance de ses avis.
                'stance' => $correction === null ? $trend : self::stance($correction),
            ];
        }

        $families = [];
        foreach (['liked' => $liked, 'disliked' => $disliked] as $side => $list) {
            foreach ($list as $e) {
                foreach ($bottles[$e['bottle_id']]->aromaFamilies as $f) {
                    $families[$f->key] ??= ['key' => $f->key, 'label' => $f->label, 'liked' => [], 'disliked' => []];
                    $families[$f->key][$side][] = $e['name'];
                }
            }
        }
        $families = collect($families)->map(fn ($f) => $f + [
            'tendency' => count($f['liked']) >= 2 && count($f['disliked']) === 0 ? 'appréciée'
                : (count($f['disliked']) >= 2 && count($f['liked']) === 0 ? 'moins appréciée' : 'partagée'),
        ])->sortByDesc(fn ($f) => count($f['liked']) - count($f['disliked']))->values()->all();

        $categories = collect([...$liked, ...$disliked])->groupBy('category')->map(fn ($g, $cat) => [
            'category' => $cat, 'liked' => $g->where('side', 'liked')->count(), 'rated' => $g->count(),
            'mean_score' => $g->whereNotNull('score')->avg('score') ? (int) round($g->whereNotNull('score')->avg('score')) : null,
        ])->values()->all();

        $rated = $latest->count();
        $active = $bottles->where('status', Bottle::STATUS_AVAILABLE);

        $result = [
            'scope' => [
                'category' => $category?->slug, 'category_name' => $category?->name,
                'subcategory' => $subcategory?->slug, 'subcategory_name' => $subcategory?->name,
            ],
            // Ce que Lionel possède n'est pas ce qu'il apprécie (mandat du 26.12, point 5).
            'owned' => [
                'available' => $active->count(),
                'finished' => $bottles->where('status', Bottle::STATUS_FINISHED)->count(),
                'rated' => $rated, 'liked' => count($liked), 'disliked' => count($disliked),
                'liked_available' => collect($liked)->where('archived', false)->count(),
            ],
            'basis' => count($liked) + count($disliked),
            'specific' => $category ? self::specific($category->slug, $bottles, $liked, $disliked) : [],
            'evolution' => self::evolution($bottles, $history),
            'liked' => self::strip($liked), 'disliked' => self::strip($disliked),
            'axes' => $axisRows, 'families' => $families, 'categories' => $categories,
            'signals' => self::signals($bottles, $history),
            // Ce qui est perçu, à part de ce qui est apprécié : n'entre dans aucun conseil ni aucune demande à l'IA.
            'perception' => Perceptions::gaps($latest->map(fn ($r, $id) => ['bottle' => $bottles[$id], 'perceptions' => $r->perceptions])),
            'missing' => [
                'rated' => $rated,
                'active_unrated' => $active->filter(fn ($b) => ! $latest->has($b->id))->count(),
                'liked_without_profile' => collect($liked)->filter(fn ($e) => $bottles[$e['bottle_id']]->axisValues->whereNotNull('value')->isEmpty())->count(),
            ],
            'confidence' => self::confidence(count($liked) + count($disliked)),
        ];
        // Analyse gardée de cet hôte (décision 0096), encore justifiée par ses avis et ses corrections d'aujourd'hui.
        $insight = TasteInsight::current($host, $scope, TasteInsight::hostFacts($result, TasteInsight::verdicts($host, $scope)), fn () => self::proofs($result));
        $precise = TasteInsight::levels($insight);
        foreach ($result['axes'] as &$a) {
            // Niveau visé par les conseils : précisé par l'analyse, sinon moyenne des références appréciées.
            $a['refined'] = $a['correction'] === null && isset($precise[$a['key']]) ? GuestAiAdvisor::LEVELS[$precise[$a['key']]] : null;
            $a['target'] = match (true) {
                $a['correction'] === 'ignore' => null,
                $a['correction'] !== null => GuestAiAdvisor::LEVELS[$a['correction']],
                default => $a['refined'] ?? $a['liked_mean'],
            };
        }

        return $result + ['insight' => $insight];
    }

    /**
     * Profils par catégorie, et par sous-catégorie lorsque les évaluations suffisent. Une catégorie sans
     * évaluation figure quand même : elle montre ce qui est possédé, avec une fiabilité faible.
     *
     * @return list<array<string, mixed>>
     */
    public static function byCategory(): array
    {
        $used = Bottle::query()->whereNull('draft_source')->select('category_id', 'subcategory_id')->get();
        $out = [];
        foreach (Category::query()->whereNull('parent_id')->whereIn('id', $used->pluck('category_id')->unique())->orderBy('sort_order')->get() as $cat) {
            $profile = self::build($cat);
            $subs = [];
            $subIds = $used->where('category_id', $cat->id)->pluck('subcategory_id')->filter()->unique();
            foreach (Category::query()->whereIn('id', $subIds)->orderBy('sort_order')->orderBy('name')->get() as $sub) {
                $sp = self::build($cat, $sub);
                if ($sp['owned']['rated'] >= self::SUBCATEGORY_MIN) {
                    $subs[] = $sp;
                }
            }
            $out[] = $profile + ['subcategories' => $subs];
        }

        return $out;
    }

    /**
     * Profil sur lequel fonder un conseil dans une catégorie : celui de la catégorie s'il est assez étayé,
     * sinon le profil global, en le disant.
     *
     * @return array{profile: array<string, mixed>, scope: string, note: string, type?: string} type : celui qui manque d'évaluations
     */
    public static function forAdvice(?string $categorySlug): array
    {
        $cat = $categorySlug ? Category::query()->whereNull('parent_id')->where('slug', $categorySlug)->first() : null;
        if ($cat) {
            $own = self::build($cat);
            if ($own['basis'] >= self::CATEGORY_BASIS_MIN) {
                return ['profile' => $own, 'scope' => $cat->name, 'note' => "Fondé sur vos évaluations de la catégorie {$cat->name} ({$own['basis']})."];
            }

            return ['profile' => self::withOwnSettings(self::build(), $own), 'scope' => 'global', 'type' => $cat->name,
                'note' => "Profil global : trop peu d’évaluations en {$cat->name} ({$own['basis']}, il en faut ".self::CATEGORY_BASIS_MIN.').'];
        }

        return ['profile' => self::build(), 'scope' => 'global', 'note' => 'Profil global : catégorie non précisée.'];
    }

    /**
     * Niveaux fixés à la main par cet hôte pour ce profil (décision 0098) : 1 à 5, ou « ignore ».
     *
     * @return array<string, int|string> par axe
     */
    private static function corrections(Host $host, string $scope): array
    {
        $out = [];
        foreach (DB::table('taste_feedback')->where('host_id', $host->id)->where('scope', $scope)->whereIn('verdict', ['niveau', 'ignore'])->get(['conclusion', 'verdict', 'level']) as $r) {
            $out[explode(':', $r->conclusion)[1]] = $r->verdict === 'ignore' ? 'ignore' : (int) $r->level;
        }

        return $out;
    }

    private static function stance(int|string $correction): ?string
    {
        return match (true) {
            $correction === 'ignore' => null,
            $correction >= 4 => 'plutôt marqué',
            $correction <= 2 => 'plutôt discret',
            // Préférence moyenne, choisie : distincte d'« ignorer ».
            default => 'équilibré',
        };
    }

    /** Type trop peu évalué : le profil global sert d'indication, mais les réglages faits pour ce type priment. */
    private static function withOwnSettings(array $global, array $own): array
    {
        $set = array_column(array_filter($own['axes'], fn ($a) => $a['correction'] !== null), null, 'key');
        $rows = array_column($global['axes'], null, 'key');
        foreach ($set as $key => $a) {
            $rows[$key] = array_intersect_key($a, array_flip(['correction', 'stance', 'target', 'refined'])) + ($rows[$key] ?? $a);
        }

        return ['axes' => array_values($rows)] + $global;
    }

    /**
     * Avis marqués, avec l'empreinte des indices envoyés à leur sujet (mots-clés, mots des commentaires, rachat), sous une forme
     * opaque : voir TasteInsight.
     *
     * @param  array<string, mixed>  $profile
     * @return list<string>
     */
    public static function proofs(array $profile): array
    {
        $bottles = Bottle::query()->whereIn('uuid', array_column([...$profile['liked'], ...$profile['disliked']], 'id'))->with('tags:id,label')->get(['id', 'uuid'])->keyBy('uuid');
        $comments = CurrentHost::get()->restrict(OwnerRating::query())->whereIn('bottle_id', $bottles->pluck('id'))->whereNotNull('comment')->get(['bottle_id', 'comment'])->groupBy('bottle_id');
        $proof = fn (string $side) => function (array $e) use ($side, $bottles, $comments): string {
            $b = $bottles[$e['id']];
            $words = SommelierReading::words(($comments[$b->id] ?? collect())->pluck('comment')->implode(' '));

            return $e['id'].':'.$side.':'.substr(hash('sha256', (string) json_encode([$b->tags->pluck('label')->sort()->values()->all(), $words, $e['repurchase']])), 0, 12);
        };

        return [...array_map($proof('+'), $profile['liked']), ...array_map($proof('-'), $profile['disliked'])];
    }

    public static function confidence(int $n): string
    {
        return $n >= 7 ? 'élevée' : ($n >= 3 ? 'moyenne' : 'faible');
    }

    /**
     * Dimensions propres à la catégorie (p. ex. tourbe du whisky, matière première du rhum) : options
     * rencontrées chez les références appréciées ou moins appréciées. Une option inconnue n'est pas comptée.
     *
     * @return list<array{key: string, label: string, options: list<array{value: string, label: string, liked: list<string>, disliked: list<string>}>}>
     */
    private static function specific(string $slug, $bottles, array $liked, array $disliked): array
    {
        $out = [];
        foreach (CategoryFields::for($slug) as $key => $def) {
            if ($def['type'] !== 'enum') {
                continue;
            }
            $opts = [];
            foreach (['liked' => $liked, 'disliked' => $disliked] as $side => $list) {
                foreach ($list as $e) {
                    $v = $bottles[$e['bottle_id']]->type_details[$key] ?? null;
                    if (! is_string($v) || ! isset($def['options'][$v])) {
                        continue;
                    }
                    $opts[$v] ??= ['value' => $v, 'label' => $def['options'][$v], 'liked' => [], 'disliked' => []];
                    $opts[$v][$side][] = $e['name'];
                }
            }
            if ($opts) {
                $out[] = ['key' => $key, 'label' => $def['label'], 'options' => array_values($opts)];
            }
        }

        return $out;
    }

    /**
     * Évolution des appréciations : références évaluées au moins deux fois, du plus ancien au plus récent.
     *
     * @return list<array{id: string, name: string, points: list<array{rated_on: ?string, score: int}>, delta: int}>
     */
    /**
     * Signaux de l'évaluation rapide (mandat du 27.12, lot 7b) : impressions explicites de Lionel, comptées par
     * bouteille (plusieurs évaluations d'une même bouteille ne pèsent qu'une fois). Une tendance demande au moins
     * TastingSignals::TREND_MIN bouteilles ; l'absence d'un signal n'est jamais lue comme un rejet.
     *
     * @return list<array{key: string, label: string, side: string, count: int, bottles: list<string>, trend: bool}>
     */
    private static function signals($bottles, $history): array
    {
        $seen = [];
        foreach ($history as $bottleId => $ratings) {
            foreach ($ratings as $r) {
                foreach (['liked' => $r->liked_signals, 'disliked' => $r->disliked_signals] as $side => $keys) {
                    foreach ($keys ?? [] as $k) {
                        $seen["$side:$k"][$bottleId] = $bottles[$bottleId]->name;
                    }
                }
            }
        }
        $out = [];
        foreach ($seen as $id => $names) {
            [$side, $key] = explode(':', $id, 2);
            $out[] = [
                'key' => $key, 'label' => TastingSignals::label($key), 'side' => $side, 'count' => count($names),
                'bottles' => array_values($names), 'trend' => count($names) >= TastingSignals::TREND_MIN,
            ];
        }
        usort($out, fn ($a, $b) => [$a['side'], -$a['count'], $a['label']] <=> [$b['side'], -$b['count'], $b['label']]);

        return $out;
    }

    private static function evolution($bottles, $history): array
    {
        $out = [];
        foreach ($history as $bottleId => $ratings) {
            if ($ratings->count() < 2 || ! isset($bottles[$bottleId])) {
                continue;
            }
            $points = $ratings->map(fn ($r) => ['rated_on' => $r->rated_on?->toDateString(), 'score' => (int) $r->score_100])->values()->all();
            $out[] = ['id' => $bottles[$bottleId]->uuid, 'name' => $bottles[$bottleId]->name, 'points' => $points,
                'delta' => end($points)['score'] - $points[0]['score']];
        }
        usort($out, fn ($a, $b) => abs($b['delta']) <=> abs($a['delta']));

        return $out;
    }

    /** @return array<string, mixed> */
    private static function evidence(Bottle $b, ?OwnerRating $r, string $side): array
    {
        return [
            'bottle_id' => $b->id, 'id' => $b->uuid, 'name' => $b->name, 'category' => $b->category?->name,
            'score' => $r?->score_100, 'rated_on' => $r?->rated_on?->toDateString(), 'favorite' => (bool) CurrentHost::get()->noteFor($b)?->favorite,
            'repurchase' => CurrentHost::get()->noteFor($b)?->repurchase_intent, 'archived' => $b->status === Bottle::STATUS_FINISHED, 'side' => $side,
        ];
    }

    /** @return list<array{name: string, value: int}> */
    private static function axisValues($bottles, array $list, int $axisId): array
    {
        $out = [];
        foreach ($list as $e) {
            $v = $bottles[$e['bottle_id']]->axisValues->firstWhere('axis_id', $axisId)?->value;
            if ($v !== null) {
                $out[] = ['name' => $e['name'], 'value' => (int) $v];
            }
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $list */
    private static function strip(array $list): array
    {
        return array_map(fn ($e) => array_diff_key($e, ['bottle_id' => 1, 'side' => 1]), $list);
    }
}
