<?php

namespace App\Support;

/**
 * Caractéristiques propres à chaque type de spiritueux (colonne `bottles.type_details`).
 *
 * Une seule source de vérité pour la fiche, la carte, la future saisie (1b-B)
 * et l'import ETIF (1c). Seules les clés décrites ici, avec une valeur valide,
 * sont conservées : tout le reste est ignoré.
 *
 * Valeur absente = inconnue. Une valeur « none » (ex. tourbe) signifie « absent »,
 * ce qui n'est pas la même chose qu'« inconnu ».
 *
 * Types : `enum` (une valeur de `options`), `list` (liste de textes courts),
 * `bool` (oui/non), `text` (texte court).
 */
final class CategoryFields
{
    private const STILLS = ['pot' => 'Alambic à repasse', 'column' => 'Colonne', 'mixed' => 'Alambic et colonne'];

    private const AGAVE_COOKING = [
        'earth_pit' => 'Four en terre', 'masonry_oven' => 'Four maçonné', 'autoclave' => 'Autoclave', 'diffuser' => 'Diffuseur',
    ];

    /**
     * @return array<string, array<string, array{label: string, type: string, options?: array<string, string>}>>
     */
    public static function definitions(): array
    {
        return [
            'whisky' => [
                'whisky_style' => ['label' => 'Style', 'type' => 'enum', 'options' => [
                    'single_malt' => 'Single malt', 'blended_malt' => 'Blended malt', 'blend' => 'Blend',
                    'single_grain' => 'Single grain', 'bourbon' => 'Bourbon', 'rye' => 'Rye', 'other' => 'Autre',
                ]],
                // Tourbé ≠ fumé : la tourbe est décrite ici, la fumée par l'axe « Fumé ».
                'peat_level' => ['label' => 'Tourbe', 'type' => 'enum', 'options' => [
                    'none' => 'Non tourbé', 'light' => 'Légèrement tourbé', 'medium' => 'Moyennement tourbé', 'heavy' => 'Fortement tourbé',
                ]],
                'cask_strength' => ['label' => 'Brut de fût', 'type' => 'bool'],
                'non_chill_filtered' => ['label' => 'Non filtré à froid', 'type' => 'bool'],
                'natural_colour' => ['label' => 'Couleur naturelle', 'type' => 'bool'],
                'still_type' => ['label' => 'Distillation', 'type' => 'enum', 'options' => self::STILLS],
            ],
            'rhum' => [
                'raw_material' => ['label' => 'Matière première', 'type' => 'enum', 'options' => [
                    'molasses' => 'Mélasse', 'cane_juice' => 'Pur jus de canne', 'cane_honey' => 'Miel de canne', 'cane_syrup' => 'Sirop de canne',
                ]],
                'still_type' => ['label' => 'Distillation', 'type' => 'enum', 'options' => self::STILLS],
                // Douceur perçue ≠ sucre ajouté.
                'added_sugar' => ['label' => 'Sucre ajouté', 'type' => 'enum', 'options' => [
                    'none' => 'Sans sucre ajouté', 'added' => 'Sucre ajouté',
                ]],
            ],
            'gin' => [
                'gin_style' => ['label' => 'Style', 'type' => 'enum', 'options' => [
                    'london_dry' => 'London dry', 'distilled' => 'Distilled gin', 'compound' => 'Gin composé',
                    'old_tom' => 'Old Tom', 'navy_strength' => 'Navy strength', 'other' => 'Autre',
                ]],
                'botanicals' => ['label' => 'Botaniques', 'type' => 'list'],
            ],
            'tequila' => [
                'tequila_class' => ['label' => 'Classe', 'type' => 'enum', 'options' => [
                    'blanco' => 'Blanco', 'joven' => 'Joven', 'reposado' => 'Reposado', 'anejo' => 'Añejo',
                    'extra_anejo' => 'Extra añejo', 'cristalino' => 'Cristalino',
                ]],
                'agave_species' => ['label' => 'Agave', 'type' => 'list'],
                'agave_cooking' => ['label' => 'Cuisson de l’agave', 'type' => 'enum', 'options' => self::AGAVE_COOKING],
                'additive_free' => ['label' => 'Sans additif', 'type' => 'bool'],
            ],
            'mezcal' => [
                'mezcal_category' => ['label' => 'Catégorie', 'type' => 'enum', 'options' => [
                    'mezcal' => 'Mezcal', 'artesanal' => 'Mezcal artesanal', 'ancestral' => 'Mezcal ancestral',
                ]],
                'agave_species' => ['label' => 'Agave', 'type' => 'list'],
                'agave_cooking' => ['label' => 'Cuisson de l’agave', 'type' => 'enum', 'options' => self::AGAVE_COOKING],
            ],
            'cognac' => [
                'cru' => ['label' => 'Cru', 'type' => 'enum', 'options' => [
                    'grande_champagne' => 'Grande Champagne', 'petite_champagne' => 'Petite Champagne',
                    'fine_champagne' => 'Fine Champagne', 'borderies' => 'Borderies', 'fins_bois' => 'Fins Bois',
                    'bons_bois' => 'Bons Bois', 'bois_ordinaires' => 'Bois ordinaires',
                ]],
            ],
            'armagnac' => [
                'appellation' => ['label' => 'Appellation', 'type' => 'enum', 'options' => [
                    'bas_armagnac' => 'Bas-Armagnac', 'tenareze' => 'Armagnac-Ténarèze', 'haut_armagnac' => 'Haut-Armagnac', 'armagnac' => 'Armagnac',
                ]],
                'still_type' => ['label' => 'Distillation', 'type' => 'enum', 'options' => [
                    'column' => 'Alambic armagnacais', 'pot' => 'Double distillation',
                ]],
            ],
            'calvados' => [
                'appellation' => ['label' => 'Appellation', 'type' => 'enum', 'options' => [
                    'calvados' => 'Calvados', 'pays_d_auge' => 'Calvados Pays d’Auge', 'domfrontais' => 'Calvados Domfrontais',
                ]],
            ],
            'eaux-de-vie' => [
                'fruit' => ['label' => 'Fruit', 'type' => 'text'],
            ],
            'vodka' => [
                'base_material' => ['label' => 'Matière première', 'type' => 'text'],
            ],
            'liqueurs' => [
                'base_spirit' => ['label' => 'Base', 'type' => 'text'],
            ],
            'vermouths-et-aperitifs' => [
                'vermouth_style' => ['label' => 'Style', 'type' => 'enum', 'options' => [
                    'rosso' => 'Rosso (rouge)', 'bianco' => 'Bianco (blanc)', 'extra_dry' => 'Extra dry', 'rose' => 'Rosé',
                    'ambre' => 'Ambré', 'quinquina' => 'Quinquina', 'americano' => 'Americano', 'bitter' => 'Bitter apéritif', 'other' => 'Autre',
                ]],
                'base_wine' => ['label' => 'Vin de base', 'type' => 'text'],
                'botanicals' => ['label' => 'Principales botaniques', 'type' => 'list'],
                'bitterness' => ['label' => 'Amertume', 'type' => 'enum', 'options' => [
                    'none' => 'Absente', 'light' => 'Légère', 'marked' => 'Marquée', 'intense' => 'Intense',
                ]],
                // Douceur perçue ≠ sucre ajouté.
                'sweetness' => ['label' => 'Douceur', 'type' => 'enum', 'options' => [
                    'dry' => 'Sec', 'off_dry' => 'Demi-sec', 'medium' => 'Moelleux', 'sweet' => 'Doux',
                ]],
            ],
        ];
    }

