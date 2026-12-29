<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\LiveAdvice;
use App\Advice\SommelierReading;
use App\Ai\AiUsage;
use App\Ai\Live\LiveEngine;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\PurchaseIdea;
use App\Models\TastingEvent;
use App\Tasting\GroupTaste;
use App\Tasting\LiveRoute;
use App\Tasting\RouteSuggester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Appels directs du moteur réel, à la demande de l'hôte (décision 0065). Chaque réponse est affichée puis oubliée :
 * rien n'est écrit dans la collection. Hors du verrou des écritures, que LiveEngine prend le temps de réserver le coût.
 */
class LiveAiController extends Controller
{
    /** Boutons proposés seulement si un appel est possible ; sinon, le motif et où le régler (décision 0070). */
    public function status(LiveEngine $engine): JsonResponse
    {
        $state = $engine->state();

        return response()->json(['active' => $state->available()] + $state->toArray(AiUsage::SOMMELIER));
    }

    public function reading(Request $request, LiveAdvice $advice): JsonResponse
    {
        $data = $request->validate([
            'categorie' => ['nullable', 'required_with:sous_categorie', 'string', 'max:80'],
            'sous_categorie' => ['nullable', 'string', 'max:80'],
        ]);
        $category = empty($data['categorie']) ? null : Category::query()->whereNull('parent_id')->where('slug', $data['categorie'])->firstOrFail();
        $sub = empty($data['sous_categorie']) ? null : Category::query()->where('parent_id', $category?->id)->where('slug', $data['sous_categorie'])->firstOrFail();
        $context = SommelierReading::context($category, $sub);

        return response()->json(['context' => $context, 'reading' => $advice->onProfile($context)]);
    }

    public function offer(string $idea, LiveAdvice $advice): JsonResponse
    {
        return response()->json($advice->onOffer(PurchaseIdea::query()->where('uuid', $idea)->firstOrFail()));
    }

    public function route(Request $request, TastingEvent $event, LiveRoute $route): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['nullable', 'integer', 'between:'.RouteSuggester::MIN.','.RouteSuggester::MAX],
            'categorie' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'profils' => ['nullable', 'boolean'],
        ]);

        return response()->json($route->suggest($event, (int) ($data['nombre'] ?? 5), $data['categorie'] ?? null, ($data['profils'] ?? false) ? GroupTaste::of($event) : null));
    }
}
