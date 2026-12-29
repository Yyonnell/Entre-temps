<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\OfferIdentity;
use App\Http\Controllers\Controller;
use App\Merchant\OfferLink;
use App\Merchant\OfferUnreadable;
use App\Merchant\PageLink;
use App\Merchant\PageOffer;
use App\Merchant\QoqaOffer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Offre à analyser (décision 0071) : ce que dit le nom, ou la lecture d'un lien public (0074). Rien n'est écrit. */
class OfferController extends Controller
{
    public function name(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:200', 'not_regex:/^\s*(https?:|www\.)/i']]);

        return response()->json(OfferIdentity::describe(trim($data['name'])));
    }

    public function link(Request $request, QoqaOffer $qoqa, PageOffer $page): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:2000']]);
        try {
            return response()->json(['offer' => OfferLink::isQoqa($data['url']) ? $qoqa->read(OfferLink::parse($data['url'])) : $page->read($data['url'])]);
        } catch (OfferUnreadable $e) {
            $message = $e->getMessage();
        } catch (Throwable $e) {
            // Panne de lecture : journalisée sans l'adresse, et l'hôte continue par le nom.
            Log::error('Offre : lecture d’un lien en échec.', ['erreur' => $e::class, 'fichier' => basename($e->getFile()).':'.$e->getLine()]);
            $message = 'La lecture de cette page a échoué.';
        }

        // Réponse attendue, pas une panne : l'écran passe aussitôt à la saisie, avec le nom écrit dans l'adresse s'il y en a un.
        return response()->json(['offer' => null, 'message' => $message, 'guess' => PageLink::guess($data['url'])]);
    }
}
