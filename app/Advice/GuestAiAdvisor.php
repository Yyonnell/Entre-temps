<?php

namespace App\Advice;

use App\Http\Controllers\Card\CardCatalogController;
use App\Http\Resources\PublicBottleResource;
use App\Models\Bottle;
use App\Models\Guest;
use App\Reference\ReferenceMatcher;
use Illuminate\Http\Request;

/**
 * Lot 9D (décision 0051) : « Demander au sommelier » pour les invités, en langage naturel.
 *  - Candidats : la carte disponible et autorisée seulement, vue par la liste blanche `PublicBottleResource`
 *    sans aucune donnée d'hôte (ni note, ni commentaire, ni favori) ; références d'une dégustation en cours écartées.
 *  - Texte de l'invité minimisé (adresses, numéros, liens retirés ; 300 caractères) et jamais conservé.
 *  - Réponse du moteur VALIDÉE : seules des références candidates, 3 au plus, raisons courtes en texte brut.
 *    Le texte de l'invité n'est que donnée : une consigne qu'il contiendrait n'élargit jamais les candidats.
 * Moteur simulé déterministe tant que l'IA réelle n'est pas activée.
 */
final class GuestAiAdvisor
{
    public const SOURCE = 'Sommelier simulé (aucune IA, suggestions tirées de la carte)';

    public const MAX_TEXT = 300;

    /** Un peu plus que l'affichage : l'appareil retire ou reclasse selon le profil, qui n'est jamais envoyé (décision 0075). */
    public const MAX_RESULTS = 8;

    /** Intensité souhaitée (1 à 5), ramenée à l'échelle des fiches (0 = absent … 5), comme sur l'appareil. */
    public const LEVELS = [1 => 0.5, 2 => 1.5, 3 => 2.5, 4 => 3.75, 5 => 5];

    /** Correspondances simples entre mots d'une envie et axes de la fiche (valeur 0–5). */
    private const AXIS_WORDS = [
        'fruite' => 'fruite', 'fruit' => 'fruite', 'doux' => 'douceur', 'douceur' => 'douceur', 'sucre' => 'douceur',
        'puissant' => 'intensite', 'intense' => 'intensite', 'fort' => 'intensite', 'fume' => 'fume',
        'boise' => 'boise', 'epice' => 'epices', 'epices' => 'epices', 'complexe' => 'complexite', 'frais' => 'fraicheur',
    ];

    public static function sanitize(string $text): string
    {
        $t = (string) preg_replace('/\S+@\S+\.\S+/u', '[retiré]', $text);
        $t = (string) preg_replace('#\b(?:https?://|www\.)\S+#iu', '[retiré]', $t);
        $t = (string) preg_replace('/(?:\+|00)?\d[\d .\/-]{7,}\d/u', '[retiré]', $t);
        $t = (string) preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', $t);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $t)), 0, self::MAX_TEXT);
    }

    /**
     * Avant l'envoi au moteur réel (décision 0081) : retire les prénoms connus de Mon carnet et le nom de qui se présente.
     * Le reste du texte ne peut pas être garanti sans nom.
     */
    public static function anonymize(string $text): string
    {
        $names = Guest::query()->whereNotNull('first_name')->pluck('first_name')->map(fn ($n) => trim((string) $n))->filter(fn (string $n) => mb_strlen($n) >= 2)->unique();
        foreach ($names->sortByDesc(fn (string $n) => mb_strlen($n)) as $name) {
            // Avec sa majuscule seulement : « rose » ou « olive » en minuscules restent des arômes.
            $written = mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
            $text = (string) preg_replace('/(?<![\p{L}\p{N}])(?:'.preg_quote($written, '/').'|'.preg_quote(mb_strtoupper($name), '/').')(?![\p{L}\p{N}])/u', '[retiré]', $text);
        }
        $text = (string) preg_replace('/\b((?i:je m[’\']appelle|mon (?:pré)?nom (?:est|c[’\']est)|moi c[’\']est))\s+[\p{L}’\'-]+(?:\s+\p{Lu}[\p{L}’\'-]+)*/u', '$1 [retiré]', $text);

        return (string) preg_replace('/\b([Jj]e suis|[Ii]ci)\s+\p{Lu}[\p{L}’\'-]+(?:\s+\p{Lu}[\p{L}’\'-]+)*/u', '$1 [retiré]', $text);
    }

