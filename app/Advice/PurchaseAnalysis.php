<?php

namespace App\Advice;

use App\Hosts\CurrentHost;
use App\Http\Resources\AdminBottleResource;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\OwnerRating;
use App\Support\DuplicateFinder;
use Illuminate\Support\Collection;

/**
 * Analyse critique locale d'une référence renseignée par Lionel (lot 4, socle) : affinité avec
 * son profil, redondance avec la collection, réserve si proche d'une référence moins appréciée.
 * AUCUNE recherche externe dans cette tranche : ni offre, ni prix, ni disponibilité, ni qualité
 * documentée ne sont inventés ; ce qui manque est dit. Le verdict reste nuancé et la décision à
 * Lionel. Strictement privé.
 */
final class PurchaseAnalysis
{
    public const VERDICTS = ['Très pertinent', 'À envisager', 'À découvrir avant de décider', 'Peu d’intérêt pour votre collection', 'Informations insuffisantes'];

    /** Similarité (0 à 1) à partir de laquelle deux profils sont « très semblables ». */
    private const CLOSE = 0.85;

    /** Similarité à partir de laquelle une bouteille du même type est montrée comme proche. */
    private const NEAR = 0.7;

    /** Bouteilles proches montrées au plus. */
    private const SHOWN = 8;

    /** Axes connus en commun nécessaires pour comparer deux profils. */
    private const MIN_SHARED = 3;

