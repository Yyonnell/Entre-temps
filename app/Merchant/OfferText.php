<?php

namespace App\Merchant;

use App\Support\DuplicateFinder;

/** Degré, format et lot écrits dans un nom ou un titre. Une valeur ambiguë (deux degrés, deux formats) reste inconnue. */
final class OfferText
{
    private const COUNT = '/\b(?:lot|set|pack|carton|caisse|kiste|karton)\s?(?:de|of|von|à)?\s?(\d{1,2})\b(?:\s?(?:bouteilles?|bottles?|flaschen?))?|(?<![\d.,])(\d{1,2})\s?(?:bouteilles?|bottles?|flaschen?|btl\.?)(?![\p{L}\d])|(?<![\d.,])(\d{1,2})\s?[x×]\s?(?=\d{2,3}\s?(?:cl|ml)|bouteilles?|bottles?|flaschen?)|\b[x×]\s?(\d{1,2})\b(?!\s?(?:cl|ml|%))|(?<![\d.,])(\d{1,2})er\b/iu';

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

    /** Nombre de bouteilles écrit dans un libellé : « 1 bouteille », « 3 x 70 cl », « lot de 6 », « 6er ». Absent ou ambigu : inconnu. */
    public static function quantity(string $text): ?int
    {
        preg_match_all(self::COUNT, $text, $m, PREG_SET_ORDER);
        $found = array_values(array_unique(array_map(fn (array $x) => (int) implode('', array_slice($x, 1)), $m)));

        return count($found) === 1 && $found[0] >= 1 && $found[0] <= 24 ? $found[0] : null;
    }

    /** Le même libellé sans son conditionnement : ce qui reste nomme la bouteille ou son édition. */
    public static function bare(string $text): string
    {
        $text = (string) preg_replace([self::COUNT, '/\(\s*\)|\[\s*\]/u', '/\s{2,}/u'], [' ', ' ', ' '], $text);

        return trim((string) preg_replace('/^(?:[\s·|–—,:;\/-]+|(?:de|of|von|à)\s+|(?:karton|carton|caisse|pack)\b\s*)+|[\s·|–—,:;\/-]+$/iu', '', $text));
    }

    /** Lot attesté de bouteilles identiques : une quantité écrite, sans aucun mot ni signe d'un contenu mêlé. Le doute vaut non. */
    public static function identical(string $text): bool
    {
        return (self::quantity($text) ?? 0) > 1 && ! self::mixed($text)
            && preg_match('/\b(?:box|verres?|glas|gläser|glass(?:es)?|mix|découvertes?|discovery|entdeck\w*|dégustation|tasting|probier\w*|sélections?|selection|collections?|trio|duo|au choix|et|und|and)\b|\s[+&\/]\s/iu', $text) !== 1;
    }

    /** Coffret ou assortiment annoncé, dans le nom ou la présentation. */
    public static function mixed(string $text): bool
    {
        return preg_match('/\b(?:coffrets?|geschenk\w*|gift|assorti\w*|mixtes?|mixed|panach\w*|variety|différente?s|verschiedene\w*)\b/iu', $text) === 1;
    }

    /** Format d'une seule bouteille d'un lot. « 2 bouteilles 140 cl » peut être le total : inconnu. */
    public static function eachVolume(string $text, int $quantity): ?int
    {
        $volume = self::volumeCl($text);
        if ($volume === null || $volume <= 50 || in_array($volume, [70, 75], true) || preg_match('/(?<![\d.,])\d{1,2}\s?[x×]\s?\d{1,4}(?:[.,]\d{1,2})?\s?(?:cl|ml|l)\b/iu', $text) === 1) {
            return $volume;
        }

        return in_array(intdiv($volume, $quantity), [20, 35, 50, 70, 75, 100, 150], true) && $volume % $quantity === 0 ? null : $volume;
    }

    /**
     * Une bouteille, plusieurs conditionnements : un seul article. L'offre à l'unité sert de prix quand elle existe ; les lots
     * restent des options, sans prix par bouteille si leur contenu n'est pas attesté identique. Deux éditions, degrés ou formats différents ne sont jamais réunis.
     *
     * @param  list<array<string, mixed>>  $items  chaque article avec son libellé complet (`name`), et `mixed_lot` si l'offre annonce un contenu mêlé
     * @return list<array<string, mixed>>
     */
    public static function grouped(array $items): array
    {
        $groups = [];
        foreach ($items as $i => $item) {
            $count = self::quantity($item['name']);
            $name = $count === null ? $item['name'] : self::bare($item['name']);
            // Un coffret, un lot au contenu non dit ou mêlé, ou un nom réduit à sa quantité, reste à part.
            $same = $count === null || $count === 1 || (self::identical($item['name']) && ! ($item['mixed_lot'] ?? false));
            $alone = $name === '' || ! $same || (($count ?? 1) === 1 && $item['bundle']);
            $name = $alone ? $item['name'] : $name;
            $key = $alone ? "#{$i}" : DuplicateFinder::normalize($name).'|'.($item['abv'] ?? '').'|'.($item['volume_cl'] ?? '');
            $groups[$key][] = ['quantity' => $alone ? $count : $count ?? 1, 'same' => $same && ! $alone, 'name' => $name, 'label' => $item['name']] + $item;
        }
        $out = [];
        foreach ($groups as $group) {
            usort($group, fn (array $a, array $b) => ($a['quantity'] ?? 99) <=> ($b['quantity'] ?? 99));
            $first = $group[0];
            // Deux prix pour la même quantité : lequel vaut n'est pas dit.
            $prices = fn (?int $q) => array_values(array_unique(array_filter(array_column(array_filter($group, fn (array $g) => $g['quantity'] === $q), 'price_chf'), fn ($v) => $v !== null), SORT_REGULAR));
            $single = fn (?int $q) => count($prices($q)) === 1 ? $prices($q)[0] : null;
            $packs = [];
            foreach (array_unique(array_filter(array_column($group, 'quantity'), fn ($q) => $q !== null)) as $q) {
                $packs[] = ['quantity' => $q, 'price_chf' => $single($q), 'unit_chf' => $single($q) === null || ! $first['same'] ? null : round($single($q) / $q, 2)];
            }
            $lot = ($first['quantity'] ?? 1) > 1;
            if ($lot) {
                $first['volume_cl'] = $first['same'] ? self::eachVolume($first['label'], $first['quantity']) ?? ($first['volume_cl'] === self::volumeCl($first['label']) ? null : $first['volume_cl']) : null;
            }
            $out[] = ['name' => $lot ? $first['label'] : $first['name'], 'price_chf' => count($group) > 1 ? $single($first['quantity']) : $first['price_chf'],
                'bundle' => $lot || $first['bundle'], 'packs' => count($packs) > 1 || $lot ? $packs : [], 'bottle' => $first['name']] + array_diff_key($first, ['quantity' => 1, 'label' => 1, 'same' => 1, 'mixed_lot' => 1]);
        }

        return $out;
    }

    public static function isBundle(string $text): bool
    {
        // Une quantité écrite tranche ; sinon, les mots d'un lot.
        $count = self::quantity($text);

        return $count !== null && preg_match('/\b(?:coffret|geschenk\w*|gift|verres?|glasses)\b/iu', $text) !== 1 ? $count > 1 : preg_match('/\b(?:lot|set|pack|coffret|carton)\b|(?<![\d.,])(?:[2-9]|1\d|2[0-4])\s?[x×]\s?(?=\d|[a-z])|\b[x×]\s?(?:[2-9]|1\d|2[0-4])\b/iu', $text) === 1;
    }
}
