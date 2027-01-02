<?php

namespace App\Tasting;

use App\Http\Resources\PublicBottleResource;
use App\Models\AromaFamily;
use App\Models\Bottle;
use Illuminate\Http\Request;

/**
 * Bouteille en cours (décision 0069) : extrait de la projection publique de la carte, sans l'avis des hôtes, les notes
 * externes ni les sources. L'appelant ne la demande que pour un verre dévoilé ; un champ absent d'ici n'est pas transmis.
 */
final class TastingSheet
{
    private const FIELDS = [
        'name', 'category', 'subcategory', 'country', 'region', 'abv', 'photo', 'nose', 'palate', 'finish',
        'producer', 'distillery', 'bottler', 'age', 'vintage', 'cask', 'edition', 'description', 'story', 'storyTitle',
    ];

    /** Relations lues par la projection, à charger d'avance pour une liste. */
    public const WITH = ['category', 'subcategory', 'tags', 'aromaFamilies', 'axisValues.axis', 'media', 'fieldProvenance', 'sources', 'externalRatings.source'];

    /** @return array<string, mixed> */
    public static function of(Bottle $bottle): array
    {
        $public = (new PublicBottleResource($bottle))->toArray(new Request);
        $labels = $bottle->aromaFamilies->mapWithKeys(fn (AromaFamily $f) => [$f->key => $f->label]);

        return array_intersect_key($public, array_flip(self::FIELDS)) + [
            'signature' => array_map(fn (array $s) => ['family' => $s['family'], 'label' => $labels[$s['family']], 'descriptors' => $s['descriptors']], $public['signature']),
        ];
    }
}
