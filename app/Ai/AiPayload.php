<?php

namespace App\Ai;

use App\Models\Bottle;

/**
 * Ce qu'un moteur IA peut lire d'une fiche (décision 0017, D6) : liste blanche des champs
 * descriptifs. Jamais : invités, prix d'achat, acquisitions, notes ni évaluations personnelles,
 * prix de marché, statut de publication.
 */
final class AiPayload
{
    public const FIELDS = [
        'name', 'brand', 'expression', 'producer', 'distillery', 'bottler', 'bottler_type', 'country', 'country_code',
        'region', 'abv', 'age_years', 'age_statement', 'vintage', 'bottled_year', 'edition', 'batch', 'cask', 'volume_ml',
        'character', 'description', 'nose', 'palate', 'finish', 'barcode',
    ];

    /** Champs qu'un moteur peut proposer, avec leur longueur maximale (textes) ou leur type. */
    public const PROPOSABLE = [
        'name' => 200, 'brand' => 120, 'expression' => 200, 'producer' => 200, 'distillery' => 200, 'bottler' => 200,
        'country' => 80, 'region' => 120, 'age_statement' => 80, 'edition' => 200, 'batch' => 120, 'cask' => 200,
        'character' => 300, 'description' => 3000, 'nose' => 2000, 'palate' => 2000, 'finish' => 2000,
        'abv' => 'number', 'age_years' => 'integer', 'vintage' => 'integer', 'bottled_year' => 'integer', 'volume_ml' => 'integer',
    ];

    /** @return array<string, mixed> */
    public static function bottle(Bottle $bottle): array
    {
        $out = ['uuid' => $bottle->uuid, 'category' => $bottle->category?->slug];
        foreach (self::FIELDS as $f) {
            $out[$f] = $bottle->getAttribute($f);
        }

        return $out;
    }
}
