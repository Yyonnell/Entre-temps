<?php

namespace App\Import;

use App\Models\Category;
use App\Support\CategoryFields;
use Locale;

/** Correspondances ETIF → modèle de l'application (codes français du format → valeurs internes). */
final class EtifMapper
{
    public const SOURCE_TYPES = [
        'officielle' => 'official', 'specialisee' => 'specialist', 'marchand' => 'merchant', 'base_de_donnees' => 'database',
        'etiquette' => 'label', 'lionel' => 'owner', 'autre' => 'other',
    ];

    public const CONFIDENCE = ['haute' => 'high', 'moyenne' => 'medium', 'faible' => 'low'];

    public const PRECISION = ['jour' => 'day', 'mois' => 'month', 'annee' => 'year'];

    public const REPURCHASE = ['oui' => 'yes', 'peut_etre' => 'maybe', 'non' => 'no'];

    public const DETAIL_20 = ['nez' => 'nose', 'bouche' => 'palate', 'finale' => 'finish', 'equilibre' => 'balance', 'plaisir' => 'pleasure'];

    public const MEDIA_ORIGIN = ['photo_lionel' => 'owner_photo', 'source_externe' => 'external', 'derive' => 'derived'];

    public const PROCESSING = [
        'segmentation_composite' => 'segmentation_composite', 'generative_edit' => 'generative_edit',
        'retouche_manuelle' => 'manual_retouch', 'aucun' => 'none',
    ];

    public const BOTTLER_TYPE = ['officiel' => 'official', 'independant' => 'independent', 'inconnu' => 'unknown'];

    /** Champs de `bottles` qu'un import peut écrire (statut et publication exclus : décidés par Lionel). */
    public const BOTTLE_FIELDS = [
        'name', 'brand', 'expression', 'producer', 'distillery', 'bottler', 'bottler_type', 'country', 'country_code', 'region',
        'abv', 'age_years', 'age_statement', 'vintage', 'bottled_year', 'edition', 'batch', 'cask', 'volume_ml', 'barcode',
        'description', 'character', 'nose', 'palate', 'finish', 'story_title', 'story_text', 'type_details', 'subcategory_id',
    ];

    /**
     * Attributs de bouteille issus d'une fiche (sans statut ni publication).
     *
     * @param  array<string, mixed>  $rec
     * @return array<string, mixed>
     */
    public static function bottleAttributes(array $rec): array
    {
        $i = $rec['identity'];
        $t = $rec['tasting'] ?? [];
        $category = Category::query()->where('slug', $i['category'])->whereNull('parent_id')->first();
        $sub = null;
        if ($category && isset($i['subcategory'])) {
            $sub = Category::query()->where('parent_id', $category->id)
                ->get()->first(fn (Category $c) => EtifValidator::normalize($c->name) === EtifValidator::normalize($i['subcategory']));
        }
        $code = $i['country_code'] ?? null;

        return [
            'category_id' => $category?->id,
            'subcategory_id' => $sub?->id,
            'name' => $i['name'],
            'brand' => $i['brand'] ?? null,
            'expression' => $i['expression'] ?? null,
            'producer' => $i['producer'] ?? null,
            'distillery' => $i['distillery'] ?? null,
            'bottler' => $i['bottler'] ?? null,
            'bottler_type' => isset($i['bottler_type']) ? self::BOTTLER_TYPE[$i['bottler_type']] : null,
            'country_code' => $code,
            'country' => $code ? (Locale::getDisplayRegion('-'.$code, 'fr') ?: null) : null,
            'region' => $i['region'] ?? null,
            'abv' => $i['abv'] ?? null,
            'age_years' => $i['age_years'] ?? null,
            'age_statement' => $i['age_statement'] ?? null,
            'vintage' => $i['vintage'] ?? null,
            'bottled_year' => $i['bottled_year'] ?? null,
            'edition' => $i['edition'] ?? null,
            'batch' => $i['batch'] ?? null,
            'cask' => $i['cask'] ?? null,
            'volume_ml' => $i['volume_ml'] ?? null,
            'barcode' => $rec['identification']['barcode'] ?? null,
            'description' => $t['description'] ?? null,
            'character' => $t['character'] ?? null,
            'nose' => $t['nose'] ?? null,
            'palate' => $t['palate'] ?? null,
            'finish' => $t['finish'] ?? null,
            'story_title' => $rec['story']['title'] ?? null,
            'story_text' => $rec['story']['text'] ?? null,
            'type_details' => CategoryFields::sanitize($i['category'], $i['type_details'] ?? []) ?: null,
        ];
    }

    /**
     * Évaluation privée ETIF → colonnes `owner_ratings` (qualité-prix 1-5 convertie ×2).
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    public static function rating(array $r): array
    {
        $detail = null;
        if (! empty($r['detail_20'])) {
            foreach (self::DETAIL_20 as $fr => $en) {
                if (isset($r['detail_20'][$fr])) {
                    $detail[$en] = (float) $r['detail_20'][$fr];
                }
            }
        }
        $score = $r['score_100'] ?? ($detail && count($detail) === 5 ? (int) round(array_sum($detail)) : null);

        return [
            'rated_on' => $r['rated_on'],
            'score_100' => $score,
            'detail_20' => $detail,
            'value_for_money' => $r['value_for_money_10'] ?? (isset($r['value_for_money']) ? $r['value_for_money'] * 2 : null),
            'comment' => $r['comment'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    public static function acquisition(array $a): array
    {
        return [
            'acquired_on' => $a['acquired_on'] ?? null,
            'acquired_on_precision' => isset($a['acquired_on_precision']) ? self::PRECISION[$a['acquired_on_precision']] : null,
            'price_chf' => $a['price_chf'] ?? null,
            'supplier' => $a['supplier'] ?? null,
            'comment' => $a['comment'] ?? null,
        ];
    }
}
