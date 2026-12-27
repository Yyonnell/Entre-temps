<?php

namespace App\Advice;

use Carbon\CarbonImmutable;

/**
 * Prix indicatifs suisses d'une envie (lot 9E, décision 0052) : chaque relevé porte un montant en CHF, un
 * vendeur, une date d'observation et, s'il vient d'un moteur, un lien source obligatoire. Rien n'est inventé :
 * sans relevé, aucun prix n'est affiché ; une seule source ne fait pas une fourchette ; un relevé de plus de
 * 90 jours est signalé ancien et ne compte pas dans la fourchette. Aucune conclusion « bonne affaire » :
 * seulement la position du prix vu par rapport aux relevés. Strictement privé.
 */
final class PriceEvidence
{
    /** Au-delà, un relevé est « ancien » : affiché mais hors fourchette. */
    public const FRESH_DAYS = 90;

    /** Format de comparaison des prix. */
    private const REFERENCE_CL = 70;

    /**
     * @param  list<array<string, mixed>>  $observations
     * @return array<string, mixed>
     */
    public static function summarize(array $observations, ?float $seenPrice, ?int $seenVolumeCl = null, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $rows = [];
        foreach ($observations as $o) {
            $date = CarbonImmutable::parse($o['observed_on']);
            $per70 = ! empty($o['volume_cl']) ? round((float) $o['amount_chf'] * self::REFERENCE_CL / (int) $o['volume_cl'], 2) : null;
            $rows[] = $o + ['per_70cl' => $per70, 'age_days' => (int) $date->diffInDays($today), 'fresh' => $date->diffInDays($today) <= self::FRESH_DAYS];
        }
        usort($rows, fn ($a, $b) => strcmp($b['observed_on'], $a['observed_on']));
        $fresh = array_values(array_filter($rows, fn ($r) => $r['fresh'] && $r['per_70cl'] !== null));
        $merchants = array_unique(array_map(fn ($r) => mb_strtolower($r['merchant']), $fresh));
        $range = null;
        if (count($merchants) >= 2) {
            $values = array_column($fresh, 'per_70cl');
            $range = ['min' => min($values), 'max' => max($values), 'sources' => count($merchants), 'latest' => $fresh[0]['observed_on']];
        }

        $notes = [];
        if ($rows === []) {
            $notes[] = 'Aucun prix relevé : pas de verdict financier.';
        } elseif ($range === null) {
            $notes[] = $fresh === []
                ? 'Aucun relevé récent comparable (moins de '.self::FRESH_DAYS.' jours, format connu) : fourchette non établie.'
                : 'Une seule source récente : fourchette non établie.';
        }
        $stale = count(array_filter($rows, fn ($r) => ! $r['fresh']));
        if ($stale > 0) {
            $notes[] = $stale.' relevé'.($stale > 1 ? 's' : '').' de plus de '.self::FRESH_DAYS.' jours, à revérifier.';
        }
        if (array_filter($rows, fn ($r) => $r['per_70cl'] === null)) {
            $notes[] = 'Format inconnu pour au moins un relevé : non comparé.';
        }

        // Position du prix vu seulement dans la même unité : format inconnu = aucune position (revue 1/2).
        $position = null;
        $seenPer70 = $seenPrice !== null && $seenVolumeCl ? round($seenPrice * self::REFERENCE_CL / $seenVolumeCl, 2) : null;
        if ($range !== null && $seenPer70 !== null) {
            $position = match (true) {
                $seenPer70 < $range['min'] => 'sous la fourchette relevée',
                $seenPer70 > $range['max'] => 'au-dessus de la fourchette relevée',
                default => 'dans la fourchette relevée',
            };
        } elseif ($range !== null && $seenPrice !== null) {
            $notes[] = 'Format du prix vu inconnu : pas de comparaison avec la fourchette.';
        }

        return [
            'observations' => $rows,
            'range' => $range,
            'position' => $position,
            'summary' => $range === null ? null : sprintf(
                'Fourchette indicative %s – %s CHF pour 70 cl (%d sources, relevé le plus récent le %s)%s.',
                self::chf($range['min']), self::chf($range['max']), $range['sources'], CarbonImmutable::parse($range['latest'])->format('d.m.Y'),
                $position ? ' ; prix vu '.self::chf((float) $seenPrice).' CHF pour '.$seenVolumeCl.' cl'.($seenVolumeCl !== self::REFERENCE_CL ? ' (soit '.self::chf((float) $seenPer70).' CHF pour 70 cl)' : '').' : '.$position : ''
            ),
            'notes' => $notes,
            'caveat' => 'Prix indicatifs : livraison, frais, millésime ou édition peuvent différer. L’application ne décide ni ne passe aucun achat.',
        ];
    }

    public static function chf(float $v): string
    {
        return number_format($v, 2, '.', '’');
    }
}