    /**
     * Impressions récurrentes de Lionel rapprochées des intensités de la référence (fiche renseignée seulement).
     *
     * @param  list<array<string, mixed>>  $signals
     * @param  array<string, int>  $axes
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function signalNotes(array $signals, array $axes): array
    {
        $reasons = [];
        $counter = [];
        foreach ($signals as $s) {
            [$axis, $direction] = TastingSignals::AXES[$s['key']] ?? [null, null];
            if (! $s['trend'] || $axis === null || ! isset($axes[$axis])) {
                continue;
            }
            $v = $axes[$axis];
            $label = mb_strtolower($s['label']);
            if ($s['side'] === 'liked' && $v >= 3) {
                $reasons[] = "Vous avez souvent apprécié : {$label} ({$s['count']} bouteilles) ; cette référence l'est aussi ({$v}/5).";
            } elseif ($s['side'] === 'disliked' && $direction === 'plus' && $v >= 4) {
                $counter[] = "Vous avez plusieurs fois noté « {$label} » ({$s['count']} bouteilles) ; cette référence est marquée sur ce point ({$v}/5).";
            } elseif ($s['side'] === 'disliked' && $direction === 'moins' && $v <= 1) {
                $counter[] = "Vous avez plusieurs fois noté « {$label} » ({$s['count']} bouteilles) ; cette référence est discrète sur ce point ({$v}/5).";
            }
        }

        return [$reasons, $counter];
    }

    /**
     * @param  array{name: string, category?: ?string, axes?: array<string, int>, families?: list<string>, abv?: ?float, price_chf?: ?float, estimated?: bool}  $in
     * @return array<string, mixed>
     */
    public static function analyse(array $in): array
    {
        $axisRefs = Axis::query()->orderBy('sort_order')->get(['id', 'key', 'label']);
        $axisKeys = $axisRefs->pluck('key', 'id');
        $candidate = ['axes' => array_filter($in['axes'] ?? [], fn ($v) => $v !== null), 'families' => array_values($in['families'] ?? []), 'category' => $in['category'] ?? null];
        // Mandat du 26.12 (point 5) : dans une catégorie, le conseil s'appuie d'abord sur les évaluations de cette catégorie.
        $basis = TasteProfile::forAdvice($in['category'] ?? null);
        $profile = $basis['profile'];
        $bottles = Bottle::query()->whereNull('draft_source')->with(['category:id,slug,name', 'axisValues', 'aromaFamilies:id,key', 'ownerNote', 'hostNotes', 'media'])->get();
        // Lot 8b : conseil individuel, fondé sur les seules évaluations de l'hôte connecté.
        $host = CurrentHost::get();
        $latest = $host->restrict(OwnerRating::query())->whereNotNull('score_100')->orderBy('rated_on')->orderBy('id')->get()->groupBy('bottle_id')->map(fn ($r) => $r->last()->score_100);
        $missing = [];
        if (! $candidate['axes']) {
            $missing[] = 'profil gustatif (aucun axe renseigné)';
        }
        if (! $candidate['families']) {
            $missing[] = 'familles aromatiques';
        }
        if (! $candidate['category']) {
            $missing[] = 'catégorie';
        }

        // Comparaison avec chaque référence connue (actives et archivées).
        $similar = $bottles->map(function (Bottle $b) use ($candidate, $axisKeys, $latest, $host) {
            $axes = $b->axisValues->whereNotNull('value')->mapWithKeys(fn ($v) => [$axisKeys[$v->axis_id] => (int) $v->value])->all();
            $cmp = self::compare($candidate, ['axes' => $axes, 'families' => $b->aromaFamilies->pluck('key')->all(), 'category' => $b->category?->slug]);

            return $cmp === null ? null : $cmp + [
                'id' => $b->uuid, 'name' => $b->name, 'category' => $b->category?->name,
                'active' => $b->status === Bottle::STATUS_AVAILABLE, 'score' => $latest->get($b->id),
                'repurchase' => $host->noteFor($b)?->repurchase_intent, 'favorite' => (bool) $host->noteFor($b)?->favorite,
                'thumb' => AdminBottleResource::thumb($b),
            ];
        })->filter()->sortByDesc('similarity')->values();
        // Type inconnu : ressembler à une bouteille d'un type quelconque ne prouve rien, donc aucune proximité n'entre dans l'avis.
        $typed = $candidate['category'] !== null;
        $close = $typed ? $similar->filter(fn ($x) => self::isClose($x))->values() : collect();
        // Comparaison possible seulement sur des axes communs suffisants (pas sur une famille seule).
        $comparable = $similar->filter(fn ($x) => $x['shared_axes'] >= self::MIN_SHARED)->isNotEmpty();

        // Correspondance d'identité : même nom qu'une référence connue = à confirmer.
        $sameName = $bottles->filter(fn (Bottle $b) => DuplicateFinder::normalize($b->name) === DuplicateFinder::normalize($in['name']))->map(fn ($b) => $b->name)->values()->all();

        $own = $bottles->first(fn (Bottle $b) => DuplicateFinder::normalize($b->name) === DuplicateFinder::normalize($in['name']));

        // Sans type établi, vos goûts d'un autre type ne disent rien de cette bouteille : aucune conclusion personnelle.
        $affinity = $typed ? self::affinity($candidate, $profile, $close) : ['level' => 'inconnue', 'reasons' => [], 'against' => [], 'support' => 0];
        // Redondance = même catégorie connue des deux côtés ; une autre catégorie n'est qu'une proximité aromatique.
        $redundant = $close->filter(fn ($x) => $x['active'] && $x['same_category'] === true)->values();
        $aromaticOnly = $close->filter(fn ($x) => $x['active'] && $x['same_category'] !== true)->values();
        $disliked = $close->filter(fn ($s) => $s['score'] !== null && $s['score'] <= TasteProfile::DISLIKED_MAX);
        // Revue ChatGPT de la PR 53 : quand le profil de la catégorie est retenu, seule une référence moins appréciée
        // de cette catégorie peut imposer la réserve ; hors catégorie, la proximité reste un contexte, sans veto.
        $categoryScoped = $basis['scope'] !== 'global';
        $nearDisliked = ($categoryScoped ? $disliked->filter(fn ($s) => $s['same_category'] === true) : $disliked)->values();
        $nearDislikedElsewhere = $categoryScoped ? $disliked->filter(fn ($s) => $s['same_category'] !== true)->values() : collect();
        $wantedAgain = $close->filter(fn ($s) => ! $s['active'] && $s['repurchase'] === 'yes' && $s['same_category'] !== false)->values();

        $reasons = [];
        $counter = [];
        if (! $typed && ($candidate['axes'] || $candidate['families'])) {
            $counter[] = 'Type de spiritueux non précisé : cette bouteille n’est comparée à aucune des vôtres. Indiquez-le pour un avis fondé.';
        }
        if ($redundant->isNotEmpty()) {
            $counter[] = 'Alerte de redondance : très semblable à '.$redundant->take(3)->pluck('name')->implode(', ').' (déjà dans la collection).';
        }
        if ($aromaticOnly->isNotEmpty()) {
            $counter[] = 'Profil aromatique proche de '.$aromaticOnly->take(3)->pluck('name')->implode(', ').' (autre catégorie) : pas un doublon établi.';
        }
        if ($nearDisliked->isNotEmpty()) {
            $counter[] = 'Réserve : profil proche de '.$nearDisliked->take(3)->map(fn ($s) => "{$s['name']} ({$s['score']}/100)")->implode(', ').', moins appréciée.';
        }
        if ($nearDislikedElsewhere->isNotEmpty()) {
            $counter[] = 'À titre indicatif, hors catégorie : profil proche de '.$nearDislikedElsewhere->take(3)->map(fn ($s) => "{$s['name']} ({$s['score']}/100, {$s['category']})")->implode(', ').', moins appréciée ; sans incidence sur le verdict, fondé sur la catégorie.';
        }
        if ($wantedAgain->isNotEmpty()) {
            $reasons[] = 'Proche de '.$wantedAgain->pluck('name')->implode(', ').', terminée avec une intention de rachat.';
        }
        array_push($reasons, ...$affinity['reasons']);
        array_push($counter, ...$affinity['against']);
        // Signaux de l'évaluation rapide (lot 7b) : tendances seulement, en complément, sans changer le verdict.
        [$liked, $wary] = self::signalNotes($typed ? $profile['signals'] ?? [] : [], $candidate['axes']);
        array_push($reasons, ...$liked);
        array_push($counter, ...$wary);

        // Même maison (décision 0071) : un repère connu, sans incidence sur le verdict.
        foreach (! $typed ? [] : array_slice(array_filter(OfferIdentity::references($in['name'], $bottles), fn ($r) => ! $r['same'] && $r['score'] !== null), 0, 2) as $r) {
            if ($r['score'] >= TasteProfile::LIKED_MIN) {
                $reasons[] = "Même maison que {$r['name']} ({$r['score']}/100), que vous appréciez.";
            } elseif ($r['score'] <= TasteProfile::DISLIKED_MAX) {
                $counter[] = "Même maison que {$r['name']} ({$r['score']}/100), moins appréciée.";
            }
        }
        $estimated = (bool) ($in['estimated'] ?? false);
        if ($estimated) {
            $counter[] = 'Profil de la bouteille estimé, non vérifié : à confirmer avant de décider.';
        }
        // Catégorie seule connue : vos notes dans cette catégorie donnent un premier repère, pas une adéquation.
        $inCategory = $candidate['category'] ? $bottles->filter(fn (Bottle $b) => $b->category?->slug === $candidate['category'] && $latest->has($b->id))->map(fn (Bottle $b) => $latest[$b->id]) : collect();
        $categoryNote = $inCategory->isEmpty() ? null
            : $inCategory->count().' référence'.($inCategory->count() > 1 ? 's notées' : ' notée').' dans cette catégorie, '.(int) round($inCategory->avg()).'/100'.($inCategory->count() > 1 ? ' en moyenne.' : '.');

        $goal = null;
        if ($comparable) {
            if ($affinity['level'] === 'favorable' && $affinity['support'] >= 2) {
                $goal = 'choix rassurant';
            } elseif ($redundant->isEmpty() && $candidate['category'] && ! self::categoryWellRepresented($bottles, $candidate['category'])) {
                $goal = 'diversification';
            }
        }

        $verdict = match (true) {
            ! $candidate['axes'] && ! $candidate['families'] => $inCategory->count() >= self::MIN_SHARED ? 'À découvrir avant de décider' : 'Informations insuffisantes',
            ! $typed => 'À découvrir avant de décider',
            $sameName !== [] && $redundant->isNotEmpty() && $wantedAgain->isEmpty() => 'Peu d’intérêt pour votre collection',
            $wantedAgain->isNotEmpty() && $nearDisliked->isEmpty() => 'À envisager',
            $nearDisliked->isNotEmpty() => 'À découvrir avant de décider',
            $redundant->isNotEmpty() => 'Peu d’intérêt pour votre collection',
            // Verdict fort seulement sur des preuves locales concordantes, pas sur la seule confiance du profil.
            $affinity['level'] === 'favorable' && $affinity['support'] >= 2 && $affinity['against'] === [] && $comparable && $profile['confidence'] !== 'faible' && ! $estimated => 'Très pertinent',
            $affinity['level'] === 'défavorable' => 'Peu d’intérêt pour votre collection',
            $affinity['level'] === 'inconnue' => 'À découvrir avant de décider',
            default => 'À envisager',
        };

        $price = $in['price_chf'] ?? null;

        return [
            'name' => $in['name'],
            'verdict' => $verdict,
            'goal' => $goal,
            'reasons' => $reasons,
            'counter' => $counter,
            'estimated' => $estimated,
            'identity' => $sameName ? ['status' => 'à confirmer', 'note' => 'Même nom que '.implode(', ', $sameName).' : vérifiez l’expression exacte (âge, degré, édition, format).'] : ['status' => 'non vérifiée', 'note' => 'Expression à vérifier : cette analyse part de vos seules fiches.'],
            'dimensions' => [
                'affinite' => ['level' => $affinity['level'], 'confidence' => $profile['confidence'], 'scope' => $typed ? $basis['scope'] : 'aucun', 'basis' => $typed ? $basis['note'] : 'Type de spiritueux non précisé : vos goûts ne sont pas comparés.', 'category_note' => $categoryNote, 'bottle_profile' => $candidate['axes'] || $candidate['families']],
                'complementarite' => match (true) {
                    ! $typed && $candidate['axes'] !== [] => 'indéterminée : catégorie non précisée',
                    $redundant->isNotEmpty() => 'risque de doublon',
                    ! $comparable => $candidate['axes'] ? 'indéterminée : aucune comparaison possible (profil trop parcellaire ou sans axes communs)' : 'indéterminée : le profil gustatif de cette bouteille n’est pas connu',
                    $goal === 'diversification' => 'diversifie la collection',
                    default => 'pas de doublon parmi les références comparables',
                },
                'diversification' => self::diversification($bottles, $candidate['category']),
                'qualite' => 'Non documentée par cette analyse, fondée sur vos seules fiches.',
                'prix' => $price === null
                    ? 'Aucun prix : pas de verdict financier.'
                    : 'Prix indiqué '.number_format((float) $price, 2, '.', '’').' CHF, non vérifié ici : cette analyse ne juge pas le prix, et les prix relevés chez les marchands sont montrés à part.',
            ],
            'similar' => $similar->filter(fn ($x) => $x['same_category'] === true && $x['shared_axes'] >= self::MIN_SHARED && $x['similarity'] >= self::NEAR)->take(self::SHOWN)->values()->all(),
            'own_thumb' => $own === null ? null : AdminBottleResource::thumb($own),
            // Vos goûts et la bouteille sur les mêmes axes ; une valeur inconnue reste absente, jamais zéro.
            'scales' => $axisRefs->map(fn (Axis $a) => ['key' => $a->key, 'label' => $a->label,
                'host' => $typed ? self::shown(collect($profile['axes'])->firstWhere('key', $a->key)) : null, 'bottle' => $candidate['axes'][$a->key] ?? null])
                ->filter(fn ($s) => $s['host'] !== null || $s['bottle'] !== null)->values()->all(),
            'missing' => $missing,
        ];
    }

