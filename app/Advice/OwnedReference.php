<?php

namespace App\Advice;

use App\Ai\Label\EditionSection;
use App\Hosts\CurrentHost;
use App\Merchant\OfferText;
use App\Models\Bottle;
use App\Models\OwnerRating;
use App\Support\DuplicateFinder;
use Illuminate\Support\Collection;

/**
 * Une bouteille suggérée est-elle déjà dans la collection ? (décision 0087) Comparaison faite ici, jamais par le moteur : ni
 * liste ni nom privé ne part. Un âge, un degré ou une édition qui diffère est une autre bouteille ; dans le doute, on le dit.
 */
final class OwnedReference
{
    /** @var Collection<int, Bottle> */
    private Collection $bottles;

    public function __construct()
    {
        $this->bottles = Bottle::query()->whereNull('draft_source')->with('media')->get(['id', 'name', 'brand', 'expression', 'edition', 'age_years', 'vintage', 'abv', 'status']);
    }

    /** @return array{state: 'collection'|'terminee'|'voisine', bottle: Bottle}|null  possédée, déjà eue, édition voisine à vérifier, ou inconnue */
    public function of(string $name): ?array
    {
        $abv = OfferText::abv($name);
        $found = null;
        foreach ($this->bottles as $b) {
            $theirs = $b->abv === null ? null : (float) $b->abv;
            if ($abv !== null && $theirs !== null && abs($abv - $theirs) > 0.05) {
                continue;
            }
            $full = self::full($b);
            if (DuplicateFinder::normalize($b->name) === DuplicateFinder::normalize($name) || EditionSection::same($full, $name, null, null)) {
                if ($b->status === Bottle::STATUS_AVAILABLE) {
                    return ['state' => 'collection', 'bottle' => $b];
                }
                $found = ['state' => 'terminee', 'bottle' => $b];
            } elseif ($found === null && EditionSection::within($full, $name)) {
                $found = ['state' => 'voisine', 'bottle' => $b];
            }
        }

        return $found;
    }

    /** Dernière note de l'hôte connecté sur cette bouteille ; jamais celle de l'autre hôte. */
    public function lastScore(Bottle $b): ?int
    {
        $score = CurrentHost::get()->restrict(OwnerRating::query())->where('bottle_id', $b->id)->whereNotNull('score_100')->orderByDesc('rated_on')->orderByDesc('id')->value('score_100');

        return $score === null ? null : (int) $score;
    }

    /** Nom de la fiche avec ses repères d'édition, sans répéter ce qu'il dit déjà. */
    private static function full(Bottle $b): string
    {
        $name = $b->name;
        foreach ([$b->brand, $b->expression, $b->edition, $b->age_years === null ? null : "{$b->age_years} ans", $b->vintage] as $part) {
            $n = DuplicateFinder::normalize($part);
            if ($n !== '' && ! str_contains(' '.DuplicateFinder::normalize($name).' ', " {$n} ")) {
                $name .= ' '.$part;
            }
        }

        return $name;
    }
}
