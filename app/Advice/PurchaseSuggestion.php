<?php

namespace App\Advice;

use App\Models\AromaFamily;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\PurchaseIdea;

/**
 * Mon sommelier › Conseils d'achat › « Demander une suggestion » (mandat ergonomie du 27.12).
 *
 * Socle LOCAL, sans IA ni recherche externe : à partir des critères libres, de la catégorie et du budget,
 * propose des pistes tirées du profil de l'hôte (ce qu'il apprécie, ce qu'il apprécie moins), ses
 * références appréciées comme repères et les envies déjà notées qui correspondent. Aucune bouteille
 * extérieure n'est inventée ; des références précises viennent du moteur réel, à la demande (LiveAdvice::suggest,
 * décision 0071).
 */
final class PurchaseSuggestion
{
    /** « Selon mes goûts » par défaut ; « Découvrir autre chose » s'en écarte volontairement (décision 0074). */
    public const APPROACHES = ['gouts', 'decouvrir'];

    /** En dessous, un type ou une famille est peu présent dans la collection. */
    private const RARE = 2;

    /** @param  array{request?: ?string, category?: ?string, budget_chf?: float|int|string|null, approche?: ?string}  $data */
    public static function suggest(array $data): array
    {
        // Type cité dans la demande (« Rhum rare ») : repris si aucune catégorie n'est choisie.
        $slugs = isset($data['category']) ? [$data['category']] : array_column(OfferIdentity::wanted((string) ($data['request'] ?? '')), 'slug');
        // Plusieurs types cités : chacun selon ses propres évaluations, jamais selon celles d'un autre (décision 0083).
        $advices = array_map(TasteProfile::forAdvice(...), $slugs === [] ? [null] : $slugs);
        $several = count($advices) > 1;
        $budget = isset($data['budget_chf']) ? (float) $data['budget_chf'] : null;

        $tracks = [];
        foreach ($advices as $a) {
            // Le profil global n'est repris qu'une fois, même si deux types manquent d'évaluations.
            $tracks[$a['scope']] ??= self::tracks($a['profile'], $several ? ($a['scope'] === 'global' ? 'Tous types : ' : $a['scope'].' : ') : '');
        }
        $merge = fn (int $side) => array_merge(...array_map(fn ($t) => array_slice($t[$side], 0, $several ? 3 : 6), array_values($tracks)));
        [$seek, $avoid] = [$merge(0), $merge(1)];

        $explore = ($data['approche'] ?? null) === 'decouvrir';
        if ($explore) {
            // Ce qui plaît déjà n'est pas une découverte ; ce qui plaît moins reste à éviter.
            $seek = self::unexploredIn(Category::query()->whereIn('slug', $slugs)->orderBy('sort_order')->get()->all());
        }

        $wishes = PurchaseIdea::query()->where('status', 'envie')->latest('updated_at')->limit(50)->get()
            ->filter(function (PurchaseIdea $i) use ($slugs, $budget) {
                $c = $i->criteria ?? [];
                if ($slugs !== [] && ($c['category'] ?? null) && ! in_array($c['category'], $slugs, true)) {
                    return false;
                }

                return $budget === null || ! isset($c['price_chf']) || (float) $c['price_chf'] <= $budget;
            })
            ->take(5)
            ->map(fn (PurchaseIdea $i) => ['id' => $i->uuid, 'name' => $i->name, 'price_chf' => isset($i->criteria['price_chf']) ? (float) $i->criteria['price_chf'] : null])
            ->values()->all();

        return [
            'approach' => $explore ? 'decouvrir' : 'gouts',
            'request' => trim((string) ($data['request'] ?? '')),
            'budget_chf' => $budget,
            'scope' => implode(', ', array_keys($tracks)),
            'basis_note' => $explore ? 'D’après ce qui est peu présent dans votre collection disponible.' : implode(' ', array_unique(array_column($advices, 'note'))),
            'confidence' => collect(['faible', 'moyenne', 'élevée'])->first(fn (string $c) => in_array($c, array_column(array_column($advices, 'profile'), 'confidence'), true)),
            'seek' => array_values(array_slice($seek, 0, $several ? 9 : 6)),
            'avoid' => array_values(array_slice($avoid, 0, $several ? 9 : 6)),
            'references' => $explore ? [] : array_map(fn ($e) => ['id' => $e['id'], 'name' => $e['name'], 'score' => $e['score']], array_slice(array_values(array_column(array_merge(...array_map(fn ($a) => array_slice($a['profile']['liked'], 0, $several ? 1 : null), $advices)), null, 'name')), 0, 3)),
            'wishes' => $wishes,
            'category' => $several ? null : ($slugs[0] ?? null),
            'limits' => ''.($explore ? 'Pistes à explorer, calculées à partir de votre collection' : 'Pistes de goût, calculées à partir de vos évaluations').' : ce ne sont pas des bouteilles, et aucun prix n’est inventé.'
                .(trim((string) ($data['request'] ?? '')) === '' ? '' : ' Sans IA, seul le type de spiritueux est compris dans votre demande ; le reste (« rare », une occasion…) n’est pas pris en compte.'),
        ];
    }

