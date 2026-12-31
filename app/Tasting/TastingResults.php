<?php

namespace App\Tasting;

use App\Models\TastingEventBottle;

/**
 * Résultats groupés d'un verre (décision 0069), avec et sans compte confondus, sans nom. Une absence d'avis n'est
 * jamais une note : elle est comptée à part. Moyennes d'arômes sur les seules intensités renseignées.
 */
final class TastingResults
{
    /** Avis au moins pour une moyenne d'arôme, ou pour toute moyenne montrée aux invités (seuil des statistiques). */
    public const MIN = 3;

    /** @return array<string, mixed> vue des hôtes */
    public static function of(TastingEventBottle $item, int $participants): array
    {
        $all = $item->ratings->toBase()->merge($item->deviceRatings);
        $rated = $all->whereNotNull('rating');
        $opinions = $all->filter(fn ($r) => $r->hasOpinion())->count();
        $skipped = $all->filter(fn ($r) => $r->kept_out && ! $r->hasOpinion())->count();
        $aromas = [];
        foreach ($all as $r) {
            foreach ($r->perceptions ?? [] as $key => $value) {
                $aromas[$key][] = (int) $value;
            }
        }

        return [
            'count' => $rated->count(),
            // Avis donnés sans note : arômes ou commentaire seuls.
            'unrated' => $opinions - $rated->count(),
            'average' => $rated->isEmpty() ? null : round((float) $rated->avg('rating'), 1),
            'favourites' => $rated->where('rating', 5)->count(),
            'skipped' => $skipped,
            'missing' => max(0, $participants - $skipped - $opinions),
            'aromas' => (object) array_map(fn (array $v) => round(array_sum($v) / count($v), 1), array_filter($aromas, fn (array $v) => count($v) >= self::MIN)),
            'comments' => $all->pluck('comment')->filter()->values()->all(),
        ];
    }

    /** @return array<string, mixed> vue des invités : aucun commentaire ; sous trois notes, moyenne et coups de cœur révéleraient l'avis d'une personne : retenus, soirée finie ou non */
    public static function forGuests(TastingEventBottle $item, int $participants): array
    {
        $r = self::of($item, $participants);
        unset($r['comments']);
        if ($r['count'] < self::MIN) {
            $r['average'] = null;
            $r['favourites'] = 0;
        }

        return $r;
    }
}
