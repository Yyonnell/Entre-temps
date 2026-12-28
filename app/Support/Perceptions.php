<?php

namespace App\Support;

use App\Models\Axis;
use App\Models\Bottle;
use Illuminate\Validation\Rule;

/**
 * Intensités perçues lors d'une dégustation (décision 0067), sur les axes et l'échelle des fiches (0 absent à 5 très
 * marqué), pour les invités comme pour les hôtes. Un axe non renseigné n'est pas gardé : il ne vaut jamais zéro. Une
 * intensité dit ce qui est perçu, jamais ce qui est apprécié.
 */
final class Perceptions
{
    /** Écart moyen (échelle 0 à 5) à partir duquel une perception diffère nettement des fiches. */
    private const GAP = 1.0;

    /** Bouteilles comparées au moins avant de parler d'écart. */
    private const GAP_MIN = 2;

    /** @return list<string> axes connus, dans l'ordre des fiches */
    public static function keys(): array
    {
        return Axis::query()->orderBy('sort_order')->pluck('key')->all();
    }

    /** @return list<array{key: string, label: string}> */
    public static function axes(): array
    {
        return Axis::query()->orderBy('sort_order')->get(['key', 'label'])->map(fn (Axis $a) => ['key' => $a->key, 'label' => $a->label])->all();
    }

    /**
     * Absent de la requête : intensités inchangées.
     *
     * @param  bool  $strict  refuse un axe inconnu ; sinon il est ignoré par `clean`
     * @return array<string, mixed>
     */
    public static function rules(string $prefix = '', bool $strict = true): array
    {
        return [
            $prefix.'perceptions' => ['sometimes', 'nullable', $strict ? Rule::array(self::keys()) : 'array', 'max:20'],
            $prefix.'perceptions.*' => ['nullable', 'integer', 'between:0,5'],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, int>|null
     */
    public static function clean(?array $values): ?array
    {
        $kept = [];
        foreach ($values ? self::keys() : [] as $key) {
            if (isset($values[$key])) {
                $kept[$key] = (int) $values[$key];
            }
        }

        return $kept ?: null;
    }

    /**
     * Sensibilité : axes perçus nettement plus (ou moins) fort que sur les fiches. Aucune préférence n'en est déduite.
     *
     * @param  iterable<array{bottle: Bottle, perceptions: ?array<string, int>}>  $tasted
     * @return list<array{key: string, label: string, side: string, count: int}>
     */
    public static function gaps(iterable $tasted): array
    {
        $gaps = [];
        $axes = Axis::query()->orderBy('sort_order')->get(['id', 'key', 'label']);
        foreach ($tasted as $t) {
            foreach ($axes as $axis) {
                $mine = $t['perceptions'][$axis->key] ?? null;
                $sheet = $t['bottle']->axisValues->firstWhere('axis_id', $axis->id)?->value;
                if ($mine !== null && $sheet !== null) {
                    $gaps[$axis->key][] = $mine - (int) $sheet;
                }
            }
        }
        $out = [];
        foreach ($axes as $axis) {
            $list = $gaps[$axis->key] ?? [];
            $mean = $list ? array_sum($list) / count($list) : 0;
            if (count($list) >= self::GAP_MIN && abs($mean) >= self::GAP) {
                $out[] = ['key' => $axis->key, 'label' => $axis->label, 'side' => $mean > 0 ? 'up' : 'down', 'count' => count($list)];
            }
        }

        return $out;
    }
}