    /** @return array{0: list<string>, 1: list<string>} goûts à rechercher et à éviter d'un profil */
    private static function tracks(array $p, string $prefix): array
    {
        $seek = [];
        $avoid = [];
        foreach ($p['axes'] as $a) {
            if ($a['trend'] === 'plutôt marqué') {
                $seek[] = $prefix."{$a['label']} présent (".self::mean($a['liked_mean']).' dans vos appréciées)';
            } elseif ($a['trend'] === 'plutôt discret') {
                $avoid[] = $prefix."{$a['label']} marqué (".self::mean($a['disliked_mean']).' dans vos moins appréciées)';
            }
        }
        foreach ($p['families'] as $f) {
            if ($f['tendency'] === 'appréciée') {
                $seek[] = $prefix."famille {$f['label']} (".implode(', ', array_slice(array_unique($f['liked']), 0, 3)).')';
            } elseif ($f['tendency'] === 'moins appréciée') {
                $avoid[] = $prefix."famille {$f['label']} (".implode(', ', array_slice(array_unique($f['disliked']), 0, 3)).')';
            }
        }
        foreach ($p['signals'] ?? [] as $s) {
            if ($s['trend']) {
                ${$s['side'] === 'liked' ? 'seek' : 'avoid'}[] = $prefix."{$s['label']} ({$s['count']} bouteille(s))";
            }
        }

        return [$seek, $avoid];
    }

    /**
     * @param  list<Category>  $types  aucun : toute la collection
     * @return list<string>
     */
    public static function unexploredIn(array $types): array
    {
        return $types === [] ? self::unexplored() : array_merge(...array_map(fn (Category $c) => self::unexplored($c, count($types) > 1 ? 3 : 6), $types));
    }

    /**
     * Styles peu présents dans la collection disponible, sans ceux que l'hôte apprécie moins : types (ou sous-types du type
     * choisi), puis familles aromatiques. Fonctionne sans aucune évaluation.
     *
     * @return list<string>
     */
    public static function unexplored(?Category $category = null, int $max = 6): array
    {
        $root = $category?->parent_id ? Category::query()->find($category->parent_id) : $category;
        $bottles = Bottle::query()->whereNull('draft_source')->where('status', Bottle::STATUS_AVAILABLE)
            ->when($root, fn ($q) => $q->where(fn ($q) => $q->where('category_id', $root->id)->orWhereIn('category_id', Category::query()->where('parent_id', $root->id)->pluck('id'))))
            ->with(['category:id,parent_id', 'aromaFamilies:id,key'])->get();
        $count = fn (int $n) => $n === 0 ? 'aucune bouteille chez vous' : $n.' bouteille'.($n > 1 ? 's' : '').' seulement';
        $types = Category::query()->where('parent_id', $root?->id)->orderBy('sort_order')->get(['id', 'name', 'parent_id'])
            ->map(fn (Category $c) => [$c->name, $bottles->filter(fn (Bottle $b) => $b->category_id === $c->id || $b->subcategory_id === $c->id || $b->category?->parent_id === $c->id)->count()])
            ->filter(fn ($t) => $t[1] <= self::RARE)->sortBy(fn ($t) => $t[1])->take(3)->map(fn ($t) => "{$t[0]} ({$count($t[1])})");
        $disliked = array_column(array_filter(TasteProfile::forAdvice($root?->slug)['profile']['families'], fn ($f) => $f['tendency'] === 'moins appréciée'), 'key');
        $families = AromaFamily::query()->whereNotIn('key', $disliked)->orderBy('sort_order')->get(['id', 'key', 'label'])
            ->map(fn (AromaFamily $f) => [$f->label, $bottles->filter(fn (Bottle $b) => $b->aromaFamilies->contains('id', $f->id))->count()])
            ->filter(fn ($f) => $f[1] <= self::RARE)->sortBy(fn ($f) => $f[1])->take(3)->map(fn ($f) => "Famille {$f[0]} ({$count($f[1])})");

        return $types->concat($families)->take($max)->values()->all();
    }

    private static function mean(?float $v): string
    {
        return $v === null ? 'moyenne inconnue' : "{$v}/5";
    }
}
