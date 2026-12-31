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
        'cognac', 'armagnac', 'calvados', 'vodka', 'tequila', 'mezcal', 'agricole', 'distillery', 'distillerie', 'bottle', 'bouteille', 'spirit', 'spirits',
        'aged', 'age', 'jahre', 'jahr', 'anni', 'anos', 'yo', 'flasche', 'bottiglia', 'und', 'von', 'der', 'die', 'das', 'aus', 'del', 'di'];

    /** Mêmes notions écrites autrement d'un site ou d'une langue à l'autre. */
    private const SAME = ['tokay' => 'tokaj', 'fut' => 'cask', 'futs' => 'cask', 'casks' => 'cask', 'barrel' => 'cask', 'barrels' => 'cask', 'finished' => 'finish', 'affine' => 'finish',
        'affinage' => 'finish', 'limitee' => 'limited', 'speciale' => 'special', 'millesime' => 'vintage', 'white' => 'blanc', 'blanche' => 'blanc',
        'noir' => 'black', 'noire' => 'black', 'rouge' => 'red', 'bleu' => 'blue', 'bleue' => 'blue', 'vert' => 'green', 'verte' => 'green', 'argent' => 'silver', 'jaune' => 'yellow', 'platine' => 'platinum'];

    /** Façons de nommer une maison, souvent omises : les seuls mots du nom dont l'absence est admise, à degré égal. */
    private const HOUSE = ['habitation', 'maison', 'domaine', 'chateau', 'estate', 'plantation', 'company', 'compagnie', 'freres', 'brothers', 'fils', 'sons'];

    /** Mots de boutique ou de rubrique ajoutés à un titre : ils ne nomment aucune édition. */
    private const NEUTRAL = ['vol', 'alc', 'alcool', 'alcohol', 'acheter', 'achat', 'achetez', 'commander', 'buy', 'kaufen', 'online', 'ligne', 'shop', 'boutique', 'prix', 'price', 'preis', 'chf',
        'etui', 'tube', 'gb', 'avec', 'with', 'mit', 'dans', 'chez', 'suisse', 'schweiz', 'switzerland', 'livraison', 'avis', 'review', 'reviews', 'test', 'note', 'notes', 'degustation', 'tasting', 'fiche', 'technique', 'spiritueux', 'scotch',
        'liter', 'litre', 'gift', 'box', 'giftbox', 'geschenkbox', 'geschenkpackung', 'verpackung', 'canister', 'boite', 'coffret', 'spirituosen', 'bestellen', 'comprare', 'prezzo', 'inkl', 'incl'];

    /** Provenances souvent ajoutées au nom : admises seulement quand la page porte exactement le degré connu. */
    private const ORIGINS = ['martinique', 'guadeloupe', 'jamaique', 'jamaica', 'barbade', 'barbados', 'ecosse', 'scotland', 'islay', 'speyside', 'highland', 'highlands', 'japon', 'japan', 'france', 'irlande', 'ireland',
        'cuba', 'haiti', 'venezuela', 'guatemala', 'guyana', 'trinidad'];

    /** Mentions que les sites oublient souvent : leur absence n'est pas une contradiction. */
    private const OPTIONAL = ['limited', 'special', 'single', 'small', 'batch', 'vintage'];

    /** Bois ou vins qui nomment à eux seuls une finition : « Tokaj » et « Tokaj Cask Finish » sont la même bouteille. */
    private const WOODS = ['sherry', 'porto', 'port', 'tokaj', 'bourbon', 'madere', 'madeira', 'sauternes', 'mizunara', 'oloroso', 'moscatel'];

    /** Titres de rubrique d'une même fiche : ils ne changent pas de bouteille. */
    private const RUBRICS = '/\\A(?:(?:la|le|les|the|notes?|de|du|des|d|of|a|et|and|en|details?|product|produit|informations?|caracteristiques?|description|degustation|tasting|nez|nose|bouche|palate|gout|taste|finale?|finish|aromes?|aromas?|histoire|history|story|maturation|vieillissement|elaboration|production|fiche|technique|specifications?|profil|profile|avis|expert|presentation|origine|distillerie|distillery)\\s*)+\\z/';

    /** Mots qui distinguent deux éditions d'une même maison. */
    private const EDITIONS = ['brut', 'cask', 'strength', 'finish', 'reserve', 'limited', 'special', 'single', 'small', 'batch', 'xo', 'vs', 'vsop',
        'hors', 'sherry', 'porto', 'port', 'tokaj', 'peated', 'tourbe', 'double', 'triple', 'extra', 'vieux', 'blanc', 'ambre', 'dark', 'gold', 'black', 'vintage',
        'navy', 'overproof', 'red', 'blue', 'green', 'silver', 'yellow', 'orange', 'purple', 'platinum', 'bronze', 'copper', 'rose', 'premium', 'heritage', 'signature', 'classic', 'original'];

    /** Titres qui ouvrent sur d'autres bouteilles. */
    private const ELSEWHERE = '/\b(aussi|similaires?|autres?|related|similar|others?|also|like|recommand\w*|recommend\w*|decouvrez|avis|commentaires?|reviews?)\b/';

    /**
     * @param  list<array{level: int, title: string, text: string}>  $blocks
     * @param  array<string, scalar|null>  $known  autres repères connus : âge, millésime, édition
     * @param  string  $site  hôte de la page : son propre nom en fin de titre ne désigne pas une édition
     */
    public static function of(string $name, array $blocks, ?float $abv = null, array $known = [], string $site = ''): ?string
    {
        $words = self::words($name);
        // Repères connus que le titre peut porter sans annoncer une autre bouteille.
        $extra = self::words(implode(' ', array_filter(array_map(fn (string $k) => (string) ($known[$k] ?? ''), ['edition', 'expression', 'age_statement', 'age_years', 'vintage']))));
        if ($words === []) {
            return null;
        }
        $blocks = array_map(fn (array $b) => ['title' => self::unsigned($b['title'], $site)] + $b, $blocks);
        $foreign = fn (string $title) => self::strangers([...$words, ...$extra], $title);
        // Le titre qui porte tout le nom, sans aucun mot étranger : un suffixe inconnu peut nommer une autre édition ; un titre de section passe avant celui de la page.
        $whole = fn (array $b) => self::missing($words, $b['title']) === [] && array_diff($foreign($b['title']), $abv === null ? [] : self::ORIGINS) === [];
        $start = self::first($blocks, $whole);
        // À défaut, un titre où ne manque que « Maison », « Habitation »… et sans mot étranger : la page doit porter le degré connu.
        $near = $start === null && $abv !== null;
        $start ??= $near ? self::first($blocks, fn (array $b) => count(array_diff($words, self::HOUSE)) >= 2
            && array_diff(self::missing($words, $b['title']), self::HOUSE) === [] && $foreign($b['title']) === []) : null;
        if ($start === null) {
            return null;
        }
        $level = $blocks[$start]['level'];
        $text = [];
        foreach (array_slice($blocks, $start) as $i => $b) {
            $title = DuplicateFinder::normalize($b['title']);
            $rubric = preg_match(self::RUBRICS, $title) === 1;
            $cousin = array_intersect($words, self::words($b['title'])) !== [];
            if ($i > 0 && ! $rubric && (($level > 0 && $b['level'] <= $level) || preg_match(self::ELSEWHERE, $title) || ($cousin && self::others([...$words, ...$extra], $b['title']) !== [])
                || (self::missing($words, $b['title']) === [] && $foreign($b['title']) !== []))) {
                break;
            }
            array_push($text, $b['title'], $b['text']);
        }
        $text = mb_substr(trim(implode(' ', array_filter($text))), 0, PageText::MAX);
        $degrees = self::degrees($text);
        if (self::contradicts($text, $known) || ($foreign($blocks[$start]['title']) !== [] && $degrees !== [$abv])) {
            return null;
        }

        // Deux degrés : deux bouteilles, dont rien ne dit laquelle porte quel fait. Un autre degré que le sien : une autre édition.
        return ($near && $degrees !== [$abv]) || count($degrees) > 1 || ($abv !== null && $degrees !== [] && $degrees !== [$abv]) ? null : $text;
    }

    /**
     * Un titre d'offre désigne-t-il cette bouteille et cette édition ? Un mot étranger au nom, un degré différent, ou absent alors
     * que celui de la bouteille est connu : on ne sait pas, donc non.
     */
    public static function same(string $name, string $title, ?float $abv, ?float $theirs): bool
    {
        $words = self::words($name);
        // Une provenance ajoutée au nom (« Islay ») ne nomme aucune édition quand les deux degrés sont connus et égaux.
        if ($words === [] || array_diff(self::strangers($words, $title), $abv === null ? [] : self::ORIGINS) !== [] || ($abv !== null && ($theirs === null || abs($abv - $theirs) > 0.05))) {
            return false;
        }
        $missing = self::missing($words, $title);

        // Un mot de maison (« Habitation ») peut manquer, si les deux degrés sont connus et égaux.
        return $missing === [] || ($abv !== null && count(array_diff($words, self::HOUSE)) >= 2 && array_diff($missing, self::HOUSE) === []);
    }

    /** Le titre ne dit que des mots du nom, mais pas tous : peut-être cette bouteille, peut-être une autre édition. */
    public static function within(string $name, string $title): bool
    {
        $words = self::words($name);

        return count(array_intersect(self::words($title), $words)) >= 2 && self::strangers($words, $title) === [] && self::missing($words, $title) !== [];
    }

    /**
     * La partie lue donne-t-elle un autre âge, un autre millésime ou une autre édition que ceux de la bouteille ?
     *
     * @param  array<string, scalar|null>  $known
     */
    private static function contradicts(string $text, array $known): bool
    {
        $numbers = function (string $pattern) use ($text): array {
            preg_match_all($pattern, $text, $m);

            return array_map(intval(...), $m[1]);
        };
        $age = is_numeric($known['age_years'] ?? null) ? (int) $known['age_years'] : null;
        // « Depuis 150 ans » parle de la maison : seuls les âges possibles d'une bouteille comptent.
        $ages = array_filter($age === null ? [] : $numbers('/(?<!\d)(\d{1,2})\s*(?:ans\b|years?\b|yo\b|y\.o)/iu'), fn (int $n) => $n >= 2);
        $vintage = is_numeric($known['vintage'] ?? null) ? (int) $known['vintage'] : null;
        $years = $vintage === null ? [] : $numbers('/(?:mill[ée]sime|vintage|distill(?:ed|[ée]e?)(?:\s+(?:in|en))?|r[ée]colte)\s*:?\s*((?:19|20)\d{2})/iu');
        // Ce qui nomme l'édition (« Tokaj », « Brut », « Blue ») doit se retrouver dans la page.
        $edition = array_diff(array_intersect(self::words((string) ($known['edition'] ?? '')), self::EDITIONS), self::OPTIONAL);
        $page = self::words($text);

        return ($ages !== [] && ! in_array($age, $ages, true)) || ($years !== [] && ! in_array($vintage, $years, true))
            || array_diff($edition, $page, self::soft(array_values($edition), $page)) !== [];
    }

    /** @return list<float> degrés d'alcool écrits, sans doublon */
    public static function degrees(string $text): array
    {
        // Une remise (« -20 % », « 20 % de rabais ») ou une part d'assemblage (« 30 % de fûts neufs ») n'est pas un degré.
        preg_match_all('/(?<![\d.,])(?<![-–−+]|[-–−+]\s)(\d{2}(?:[.,]\d{1,2})?)\s*(?:°(?!\s*C)|%(?!\s*(?:off|rabais|remise|(?:de|d[’\']|des|du|of)\s*(?!vol|alc))))/iu', $text, $m);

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
            if (preg_match_all('/\b'.preg_quote($w, '/').'((?: [a-z0-9]+){1,3})/', self::canonical($sentence), $m)) {
                foreach ($m[1] as $next) {
                    $first = explode(' ', trim($next))[0];
                    if (in_array($first, self::EDITIONS, true) && ! in_array($first, $words, true) && ! in_array($first, self::soft($words, $words), true)) {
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
        $there = self::words($title);

        return array_values(array_filter(array_diff($there, $words, self::soft($words, $there)), fn (string $w) => ctype_digit($w) || in_array($w, self::EDITIONS, true)));
    }

    /**
     * Tout mot distinctif du titre absent du nom, connu ou non comme mot d'édition.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function strangers(array $words, string $title): array
    {
        $there = self::words($title);

        return array_values(array_diff($there, $words, self::soft($words, $there), self::HOUSE, self::NEUTRAL));
    }

    /**
     * Mots du nom que le titre ne porte pas.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function missing(array $words, string $title): array
    {
        $there = self::words($title);

        return array_values(array_diff($words, $there, self::soft($words, $there)));
    }

    /**
     * « Cask » et « finish » ne distinguent rien quand le bois est nommé des deux côtés, hors brut de fût.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<string>
     */
    private static function soft(array $a, array $b): array
    {
        return array_intersect($a, $b, self::WOODS) !== [] && array_intersect(['strength', 'brut', 'single'], [...$a, ...$b]) === [] ? ['cask', 'finish'] : [];
    }

    /**
     * Premier titre qui convient ; un titre de section passe avant celui de la page.
     *
     * @param  list<array{level: int, title: string, text: string}>  $blocks
     */
    private static function first(array $blocks, callable $fits): ?int
    {
        $found = array_keys(array_filter($blocks, $fits));

        return array_values(array_filter($found, fn (int $i) => $blocks[$i]['level'] > 0))[0] ?? $found[0] ?? null;
    }

    /** Titre sans le nom du site qui le termine (« Rhum Exemple | Cave Exemple »). */
    private static function unsigned(string $title, string $site): string
    {
        $host = (string) preg_replace('/[^a-z0-9]/', '', strtolower($site));
        $parts = preg_split('/\s+[|–—·•-]\s+/u', $title) ?: [$title];
        while ($host !== '' && count($parts) > 1 && array_filter(array_diff(self::words((string) end($parts)), self::NEUTRAL), fn (string $w) => ! str_contains($host, $w)) === []) {
            array_pop($parts);
        }

        return implode(' - ', $parts);
    }

    private static function canonical(string $text): string
    {
        return implode(' ', array_map(fn (string $w) => self::SAME[$w] ?? $w, explode(' ', DuplicateFinder::normalize($text))));
    }

    /** @return list<string> mots distinctifs, sans contenance, degré ni prix */
    private static function words(string $text): array
    {
        $text = (string) preg_replace('/(?:chf|eur|€|fr\.?)\s*\d+(?:[.,]\d+)?|\d+(?:[.,]\d+)?\s*(?:cl|ml|lit(?:er|re)s?|l|%|°|vol|chf|eur|€|fr\.?)(?![\p{L}])/iu', ' ', $text);
        // « Single malt » dit un type, pas une édition.
        $all = array_filter(explode(' ', (string) preg_replace('/\bsingle malt\b/', ' ', self::canonical($text))), fn (string $w) => strlen($w) >= 3 || ctype_digit($w) || in_array($w, self::EDITIONS, true));

        return array_values(array_unique(array_diff($all, self::FILLERS) ?: $all));
    }
}
