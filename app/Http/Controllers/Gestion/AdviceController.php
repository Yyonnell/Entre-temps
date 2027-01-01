<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\OfferCriteria;
use App\Advice\PurchaseAnalysis;
use App\Advice\PurchaseSuggestion;
use App\Advice\SommelierReading;
use App\Advice\TasteProfile;
use App\Hosts\CurrentHost;
use App\Http\Controllers\Controller;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Conseils d'achat (lot 4, socle local) : profil explicable et analyse d'une référence. Administrateur seulement. */
class AdviceController extends Controller
{
    public function profile(): JsonResponse
    {
        return response()->json([
            'profile' => TasteProfile::build(),
            'by_category' => TasteProfile::byCategory(),
            'subcategory_min' => TasteProfile::SUBCATEGORY_MIN,
            'thresholds' => ['liked_min' => TasteProfile::LIKED_MIN, 'disliked_max' => TasteProfile::DISLIKED_MAX],
            'axes' => Axis::query()->orderBy('sort_order')->get(['key', 'label']),
            'families' => AromaFamily::query()->orderBy('label')->get(['key', 'label']),
            'categories' => Category::query()->orderBy('sort_order')->get(['slug', 'name']),
            'feedback' => self::feedback(),
        ]);
    }

    /** Retours de l'hôte connecté sur les conclusions de son profil (jamais ceux d'un autre hôte). */
    private static function feedback(): array
    {
        return DB::table('taste_feedback')->where('host_id', CurrentHost::get()->id)->whereIn('verdict', ['right', 'wrong'])->orderBy('id')
            ->get(['scope', 'conclusion', 'statement', 'verdict', 'comment', 'updated_at'])
            ->map(fn ($r) => (array) $r)->all();
    }

    /**
     * « Juste » ou « à corriger » sur une conclusion du profil (mandat du 27.12), par auteur. `verdict` nul
     * retire le retour. L'énoncé affiché est gardé tel quel : le futur moteur saura ce qui a été jugé.
     */
    public function saveFeedback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9-]+(\/[a-z0-9-]+)?$/'],
            'conclusion' => ['required', 'string', 'max:120', 'regex:/^(axe|famille|signal):[a-z0-9_-]+(:(liked|disliked))?$/'],
            'statement' => ['required', 'string', 'max:300'],
            'verdict' => ['nullable', Rule::in(['right', 'wrong'])],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);
        $host = CurrentHost::get()->id;
        $key = ['host_id' => $host, 'scope' => $data['scope'], 'conclusion' => $data['conclusion']];
        if ($data['verdict'] === null) {
            DB::table('taste_feedback')->where($key)->delete();
        } else {
            $values = [
                'statement' => $data['statement'], 'verdict' => $data['verdict'],
                'comment' => $data['verdict'] === 'wrong' ? ($data['comment'] ?? null) : null, 'updated_at' => now(),
            ];
            DB::table('taste_feedback')->where($key)->exists()
                ? DB::table('taste_feedback')->where($key)->update($values)
                : DB::table('taste_feedback')->insert([...$key, ...$values, 'created_at' => now()]);
        }

        return response()->json(['feedback' => self::feedback()]);
    }

    /**
     * Jauges de « Mes goûts » (décision 0098) : niveaux fixés par l'hôte connecté pour un profil (tous les spiritueux, un type
     * ou une sous-catégorie). L'envoi remplace tous les réglages de ce profil et d'aucun autre ; évaluations et moyennes intactes.
     */
    public function saveLevels(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9-]+(\/[a-z0-9-]+)?$/'],
            'levels' => ['present', 'array', 'max:40'],
            'levels.*' => [fn (string $name, mixed $v, \Closure $fail) => $v === 'ignore' || (is_int($v) && $v >= 1 && $v <= 5) ? null : $fail('Niveau de 1 à 5, ou « ignore ».')],
        ]);
        $axes = Axis::query()->pluck('label', 'key');
        abort_if(array_diff_key($data['levels'], $axes->all()) !== [], 422, 'Axe inconnu.');
        [$slug, $subSlug] = [...explode('/', $data['scope']), null];
        $category = $slug === 'global' ? null : Category::query()->whereNull('parent_id')->where('slug', $slug)->firstOrFail();
        if ($subSlug !== null) {
            abort_if($category === null, 422, 'Sous-catégorie sans catégorie.');
            Category::query()->where('parent_id', $category->id)->where('slug', $subSlug)->firstOrFail();
        }
        $host = CurrentHost::get()->id;
        DB::transaction(function () use ($host, $data, $axes) {
            DB::table('taste_feedback')->where('host_id', $host)->where('scope', $data['scope'])->whereIn('verdict', ['niveau', 'ignore'])->delete();
            foreach ($data['levels'] as $key => $level) {
                DB::table('taste_feedback')->insert([
                    'host_id' => $host, 'scope' => $data['scope'], 'conclusion' => "axe:{$key}:niveau", 'statement' => $axes[$key],
                    'verdict' => $level === 'ignore' ? 'ignore' : 'niveau', 'level' => $level === 'ignore' ? null : $level, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return $this->profile();
    }

    /** « Demander une suggestion » : pistes locales tirées du profil, sans IA (PurchaseSuggestion). */
    /**
     * Lot 9C (décision 0050) : lecture prudente du profil de l'hôte connecté, avec le contexte minimisé que
     * le moteur recevrait. Moteur simulé : rien n'est envoyé, rien n'est écrit.
     */
    public function reading(Request $request): JsonResponse
    {
        $data = $request->validate([
            'categorie' => ['nullable', 'string', 'max:80'],
            'sous_categorie' => ['nullable', 'string', 'max:80'],
        ]);
        $category = null;
        $sub = null;
        if (! empty($data['categorie'])) {
            $category = Category::query()->whereNull('parent_id')->where('slug', $data['categorie'])->first();
            abort_if(! $category, 404);
        }
        if (! empty($data['sous_categorie'])) {
            abort_if(! $category, 422, 'Sous-catégorie sans catégorie.');
            $sub = Category::query()->where('parent_id', $category->id)->where('slug', $data['sous_categorie'])->first();
            abort_if(! $sub, 404);
        }
        $context = SommelierReading::context($category, $sub);

        return response()->json(['context' => $context, 'reading' => SommelierReading::read($context)]);
    }

    public function suggest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'request' => ['nullable', 'string', 'max:500'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'budget_chf' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'approche' => ['nullable', Rule::in(PurchaseSuggestion::APPROACHES)],
        ]);

        return response()->json(['suggestion' => PurchaseSuggestion::suggest($data)]);
    }

    public function analyse(Request $request): JsonResponse
    {
        return response()->json(['analysis' => PurchaseAnalysis::analyse(OfferCriteria::from($request))]);
    }
}
