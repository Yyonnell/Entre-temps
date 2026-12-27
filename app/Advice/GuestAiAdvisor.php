<?php

namespace App\Advice;

use App\Http\Controllers\Card\CardCatalogController;
use App\Http\Resources\PublicBottleResource;
use App\Models\Bottle;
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

    public const MAX_RESULTS = 3;

    /** Correspondances simples entre mots d'une envie et axes de la fiche (valeur 0–5). */
    private const AXIS_WORDS = [
        'fruite' => 'fruite', 'fruit' => 'fruite', 'doux' => 'douceur', 'douceur' => 'douceur', 'sucre' => 'douceur',
        'puissant' => 'intensite', 'intense' => 'intensite', 'fort' => 'intensite', 'fume' => 'fume', 'tourbe' => 'tourbe',
        'boise' => 'boise', 'epice' => 'epice', 'floral' => 'floral',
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
     * Projection minimale de la carte autorisée, issue de la liste blanche publique.
     *
     * @return list<array<string, mixed>>
     */
    public static function candidates(Request $request): array
    {
        $excluded = CardCatalogController::suggestionExclusions();
        $keep = ['id', 'name', 'category', 'subcategory', 'country', 'region', 'character', 'tags', 'aromaFamilies', 'axes'];

        return Bottle::query()->onCard()->with(['category', 'subcategory', 'tags', 'aromaFamilies', 'axisValues.axis', 'media', 'fieldProvenance', 'sources', 'externalRatings.source'])
            ->orderBy('name')->get()
            ->map(fn (Bottle $b) => (new PublicBottleResource($b))->toArray($request))
            ->reject(fn (array $p) => in_array($p['id'], $excluded, true))
            ->map(fn (array $p) => array_intersect_key(json_decode(json_encode($p), true), array_flip($keep)))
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
        $words = array_values(array_filter(explode(' ', ReferenceMatcher::normalize($text)), fn ($w) => mb_strlen($w) > 2));
        $scored = [];
        foreach ($candidates as $c) {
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