    /**
     * Comparaison de deux profils : similarité (0 à 1), nombre d'axes connus en commun et même
     * catégorie (null si l'une manque). Null si trop peu de données communes pour comparer.
     * Seule une comparaison étayée (au moins MIN_SHARED axes communs) peut fonder une proximité
     * forte ; une famille commune seule n'y suffit jamais.
     *
     * @param  array{axes: array<string, int>, families: list<string>, category: ?string}  $a
     * @param  array{axes: array<string, int>, families: list<string>, category: ?string}  $b
     * @return array{similarity: float, shared_axes: int, same_category: ?bool}|null
     */
    public static function compare(array $a, array $b): ?array
    {
        $shared = array_intersect_key($a['axes'], $b['axes']);
        $hasFamilies = $a['families'] && $b['families'];
        if (count($shared) < self::MIN_SHARED && ! $hasFamilies) {
            return null;
        }
        $parts = [];
        if (count($shared) >= self::MIN_SHARED) {
            $diff = array_sum(array_map(fn ($k) => abs($a['axes'][$k] - $b['axes'][$k]), array_keys($shared))) / count($shared);
            $parts[] = [1 - $diff / 5, 2];
        }
        if ($hasFamilies) {
            $inter = count(array_intersect($a['families'], $b['families']));
            $parts[] = [$inter / count(array_unique([...$a['families'], ...$b['families']])), 1];
        }
        $sim = array_sum(array_map(fn ($p) => $p[0] * $p[1], $parts)) / array_sum(array_column($parts, 1));

        return [
            'similarity' => round($sim, 2),
            'shared_axes' => count($shared),
            'same_category' => $a['category'] && $b['category'] ? $a['category'] === $b['category'] : null,
        ];
    }

