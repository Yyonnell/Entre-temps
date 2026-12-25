<?php

namespace App\Advice;

use App\Models\Axis;
use App\Models\Bottle;
use App\Models\OwnerRating;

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

    /**
     * @return array{
     *   liked: list<array<string, mixed>>, disliked: list<array<string, mixed>>,
     *   axes: list<array<string, mixed>>, families: list<array<string, mixed>>, categories: list<array<string, mixed>>,
     *   missing: array<string, int>, confidence: string
     * }
     */
    public static function build(): array
    {
        $axes = Axis::query()->orderBy('sort_order')->get(['id', 'key', 'label'])->keyBy('id');
        $bottles = Bottle::query()->whereNull('draft_source')
            ->with(['category:id,slug,name', 'axisValues', 'aromaFamilies:id,key,label', 'ownerNote'])
            ->get()->keyBy('id');
        $latest = OwnerRating::query()->whereNotNull('score_100')->orderBy('rated_on')->orderBy('id')->get()
            ->groupBy('bottle_id')->map(fn ($r) => $r->last());

        $liked = [];
        $disliked = [];
        foreach ($bottles as $b) {
            $r = $latest->get($b->id);
            $fav = (bool) $b->ownerNote?->favorite;
            if (($r && $r->score_100 >= self::LIKED_MIN) || ($fav && (! $r || $r->score_100 > self::DISLIKED_MAX))) {
                $liked[] = self::evidence($b, $r, 'liked');
            } elseif ($r && $r->score_100 <= self::DISLIKED_MAX) {
                $disliked[] = self::evidence($b, $r, 'disliked');
            }
        }

        $axisRows = [];
        foreach ($axes as $axis) {
            $l = self::axisValues($bottles, $liked, $axis->id);
            $d = self::axisValues($bottles, $disliked, $axis->id);
            if (! $l && ! $d) {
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
                'liked' => $l, 'disliked' => $d,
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

        return [
            'liked' => self::strip($liked), 'disliked' => self::strip($disliked),
            'axes' => $axisRows, 'families' => $families, 'categories' => $categories,
            'missing' => [
                'rated' => $rated,
                'active_unrated' => $active->filter(fn ($b) => ! $latest->has($b->id))->count(),
                'liked_without_profile' => collect($liked)->filter(fn ($e) => $bottles[$e['bottle_id']]->axisValues->whereNotNull('value')->isEmpty())->count(),
            ],
            'confidence' => self::confidence(count($liked) + count($disliked)),
        ];
    }

    public static function confidence(int $n): string
    {
        return $n >= 7 ? 'élevée' : ($n >= 3 ? 'moyenne' : 'faible');
    }

    /** @return array<string, mixed> */
    private static function evidence(Bottle $b, ?OwnerRating $r, string $side): array
    {
        return [
            'bottle_id' => $b->id, 'id' => $b->uuid, 'name' => $b->name, 'category' => $b->category?->name,
            'score' => $r?->score_100, 'rated_on' => $r?->rated_on?->toDateString(), 'favorite' => (bool) $b->ownerNote?->favorite,
            'repurchase' => $b->ownerNote?->repurchase_intent, 'archived' => $b->status === Bottle::STATUS_FINISHED, 'side' => $side,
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
