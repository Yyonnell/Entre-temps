<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\PurchaseAnalysis;
use App\Advice\PurchaseSuggestion;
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
        return DB::table('taste_feedback')->where('host_id', CurrentHost::get()->id)->orderBy('id')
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
            'conclusion' => ['required', 'string', 'max:120', 'regex:/^(axe|famille|signal):[a-z0-9_-]+$/'],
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

    /** « Demander une suggestion » : pistes locales tirées du profil, sans IA (PurchaseSuggestion). */
    public function suggest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'request' => ['nullable', 'string', 'max:500'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'budget_chf' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        return response()->json(['suggestion' => PurchaseSuggestion::suggest($data)]);
    }

    public function analyse(Request $request): JsonResponse
    {
        $axes = Axis::query()->pluck('key')->all();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'axes' => ['nullable', 'array'],
            'axes.*' => ['nullable', 'integer', 'between:0,5'],
            'families' => ['nullable', 'array', 'max:12'],
            'families.*' => ['string', Rule::exists('aroma_families', 'key')],
            'price_chf' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);
        if ($unknown = array_diff(array_keys($data['axes'] ?? []), $axes)) {
            return response()->json(['message' => 'Axe inconnu : '.implode(', ', $unknown), 'errors' => ['axes' => ['Axe inconnu.']]], 422);
        }

        return response()->json(['analysis' => PurchaseAnalysis::analyse($data)]);
    }
}
