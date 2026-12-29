<?php

namespace App\Advice;

use App\Models\Axis;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Critères d'une offre, contrôlés de la même façon pour l'analyse immédiate et pour la liste d'envies. */
final class OfferCriteria
{
    /** @return array<string, mixed> */
    public static function from(Request $request): array
    {
        $data = $request->validate([
            // Une adresse n'est pas un nom : elle se lit à part (décision 0071).
            'name' => ['required', 'string', 'max:200', 'not_regex:/^\s*(https?:|www\.)/i'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'axes' => ['nullable', 'array'],
            'axes.*' => ['nullable', 'integer', 'between:0,5'],
            'families' => ['nullable', 'array', 'max:12'],
            'families.*' => ['string', Rule::exists('aroma_families', 'key')],
            'price_chf' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            // Lot 9E : format du prix vu, pour le comparer aux relevés dans la même unité ; inconnu = aucune position.
            'price_volume_cl' => ['nullable', 'integer', 'between:3,500'],
            'abv' => ['nullable', 'numeric', 'between:0,100'],
            // Profil repris d'une estimation (IA ou fiche voisine) sans vérification : la recommandation en tient compte.
            'estimated' => ['nullable', 'boolean'],
        ], ['name.not_regex' => 'Indiquez le nom de la bouteille : une adresse se lit à part.']);
        if ($unknown = array_diff(array_keys($data['axes'] ?? []), Axis::query()->pluck('key')->all())) {
            throw ValidationException::withMessages(['axes' => 'Axe inconnu : '.implode(', ', $unknown)]);
        }
        $axes = array_filter($data['axes'] ?? [], fn ($v) => $v !== null);
        $families = array_values($data['families'] ?? []);

        return [
            'name' => $data['name'],
            'category' => $data['category'] ?? null,
            'axes' => $axes,
            'families' => $families,
            'price_chf' => $data['price_chf'] ?? null,
            'price_volume_cl' => isset($data['price_chf'], $data['price_volume_cl']) ? (int) $data['price_volume_cl'] : null,
        ] + (isset($data['abv']) ? ['abv' => (float) $data['abv']] : []) + (($data['estimated'] ?? false) && ($axes || $families) ? ['estimated' => true] : []);
    }
}