    /** Proximité forte et étayée : axes communs suffisants et similarité élevée. */
    private static function isClose(array $s): bool
    {
        return $s['shared_axes'] >= self::MIN_SHARED && $s['similarity'] >= self::CLOSE;
    }

    /** Valeur montrée sur les échelles : le réglage de l'hôte, sinon la moyenne de ce qu'il apprécie ; ignoré : rien. */
    private static function shown(?array $row): float|int|null
    {
        return match ($row['correction'] ?? null) {
            'ignore' => null,
            null => $row['liked_mean'] ?? null,
            default => $row['correction'],
        };
    }

    /** @return array{level: string, reasons: list<string>, against: list<string>, support: int} */
    private static function affinity(array $candidate, array $profile, Collection $close): array
    {
        $reasons = [];
        $against = [];
        $score = 0;
        $n = 0;
        foreach ($profile['axes'] as $row) {
            $v = $candidate['axes'][$row['key']] ?? null;
            if ($v === null || $row['stance'] === null) {
                continue;
            }
            $n++;
            if ($row['correction'] !== null) {
                // Réglage de l'hôte : il remplace la comparaison avec ses avis, et le dit.
                $near = abs($v - $row['target']) <= 1.5;
                $score += $near ? 1 : -1;
                ${$near ? 'reasons' : 'against'}[] = "{$row['label']} {$v}/5, ".($near ? 'proche' : 'loin')." du niveau que vous avez fixé ({$row['correction']}/5).";

                continue;
            }
            $toLiked = abs($v - ($row['refined'] ?? $row['liked_mean']));
            $toDisliked = abs($v - $row['disliked_mean']);
            if ($toLiked + 0.5 < $toDisliked) {
                $score++;
                $reasons[] = "{$row['label']} {$v}/5, comme vos références appréciées ({$row['liked_mean']}/5 en moyenne".($row['refined'] !== null ? ', précisé par l’analyse de '.config('entretemps.sommelier.name') : '').').';
            } elseif ($toDisliked + 0.5 < $toLiked) {
                $score--;
                $against[] = "{$row['label']} {$v}/5, plus proche de vos références moins appréciées ({$row['disliked_mean']}/5).";
            }
        }
        foreach ($profile['families'] as $f) {
            if (! in_array($f['key'], $candidate['families'], true) || $f['tendency'] === 'partagée') {
                continue;
            }
            $n++;
            if ($f['tendency'] === 'appréciée') {
                $score++;
                $reasons[] = "Famille {$f['label']} : appréciée (".implode(', ', array_slice(array_unique($f['liked']), 0, 3)).').';
            } else {
                $score--;
                $against[] = "Famille {$f['label']} : moins appréciée (".implode(', ', array_slice(array_unique($f['disliked']), 0, 3)).').';
            }
        }
        foreach ($close->filter(fn ($s) => $s['score'] !== null && $s['score'] >= TasteProfile::LIKED_MIN && $s['same_category'] !== false)->take(2) as $s) {
            $n++;
            $score++;
            $reasons[] = "Proche de {$s['name']} ({$s['score']}/100).";
        }
        $level = $n === 0 ? 'inconnue' : ($score > 0 ? 'favorable' : ($score < 0 ? 'défavorable' : 'mitigée'));

        return ['level' => $level, 'reasons' => $reasons, 'against' => $against, 'support' => count($reasons)];
    }