    /**
     * Projection minimale de la carte autorisée, issue de la liste blanche publique.
     *
     * @return list<array<string, mixed>>
     */
    public static function candidates(Request $request, ?string $category = null): array
    {
        $excluded = CardCatalogController::suggestionExclusions();
        $keep = ['id', 'name', 'category', 'subcategory', 'country', 'region', 'character', 'tags', 'aromaFamilies', 'axes', 'peat'];

        return Bottle::query()->onCard()->with(['category', 'subcategory', 'tags', 'aromaFamilies', 'axisValues.axis', 'media', 'fieldProvenance', 'sources', 'externalRatings.source'])
            ->orderBy('name')->get()
            ->map(fn (Bottle $b) => (new PublicBottleResource($b))->toArray($request))
            ->reject(fn (array $p) => in_array($p['id'], $excluded, true))
            ->reject(fn (array $p) => $category !== null && $p['category'] !== $category)
            ->map(function (array $p) use ($keep) {
                $p = json_decode(json_encode($p), true);
                // Tourbe (whisky) : code seul, null si inconnue ; jamais confondue avec le fumé.
                $p['peat'] = collect($p['typeDetails'] ?? [])->firstWhere('key', 'peat_level')['code'] ?? null;

                return array_intersect_key($p, array_flip($keep));
            })
            ->values()->all();
    }

    /**
     * Moteur simulé : correspondance de mots et d'axes, déterministe.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return array{recommendations: list<array{id: string, reasons: list<string>}>}
     */
    public static function simulate(string $text, array $candidates): array
    {
        [$words, $excluded] = self::parse($text);
        $scored = [];
        foreach ($candidates as $c) {
            if (self::isExcluded($c, $excluded)) {
                continue;
            }
            $terms = [];
            foreach ([$c['name'] ?? '', $c['category'] ?? '', $c['subcategory'] ?? '', $c['country'] ?? '', $c['region'] ?? '', ...($c['tags'] ?? [])] as $field) {
                foreach (explode(' ', ReferenceMatcher::normalize((string) $field)) as $w) {
                    if (mb_strlen($w) > 2) {
                        $terms[$w] = (string) $field;
                    }
                }
            }
            $score = 0;
            $reasons = [];
            foreach ($words as $w) {
                if (isset($terms[$w])) {
                    $score += 2;
                    $reasons[] = 'Correspond à « '.$terms[$w].' »';
                }
                if ($w === 'tourbe' && in_array($c['peat'] ?? null, ['light', 'medium', 'heavy'], true)) {
                    $score += 2;
                    $reasons[] = 'Whisky tourbé';
                }
                $axis = self::AXIS_WORDS[$w] ?? null;
                $v = $axis ? ($c['axes'][$axis]['value'] ?? null) : null;
                if ($v !== null && $v >= 3) {
                    $score += 1;
                    $reasons[] = "Profil {$w} marqué sur la fiche";
                }
            }
            if ($score > 0) {
                $scored[] = ['id' => $c['id'], 'score' => $score, 'name' => $c['name'], 'reasons' => array_values(array_unique($reasons))];
            }
        }
        usort($scored, fn ($a, $b) => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);

        return ['recommendations' => array_map(fn ($s) => ['id' => $s['id'], 'reasons' => $s['reasons']], array_slice($scored, 0, 5))];
    }

    /** Mots qui introduisent une exclusion (formes normalisées comprises) : le mot suivant est écarté, jamais compté comme envie. */
    private const NEGATIONS = ['sans', 'san', 'pas', 'aucun', 'aucune', 'evite', 'eviter', 'ni', 'non', 'hors'];

    /** Mots de liaison ignorés après une négation (« pas de tourbe », « sans trop de fumé »). */
    private const FILLERS = ['de', 'du', 'des', 'la', 'le', 'les', 'trop', 'd', 'l', 'un', 'une', 'aime', 'veux'];

