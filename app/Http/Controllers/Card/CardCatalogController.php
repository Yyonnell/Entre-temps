<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicBottleResource;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Setting;
use App\Models\TagSynonym;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CardCatalogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $visibility = [
            'scores' => Setting::bool('show_owner_scores'),
            'comments' => Setting::bool('show_owner_comments'),
        ];

        $with = [
            'category', 'subcategory', 'tags', 'aromaFamilies', 'axisValues.axis', 'media',
            'fieldProvenance', 'sources', 'externalRatings.source',
        ];
        if ($visibility['scores'] || $visibility['comments']) {
            $with[] = 'ownerRatings';
        }

        $bottles = Bottle::query()->onCard()->with($with)->orderBy('name')->get();

        // Données de référence publiques : seulement les catégories présentes sur la carte.
        $present = $bottles->pluck('category_id')->unique();

        return response()->json([
            'bottles' => $bottles->map(fn (Bottle $b) => (new PublicBottleResource($b, $visibility))->toArray($request))->values(),
            'categories' => Category::query()->whereIn('id', $present)->orderBy('sort_order')->get(['slug', 'name'])
                ->map(fn (Category $c) => ['key' => $c->slug, 'label' => $c->name])->values(),
            'axes' => Axis::query()->orderBy('sort_order')->get(['key', 'label']),
            'families' => AromaFamily::query()->orderBy('sort_order')->get(['key', 'label']),
            // Synonymes des mots-clés utilisés sur la carte (recherche locale).
            'synonyms' => TagSynonym::query()->with('tag:id,label')
                ->whereHas('tag.bottles', fn ($q) => $q->whereIn('bottles.id', $bottles->pluck('id')))
                ->get()->map(fn (TagSynonym $s) => ['term' => $s->term, 'tag' => $s->tag->label])->values(),
        ]);
    }
}
