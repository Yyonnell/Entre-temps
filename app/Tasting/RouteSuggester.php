<?php

namespace App\Tasting;

use App\Models\Axis;
use App\Models\Bottle;
use App\Models\TastingEvent;
use App\Reference\ReferenceMatcher;
use Illuminate\Support\Collection;

/**
 * Parcours de dégustation proposé (lot 9F, décision 0053) : une suite ordonnée tirée des seules références
 * autorisées (disponibles et validées, comme l'ajout manuel), de la plus douce à la plus intense, le fumé en fin
 * de parcours. Moteur simulé et déterministe : chaque étape dit pourquoi elle est là ; une intensité inconnue
 * est dite, jamais supposée. Rien n'est écrit : le parcours ne s'applique que sur geste explicite, et jamais
 * par-dessus une sélection existante.
 */
final class RouteSuggester
{
    public const SOURCE = 'Moteur simulé (parcours déterministe tiré de vos références autorisées, aucune IA)';

    public const MIN = 3;

    public const MAX = 8;

    /**
     * @return array<string, mixed>
     */
    public static function suggest(TastingEvent $event, int $count, ?string $category, ?GroupTaste $tastes = null): array
    {
        $count = max(self::MIN, min(self::MAX, $count));
        $axisKeys = Axis::query()->pluck('key', 'id');
        $pool = self::authorised($category)
            ->with(['category:id,name,slug', 'axisValues'])->get()
            ->map(function (Bottle $b) use ($axisKeys) {
                $axes = $b->axisValues->whereNotNull('value')->mapWithKeys(fn ($v) => [$axisKeys[$v->axis_id] => (int) $v->value])->all();

                return ['bottle' => $b, 'axes' => $axes, 'intensity' => $axes['intensite'] ?? null, 'smoke' => $axes['fume'] ?? null, 'abv' => $b->abv !== null ? (float) $b->abv : null];
            });

        // Thème libre de l'événement : les références dont le nom, le type ou la sous-catégorie le citent passent devant.
        $themeWords = array_values(array_filter(explode(' ', ReferenceMatcher::normalize((string) $event->theme)), fn ($w) => mb_strlen($w) > 3));
        $pool = $pool->map(function (array $r) use ($themeWords) {
            $hay = ReferenceMatcher::normalize($r['bottle']->name.' '.($r['bottle']->category?->name ?? ''));
            $r['theme'] = $themeWords !== [] && collect($themeWords)->contains(fn ($w) => str_contains($hay, $w));

            return $r;
        });

        $known = $pool->filter(fn ($r) => $r['intensity'] !== null)->values();
        // Décision 0063 : les profils partagés resserrent le choix avant la progression, sans en changer les règles.
        if ($tastes !== null && $tastes->used > 0) {
            $known = $known->map(fn (array $r) => ['fit' => $tastes->fit($r['axes'], $r['bottle']->category?->slug)] + $r)
                ->sortBy([fn ($a, $b) => [$b['fit'] ?? 0.4, $a['bottle']->name] <=> [$a['fit'] ?? 0.4, $b['bottle']->name]])
                ->take(max($count + 2, (int) ceil($known->count() / 2)))->values();
        }
        // Revue 1/2 : progression ET fumé en fin. Les fumés (3/5 ou plus) ferment le parcours ; avant eux, seules
        // les références pas plus intenses que le premier fumé, pour que l'intensité ne redescende jamais.
        $smoky = $known->filter(fn ($r) => ($r['smoke'] ?? 0) >= 3)->values();
        $plain = $known->filter(fn ($r) => ($r['smoke'] ?? 0) < 3)->values();
        $smokyPicks = $smoky->isEmpty() ? [] : self::spread($smoky, max(1, intdiv($count, 3)));
        $cap = $smokyPicks === [] ? null : min(array_column($smokyPicks, 'intensity'));
        $eligible = $cap === null ? $plain : $plain->filter(fn ($r) => $r['intensity'] <= $cap)->values();
        $held = $plain->count() - $eligible->count();
        $want = $count - count($smokyPicks);
        $plainPicks = self::spread($eligible->where('theme', true)->values(), $want);
        if (count($plainPicks) < $want) {
            $taken = array_map(fn ($p) => $p['bottle']->id, $plainPicks);
            $plainPicks = [...$plainPicks, ...self::spread($eligible->reject(fn ($r) => in_array($r['bottle']->id, $taken, true))->values(), $want - count($plainPicks))];
        }
        $order = fn ($a, $b) => [$a['intensity'], $a['abv'] ?? 0, $a['bottle']->name] <=> [$b['intensity'], $b['abv'] ?? 0, $b['bottle']->name];
        usort($plainPicks, $order);
        usort($smokyPicks, $order);
        $picked = [...$plainPicks, ...$smokyPicks];

        $steps = [];
        foreach ($picked as $i => $r) {
            $why = [];
            $previous = $i > 0 ? $picked[$i - 1]['intensity'] : null;
            $why[] = match (true) {
                $i === 0 => "Ouverture : intensité {$r['intensity']}/5",
                $i === count($picked) - 1 => "Final : intensité {$r['intensity']}/5",
                $r['intensity'] > $previous => "Montée progressive : intensité {$r['intensity']}/5",
                default => "Même palier : intensité {$r['intensity']}/5",
            };
            if (($r['smoke'] ?? 0) >= 3) {
                $why[] = "fumé {$r['smoke']}/5, placé en fin de parcours pour ne pas masquer les suivants";
            }
            if ($r['abv'] !== null) {
                $why[] = rtrim(rtrim(number_format($r['abv'], 1, '.', ''), '0'), '.').' % vol.';
            }
            if ($r['theme']) {
                $why[] = 'correspond au thème';
            }
            if (($r['fit'] ?? 0) >= GroupTaste::CLOSE) {
                $why[] = 'proche des goûts de vos invités';
            }
            $steps[] = ['position' => $i + 1, 'bottle' => $r['bottle']->uuid, 'name' => $r['bottle']->name, 'category' => $r['bottle']->category?->name, 'reason' => implode(' ; ', $why).'.'];
        }

        $notes = $tastes === null ? [] : array_values(array_filter([$tastes->note(), $tastes->limit(array_values(array_unique(array_filter(array_map(fn ($r) => $r['bottle']->category?->slug, $picked)))))]));
        $unknown = $pool->whereNull('intensity')->count();
        if ($unknown > 0) {
            $notes[] = "{$unknown} référence".($unknown > 1 ? 's' : '').' sans intensité renseignée : non placée'.($unknown > 1 ? 's' : '').' (rien n’est supposé).';
        }
        if ($held > 0 && $steps !== []) {
            $notes[] = "{$held} référence".($held > 1 ? 's' : '').' plus intense'.($held > 1 ? 's' : '').' que la finale fumée laissée'.($held > 1 ? 's' : '').' de côté, pour que l’intensité ne redescende pas.';
        }
        $short = null;
        if ($category !== null && count($steps) < $count) {
            // Catégorie choisie : jamais complétée par une autre, même s'il manque des bouteilles.
            $short = $steps === []
                ? 'Aucune bouteille de cette catégorie n’a une intensité renseignée : aucun parcours possible.'
                : 'Seulement '.count($steps).' bouteille'.(count($steps) > 1 ? 's' : '').' de cette catégorie au profil connu, pour '.$count.' demandées. Aucune autre catégorie n’est ajoutée.';
        } elseif (count($steps) < self::MIN) {
            $short = 'Trop peu de références autorisées au profil connu pour un parcours ('.self::MIN.' au moins).';
            $steps = [];
        } elseif (count($steps) < $count) {
            $short = 'Parcours plus court que demandé : pas assez de références autorisées au profil connu.';
        }

        $short !== null && $notes[] = $short;

        // `short` : motif d'un parcours plus court que demandé, vrai aussi quand l'IA choisit les bouteilles.
        return ['source' => self::SOURCE, 'steps' => $steps, 'notes' => $notes, 'short' => $short, 'applicable' => $steps !== [] && $event->items()->doesntExist() && $event->status !== 'terminee'];
    }

    /** Références autorisées : disponibles et validées, comme pour l'ajout manuel. */
    public static function authorised(?string $category = null)
    {
        return Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->whereNull('draft_source')
            ->when($category, fn ($q) => $q->whereHas('category', fn ($c) => $c->where('slug', $category)));
    }

    /**
     * Choix réparti sur l'échelle d'intensité (et non les n premières), pour une vraie progression.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function spread(Collection $rows, int $n): array
    {
        $all = $rows->all();
        usort($all, fn ($a, $b) => [$a['intensity'], $a['abv'] ?? 0, $a['bottle']->name] <=> [$b['intensity'], $b['abv'] ?? 0, $b['bottle']->name]);
        $sorted = collect($all)->values();
        if ($sorted->count() <= $n) {
            return $sorted->all();
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $sorted[(int) round($i * ($sorted->count() - 1) / max(1, $n - 1))];
        }

        return $out;
    }
}
