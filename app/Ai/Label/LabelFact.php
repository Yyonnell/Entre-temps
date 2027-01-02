<?php

namespace App\Ai\Label;

use App\Support\DuplicateFinder;

/**
 * Un fait est-il écrit en toutes lettres sur l'étiquette (décision 0104) ? Les mots relevés sur la photo doivent contenir la
 * valeur : alors il est sourcé par l'étiquette. Ce qui en découle, ce qui se traduit sans preuve et ce qui n'y est pas
 * (« sans âge ») restent à vérifier. Ce n'est jamais « vérifié par l'hôte ».
 */
final class LabelFact
{
    /** En dessous, une lecture hésitante reste à vérifier même si ses mots concordent. */
    public const MIN_CONFIDENCE = 0.8;

    private const NUMBERS = ['abv', 'volume_ml', 'age_years', 'vintage', 'bottled_year'];

    /** Mots sans portée pour comparer une valeur à ce qui est écrit. */
    private const FILLERS = ['ans', 'an', 'year', 'years', 'old', 'aged', 'yo', 'de', 'du', 'des', 'd', 'la', 'le', 'les', 'l', 'the', 'of', 'en', 'et', 'and', 'age'];

    private const COUNTRIES = [
        'ecosse' => 'scotland|scotch|scottish|schottland', 'irlande' => 'ireland|irish|irland', 'angleterre' => 'england|english', 'royaume uni' => 'united kingdom|uk|great britain',
        'pays de galles' => 'wales|welsh', 'etats unis' => 'united states|usa|u s a|american', 'japon' => 'japan|japanese', 'france' => 'french|francais|francaise', 'suisse' => 'switzerland|swiss|schweiz|svizzera',
        'italie' => 'italy|italia|italian', 'espagne' => 'spain|espana|spanish', 'allemagne' => 'germany|deutschland|german', 'jamaique' => 'jamaica|jamaican', 'barbade' => 'barbados', 'mexique' => 'mexico|mexican',
        'guyana' => 'guyane britannique', 'trinite et tobago' => 'trinidad and tobago|trinidad tobago', 'perou' => 'peru', 'colombie' => 'colombia', 'republique dominicaine' => 'dominican republic|republica dominicana',
        'pologne' => 'poland|polska', 'suede' => 'sweden|sverige|swedish', 'taiwan' => 'taiwanese', 'inde' => 'india|indian', 'australie' => 'australia|australian', 'autriche' => 'austria|osterreich', 'pays bas' => 'netherlands|holland',
        'bresil' => 'brazil|brasil', 'maurice' => 'mauritius', 'philippines' => 'pilipinas',
    ];

    /** Les bois se disent autrement d'une langue à l'autre : chaque notion de la valeur doit se retrouver dans le passage. */
    private const CASKS = [
        'chene|oak|eiche|roble' => 'chene|oak|eiche|roble', 'sherry|xeres|jerez|oloroso|px' => 'sherry|xeres|jerez|oloroso|px|pedro', 'bourbon' => 'bourbon', 'porto|port' => 'porto|port', 'americain|american' => 'americain|american',
        'francais|french' => 'francais|french', 'europeen|european' => 'europeen|european', 'neuf|neufs|new|virgin' => 'neuf|neufs|new|virgin', 'tokaj|tokay' => 'tokaj|tokay', 'madere|madeira' => 'madere|madeira', 'sauternes' => 'sauternes',
        'mizunara' => 'mizunara', 'cognac' => 'cognac', 'rhum|rum' => 'rhum|rum', 'vin|wine' => 'vin|wine',
    ];

    public static function legible(string $field, string|int|float $value, ?string $passage): bool
    {
        $passage = trim((string) $passage);
        if ($passage === '' || in_array($field, BottleReading::TEXTS, true)) {
            return false;
        }
        if (in_array($field, self::NUMBERS, true)) {
            return BottleReading::written($field, (string) $value, $passage);
        }
        $hay = ' '.DuplicateFinder::normalize($passage).' ';
        $has = fn (string $words) => preg_match('/ (?:'.$words.') /', $hay) === 1;
        $value = DuplicateFinder::normalize((string) $value);
        $words = array_values(array_diff(explode(' ', $value), self::FILLERS, ['']));
        if ($words === []) {
            return false;
        }
        if (self::all($words, $hay)) {
            return true;
        }
        if ($field === 'country') {
            return isset(self::COUNTRIES[$value]) && $has(self::COUNTRIES[$value]);
        }
        if ($field !== 'cask') {
            return false;
        }
        $notions = array_filter(self::CASKS, fn (string $written, string $said) => preg_match('/ (?:'.$said.') /', ' '.$value.' ') === 1, ARRAY_FILTER_USE_BOTH);
        $known = implode('|', array_keys($notions)).'|fut|futs|cask|casks|barrel|barrels|ex|finition|finish|affine|affinage|vieilli|premier|remplissage';
        $rest = array_filter($words, fn (string $w) => preg_match('/\A(?:'.$known.')\z/', $w) !== 1);

        // Un mot de la valeur qu'aucune notion connue n'explique n'est pas prouvé.
        return $notions !== [] && self::all($rest, $hay) && array_filter($notions, fn (string $written) => ! $has($written)) === [];
    }

    /** Texte recopié de l'étiquette, mot pour mot : sa propre preuve. Une reformulation ou une traduction n'en est pas une. */
    public static function quoted(string $text, ?string $passage): bool
    {
        $text = DuplicateFinder::normalize($text);

        return mb_strlen($text) >= 8 && str_contains(' '.DuplicateFinder::normalize((string) $passage).' ', ' '.$text.' ');
    }

    /** Garde-fou minimal, pas une preuve : une phrase rédigée d'après l'étiquette ne dit aucun nombre qui n'y est pas écrit. */
    public static function faithful(string $text, ?string $passage): bool
    {
        preg_match_all('/\d+(?:[.,]\d+)?/', $text, $said);
        preg_match_all('/\d+(?:[.,]\d+)?/', (string) $passage, $written);
        $plain = fn (array $list) => array_map(fn (string $n) => str_replace(',', '.', $n), $list);

        return mb_strlen(trim((string) $passage)) >= 8 && array_diff($plain($said[0]), $plain($written[0])) === [];
    }

    /** @param  array<int, string>  $words */
    private static function all(array $words, string $hay): bool
    {
        return array_filter($words, fn (string $w) => ! str_contains($hay, ' '.$w.' ')) === [];
    }
}
