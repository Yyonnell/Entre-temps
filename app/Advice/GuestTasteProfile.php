<?php

namespace App\Advice;

use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Support\Perceptions;
use Illuminate\Database\Eloquent\Collection;

/**
 * Profil gustatif facultatif d'un invité (lot 3d, CDC §5) : déduit de ses seules appréciations dans
 * Mon carnet (notes, favoris, arômes qu'il a relevés), références terminées ou retirées comprises.
 * C'est une suggestion, jamais une vérité : chaque déduction cite les références qui la justifient,
 * l'invité peut la corriger sans que ses notes changent. Une dégustation sans note n'est jamais un avis
 * négatif ; une donnée inconnue n'est jamais une valeur faible. Seuls des champs publiables des fiches
 * servent (axes et familles d'arômes), et aucune référence hors carte n'est identifiée autrement que
 * par le nom que l'invité a déjà dans son carnet.
 */
final class GuestTasteProfile
{
    /** Note (sur 5) à partir de laquelle une référence est appréciée. */
    public const LIKED_MIN = 4;

    /** Note (sur 5) au plus de laquelle une référence est moins appréciée. */
    public const DISLIKED_MAX = 2;

    /** Écart minimal (échelle 0 à 5) entre appréciées et moins appréciées pour parler de tendance. */
    private const TREND_GAP = 1.0;

    /** Références appréciées ou moins appréciées nécessaires pour qu'un type de spiritueux ait son propre profil, comme chez les hôtes. */
    public const CATEGORY_MIN = TasteProfile::CATEGORY_BASIS_MIN;

    /** Valeurs admises pour une correction d'axe : niveau 1 à 5, ou « ignore » (ne pas en tenir compte). */
    public const CORRECTIONS = [1, 2, 3, 4, 5, 'ignore'];

    /**
     * Dernier avis marqué par référence, avec l'empreinte des ressentis qu'il porte, sous une forme opaque : seul moyen de savoir si une analyse repose encore sur eux.
     *
     * @return list<string>
     */
    public static function proofs(Guest $guest, ?Category $category = null): array
    {
        [$liked, $disliked] = self::judged($guest, false, $category);
        $proof = fn (string $side) => function (array $e) use ($side): string {
            $felt = $e['perceptions'] ?? [];
            $flavors = $e['flavors'];
            ksort($felt);
            sort($flavors);

            return $e['bottle']->id.':'.$side.':'.substr(hash('sha256', (string) json_encode([$felt, $flavors])), 0, 12);
        };

        return [...array_map($proof('+'), $liked), ...array_map($proof('-'), $disliked)];
    }

    /**
     * Références appréciées et moins appréciées, avec toutes les dégustations et favoris dont elles sont tirées.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: Collection<int, GuestTasting>, 3: \Illuminate\Support\Collection<int, string>}
     */
    private static function judged(Guest $guest, bool $forHosts, ?Category $category): array
    {
        $inType = fn ($q) => $q->whereHas('bottle', fn ($b) => $b->where('category_id', $category?->id));
        // Un verre seulement prévu n'a pas été goûté : il ne compte nulle part.
        $tastings = $guest->tastings()->whereNotNull('bottle_id')->where('planned', false)->when($category, $inType)
            // Vue des hôtes : ni les souvenirs privés, ni un avis transmis anonymement ne doivent y être reconnaissables.
            ->when($forHosts, fn ($q) => $q->visibleToHosts())->orderBy('tasted_on')->orderBy('id')->get();
        // Dernier avis noté par référence : une appréciation plus récente remplace l'ancienne dans le profil.
        $latest = $tastings->whereNotNull('rating')->groupBy('bottle_id')->map(fn ($g) => $g->last());
        $favorites = $guest->favorites()->whereNotNull('bottle_id')->when($category, $inType)->when($forHosts, fn ($q) => $q->visibleToHosts())->pluck('bottle_name', 'bottle_id');

        $ids = $latest->keys()->merge($favorites->keys())->unique()->values();
        $bottles = Bottle::query()->whereIn('id', $ids)->with(['category:id,name', 'axisValues', 'aromaFamilies:id,key'])->get()->keyBy('id');

        $liked = [];
        $disliked = [];
        foreach ($ids as $id) {
            $b = $bottles->get($id);
            if ($b === null) {
                continue;
            }
            /** @var GuestTasting|null $t */
            $t = $latest->get($id);
            $name = $t?->bottle_name ?? (string) $favorites->get($id);
            $favorite = $favorites->has($id);
            if (($t && $t->rating >= self::LIKED_MIN) || ($favorite && (! $t || $t->rating > self::DISLIKED_MAX))) {
                $liked[] = ['bottle' => $b, 'name' => $name, 'why' => $t && $t->rating >= self::LIKED_MIN ? GuestTasting::RATINGS[$t->rating] : 'favori', 'flavors' => $t?->flavors ?? [], 'perceptions' => $t?->perceptions];
            } elseif ($t && $t->rating <= self::DISLIKED_MAX) {
                $disliked[] = ['bottle' => $b, 'name' => $name, 'why' => GuestTasting::RATINGS[$t->rating], 'flavors' => $t->flavors ?? [], 'perceptions' => $t->perceptions];
            }
        }

        return [$liked, $disliked, $tastings, $favorites];
    }

