<?php

namespace App\Advice;

/**
 * Signaux d'appréciation de l'évaluation rapide (mandat du 27.12, lot 7b), en liste fermée. Ils sont
 * privés (jamais exposés à la carte) et exploités localement par le profil et les conseils d'achat.
 *
 * Un signal est une impression de Lionel. Ce n'est pas une donnée de la fiche : « fruité » apprécié n'est
 * pas « fruité » présent. Une absence de signal n'est jamais un rejet.
 */
final class TastingSignals
{
    public const POSITIVE = [
        'fruite' => 'Fruité', 'boise' => 'Boisé', 'vanille' => 'Vanillé', 'epice' => 'Épicé', 'gourmand' => 'Gourmand',
        'fume' => 'Fumé', 'complexite' => 'Complexité', 'douceur' => 'Douceur', 'intensite' => 'Intensité',
        'equilibre' => 'Équilibre', 'longueur' => 'Longueur en bouche',
    ];

    public const NEGATIVE = [
        'trop_sucre' => 'Trop sucré', 'trop_boise' => 'Trop boisé', 'trop_puissant' => 'Trop puissant', 'trop_amer' => 'Trop amer',
        'trop_fume' => 'Trop fumé', 'trop_sec' => 'Trop sec', 'trop_epice' => 'Trop épicé', 'manque_caractere' => 'Manque de caractère',
        'manque_complexite' => 'Manque de complexité', 'finale_courte' => 'Finale trop courte',
    ];

    /**
     * Lien prudent avec les axes de la fiche, pour les conseils : [axe, sens]. « plus » : l'impression
     * porte sur un axe marqué ; « moins » : sur un axe discret. Les signaux sans axe ne servent qu'au profil.
     */
    public const AXES = [
        'fruite' => ['fruite', 'plus'], 'boise' => ['boise', 'plus'], 'epice' => ['epices', 'plus'], 'fume' => ['fume', 'plus'],
        'complexite' => ['complexite', 'plus'], 'douceur' => ['douceur', 'plus'], 'intensite' => ['intensite', 'plus'],
        'trop_sucre' => ['douceur', 'plus'], 'trop_boise' => ['boise', 'plus'], 'trop_puissant' => ['intensite', 'plus'],
        'trop_fume' => ['fume', 'plus'], 'trop_epice' => ['epices', 'plus'], 'trop_sec' => ['douceur', 'moins'],
        'manque_caractere' => ['intensite', 'moins'], 'manque_complexite' => ['complexite', 'moins'],
    ];

    /** Nombre d'évaluations à partir duquel un signal devient une tendance (pas de déduction sur un cas isolé). */
    public const TREND_MIN = 2;

    public static function label(string $key): string
    {
        return self::POSITIVE[$key] ?? self::NEGATIVE[$key] ?? $key;
    }

    /** @return array{positive: list<array{key: string, label: string}>, negative: list<array{key: string, label: string}>} */
    public static function catalogue(): array
    {
        $list = fn (array $l) => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v], array_keys($l), $l);

        return ['positive' => $list(self::POSITIVE), 'negative' => $list(self::NEGATIVE)];
    }
}
