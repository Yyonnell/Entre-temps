<?php

namespace Tests\Feature;

use App\Models\Bottle;
use App\Models\Category;
use App\Models\Tag;
use App\Models\TagSynonym;
use App\Support\CategoryFields;
use Database\Seeders\E2eSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Mission 1b-A : projection publique étendue (liste blanche) et données de la carte. */
class CardCatalogTest extends TestCase
{
    use RefreshDatabase;

    private string $cookie;

    /** Liste blanche EXACTE des champs d'une référence vue par un invité. */
    private const PUBLIC_KEYS = [
        'id', 'name', 'brand', 'expression', 'producer', 'distillery', 'bottler', 'bottlerType',
        'category', 'categoryKey', 'subcategory', 'country', 'region', 'abv', 'age', 'ageYears',
        'vintage', 'bottledYear', 'edition', 'batch', 'cask', 'volumeMl', 'character', 'description',
        'nose', 'palate', 'finish', 'story', 'storyTitle', 'typeDetails', 'tags', 'aromaFamilies',
        'signature', 'axes', 'certainty', 'sources', 'externalRatings', 'addedAt', 'photo',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(E2eSeeder::class);
        [, $token] = $this->newLink();
        $this->cookie = $this->openCardSession($token);
    }

    private function catalog(): TestResponse
    {
        return $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->cookie)
            ->getJson('/api/card/bottles')->assertOk();
    }

    /** @return array<string, mixed> */
    private function bottle(string $name): array
    {
        return collect($this->catalog()->json('bottles'))->firstWhere('name', $name);
    }

    public function test_each_bottle_exposes_exactly_the_whitelisted_fields(): void
    {
        foreach ($this->catalog()->json('bottles') as $bottle) {
            $this->assertSame(self::PUBLIC_KEYS, array_keys($bottle), 'Champ ajouté ou retiré sans mise à jour de la liste blanche');
        }
    }

    /** Sous-clés exactes de la photo : aucun chemin, aucune donnée privée du média (décision 0015). */
    public function test_photo_exposes_only_urls_and_transparency_flag(): void
    {
        foreach ($this->catalog()->json('bottles') as $bottle) {
            $this->assertSame(['thumb', 'detail', 'transparent'], array_keys($bottle['photo']));
            $this->assertIsBool($bottle['photo']['transparent']);
        }
    }

    public function test_type_details_are_filtered_and_labelled(): void
    {
        $glen = $this->bottle('Glen d’Or 18 ans');
        $keys = array_column($glen['typeDetails'], 'key');

        $this->assertSame(['whisky_style', 'peat_level', 'natural_colour'], $keys);
        $this->assertNotContains('secret_key', $keys);
        $this->assertSame('Non tourbé', $glen['typeDetails'][1]['value']);
        $this->assertSame('none', $glen['typeDetails'][1]['code']);

        $gin = $this->bottle('Sylve Botanique');
        $this->assertSame(['Genévrier', 'Citron', 'Coriandre', 'Fleur de sureau'], $gin['typeDetails'][1]['value']);
    }

    public function test_category_fields_reject_invalid_values(): void
    {
        $clean = CategoryFields::sanitize('whisky', [
            'peat_level' => 'volcanique', 'cask_strength' => 'oui', 'whisky_style' => 'single_malt', 'botanicals' => ['x'],
        ]);
        $this->assertSame(['whisky_style' => 'single_malt'], $clean);
        $this->assertSame([], CategoryFields::sanitize('inconnue', ['peat_level' => 'none']));
        $this->assertSame([], CategoryFields::sanitize('gin', ['botanicals' => ['  ', '']]));
        $this->assertSame(
            ['vermouth_style' => 'rosso', 'base_wine' => 'Trebbiano', 'botanicals' => ['absinthe'], 'bitterness' => 'marked', 'sweetness' => 'dry'],
            CategoryFields::sanitize('vermouths-et-aperitifs', ['vermouth_style' => 'rosso', 'base_wine' => 'Trebbiano', 'botanicals' => ['absinthe'], 'bitterness' => 'marked', 'sweetness' => 'dry', 'peat_level' => 'none', 'bitterness_x' => 1]),
        );
    }

    public function test_absent_and_unknown_axes_are_distinct(): void
    {
        $glen = $this->bottle('Glen d’Or 18 ans');
        $this->assertSame(0, $glen['axes']['fume']['value'], '0 = absent, envoyé');

        $casa = $this->bottle('Casa Azur Reposado');
        $this->assertArrayNotHasKey('complexite', $casa['axes'], 'inconnu = non envoyé');
    }

    public function test_signature_groups_descriptors_by_family(): void
    {
        $casa = $this->bottle('Casa Azur Reposado');
        $this->assertSame([
            ['family' => 'gourmand', 'descriptors' => ['Vanille', 'Caramel']],
            // « Agave » est un mot-clé de la bouteille, rattaché à la famille minérale.
            ['family' => 'mineral', 'descriptors' => ['Agave']],
        ], collect($casa['signature'])->sortBy('family')->values()->all());
    }

    public function test_sources_certainty_and_external_ratings_are_public_but_filtered(): void
    {
        $glen = $this->bottle('Glen d’Or 18 ans');

        $this->assertSame(['abv' => 'sourced', 'age' => 'sourced', 'nose' => 'estimated'], $glen['certainty']);

        $titles = array_column($glen['sources'], 'title');
        $this->assertContains('Guide fictif des single malts', $titles);
        $unsafe = collect($glen['sources'])->firstWhere('title', 'Source de test');
        $this->assertNull($unsafe['url'], 'Seuls les liens http(s) sont publiés');

        $this->assertEquals(88, $glen['externalRatings'][0]['score']);
        $this->assertEquals(100, $glen['externalRatings'][0]['scaleMax']);
        $this->assertSame('Guide fictif des single malts', $glen['externalRatings'][0]['source']['title']);
    }

    public function test_only_present_categories_and_reference_data_are_sent(): void
    {
        $json = $this->catalog();
        $keys = array_column($json->json('categories'), 'key');
        $this->assertSame(['whisky', 'rhum', 'gin', 'cognac', 'tequila', 'mezcal'], $keys);
        $this->assertNotContains('calvados', $keys, 'Catégorie vide : jamais proposée');
        $this->assertTrue(Category::query()->where('slug', 'calvados')->exists());
        $this->assertTrue(Category::query()->where('slug', 'eaux-de-vie')->exists());

        $this->assertSame('Fumé', collect($json->json('axes'))->firstWhere('key', 'fume')['label']);
        $this->assertCount(8, $json->json('families'));
    }

    public function test_synonyms_of_card_tags_are_sent(): void
    {
        TagSynonym::query()->create(['tag_id' => Tag::query()->where('label', 'Vanille')->value('id'), 'term' => 'vanillé']);
        $orphan = Tag::query()->create(['label' => 'Tag hors carte']);
        TagSynonym::query()->create(['tag_id' => $orphan->id, 'term' => 'invisible']);

        $synonyms = $this->catalog()->json('synonyms');
        $this->assertContains(['term' => 'vanillé', 'tag' => 'Vanille'], $synonyms);
        $this->assertNotContains('invisible', array_column($synonyms, 'term'));
    }

    public function test_associations_are_sent_apart_from_true_synonyms(): void
    {
        $vanille = Tag::query()->where('label', 'Vanille')->value('id');
        TagSynonym::query()->create(['tag_id' => $vanille, 'term' => 'vanillé']);
        TagSynonym::query()->create(['tag_id' => $vanille, 'term' => 'pâtissier', 'kind' => TagSynonym::ASSOCIATION]);

        $json = $this->catalog();
        $this->assertSame(['vanillé'], array_column($json->json('synonyms'), 'term'));
        $this->assertSame([['term' => 'pâtissier', 'tag' => 'Vanille']], $json->json('associations'));
    }

    public function test_finished_or_unpublished_bottles_leave_the_card_immediately(): void
    {
        Bottle::query()->where('name', 'Sylve Botanique')->update(['status' => Bottle::STATUS_FINISHED]);
        Bottle::query()->where('name', 'Kumo Harmony')->update(['published_at' => null]);

        $names = array_column($this->catalog()->json('bottles'), 'name');
        $this->assertCount(6, $names);
        $this->assertNotContains('Sylve Botanique', $names);
        $this->assertNotContains('Kumo Harmony', $names);
        $this->assertNotContains('gin', array_column($this->catalog()->json('categories'), 'key'));
    }

    public function test_unvalidated_story_and_its_title_stay_private(): void
    {
        Bottle::query()->where('name', 'Glen d’Or 18 ans')->update(['story_title' => 'TITRE-NON-VALIDE', 'story_validated_at' => null]);
        $json = $this->catalog()->getContent();
        $this->assertStringNotContainsString('TITRE-NON-VALIDE', $json);
        $this->assertStringNotContainsString('maître de chai', $json);
    }
}