    /**
     * @param  array<string, int|string>  $corrections
     * @param  ?Category  $category  seulement les références de ce type ; null : toutes
     * @return array<string, mixed>
     */
    public static function build(Guest $guest, array $corrections = [], bool $forHosts = false, ?Category $category = null): array
    {
        [$liked, $disliked, $tastings, $favorites] = self::judged($guest, $forHosts, $category);

        $axes = [];
        foreach (Axis::query()->orderBy('sort_order')->get(['id', 'key', 'label']) as $axis) {
            [$lv, $ln] = self::values($liked, $axis);
            [$dv, $dn] = self::values($disliked, $axis);
            if (! $lv && ! $dv) {
                continue;
            }
            $ml = $lv ? array_sum($lv) / count($lv) : null;
            $md = $dv ? array_sum($dv) / count($dv) : null;
            $suggested = $ml === null ? null : self::level($ml);
            $correction = $corrections[$axis->key] ?? null;
            $axes[] = [
                'key' => $axis->key,
                'label' => $axis->label,
                'suggested' => $suggested,
                'trend' => $ml !== null && $md !== null && abs($ml - $md) >= self::TREND_GAP ? ($ml > $md ? 'up' : 'down') : null,
                'correction' => $correction,
                // Niveau retenu pour « Me conseiller » : correction de l'invité, sinon déduction ; null = ignoré.
                'effective' => $correction === 'ignore' ? null : ($correction ?? $suggested),
                'confidence' => self::confidence(count($lv)),
                'liked' => $ln,
                'disliked' => $dn,
            ];
        }

        $profile = [
            // Références qui fondent le profil : nom et appréciation de l'invité seulement.
            'liked' => array_map(fn ($e) => ['name' => $e['name'], 'why' => $e['why']], $liked),
            'disliked' => array_map(fn ($e) => ['name' => $e['name'], 'why' => $e['why']], $disliked),
            'basis' => ['liked' => count($liked), 'disliked' => count($disliked), 'unrated' => $tastings->whereNull('rating')->unique('bottle_id')->count(), 'tastings' => $tastings->count()],
            'axes' => $axes,
            'families' => ['liked' => self::families($liked), 'disliked' => self::families($disliked)],
            // Sensibilité, tirée de toutes ses dégustations, notées ou non : jamais lue comme une préférence.
            'perception' => self::perception($tastings),
            'categories' => collect($liked)->groupBy(fn ($e) => $e['bottle']->category?->name ?? '—')
                ->map(fn ($g, $name) => ['name' => $name, 'count' => $g->count()])->sortByDesc('count')->values()->all(),
            // Types qu'il a dégustés ou mis en favori, même si la carte n'en montre plus.
            'types' => Category::query()->whereIn('id', Bottle::query()->whereIn('id', $tastings->pluck('bottle_id')->merge($favorites->keys()))->select('category_id'))->orderBy('sort_order')
                ->get()->map(fn (Category $c) => ['key' => $c->slug, 'label' => $c->name])->all(),
            'confidence' => self::confidence(count($liked)),
        ];
        // Vue des hôtes : l'analyse repose aussi sur des souvenirs qu'ils ne voient pas, elle n'y paraît jamais.
        if ($forHosts) {
            return $profile;
        }
        $insight = TasteInsight::current($guest, $category->slug ?? 'global', TasteInsight::guestFacts($profile), fn () => self::proofs($guest, $category));
        // Priorité : correction de l'invité, puis niveau précisé par l'analyse et encore justifié, puis déduction.
        $precise = TasteInsight::levels($insight);
        foreach ($profile['axes'] as &$a) {
            $a['refined'] = $a['correction'] === null ? ($precise[$a['key']] ?? null) : null;
            $a['effective'] = $a['refined'] ?? $a['effective'];
        }

        return $profile + ['insight' => $insight];
    }

