<?php

namespace App\Advice;

use App\Hosts\CurrentHost;
use App\Merchant\OfferText;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\OwnerRating;
use App\Support\DuplicateFinder;
use Illuminate\Support\Collection;

/**
 * Ce qu'un nom seul permet de savoir sans aucun appel (décision 0071) : type, degré et format écrits dans le nom, fautes de
 * frappe plausibles, fiches de la collection du même nom ou de la même maison. Une coquille est toujours proposée,
 * jamais corrigée ; rien n'est deviné au-delà.
 */
final class OfferIdentity
{
    /** Autres noms d'un type de spiritueux. */
    private const TYPES = ['rum' => 'rhum', 'ron' => 'rhum', 'whiskey' => 'whisky', 'scotch' => 'whisky', 'single malt' => 'whisky', 'bourbon' => 'whisky'];

    /** Vocabulaire des finitions, seule liste (avec les mots de la collection) à laquelle une coquille est comparée. */
    private const WORDS = ['Tokaj', 'Sherry', 'Porto', 'Oloroso', 'Bourbon', 'Madère', 'Sauternes', 'Amontillado', 'Moscatel', 'Marsala', 'Banyuls', 'Mizunara', 'Rivesaltes', 'Cognac', 'Calvados', 'Armagnac', 'Amarone', 'Manzanilla', 'Pedro Ximénez'];

    private const MAX_TYPOS = 2;

    /** @return array<string, mixed> */
    public static function describe(string $name): array
    {
        $bottles = self::bottles();
        $references = self::references($name, $bottles);

        return [
            'name' => $name,
            'category' => self::category($name) ?? self::fromHouse($references),
            'abv' => OfferText::abv($name),
            'volume_cl' => OfferText::volumeCl($name),
            'typos' => self::typos($name, $bottles),
            'references' => array_slice($references, 0, 4),
        ];
    }

    /** @return ?array{slug: string, name: string, origin: string} */
    public static function category(string $text): ?array
    {
        $found = self::categories($text);

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Types nommés dans une demande, sans ceux qu'elle écarte (« un rhum, pas de whisky ») (décision 0083).
     *
     * @return list<array{slug: string, name: string, origin: string}>
     */
    public static function wanted(string $request): array
    {
        $t = ' '.DuplicateFinder::normalize($request).' ';

        return self::categories((string) preg_replace('/ (?:sans|pas|ni|hors|sauf|aucun|aucune|evite|eviter|evitez)(?: trop)?(?: d| de| du| des| le| la| les| l| un| une)? [a-z]+/', ' ', $t));
    }

    /** @return list<array{slug: string, name: string, origin: string}> */
    private static function categories(string $text): array
    {
        // « Cognac cask », « finition porto », « fût de bourbon » : un élevage, pas le type de la bouteille.
        $t = ' '.DuplicateFinder::normalize($text).' ';
        $t = (string) preg_replace('/ [a-z]+ (?=cask|casks|finish|barrel|barrels|wood )/', ' ', $t);
        $t = (string) preg_replace('/ (?:futs?|finition|finish|vieilli en|barriques?)(?: de| d| ex)? [a-z]+/', ' ', $t);
        $roots = Category::query()->whereNull('parent_id')->get(['slug', 'name']);
        $found = $roots->filter(fn (Category $c) => self::has($t, $c->name))->pluck('slug');
        foreach (self::TYPES as $word => $slug) {
            if ($roots->contains('slug', $slug) && self::has($t, $word)) {
                $found->push($slug);
            }
        }

        return $roots->whereIn('slug', $found->unique())->map(fn (Category $c) => ['slug' => $c->slug, 'name' => $c->name, 'origin' => 'nom'])->values()->all();
    }

    private static function has(string $normalized, string $word): bool
    {
        $w = DuplicateFinder::normalize($word);

        return $w !== '' && preg_match('/ '.preg_quote($w, '/').'s? /', $normalized) === 1;
    }

    /** @return Collection<int, Bottle> */
    private static function bottles(): Collection
    {
        return Bottle::query()->whereNull('draft_source')->with(['category:id,parent_id,slug,name', 'axisValues', 'aromaFamilies:id,key'])->orderBy('name')->get();
    }

    /**
     * Fiches de même nom, puis de même maison (marque, producteur ou distillerie citée dans le nom).
     *
     * @param  ?Collection<int, Bottle>  $bottles
     * @return list<array<string, mixed>>
     */
    public static function references(string $name, ?Collection $bottles = null): array
    {
        $n = ' '.DuplicateFinder::normalize($name).' ';
        if (trim($n) === '') {
            return [];
        }
        $keys = Axis::query()->pluck('key', 'id');
        $latest = CurrentHost::get()->restrict(OwnerRating::query())->whereNotNull('score_100')->orderByDesc('rated_on')->orderByDesc('id')->get(['bottle_id', 'score_100'])->unique('bottle_id')->pluck('score_100', 'bottle_id');
        $rows = [];
        foreach ($bottles ?? self::bottles() as $b) {
            $own = DuplicateFinder::normalize($b->name);
            $same = $own === trim($n);
            $house = collect([$b->brand, $b->producer, $b->distillery])->filter()
                ->first(fn (string $h) => mb_strlen(DuplicateFinder::normalize($h)) >= 4 && str_contains($n, ' '.DuplicateFinder::normalize($h).' '));
            // Deux fiches identiques ne comptent qu'une fois.
            if ((! $same && $house === null) || isset($rows[$own])) {
                continue;
            }
            $rows[$own] = [
                'id' => $b->uuid, 'name' => $b->name, 'same' => $same, 'house' => $house, 'active' => $b->status === Bottle::STATUS_AVAILABLE,
                'score' => isset($latest[$b->id]) ? (int) $latest[$b->id] : null,
                'category' => $b->category ? ['slug' => $b->category->slug, 'name' => $b->category->name] : null,
                'abv' => $b->abv === null ? null : (float) $b->abv,
                'axes' => $b->axisValues->whereNotNull('value')->mapWithKeys(fn ($v) => [$keys[$v->axis_id] => (int) $v->value])->all(),
                'families' => $b->aromaFamilies->pluck('key')->all(),
            ];
        }
        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => [$b['same'], $b['score'] ?? -1, $a['name']] <=> [$a['same'], $a['score'] ?? -1, $b['name']]);

        return $rows;
    }

