<?php

namespace App\Support;

use App\Models\Bottle;
use Illuminate\Support\Str;

/**
 * Détection des doublons à la saisie (et à l'import, lot 1c).
 *
 * - « même référence » : identité normalisée identique (catégorie, marque ou producteur,
 *   nom, expression, âge, millésime, édition, lot, contenance, degré) ;
 * - « référence voisine » : même catégorie et même nom normalisé, mais une édition,
 *   un âge, un millésime, un lot, un degré ou une contenance différents. Ce n'est
 *   pas un doublon : c'est signalé pour information.
 */
final class DuplicateFinder
{
    /** Libellés des éléments de `key()`, dans le même ordre ; la catégorie et le nom ne sont jamais « non précisés ». */
    private const PARTS = [null, 'la marque', null, 'l’expression', 'l’âge', 'le millésime', 'l’édition', 'le lot', 'la contenance', 'le degré'];

    public static function normalize(mixed $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) ($value ?? '')))));
    }

    /** @param  array<string, mixed>  $a  attributs de bouteille + `category_id` */
    public static function key(array $a): string
    {
        return implode('|', array_map(self::normalize(...), [
            $a['category_id'] ?? null,
            $a['brand'] ?? $a['producer'] ?? $a['distillery'] ?? null,
            $a['name'] ?? null,
            $a['expression'] ?? null,
            $a['age_years'] ?? $a['age_statement'] ?? null,
            $a['vintage'] ?? null,
            $a['edition'] ?? null,
            $a['batch'] ?? null,
            $a['volume_ml'] ?? null,
            isset($a['abv']) && $a['abv'] !== null ? number_format((float) $a['abv'], 1, '.', '') : null,
        ]));
    }

    /**
     * Ce que la saisie laisse vide alors que la fiche existante le précise, sans aucune contradiction : la même bouteille
     * est alors possible (décision 0091). Liste vide dès qu'une valeur diffère ou que la saisie en dit plus.
     *
     * @param  array<string, mixed>  $a
     * @return list<string>
     */
    public static function unsaid(array $a, Bottle $b): array
    {
        $own = explode('|', self::key($a));
        $other = explode('|', self::key($b->getAttributes()));
        $unsaid = [];
        foreach (self::PARTS as $i => $label) {
            if ($own[$i] === $other[$i]) {
                continue;
            }
            if ($own[$i] !== '' || $label === null) {
                return [];
            }
            $unsaid[] = $label;
        }

        return $unsaid;
    }

    /**
     * @param  array<string, mixed>  $a
     * @return array{same: list<Bottle>, similar: list<Bottle>}
     */
    public static function find(array $a, ?int $exceptId = null): array
    {
        $name = self::normalize($a['name'] ?? '');
        $key = self::key($a);
        $same = [];
        $similar = [];

        $candidates = Bottle::query()->where('category_id', $a['category_id'] ?? 0)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->get();

        foreach ($candidates as $b) {
            if (self::key($b->getAttributes()) === $key) {
                $same[] = $b;
            } elseif ($name !== '' && self::normalize($b->name) === $name) {
                $similar[] = $b;
            }
        }

        return ['same' => $same, 'similar' => $similar];
    }
}