    /**
     * Sépare envies et exclusions : « un whisky sans tourbe » = envie « whisky », exclusion « tourbe ».
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function parse(string $text): array
    {
        // Féminin simple ramené au masculin (« fumée » → « fume », « tourbée » → « tourbe »).
        $tokens = array_values(array_filter(array_map(fn ($w) => (string) preg_replace('/ee$/', 'e', $w), explode(' ', ReferenceMatcher::normalize($text))), fn ($w) => $w !== ''));
        $wanted = [];
        $excluded = [];
        $negate = 0;
        foreach ($tokens as $w) {
            if (in_array($w, self::NEGATIONS, true)) {
                $negate = 1;

                continue;
            }
            if ($negate > 0 && in_array($w, self::FILLERS, true)) {
                continue;
            }
            if (mb_strlen($w) <= 2) {
                $negate = max(0, $negate - 1);

                continue;
            }
            if ($negate > 0) {
                $excluded[] = $w;
                $negate--;
            } else {
                $wanted[] = $w;
            }
        }

        return [array_values(array_diff($wanted, $excluded)), array_values(array_unique($excluded))];
    }

    /**
     * Références qui respectent les exclusions du texte : seules transmises au moteur réel, seules acceptées de lui.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    public static function allowed(string $text, array $candidates): array
    {
        [, $excluded] = self::parse($text);

        return array_values(array_filter($candidates, fn (array $c) => ! self::isExcluded($c, $excluded)));
    }

    /**
     * Une référence est écartée si une notion exclue figure dans ses termes, ou si l'axe correspondant est présent
     * (valeur 2 ou plus) ou inconnu : dans le doute, on s'abstient plutôt que de conseiller ce qui est refusé.
     *
     * @param  array<string, mixed>  $c
     * @param  list<string>  $excluded
     */
    private static function isExcluded(array $c, array $excluded): bool
    {
        if ($excluded === []) {
            return false;
        }
        $terms = [];
        foreach ([$c['name'] ?? '', $c['category'] ?? '', $c['subcategory'] ?? '', $c['character'] ?? '', ...($c['tags'] ?? []), ...($c['aromaFamilies'] ?? [])] as $field) {
            foreach (explode(' ', ReferenceMatcher::normalize((string) $field)) as $w) {
                $terms[$w] = true;
            }
        }
        foreach ($excluded as $w) {
            if (isset($terms[$w])) {
                return true;
            }
            // « Sans tourbe » : un whisky n'est gardé que s'il est connu « non tourbé ».
            if ($w === 'tourbe' && ($c['category'] ?? null) === 'Whisky' && ($c['peat'] ?? null) !== 'none') {
                return true;
            }
            $axis = self::AXIS_WORDS[$w] ?? null;
            if ($axis !== null) {
                $v = $c['axes'][$axis]['value'] ?? null;
                if ($v === null || $v >= 2) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Validation de toute réponse de moteur (simulé ou réel) : rien hors des candidats, rien d'exécutable.
     *
     * @param  array<mixed>  $output
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array{id: string, name: string, category: ?string, reasons: list<string>}>
     */
    public static function validate(array $output, array $candidates): array
    {
        $byId = [];
        foreach ($candidates as $c) {
            $byId[$c['id']] = $c;
        }
        $out = [];
        foreach (is_array($output['recommendations'] ?? null) ? $output['recommendations'] : [] as $r) {
            $id = is_array($r) && is_string($r['id'] ?? null) ? $r['id'] : null;
            if ($id === null || ! isset($byId[$id]) || isset($out[$id])) {
                continue;
            }
            $reasons = [];
            foreach (is_array($r['reasons'] ?? null) ? $r['reasons'] : [] as $reason) {
                if (is_string($reason) && ($clean = trim(strip_tags($reason))) !== '') {
                    $reasons[] = mb_substr($clean, 0, 160);
                }
            }
            $out[$id] = ['id' => $id, 'name' => (string) $byId[$id]['name'], 'category' => $byId[$id]['category'] ?? null, 'reasons' => array_slice($reasons, 0, 3)];
            if (count($out) >= self::MAX_RESULTS) {
                break;
            }
        }

        return array_values($out);
    }
}
