<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\Bottle;
use App\Quality\QualityReport;
use Illuminate\Http\JsonResponse;

/** Contrôle qualité des fiches (décision 0032) : rapport déterministe, en lecture seule. */
class QualityController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(QualityReport::build());
    }

    /** Contrôle d'une fiche, affiché dans sa partie privée (lot 5d). */
    public function bottle(Bottle $bottle): JsonResponse
    {
        return response()->json(['quality' => QualityReport::forBottle($bottle)]);
    }
}
