<?php

namespace App\Http\Controllers\Card;

use App\Hosts\CardHosts;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicBottleResource;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\TagSynonym;
use App\Models\TastingEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CardCatalogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $cardHosts = CardHosts::visible();

        $with = [
            'category', 'subcategory', 'tags', 'aromaFamilies', 'axisValues.axis', 'media',
            'fieldProvenance', 'sources', 'externalRatings.source',
        ];
        // Lot 8b-2 : seules les données des hôtes qui publient sont chargées.
        if (CardHosts::needsRatings($cardHosts)) {
            $with['ownerRatings'] = fn ($q) => $q->where('hidden_from_card', false)->where(function ($q) use ($cardHosts) {
                foreach ($cardHosts as $h) {
                    if ($h['scores'] || $h['comments']) {
                        $h['host']->is_owner ? $q->orWhereNull('host_id') : $q->orWhere('host_id', $h['host']->id);
                    }
                }
            });
        }
        if (CardHosts::needsFavorites($cardHosts)) {
            $with[] = 'ownerNote';
            $with[] = 'hostNotes';
        }

        $bottles = Bottle::query()->onCard()->with($with)->orderBy('name')->get();

        // Données de référence publiques : seulement les catégories présentes sur la carte.
        $present = $bottles->pluck('category_id')->unique();

        $equivalents = fn (string $kind) => TagSynonym::query()->with('tag:id,label')->where('kind', $kind)
            ->whereHas('tag.bottles', fn ($q) => $q->whereIn('bottles.id', $bottles->pluck('id')))
            ->get()->map(fn (TagSynonym $s) => ['term' => $s->term, 'tag' => $s->tag->label])->values();

        return response()->json([
            'bottles' => $bottles->map(fn (Bottle $b) => (new PublicBottleResource($b, $cardHosts))->toArray($request))->values(),
            'categories' => Category::query()->whereIn('id', $present)->orderBy('sort_order')->get(['slug', 'name'])
                ->map(fn (Category $c) => ['key' => $c->slug, 'label' => $c->name])->values(),
            'axes' => Axis::query()->orderBy('sort_order')->get(['key', 'label']),
            'families' => AromaFamily::query()->orderBy('sort_order')->get(['key', 'label']),
            // Équivalents des mots-clés utilisés sur la carte (lot 6d) : les vrais synonymes élargissent la recherche,
            // les associations aromatiques ne servent qu'aux suggestions de « Me conseiller ».
            'synonyms' => $equivalents(TagSynonym::SYNONYM),
            'associations' => $equivalents(TagSynonym::ASSOCIATION),
            // Lot 6e-2 : références d'une dégustation en cours écartées des suggestions de Me conseiller.
            // Une référence encore masquée (aveugle, révélation progressive) n'y figure pas : la liste ne
            // doit rien révéler de la sélection.
            'suggestion_exclusions' => self::suggestionExclusions(),
            // Une dégustation à l'aveugle en cours suspend « Me conseiller » (choix du 26.12, sans rien dévoiler).
            'advisor_paused' => self::advisorPaused(),
        ]);
    }

    /**
     * État léger de « Me conseiller » (revue ChatGPT après fusion de la PR 59) : revalidé à l'ouverture de
     * l'onglet et pendant son affichage, pour qu'une dégustation démarrée après l'ouverture de la carte suspende
     * aussitôt les suggestions. Aucune donnée de bouteille, seulement la pause et les exclusions.
     */
    public function advisorState(): JsonResponse
    {
        return response()->json([
            'advisor_paused' => self::advisorPaused(),
            'suggestion_exclusions' => self::suggestionExclusions(),
        ]);
    }

    public static function advisorPaused(): bool
    {
        if (! config('entretemps.guest.notebook')) {
            return false;
        }

        return TastingEvent::query()->where('status', 'en_cours')->where('exclude_from_suggestions', true)
            ->where('mode', '<>', TastingEvent::MODE_CLASSIC)
            ->whereHas('items', fn ($q) => $q->whereNull('revealed_at'))->exists();
    }

    /** @return list<string> */
    public static function suggestionExclusions(): array
    {
        // Revue ChatGPT de la PR 59 : livré désactivé avec Mon carnet, sans effet sur la carte.
        if (! config('entretemps.guest.notebook')) {
            return [];
        }
        $events = TastingEvent::query()->where('status', 'en_cours')->where('exclude_from_suggestions', true)
            ->with('items.bottle:id,uuid,status,published_at,draft_source')->get();

        return $events->flatMap(fn (TastingEvent $e) => $e->items->filter(fn ($i) => $e->isRevealed($i) && $i->bottle?->isOnCard())
            ->map(fn ($i) => $i->bottle->uuid))->unique()->sort()->values()->all();
    }
}
