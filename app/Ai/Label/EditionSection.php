<?php

namespace App\Ai\Label;

use App\Merchant\PageText;
use App\Support\DuplicateFinder;

/**
 * Partie d'une page qui parle de LA bouteille cherchée, et d'elle seule (décision 0079). Une page présente souvent plusieurs
 * éditions : un fût ou une anecdote pris ailleurs dans la page serait celui d'une autre bouteille. Dans le doute, rien.
 */
final class EditionSection
{
    /** Mots que les sites écrivent autrement ou omettent : ils ne disent rien de l'édition. */
    private const FILLERS = ['ans', 'year', 'years', 'old', 'the', 'and', 'les', 'des', 'aux', 'sur', 'par', 'pour', 'une', 'rhum', 'rum', 'ron', 'whisky', 'whiskey', 'gin',
        'cognac', 'armagnac', 'calvados', 'vodka', 'tequila', 'mezcal'];

    /** Mots qui distinguent deux éditions d'une même maison. */
    private const EDITIONS = ['brut', 'cask', 'strength', 'finish', 'fut', 'reserve', 'limited', 'limitee', 'special', 'speciale', 'single', 'small', 'batch', 'barrel', 'xo', 'vs', 'vsop',
        'hors', 'sherry', 'porto', 'port', 'tokaj', 'tokay', 'peated', 'tourbe', 'double', 'triple', 'extra', 'vieux', 'blanc', 'ambre', 'white', 'dark', 'gold', 'black', 'millesime', 'vintage',
        'navy', 'overproof'];

    /** Titres qui ouvrent sur d'autres bouteilles. */
    private const ELSEWHERE = '/\b(aussi|similaires?|autres?|related|similar|others?|also|like|recommand\w*|recommend\w*|decouvrez|avis|commentaires?|reviews?)\b/';

    /** @param  list<array{level: int, title: string, text: string}>  $blocks */
    public static function of(string $name, array $blocks, ?float $abv = null): ?string
    {
        $words = self::words($name);
        if ($words === []) {
            return null;
        }
        // Le titre qui porte tout le nom sans annoncer une autre édition ; un titre de section passe avant celui de la page.
        $starts = array_keys(array_filter($blocks, fn (array $b) => array_diff($words, self::words($b['title'])) === [] && self::others($words, $b['title']) === []));
        $start = array_values(array_filter($starts, fn (int $i) => $blocks[$i]['level'] > 0))[0] ?? $starts[0] ?? null;
        if ($start === null) {
            return null;
        }
        $level = $blocks[$start]['level'];
        $text = [];
        foreach (array_slice($blocks, $start) as $i => $b) {
            $near = array_intersect($words, self::words($b['title'])) !== [];
            if ($i > 0 && (($level > 0 && $b['level'] <= $level) || preg_match(self::ELSEWHERE, DuplicateFinder::normalize($b['title'])) || ($near && self::others($words, $b['title']) !== []))) {
                break;
            }
            array_push($text, $b['title'], $b['text']);
        }
        $text = mb_substr(trim(implode(' ', array_filter($text))), 0, PageText::MAX);
        $degrees = self::degrees($text);

        // Deux degrés : deux bouteilles, dont rien ne dit laquelle porte quel fait. Un autre degré que le sien : une autre édition.
        return count($degrees) > 1 || ($abv !== null && $degrees !== [] && $degrees !== [$abv]) ? null : $text;
    }

    /** @return list<float> degrés d'alcool écrits, sans doublon */
    public static function degrees(string $text): array
    {
        preg_match_all('/(?<![\d.,])(\d{2}(?:[.,]\d{1,2})?)\s*(?:%|°(?!\s*C))/u', $text, $m);

        return array_values(array_unique(array_filter(array_map(fn (string $v) => (float) str_replace(',', '.', $v), $m[1]), fn (float $v) => $v >= 20 && $v <= 80), SORT_REGULAR));
    }

    /** L'extrait, lu avec sa phrase entière, ne parle pas d'une autre édition nommée. */
    public static function speaksOf(string $name, string $excerpt, string $section): bool
    {
        $words = self::words($name);
        $at = mb_strpos($section, $excerpt);
        if ($at === false) {
            return false;
        }
        $before = (string) preg_replace('/\A.*[.!?…]\s/us', '', mb_substr($section, 0, $at));
        $after = preg_match('/\A[^.!?…]*/u', mb_substr($section, $at + mb_strlen($excerpt)), $m) ? $m[0] : '';
        $sentence = $before.$excerpt.(preg_match('/[.!?…]\z/u', $excerpt) ? '' : $after);

        // Le nom de la maison suivi d'un mot d'édition étranger au nom : c'est une autre bouteille, ou on ne sait pas.
        foreach ($words as $w) {
            if (preg_match_all('/\b'.preg_quote($w, '/').'((?: [a-z0-9]+){1,3})/', DuplicateFinder::normalize($sentence), $m)) {
                foreach ($m[1] as $next) {
                    $first = explode(' ', trim($next))[0];
                    if (in_array($first, self::EDITIONS, true) && ! in_array($first, $words, true)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Mots d'édition, âges ou années d'un titre, absents du nom.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function others(array $words, string $title): array
    {
        return array_values(array_filter(array_diff(self::words($title), $words), fn (string $w) => ctype_digit($w) || in_array($w, self::EDITIONS, true)));
    }

    /** @return list<string> mots distinctifs, sans contenance, degré ni prix */
    private static function words(string $text): array
    {
        $text = (string) preg_replace('/(?:chf|eur|€|fr\.?)\s*\d+(?:[.,]\d+)?|\d+(?:[.,]\d+)?\s*(?:cl|ml|l|%|°|vol|chf|eur|€|fr\.?)(?![\p{L}])/iu', ' ', $text);
        $all = array_filter(explode(' ', DuplicateFinder::normalize($text)), fn (string $w) => strlen($w) >= 3 || ctype_digit($w) || in_array($w, self::EDITIONS, true));

        return array_values(array_unique(array_diff($all, self::FILLERS) ?: $all));
    }
}
