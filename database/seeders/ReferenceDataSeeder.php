<?php

namespace Database\Seeders;

use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Category;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/** Données de référence (toutes les installations, y compris PRODUCTION). Idempotent. */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $categories = ['Whisky', 'Rhum', 'Gin', 'Cognac', 'Armagnac', 'Tequila', 'Mezcal', 'Vodka', 'Autres spiritueux', 'Liqueurs'];
        foreach ($categories as $i => $name) {
            Category::query()->updateOrCreate(['slug' => Str::slug($name)], ['name' => $name, 'sort_order' => $i]);
        }

        // Axes du profil gustatif (intensité perçue, pas une note de qualité).
        $axes = [
            'fruite' => 'Fruité', 'boise' => 'Boisé', 'douceur' => 'Douceur perçue', 'epices' => 'Épices',
            'fume' => 'Fumé / tourbé', 'intensite' => 'Intensité', 'complexite' => 'Complexité', 'fraicheur' => 'Fraîcheur / végétal',
        ];
        $i = 0;
        foreach ($axes as $key => $label) {
            Axis::query()->updateOrCreate(['key' => $key], ['label' => $label, 'sort_order' => $i++]);
        }

        // Familles aromatiques, alignées sur les pictogrammes de la maquette.
        $families = [
            'fruite' => 'Fruité', 'boise' => 'Boisé', 'gourmand' => 'Gourmand', 'epice' => 'Épicé',
            'fume' => 'Fumé / tourbé', 'floral' => 'Floral', 'vegetal' => 'Végétal', 'mineral' => 'Minéral / agave',
        ];
        $i = 0;
        foreach ($families as $key => $label) {
            AromaFamily::query()->updateOrCreate(['key' => $key], ['label' => $label, 'sort_order' => $i++]);
        }
    }
}