    /** Place de la catégorie dans la collection disponible (lot 9E) : un constat chiffré, jamais une consigne d'achat. */
    private static function diversification(Collection $bottles, ?string $category): string
    {
        $available = $bottles->where('status', Bottle::STATUS_AVAILABLE);
        if (! $category) {
            return 'Indéterminée : catégorie non précisée.';
        }
        $same = $available->filter(fn ($b) => $b->category?->slug === $category);
        $name = $same->first()?->category?->name ?? Category::query()->where('slug', $category)->value('name') ?? $category;
        $total = $available->count();
        if ($total === 0) {
            return 'Aucune référence disponible pour comparer.';
        }
        $n = $same->count();
        $share = (int) round($n * 100 / $total);

        return match (true) {
            $n === 0 => "Aucune référence {$name} disponible sur {$total} : élargirait la collection.",
            $n < 3 => "{$n} référence".($n > 1 ? 's' : '')." {$name} disponible".($n > 1 ? 's' : '')." sur {$total} ({$share} %) : catégorie peu représentée.",
            default => "{$n} références {$name} disponibles sur {$total} ({$share} %) : catégorie déjà bien représentée.",
        };
    }

    private static function categoryWellRepresented(Collection $bottles, ?string $category): bool
    {
        if (! $category) {
            return true;
        }

        return $bottles->where('status', Bottle::STATUS_AVAILABLE)->filter(fn ($b) => $b->category?->slug === $category)->count() >= 3;
    }
}