    /** @return array<string, array{label: string, type: string, options?: array<string, string>}> */
    public static function for(?string $categorySlug): array
    {
        return self::definitions()[$categorySlug ?? ''] ?? [];
    }

    /**
     * Garde uniquement les clés connues de la catégorie, avec des valeurs valides.
     *
     * @param  array<string, mixed>|null  $details
     * @return array<string, string|bool|list<string>>
     */
    public static function sanitize(?string $categorySlug, ?array $details): array
    {
        $clean = [];
        foreach (self::for($categorySlug) as $key => $def) {
            if (! array_key_exists($key, $details ?? [])) {
                continue;
            }
            $value = $details[$key];
            $ok = match ($def['type']) {
                'enum' => is_string($value) && array_key_exists($value, $def['options'] ?? []),
                'bool' => is_bool($value),
                'text' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 120,
                'list' => is_array($value) && array_is_list($value) && count($value) <= 30,
                default => false,
            };
            if (! $ok) {
                continue;
            }
            if ($def['type'] === 'list') {
                $value = array_values(array_filter(
                    array_map(fn ($v) => is_string($v) ? trim($v) : '', $value),
                    fn (string $v) => $v !== '' && mb_strlen($v) <= 80,
                ));
                if ($value === []) {
                    continue;
                }
            }
            $clean[$key] = is_string($value) ? trim($value) : $value;
        }

        return $clean;
    }

    /**
     * Version lisible pour la fiche : libellé et valeur affichable, dans l'ordre défini.
     *
     * @param  array<string, mixed>|null  $details
     * @return list<array{key: string, label: string, value: string|list<string>, code: string|bool|null}>
     */
    public static function present(?string $categorySlug, ?array $details): array
    {
        $defs = self::for($categorySlug);
        $out = [];
        foreach (self::sanitize($categorySlug, $details) as $key => $value) {
            $def = $defs[$key];
            $out[] = [
                'key' => $key,
                'label' => $def['label'],
                'value' => match ($def['type']) {
                    'enum' => $def['options'][$value],
                    'bool' => $value ? 'Oui' : 'Non',
                    default => $value,
                },
                // Code brut (enum, bool) pour les filtres et la recherche ; null pour le texte libre.
                'code' => in_array($def['type'], ['enum', 'bool'], true) ? $value : null,
            ];
        }

        return $out;
    }
}
