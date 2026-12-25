<?php

namespace App\Advice;

use App\Models\Axis;
use App\Models\Bottle;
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
    public const VERDICTS = ['Très pertinent', 'À envisager', 'À découvrir avant de décider', 'Peu d’intérêt pour ta collection', 'Informations insuffisantes'];

    /** Similarité (0 à 1) à partir de laquelle deux profils sont « très semblables ». */
    private const CLOSE = 0.85;

    /** Axes connus en commun nécessaires pour comparer deux profils. */
    private const MIN_SHARED = 3;

    /**
     * @param  array{name: string, category?: ?string, axes?: array<string, int>, families?: list<string>, abv?: ?float, price_chf?: ?float}  $in
     * @return array<string, mixed>
     */
    public static function analyse(array $in): array
    {
        $axisKeys = Axis::query()->pluck('key', 'id');
        $candidate = ['axes' => array_filter($in['axes'] ?? [], fn ($v) => $v !== null), 'families' => array_values($in['families'] ?? []), 'category' => $in['category'] ?? null];
        $profile = TasteProfile::build();
        $bottles = Bottle::query()->whereNull('draft_source')->with(['category:id,slug,name', 'axisValues', 'aromaFamilies:id,key', 'ownerNote'])->get();
        $latest = OwnerRating::query()->whereNotNull('score_100')->orderBy('rated_on')->orderBy('id')->get()->groupBy('bottle_id')->map(fn ($r) => $r->last()->score_100);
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
        $similar = $bottles->map(function (Bottle $b) use ($candidate, $axisKeys, $latest) {
            $axes = $b->axisValues->whereNotNull('value')->mapWithKeys(fn ($v) => [$axisKeys[$v->axis_id] => (int) $v->value])->all();
            $sim = self::similarity($candidate, ['axes' => $axes, 'families' => $b->aromaFamilies->pluck('key')->all(), 'category' => $b->category?->slug]);

            return $sim === null ? null : [
                'id' => $b->uuid, 'name' => $b->name, 'category' => $b->category?->name, 'similarity' => $sim,
                'active' => $b->status === Bottle::STATUS_AVAILABLE, 'score' => $latest->get($b->id),
                'repurchase' => $b->ownerNote?->repurchase_intent, 'favorite' => (bool) $b->ownerNote?->favorite,
            ];
        })->filter()->sortByDesc('similarity')->values();
        $close = $similar->where('similarity', '>=', self::CLOSE)->values();

        // Correspondance d'identité : même nom qu'une référence connue = à confirmer.
        $sameName = $bottles->filter(fn (Bottle $b) => DuplicateFinder::normalize($b->name) === DuplicateFinder::normalize($in['name']))->map(fn ($b) => $b->name)->values()->all();

        $affinity = self::affinity($candidate, $profile, $close);
        $redundant = $close->where('active', true)->values();
        $nearDisliked = $close->filter(fn ($s) => $s['score'] !== null && $s['score'] <= TasteProfile::DISLIKED_MAX)->values();
        $wantedAgain = $close->filter(fn ($s) => ! $s['active'] && $s['repurchase'] === 'yes')->values();

        $reasons = [];
        $counter = [];
        if ($redundant->isNotEmpty()) {
            $counter[] = 'Alerte de redondance : très semblable à '.$redundant->take(3)->pluck('name')->implode(', ').' (déjà dans la collection).';
        }
        if ($nearDisliked->isNotEmpty()) {
            $counter[] = 'Réserve : profil proche de '.$nearDisliked->take(3)->map(fn ($s) => "{$s['name']} ({$s['score']}/100)")->implode(', ').', moins appréciée.';
        }
        if ($wantedAgain->isNotEmpty()) {
            $reasons[] = 'Proche de '.$wantedAgain->pluck('name')->implode(', ').', terminée avec une intention de rachat.';
        }
        array_push($reasons, ...$affinity['reasons']);
        array_push($counter, ...$affinity['against']);

        $goal = null;
        if ($candidate['axes'] || $candidate['families']) {
            $goal = $affinity['level'] === 'favorable' && ($close->isNotEmpty() || $affinity['reasons']) ? 'choix rassurant' : ($redundant->isEmpty() && ! self::categoryWellRepresented($bottles, $candidate['category']) ? 'diversification' : null);
        }

        $verdict = match (true) {
            ! $candidate['axes'] && ! $candidate['families'] => 'Informations insuffisantes',
            $sameName !== [] && $redundant->isNotEmpty() && $wantedAgain->isEmpty() => 'Peu d’intérêt pour ta collection',
            $wantedAgain->isNotEmpty() && $nearDisliked->isEmpty() => 'À envisager',
            $nearDisliked->isNotEmpty() => 'À découvrir avant de décider',
            $redundant->isNotEmpty() => 'Peu d’intérêt pour ta collection',
            $affinity['level'] === 'favorable' && $profile['confidence'] !== 'faible' => 'Très pertinent',
            $affinity['level'] === 'défavorable' => 'Peu d’intérêt pour ta collection',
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
            'identity' => $sameName ? ['status' => 'à confirmer', 'note' => 'Même nom que '.implode(', ', $sameName).' : vérifiez l’expression exacte (âge, degré, édition, format).'] : ['status' => 'non vérifiée', 'note' => 'Expression non vérifiée : aucune recherche externe dans cette version.'],
            'dimensions' => [
                'affinite' => ['level' => $affinity['level'], 'confidence' => $profile['confidence']],
                'complementarite' => $redundant->isNotEmpty() ? 'risque de doublon' : ($goal === 'diversification' ? 'diversifie la collection' : 'sans doublon détecté'),
                'qualite' => 'Non documentée : aucune source externe consultée dans cette version.',
                'prix' => $price === null
                    ? 'Aucun prix : pas de verdict financier.'
                    : 'Prix indiqué '.number_format((float) $price, 2, '.', '’').' CHF, non vérifié (livraison, taxes et format inconnus) ; comparables suisses non recherchés : pas de conclusion sur le rapport qualité-prix.',
            ],
            'similar' => $similar->take(3)->values()->all(),
            'missing' => $missing,
        ];
    }

    /**
     * Similarité de deux profils (0 à 1), ou null si trop peu de données communes.
     *
     * @param  array{axes: array<string, int>, families: list<string>, category: ?string}  $a
     * @param  array{axes: array<string, int>, families: list<string>, category: ?string}  $b
     */
    public static function similarity(array $a, array $b): ?float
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
        $sum = array_sum(array_map(fn ($p) => $p[0] * $p[1], $parts));
        $w = array_sum(array_column($parts, 1));
        $sim = $sum / $w;
        if ($a['category'] && $b['category'] && $a['category'] !== $b['category']) {
            $sim *= 0.85; // une autre catégorie n'est pas un doublon, même à profil voisin
        }

        return round($sim, 2);
    }

    /** @return array{level: string, reasons: list<string>, against: list<string>} */
    private static function affinity(array $candidate, array $profile, Collection $close): array
    {
        $reasons = [];
        $against = [];
        $score = 0;
        $n = 0;
        foreach ($profile['axes'] as $row) {
            $v = $candidate['axes'][$row['key']] ?? null;
            if ($v === null || $row['trend'] === null) {
                continue;
            }
            $n++;
            $toLiked = abs($v - $row['liked_mean']);
            $toDisliked = abs($v - $row['disliked_mean']);
            if ($toLiked + 0.5 < $toDisliked) {
                $score++;
                $reasons[] = "{$row['label']} {$v}/5, comme vos références appréciées ({$row['liked_mean']}/5 en moyenne).";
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
                $reasons[] = "Famille {$f['label']} : appréciée (".implode(', ', array_slice($f['liked'], 0, 3)).').';
            } else {
                $score--;
                $against[] = "Famille {$f['label']} : moins appréciée (".implode(', ', array_slice($f['disliked'], 0, 3)).').';
            }
        }
        foreach ($close->filter(fn ($s) => $s['score'] !== null && $s['score'] >= TasteProfile::LIKED_MIN)->take(2) as $s) {
            $n++;
            $score++;
            $reasons[] = "Proche de {$s['name']} ({$s['score']}/100).";
        }
        $level = $n === 0 ? 'inconnue' : ($score > 0 ? 'favorable' : ($score < 0 ? 'défavorable' : 'mitigée'));

        return ['level' => $level, 'reasons' => $reasons, 'against' => $against];
    }

    private static function categoryWellRepresented(Collection $bottles, ?string $category): bool
    {
        if (! $category) {
            return true;
        }

        return $bottles->where('status', Bottle::STATUS_AVAILABLE)->filter(fn ($b) => $b->category?->slug === $category)->count() >= 3;
    }
}
