<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\PurchaseAnalysis;
use App\Advice\TasteProfile;
use App\Http\Controllers\Controller;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        ]);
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
