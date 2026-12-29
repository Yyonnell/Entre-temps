<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\OfferIdentity;
use App\Http\Controllers\Controller;
use App\Merchant\OfferLink;
use App\Merchant\OfferUnreadable;
use App\Merchant\QoqaOffer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Offre à analyser (décision 0071) : ce que dit le nom, ou la lecture d'un lien marchand autorisé. Rien n'est écrit. */
class OfferController extends Controller
{
    public function name(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:200', 'not_regex:/^\s*(https?:|www\.)/i']]);

        return response()->json(OfferIdentity::describe(trim($data['name'])));
    }

    public function link(Request $request, QoqaOffer $qoqa): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:500']]);
        try {
            return response()->json(['offer' => $qoqa->read(OfferLink::parse($data['url']))]);
        } catch (OfferUnreadable $e) {
            // Réponse attendue, pas une panne : l'écran passe aussitôt à la saisie ou à une capture.
            return response()->json(['offer' => null, 'message' => $e->getMessage()]);
        }
    }
}
