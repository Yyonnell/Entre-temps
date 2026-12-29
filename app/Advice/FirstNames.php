<?php

namespace App\Advice;

use App\Models\Guest;
use Illuminate\Support\Str;
use Normalizer;

/**
 * Prénoms connus de Mon carnet retirés d'un texte avant l'envoi au moteur réel (décision 0081), quelle que soit leur
 * écriture : casse, accents, lettres décomposées ou pleine chasse, caractères invisibles, trait d'union ou espace.
 */
final class FirstNames
{
    /**
     * Mots courants ou de dégustation qui sont aussi des prénoms : laissés s'ils sont écrits tout en minuscules, pour que
     * « notes de rose » ou « j'aime » restent une envie.
     */
    private const ORDINARY = [
        'aime', 'amande', 'ambre', 'ange', 'angelique', 'anis', 'aurore', 'avril', 'blanc', 'blanche', 'brune', 'cannelle', 'capucine', 'celeste', 'cerise', 'claire', 'clementine',
        'constant', 'coco', 'desire', 'doux', 'douce', 'fleur', 'fort', 'franc', 'france', 'garance', 'gentiane', 'ginger', 'grace', 'honore', 'iris', 'jade', 'jasmin', 'juste', 'lilas',
        'mai', 'marine', 'marguerite', 'melisse', 'mirabelle', 'modeste', 'muscade', 'myrtille', 'noel', 'noisette', 'olive', 'parfait', 'perle', 'pierre', 'pomme', 'prudent', 'prune',
        'reine', 'romarin', 'rose', 'safran', 'sauge', 'soleil', 'vanille', 'violette', 'yuzu',
        'an', 'as', 'au', 'ce', 'ci', 'de', 'do', 'du', 'en', 'es', 'et', 'eu', 'il', 'je', 'la', 'le', 'lu', 'ma', 'me', 'mi', 'ne', 'ni', 'nu', 'on', 'or', 'os', 'ou', 'pu', 'sa', 'se', 'si',
        'su', 'ta', 'te', 'tu', 'un', 'us', 'va', 'vu', 'xo',
    ];

    public static function remove(string $text): string
    {
        $text = self::plain($text);
        $names = Guest::query()->whereNotNull('first_name')->pluck('first_name')->map(fn ($n) => self::fold(self::plain((string) $n)))
            ->map(fn (string $n) => trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $n)))->filter(fn (string $n) => mb_strlen($n) >= 2)->unique();
        foreach ($names->sortByDesc(fn (string $n) => mb_strlen($n)) as $name) {
            $text = self::without($text, $name);
        }

        return $text;
    }

    /** Formes équivalentes ramenées à une seule, sans caractère invisible. */
    public static function plain(string $text): string
    {
        $normal = Normalizer::normalize($text, Normalizer::FORM_KC);

        return (string) preg_replace('/\p{Cf}+/u', '', $normal === false ? $text : $normal);
    }

    private static function fold(string $text): string
    {
        return implode('', array_map(self::letter(...), mb_str_split($text)));
    }

    /** Lettre sans accent ni casse ; un signe sans équivalent latin reste lui-même. */
    private static function letter(string $char): string
    {
        // Un accent isolé, sans lettre composée équivalente, ne compte pas.
        if (preg_match('/\A\p{M}\z/u', $char)) {
            return '';
        }
        $ascii = Str::ascii($char);

        return $ascii === '' || ! preg_match('/\p{L}/u', $char) ? mb_strtolower($char) : strtolower($ascii);
    }

    private static function without(string $text, string $name): string
    {
        // Le texte replié sert à chercher ; chaque octet y connaît sa lettre d'origine.
        $chars = mb_str_split($text);
        $folded = '';
        $origin = [];
        foreach ($chars as $i => $char) {
            $letter = self::letter($char);
            for ($k = 0; $k < strlen($letter); $k++) {
                $origin[] = $i;
            }
            $folded .= $letter;
        }
        $pattern = implode('[\s\-‐-―\'’.]*', array_map(fn (string $part) => preg_quote($part, '/'), explode(' ', $name)));
        if (! preg_match_all('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $folded, $found, PREG_OFFSET_CAPTURE)) {
            return $text;
        }
        foreach (array_reverse($found[0]) as [$match, $at]) {
            $from = $origin[$at];
            $to = $origin[$at + strlen($match) - 1];
            // Accents isolés qui suivent la dernière lettre.
            while (isset($chars[$to + 1]) && preg_match('/\A\p{M}\z/u', $chars[$to + 1])) {
                $to++;
            }
            $written = implode('', array_slice($chars, $from, $to - $from + 1));
            if (in_array($name, self::ORDINARY, true) && $written === mb_strtolower($written)) {
                continue;
            }
            array_splice($chars, $from, $to - $from + 1, ['[retiré]']);
        }

        return implode('', $chars);
    }
}
