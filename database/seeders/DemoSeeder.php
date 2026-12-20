<?php

namespace Database\Seeders;

use App\Models\Acquisition;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Category;
use App\Models\Media;
use App\Models\OwnerRating;
use App\Models\Tag;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Jeu de DÉMONSTRATION : les 8 références fictives de la maquette.
 * Toutes les lignes portent is_demo = true. Interdit en PRODUCTION.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Le jeu de démonstration est interdit en production.');
        }

        $this->call(ReferenceDataSeeder::class);

        $axisIds = Axis::query()->orderBy('sort_order')->pluck('id')->all();
        $families = AromaFamily::query()->pluck('id', 'key');

        foreach ($this->bottles() as $n => $d) {
            $bottle = Bottle::query()->create([
                'uuid' => (string) Str::uuid7(),
                'category_id' => Category::query()->where('slug', Str::slug($d['category']))->value('id'),
                'status' => Bottle::STATUS_AVAILABLE,
                'name' => $d['name'],
                'country' => $d['origin'],
                'abv' => $d['abv'],
                'age_statement' => $d['age'] ?: null,
                'description' => $d['description'],
                'nose' => $d['nose'],
                'palate' => $d['palate'],
                'finish' => $d['finish'],
                'story_text' => $d['story'] ?: null,
                'story_validated_at' => $d['story'] ? now() : null,
                'published_at' => now(),
                'is_demo' => true,
            ]);

            foreach ($d['tags'] as $label) {
                $bottle->tags()->attach(Tag::query()->firstOrCreate(['label' => $label])->id);
            }
            $bottle->aromaFamilies()->attach(collect($d['families'])->map(fn ($k) => $families[$k])->all());

            foreach ($d['profile'] as $i => $value) {
                BottleAxisValue::query()->create([
                    'bottle_id' => $bottle->id, 'axis_id' => $axisIds[$i], 'value' => $value, 'certainty' => 'estimated',
                ]);
            }

            $this->attachPhoto($bottle, $n + 1);

            Acquisition::query()->create(['bottle_id' => $bottle->id, 'price_chf' => $d['price'], 'is_demo' => true]);
            if ($d['score'] !== null) {
                OwnerRating::query()->create([
                    'bottle_id' => $bottle->id, 'rated_on' => now()->subMonth()->toDateString(),
                    'score_100' => $d['score'], 'comment' => $d['note'] ?: null, 'is_demo' => true,
                ]);
            }
        }
    }

    private function attachPhoto(Bottle $bottle, int $n): void
    {
        $source = database_path("seeders/demo/bottle-{$n}.webp");
        $bytes = file_get_contents($source);
        [$w, $h] = getimagesize($source) ?: [null, null];

        foreach (['thumb', 'detail'] as $variant) {
            $uuid = (string) Str::uuid7();
            $path = "media/{$bottle->uuid}/{$uuid}.webp";
            Storage::disk('local')->put($path, $bytes);

            Media::query()->create([
                'uuid' => $uuid, 'bottle_id' => $bottle->id, 'kind' => 'harmonized', 'variant' => $variant,
                'path' => $path, 'mime' => 'image/webp', 'width' => $w, 'height' => $h,
                'sha256' => hash('sha256', $bytes), 'guest_visible' => true, 'is_demo' => true,
            ]);
        }
    }

    /** @return list<array<string, mixed>> Données reprises de la maquette (fictives). */
    private function bottles(): array
    {
        return [
            ['name' => 'Glen d’Or 18 ans', 'category' => 'Whisky', 'origin' => 'Écosse', 'abv' => 43, 'age' => '18 ans', 'tags' => ['Fruité', 'Boisé', 'Vanille'], 'families' => ['fruite', 'boise', 'gourmand'], 'description' => 'Un profil ample et équilibré, révélant des notes de fruits mûrs et de bois doux.', 'nose' => 'Pomme, vanille et noisette.', 'palate' => 'Fruits mûrs et bois fondu.', 'finish' => 'Longue, légèrement épicée.', 'story' => 'Dans ce récit de démonstration, le maître de chai choisit un ancien fût de chêne pour donner à cette expression un caractère plus discret et velouté. L’équilibre devient le fil conducteur de la cuvée.', 'profile' => [4, 4, 3, 2, 1, 3, 4, 1], 'price' => 95, 'score' => 90, 'note' => 'Très bel équilibre.'],
            ['name' => 'Port Royal Réserve', 'category' => 'Rhum', 'origin' => 'Jamaïque', 'abv' => 46, 'age' => '12 ans', 'tags' => ['Fruits exotiques', 'Épicé', 'Complexe'], 'families' => ['fruite', 'epice'], 'description' => 'Un rhum de caractère, expressif et généreusement fruité.', 'nose' => 'Ananas, orange et épices.', 'palate' => 'Fruits tropicaux, caramel et épices chaudes.', 'finish' => 'Persistante et fruitée.', 'story' => 'Dans ce récit de démonstration, un assemblage est imaginé autour de deux rhums aux caractères opposés : l’un très fruité, l’autre plus épicé. Leur rencontre donne son identité à la cuvée.', 'profile' => [5, 2, 3, 4, 1, 5, 5, 2], 'price' => 115, 'score' => 93, 'note' => 'Beaucoup de personnalité.'],
            ['name' => 'Sylve Botanique', 'category' => 'Gin', 'origin' => 'Suisse', 'abv' => 45, 'age' => '', 'tags' => ['Herbacé', 'Agrumes', 'Floral'], 'families' => ['vegetal', 'fruite', 'floral'], 'description' => 'Un gin frais, porté par les notes botaniques et une élégante touche d’agrumes.', 'nose' => 'Genévrier et zeste de citron.', 'palate' => 'Herbes fines et fleurs.', 'finish' => 'Fraîche et sèche.', 'story' => '', 'profile' => [2, 1, 1, 2, 1, 3, 3, 5], 'price' => 65, 'score' => 85, 'note' => 'Frais et précis.'],
            ['name' => 'Casa Azur Reposado', 'category' => 'Tequila', 'origin' => 'Mexique', 'abv' => 40, 'age' => 'Reposado', 'tags' => ['Agave', 'Vanille', 'Caramel'], 'families' => ['mineral', 'gourmand'], 'description' => 'Une expression douce de l’agave aux nuances boisées.', 'nose' => 'Agave cuit et vanille.', 'palate' => 'Caramel, herbes et bois.', 'finish' => 'Douce et ronde.', 'story' => '', 'profile' => [2, 3, 4, 2, 1, 3, 3, 3], 'price' => 140, 'score' => null, 'note' => ''],
            ['name' => 'Kumo Harmony', 'category' => 'Whisky', 'origin' => 'Japon', 'abv' => 43, 'age' => '', 'tags' => ['Floral', 'Fruité', 'Équilibré'], 'families' => ['floral', 'fruite'], 'description' => 'Un profil délicat, soyeux et nuancé, aux accents de fruits blancs.', 'nose' => 'Poire et fleurs.', 'palate' => 'Miel, fruits blancs et épices fines.', 'finish' => 'Fine et persistante.', 'story' => '', 'profile' => [4, 2, 3, 2, 1, 2, 4, 3], 'price' => 125, 'score' => 91, 'note' => 'Très fin.'],
            ['name' => 'Maison d’Ambre XO', 'category' => 'Cognac', 'origin' => 'France', 'abv' => 40, 'age' => 'XO', 'tags' => ['Fruits secs', 'Boisé', 'Épicé'], 'families' => ['fruite', 'boise', 'epice'], 'description' => 'Une expression ronde évoquant les fruits secs et le chêne.', 'nose' => 'Abricot sec, noix.', 'palate' => 'Fruits confits, bois doux.', 'finish' => 'Chaleureuse.', 'story' => '', 'profile' => [4, 5, 4, 3, 1, 4, 4, 1], 'price' => 110, 'score' => null, 'note' => ''],
            ['name' => 'Canne des Îles', 'category' => 'Rhum', 'origin' => 'Martinique', 'abv' => 45, 'age' => '', 'tags' => ['Herbacé', 'Boisé', 'Épicé'], 'families' => ['vegetal', 'boise', 'epice'], 'description' => 'Un style de rhum marqué par des notes végétales, boisées et épicées.', 'nose' => 'Canne et herbes.', 'palate' => 'Bois et épices.', 'finish' => 'Sèche et végétale.', 'story' => '', 'profile' => [2, 4, 2, 4, 1, 4, 4, 5], 'price' => 79, 'score' => 87, 'note' => ''],
            ['name' => 'Sierra de Niebla', 'category' => 'Mezcal', 'origin' => 'Mexique', 'abv' => 47, 'age' => '', 'tags' => ['Fumé', 'Agave', 'Minéral'], 'families' => ['fume', 'mineral'], 'description' => 'Un profil fumé et minéral, à la personnalité affirmée.', 'nose' => 'Agave et fumée.', 'palate' => 'Minéral, végétal.', 'finish' => 'Longue et fumée.', 'story' => '', 'profile' => [1, 1, 1, 3, 5, 4, 4, 4], 'price' => 89, 'score' => null, 'note' => ''],
        ];
    }
}
