<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicBottleResource;
use App\Models\Bottle;
use App\Models\Setting;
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

        $with = ['category', 'tags', 'aromaFamilies', 'axisValues.axis', 'media'];
        if ($visibility['scores'] || $visibility['comments']) {
            $with[] = 'ownerRatings';
        }

        $bottles = Bottle::query()->onCard()->with($with)->orderBy('name')->get();

        return response()->json([
            'bottles' => $bottles->map(fn (Bottle $b) => (new PublicBottleResource($b, $visibility))->toArray($request))->values(),
        ]);
    }
}
