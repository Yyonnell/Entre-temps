<?php

namespace App\Http\Resources;

use App\Models\Bottle;
use App\Models\Media;
use App\Models\OwnerRating;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Projection publique d'une référence pour la carte des invités.
 *
 * LISTE BLANCHE : seuls les champs ci-dessous quittent le serveur. Tout nouveau
 * champ est privé tant qu'il n'est pas ajouté ici explicitement, avec son test.
 * Prix, achats, fournisseurs et commentaires privés n'y figurent jamais.
 *
 * @mixin Bottle
 */
class PublicBottleResource extends JsonResource
{
    /** @param  array{scores: bool, comments: bool}  $ownerVisibility */
    public function __construct(Bottle $bottle, private readonly array $ownerVisibility)
    {
        parent::__construct($bottle);
    }

    public function toArray(Request $request): array
    {
        /** @var Bottle $b */
        $b = $this->resource;

        $data = [
            'id' => $b->uuid,
            'name' => $b->name,
            'brand' => $b->brand,
            'expression' => $b->expression,
            'producer' => $b->producer,
            'distillery' => $b->distillery,
            'category' => $b->category?->name,
            'country' => $b->country,
            'region' => $b->region,
            'abv' => $b->abv !== null ? (float) $b->abv : null,
            'age' => $b->age_statement,
            'vintage' => $b->vintage,
            'edition' => $b->edition,
            'cask' => $b->cask,
            'description' => $b->description,
            'nose' => $b->nose,
            'palate' => $b->palate,
            'finish' => $b->finish,
            'story' => $b->story_validated_at ? $b->story_text : null,
            'tags' => $b->tags->pluck('label')->values(),
            'aromaFamilies' => $b->aromaFamilies->sortBy('sort_order')->pluck('key')->values(),
            'axes' => $b->axisValues
                ->filter(fn ($v) => $v->value !== null)
                ->mapWithKeys(fn ($v) => [$v->axis->key => ['value' => $v->value, 'certainty' => $v->certainty]]),
            'photo' => $this->photo($b),
        ];

        if ($this->ownerVisibility['scores'] || $this->ownerVisibility['comments']) {
            /** @var OwnerRating|null $rating */
            $rating = $b->ownerRatings->sortByDesc('rated_on')->first();
            $data['owner'] = [
                'score' => $this->ownerVisibility['scores'] ? $rating?->score_100 : null,
                'comment' => $this->ownerVisibility['comments'] ? $rating?->comment : null,
            ];
        }

        return $data;
    }

    /** @return array{thumb: string|null, detail: string|null} */
    private function photo(Bottle $b): array
    {
        $visible = $b->media->where('kind', 'harmonized')->where('guest_visible', true);
        $url = fn (?Media $m) => $m ? route('media.show', $m) : null;

        return [
            'thumb' => $url($visible->firstWhere('variant', 'thumb')),
            'detail' => $url($visible->firstWhere('variant', 'detail')),
        ];
    }
}