    /** Toutes les fiches de la maison sont du même type : estimation, dite comme telle. */
    private static function fromHouse(array $references): ?array
    {
        $types = collect($references)->pluck('category')->filter()->unique('slug')->values();

        return $types->count() === 1 ? $types[0] + ['origin' => $references[0]['same'] ? 'fiche' : 'maison'] : null;
    }

    /**
     * @param  Collection<int, Bottle>  $bottles
     * @return list<array{from: string, to: string, name: string}>
     */
    private static function typos(string $name, Collection $bottles): array
    {
        $known = [];
        foreach ([...self::WORDS, ...$bottles->flatMap(fn (Bottle $b) => [$b->brand, $b->producer, $b->distillery, $b->name])->filter()->all()] as $text) {
            foreach (preg_split('/[^\p{L}]+/u', (string) $text) ?: [] as $w) {
                $known[DuplicateFinder::normalize($w)] ??= $w;
            }
        }
        $out = [];
        foreach (array_unique(preg_split('/[^\p{L}]+/u', $name) ?: []) as $word) {
            $w = DuplicateFinder::normalize($word);
            if (strlen($w) < 5 || isset($known[$w])) {
                continue;
            }
            $best = null;
            foreach ($known as $k => $label) {
                $k = (string) $k;
                if (strlen($k) < 5 || abs(strlen($k) - strlen($w)) > 1) {
                    continue;
                }
                $d = levenshtein($w, $k);
                if ($d <= (strlen($w) >= 8 ? 2 : 1) && ($best === null || $d < $best[0])) {
                    $best = [$d, $label];
                }
            }
            // Un pluriel n'est pas une coquille.
            if ($best && rtrim($w, 's') !== rtrim(DuplicateFinder::normalize($best[1]), 's')) {
                $out[] = ['from' => $word, 'to' => $best[1], 'name' => (string) preg_replace('/(?<!\p{L})'.preg_quote($word, '/').'(?!\p{L})/u', $best[1], $name)];
            }
        }

        return array_slice($out, 0, self::MAX_TYPOS);
    }
}
