<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\BudgetCheck;
use App\Advice\OfferIdentity;
use App\Advice\PriceEvidence;
use App\Http\Controllers\Controller;
use App\Merchant\MerchantImage;
use App\Merchant\OfferLink;
use App\Merchant\OfferUnreadable;
use App\Merchant\PageLink;
use App\Merchant\PageOffer;
use App\Merchant\PriceSearch;
use App\Merchant\QoqaOffer;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

/** Offre à analyser (décision 0071) : ce que dit le nom, ou la lecture d'un lien public (0074). Rien n'est écrit. */
class OfferController extends Controller
{
    public function name(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:200', 'not_regex:/^\s*(https?:|www\.)/i']]);

        return response()->json(OfferIdentity::describe(trim($data['name'])));
    }

    /** Prix relevés chez des marchands, sans IA, et place du prix de l'hôte parmi eux (décision 0085). */
    public function prices(Request $request, PriceSearch $search): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:200', 'not_regex:/https?:|www\./i'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'abv' => ['nullable', 'numeric', 'between:10,85'],
            'price_chf' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'price_volume_cl' => ['nullable', 'integer', 'between:3,500'],
            'url' => ['nullable', 'url:https', 'max:500'],
        ]);
        $type = empty($data['category']) ? null : Category::query()->where('slug', $data['category'])->value('name');
        $found = $search->find(trim($data['name']), $type, isset($data['abv']) ? (float) $data['abv'] : null, $data['url'] ?? null, again: true, volume: isset($data['price_volume_cl']) ? (int) $data['price_volume_cl'] : null);

        $found['offers'] = self::pictured($found['offers']);

        return response()->json(array_diff_key($found, ['offers' => 1])
            + PriceEvidence::summarize($found['offers'], isset($data['price_chf']) ? (float) $data['price_chf'] : null, isset($data['price_volume_cl']) ? (int) $data['price_volume_cl'] : null));
    }

    /** Prix vérifiés des bouteilles suggérées, face au budget de l'hôte (décision 0085). */
    public function budget(Request $request, BudgetCheck $check): JsonResponse
    {
        $data = $request->validate([
            'names' => ['required', 'array', 'min:1', 'max:'.BudgetCheck::MAX],
            'names.*' => ['string', 'min:3', 'max:200', 'not_regex:/https?:|www\./i'],
            'budget_chf' => ['present', 'nullable', 'numeric', 'gt:0', 'max:100000'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
        ]);

        $r = $check->check($data['names'], isset($data['budget_chf']) ? (float) $data['budget_chf'] : null, empty($data['category']) ? null : Category::query()->where('slug', $data['category'])->first());
        foreach (['within', 'over'] as $side) {
            $r[$side] = array_map(fn (array $row) => ['offer' => self::pictured([$row['offer']])[0]] + $row, $r[$side]);
        }

        return response()->json($r);
    }

    /**
     * L'adresse d'une photo ne quitte jamais le serveur : seul un jeton est rendu, si l'usage est ouvert.
     *
     * @param  list<array<string, mixed>>  $offers
     * @return list<array<string, mixed>>
     */
    private static function pictured(array $offers): array
    {
        return array_map(fn (array $o) => ['image' => MerchantImage::token($o['image'] ?? null)] + $o, $offers);
    }

    /** Photo de l'offre, pour l'hôte connecté seulement. */
    public function image(string $token, MerchantImage $images): Response
    {
        $bytes = $images->bytes($token);
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function link(Request $request, QoqaOffer $qoqa, PageOffer $page): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:2000']]);
        try {
            $offer = OfferLink::isQoqa($data['url']) ? $qoqa->read(OfferLink::parse($data['url'])) : $page->read($data['url']);

            return response()->json(['offer' => ['image' => MerchantImage::token($offer['image'] ?? null)] + $offer]);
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
