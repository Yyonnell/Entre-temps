<?php

namespace App\Ai\Label;

use App\Ai\AiPayload;

/**
 * Lecture de la réponse structurée (décision 0030) en propositions pour ProposalWriter. Rien
 * n'est cru sur parole : champ hors liste ignoré, valeur normalisée puis bornée, doublon
 * réduit à la plus sûre, confiance plafonnée pour une déduction. Toutes restent des estimations
 * (sans adresse de source) que Lionel valide champ par champ.
 */
final class LabelResponse
{
    public const SOURCE_READ = 'Étiquette lue par IA (à vérifier)';

    public const SOURCE_INFERRED = 'Déduit de l’étiquette par IA (à vérifier)';

    /** Une valeur déduite n'est jamais présentée comme plus sûre que ceci. */
    public const INFERRED_MAX_CONFIDENCE = 0.5;

    /**
     * @param  ?string  $source  libellé imposé (moteur simulé : la proposition reste marquée fictive)
     * @param  list<string>  $allowed  champs acceptés
     * @return array{items: list<array<string, mixed>>, skipped: int, readable: bool, note: string}
     */
    public static function parse(string $json, ?string $source = null, array $allowed = LabelRequest::FIELDS): array
    {
        $data = json_decode($json, true);
        if (! is_array($data) || ! is_array($data['fields'] ?? null)) {
            throw new \UnexpectedValueException('Réponse de lecture d’étiquette illisible.');
        }
        $best = [];
        $skipped = 0;
        foreach ($data['fields'] as $f) {
            $item = is_array($f) ? self::item($f, $source, $allowed) : null;
            if (! $item) {
                $skipped++;

                continue;
            }
            if (isset($best[$item['field']]) && $best[$item['field']]['confidence'] >= $item['confidence']) {
                $skipped++;

                continue;
            }
            if (isset($best[$item['field']])) {
                $skipped++;
            }
            $best[$item['field']] = $item;
        }

        return [
            'items' => array_values($best),
            'skipped' => $skipped,
            'readable' => ($data['readable'] ?? false) === true,
            'note' => is_string($data['note'] ?? null) ? mb_substr(trim($data['note']), 0, 200) : '',
        ];
    }

    /**
     * @param  array<mixed>  $f
     * @param  list<string>  $allowed
     */
    private static function item(array $f, ?string $source, array $allowed): ?array
    {
        $field = $f['field'] ?? null;
        if (! is_string($field) || ! in_array($field, $allowed, true) || ! array_key_exists($field, AiPayload::PROPOSABLE)) {
            return null;
        }
        $raw = $f['value'] ?? null;
        if (! is_string($raw) && ! is_int($raw) && ! is_float($raw)) {
            return null;
        }
        $value = self::value(AiPayload::PROPOSABLE[$field], $field, trim((string) $raw));
        if ($value === null) {
            return null;
        }
        $confidence = $f['confidence'] ?? null;
        if (! is_int($confidence) && ! is_float($confidence)) {
            return null;
        }
        $seen = ($f['seen_on_label'] ?? false) === true;
        $confidence = max(0.0, min(1.0, (float) $confidence, $seen ? 1.0 : self::INFERRED_MAX_CONFIDENCE));

        return [
            'field' => $field,
            'value' => $value,
            'source_label' => $source ?? ($seen ? self::SOURCE_READ : self::SOURCE_INFERRED),
            'confidence' => round($confidence, 2),
            'estimate' => true,
        ];
    }

    private static function value(int|string $rule, string $field, string $raw): int|float|string|null
    {
        if ($raw === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $raw)) {
            return null;
        }
        if (is_int($rule)) {
            return mb_strlen($raw) <= $rule ? $raw : null;
        }
        // Nombres : « 46 % vol. », « 43,5 », « 70 cl », « 0,7 l », « 2012 ».
        $s = mb_strtolower(str_replace([' ', "\u{00A0}", "\u{202F}"], '', $raw));
        if (! preg_match('/^(\d+(?:[.,]\d+)?)([a-z%.]*)$/u', $s, $m)) {
            return null;
        }
        $n = (float) str_replace(',', '.', $m[1]);
        $unit = rtrim($m[2], '.');
        if ($field === 'abv') {
            return in_array($unit, ['', '%', '%vol', 'vol', '%alc', 'alc'], true) && $n > 0 && $n <= 100 ? round($n, 1) : null;
        }
        if ($field === 'volume_ml') {
            $ml = match ($unit) {
                '', 'ml' => $n,
                'cl' => $n * 10,
                'l', 'litre', 'litres' => $n * 1000,
                default => null,
            };

            return $ml !== null && $ml >= 10 && $ml <= 10000 && abs($ml - round($ml)) < 0.01 ? (int) round($ml) : null;
        }
        if ($unit !== '' && ! ($field === 'age_years' && in_array($unit, ['ans', 'an', 'years', 'year', 'yo', 'y'], true))) {
            return null;
        }
        if (abs($n - round($n)) > 0.0001) {
            return null;
        }
        $i = (int) round($n);
        $ok = match ($field) {
            'age_years' => $i >= 0 && $i <= 100,
            default => $i >= 1800 && $i <= (int) date('Y') + 1,
        };

        return $ok ? $i : null;
    }
}