    /**
     * Niveaux (1 à 5) sur lesquels fonder un conseil (décision 0083), seul calcul pour la carte, l'IA et les parcours :
     * ceux de chaque type assez étayé, et ceux de tous les avis, qui ne servent qu'à titre indicatif pour les autres types.
     * Une correction de l'invité vaut partout. Un axe inconnu dans un type le reste : rien n'est emprunté à un autre type.
     *
     * @param  array<string, int|string>  $corrections
     * @return array{all: array<string, int>, types: array<string, array<string, int>>}
     */
    public static function levels(Guest $guest, array $corrections = [], bool $forHosts = false): array
    {
        $effective = fn (array $p): array => array_filter(array_column($p['axes'], 'effective', 'key'), is_int(...));
        $all = self::build($guest, $corrections, $forHosts);
        $types = [];
        if ($all['basis']['liked'] + $all['basis']['disliked'] >= self::CATEGORY_MIN) {
            foreach (Category::query()->whereIn('slug', array_column($all['types'], 'key'))->whereNull('parent_id')->get() as $c) {
                $own = self::build($guest, $corrections, $forHosts, $c);
                if ($own['basis']['liked'] + $own['basis']['disliked'] >= self::CATEGORY_MIN) {
                    $types[$c->slug] = array_filter($corrections, is_int(...)) + $effective($own);
                }
            }
        }

        return ['all' => $effective($all), 'types' => $types];
    }

    /**
     * Proximité moyenne (0 à 1) d'une fiche avec des niveaux, sur les axes connus des deux ; null : rien à comparer. Même
     * calcul que sur l'appareil (`advisor.ts`).
     *
     * @param  array<string, int>  $levels
     * @param  array<string, int>  $axes  valeurs de la fiche (0 à 5)
     */
    public static function fit(array $levels, array $axes): ?float
    {
        $fits = [];
        foreach (array_intersect_key($levels, $axes) as $key => $level) {
            $fits[] = max(0, 1 - abs($axes[$key] - GuestAiAdvisor::LEVELS[$level]) / 3);
        }

        return $fits === [] ? null : array_sum($fits) / count($fits);
    }

    /**
     * @param  Collection<int, GuestTasting>  $tastings
     * @return list<array<string, mixed>>
     */
    private static function perception(Collection $tastings): array
    {
        $latest = $tastings->filter(fn (GuestTasting $t) => (bool) $t->perceptions)->keyBy('bottle_id');
        $bottles = Bottle::query()->whereIn('id', $latest->keys())->with('axisValues')->get();

        return Perceptions::gaps($bottles->map(fn (Bottle $b) => ['bottle' => $b, 'perceptions' => $latest[$b->id]->perceptions]));
    }

    /**
     * Niveau d'un axe dans des bouteilles jugées : ce que l'invité y a perçu s'il l'a dit, sinon celui de la fiche.
     *
     * @param  list<array<string, mixed>>  $list
     * @return array{0: list<float>, 1: list<string>}
     */
    private static function values(array $list, Axis $axis): array
    {
        $values = [];
        $names = [];
        foreach ($list as $e) {
            $v = $e['perceptions'][$axis->key] ?? $e['bottle']->axisValues->firstWhere('axis_id', $axis->id)?->value;
            if ($v !== null) {
                $values[] = (float) $v;
                $names[] = $e['name'];
            }
        }

        return [$values, $names];
    }

    /** Échelle des fiches (0 à 5) vers les niveaux de « Me conseiller » (1 à 5). */
    public static function level(float $v): int
    {
        return match (true) {
            $v <= 1.0 => 1,
            $v <= 2.0 => 2,
            $v <= 3.0 => 3,
            $v <= 4.25 => 4,
            default => 5,
        };
    }

    private static function confidence(int $n): string
    {
        return match (true) {
            $n >= 4 => 'bonne',
            $n >= 2 => 'moyenne',
            default => 'faible',
        };
    }

    /**
     * Familles d'arômes récurrentes : celles que l'invité a relevées, sinon celles de la fiche.
     *
     * @param  list<array<string, mixed>>  $list
     * @return list<array{key: string, label: string, count: int, names: list<string>}>
     */
    private static function families(array $list): array
    {
        $labels = AromaFamily::query()->pluck('label', 'key');
        $seen = [];
        foreach ($list as $e) {
            $keys = $e['flavors'] ?: $e['bottle']->aromaFamilies->pluck('key')->all();
            foreach (array_unique($keys) as $key) {
                if (! $labels->has($key)) {
                    continue;
                }
                $seen[$key] ??= ['key' => $key, 'label' => (string) $labels->get($key), 'count' => 0, 'names' => []];
                $seen[$key]['count']++;
                $seen[$key]['names'][] = $e['name'];
            }
        }
        $rows = array_values($seen);
        usort($rows, fn ($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']));

        // Une seule occurrence ne fait pas un motif récurrent, sauf si l'invité n'a qu'une appréciation.
        return array_slice(array_values(array_filter($rows, fn ($r) => $r['count'] >= 2 || count($list) === 1)), 0, 4);
    }
}
