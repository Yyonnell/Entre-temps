<?php

namespace App\Merchant;

/** Degré, format et lot écrits dans un nom ou un titre. Une valeur ambiguë (deux degrés, deux formats) reste inconnue. */
final class OfferText
{
    public static function abv(string $text): ?float
    {
        preg_match_all('/(?<![\d.,])(\d{2}(?:[.,]\d{1,2})?)\s?(?:%|°)/u', $text, $m);
        $found = array_values(array_unique(array_filter(array_map(fn ($v) => (float) str_replace(',', '.', $v), $m[1]), fn ($v) => $v >= 10 && $v <= 85)));

        return count($found) === 1 ? $found[0] : null;
    }

    public static function volumeCl(string $text): ?int
    {
        preg_match_all('/(?<![\d.,])(\d{1,4}(?:[.,]\d{1,2})?)\s?(cl|ml|l|litres?)\b/iu', $text, $m, PREG_SET_ORDER);
        $found = array_map(function (array $x) {
            $n = (float) str_replace(',', '.', $x[1]);

            return (int) round(match (strtolower($x[2])) {
                'cl' => $n, 'ml' => $n / 10, default => $n * 100
            });
        }, $m);
        $found = array_values(array_unique(array_filter($found, fn ($v) => $v >= 3 && $v <= 500)));

        return count($found) === 1 ? $found[0] : null;
    }

    public static function isBundle(string $text): bool
    {
        return preg_match('/\b(?:lot|set|pack|coffret|carton)\b|(?<![\d.,])(?:[2-9]|1\d|2[0-4])\s?[x×]\s?(?=\d|[a-z])|\b[x×]\s?(?:[2-9]|1\d|2[0-4])\b/iu', $text) === 1;
    }
}
