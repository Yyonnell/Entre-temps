<?php

namespace Tests\Feature;

use App\Ai\AiSettings;
use App\Ai\Api\ApiReply;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Label\BottleReading;
use App\Ai\TrialScope;
use App\Merchant\PageText;
use App\Merchant\PublicFetch;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\FieldProvenance;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Décision 0078 : ajout par deux photos. Aucun appel réel : moteur et page fictifs. */
class BottleReadingTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /** @var array<string, mixed> */
    public array $answer = [];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        config(['entretemps.ai.gemini_environments' => ['testing'], 'entretemps.ai.gemini_api_key' => 'cle-fictive-de-test']);
        AiSettings::put(['enabled' => true, 'provider' => 'api_gemini', 'monthly_cap_chf' => 5, 'job_cap_chf' => 0.5, 'daily_jobs' => 20]);
        TrialScope::open($this->admin);
        $test = $this;
        $this->app->bind(GeminiClient::class, fn () => new class($test) implements GeminiClient
        {
            public function __construct(private BottleReadingTest $test) {}

            public function generate(string $model, array $body, ?int $timeout = null): ApiReply
            {
                $this->test->calls[] = $body;

                return new ApiReply('end_turn', (string) json_encode($this->test->answer), $model, 3000, 400);
            }
        });
        $this->app->bind(PublicFetch::class, fn () => new class extends PublicFetch
        {
            protected function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }

            protected function peer(Response $response): ?string
            {
                return '93.184.216.34';
            }
        });
        $this->answer = $this->reply();
    }

    /** @param  array<string, mixed>  $change */
    private function reply(array $change = []): array
    {
        $f = fn ($field, $value, $origin = 'etiquette') => ['field' => $field, 'value' => $value, 'confidence' => 0.9, 'origine' => $origin];

        return $change + [
            'readable' => true, 'identite_certaine' => true, 'candidats' => [], 'type' => 'rhum', 'sous_type' => '',
            'fields' => [$f('name', 'Rhum Fictif Ambré 12 ans'), $f('abv', '43,5 %'), $f('volume_ml', '70 cl', 'page'), $f('cask', 'Fût de tokay', 'page'), $f('country', 'Martinique', 'deduit'),
                $f('nose', 'Vanille et poire', 'deduit'), $f('region', 'Vallée inventée', 'page'), $f('prix', '50'), $f('age_years', 'douze')],
            'histoire' => ['passage' => ''],
        ];
    }

    private function photo(string $name = 'face.jpg'): UploadedFile
    {
        return new UploadedFile(base_path('tests/fixtures/gps-fictif.jpg'), $name, 'image/jpeg', null, true);
    }

    /** @param  array<string, mixed>  $data */
    private function read(array $data = []): array
    {
        return $this->actingAs($this->admin)->post('/gestion/api/ia-directe/etiquettes', $data + ['face' => $this->photo()], ['Accept' => 'application/json'])->assertOk()->json();
    }

    private function site(string $html): void
    {
        Http::fake(['exemple-fictif.ch/robots.txt' => Http::response('', 404), 'exemple-fictif.ch/*' => Http::response($html, 200, ['Content-Type' => 'text/html'])]);
    }

    public function test_two_photos_and_a_page_are_read_in_one_bounded_call_and_nothing_is_written(): void
    {
        $this->site('<html><head><title>Rhum Fictif Ambré 12 ans</title></head><body><nav>Panier 99 CHF</nav><h1>Rhum Fictif Ambré 12 ans</h1><p>Affiné en fût de Tokay, bouteille de 70 cl.</p><p>La distillerie fictive a rouvert ses portes en 1987 après un incendie.</p><script>vol()</script></body></html>');
        // Un récit et un titre ajoutés par le modèle à côté d'un passage authentique ne sont jamais repris.
        $this->answer = $this->reply(['histoire' => ['titre' => 'Le corsaire', 'texte' => 'Créé par un corsaire en 1712.', 'passage' => 'la DISTILLERIE fictive a rouvert ses portes en 1987, après un incendie']]);
        $before = Bottle::query()->count();
        $r = $this->read(['dos' => $this->photo('dos.jpg'), 'lien' => 'https://www.exemple-fictif.ch/rhum']);
        $this->assertCount(1, $this->calls);
        $this->assertSame(1, DB::table('ai_ledger')->where('entry', 'reservation')->where('usage', 'enrichissement')->count());
        $parts = $this->calls[0]['contents'][0]['parts'];
        $this->assertCount(3, $parts, 'données puis deux photos');
        // Réencodées : ni position ni appareil.
        $this->assertStringNotContainsString('Exif', base64_decode($parts[1]['inlineData']['data']));
        $this->assertStringContainsString('Tokay', $parts[0]['text']);
        $this->assertStringNotContainsString('Panier', $parts[0]['text']);
        $this->assertStringNotContainsString('vol()', $parts[0]['text']);

        $this->assertEquals([
            'name' => ['Rhum Fictif Ambré 12 ans', 'etiquette'], 'abv' => [43.5, 'etiquette'], 'volume_ml' => [700, 'page'], 'cask' => ['Fût de tokay', 'page'],
            'country' => ['Martinique', 'deduit'], 'region' => ['Vallée inventée', 'deduit'],
        ], collect($r['fields'])->mapWithKeys(fn ($f) => [$f['field'] => [$f['value'], $f['origin']]])->all(), 'ni nez imaginé, ni prix, ni âge illisible ; une source introuvable devient une déduction');
        $this->assertLessThanOrEqual(0.5, collect($r['fields'])->firstWhere('field', 'region')['confidence']);
        $this->assertSame(['rhum', null, []], [$r['category'], $r['subcategory'], $r['candidates']]);
        $this->assertSame(['title' => null, 'text' => 'La distillerie fictive a rouvert ses portes en 1987 après un incendie.', 'origin' => 'page'], $r['story']);
        $this->assertSame('exemple-fictif.ch', $r['page']['site']);
        $this->assertSame($before, Bottle::query()->count());
    }

    public function test_an_ambiguous_identity_is_chosen_by_the_host_and_a_story_needs_a_written_proof(): void
    {
        $this->answer = $this->reply(['identite_certaine' => false, 'candidats' => ['Rhum Fictif Ambré', 'Rhum Fictif Ambré Brut'],
            'histoire' => ['passage' => 'Le Brut a dormi douze ans en fût de tokay']]);
        $this->site('<html><head><title>Rhum Fictif</title></head><body><h1>Rhum Fictif</h1><p>Le Brut a dormi douze ans en fût de tokay.</p></body></html>');
        $r = $this->read(['lien' => 'https://exemple-fictif.ch/a']);
        $this->assertCount(2, $this->calls[0]['contents'][0]['parts'], 'une seule photo suffit');
        $this->assertSame(['Rhum Fictif Ambré', 'Rhum Fictif Ambré Brut'], $r['candidates']);
        // Degré, fût, contenance ou anecdote pourraient être ceux de l'autre édition : rien n'en est proposé.
        $this->assertSame(['country', 'region'], collect($r['fields'])->pluck('field')->sort()->values()->all());
        $this->assertNull($r['story']);

        // Passage absent de la page : anecdote écartée. Page illisible : dite, et les photos suffisent.
        $this->answer = $this->reply(['histoire' => ['passage' => 'créé par un corsaire en 1712']]);
        $this->assertNull($this->read(['lien' => 'https://exemple-fictif.ch/a'])['story']);
        $r = $this->read(['lien' => 'http://127.0.0.1/a']);
        $this->assertStringContainsString('Lien non lu', $r['page_message']);
        $this->assertNotSame([], $r['fields']);
        // Les mêmes photos relues dans l'heure reprennent la réponse, sans nouvel appel.
        $calls = count($this->calls);
        $this->answer = ['readable' => false];
        $this->assertNotSame([], $this->read(['lien' => 'http://127.0.0.1/a'])['fields']);
        $this->assertCount($calls, $this->calls);
        Cache::flush();
        TrialScope::open($this->admin);
        $this->assertStringContainsString('illisible', $this->read()['message']);
    }

    public function test_a_missing_type_is_only_proposed_and_an_existing_one_is_reused(): void
    {
        $before = Category::query()->count();
        $ask = function (array $change) {
            Cache::flush();
            TrialScope::open($this->admin);
            $this->answer = $this->reply($change);

            return $this->read();
        };
        $r = $ask(['type' => '', 'notion_nouvelle' => 'Pisco', 'notion_pourquoi' => 'L’étiquette porte « Pisco », absent des types.']);
        $this->assertNull($r['category']);
        $this->assertSame(['kind' => 'category', 'label' => 'Pisco', 'parent' => null, 'why' => 'L’étiquette porte « Pisco », absent des types.'], $r['proposal']);
        // Notion existante : réutilisée. Sans raison, ou identité incertaine : rien.
        $this->assertSame(['rhum', null], [($x = $ask(['type' => '', 'notion_nouvelle' => 'RHUMS', 'notion_pourquoi' => 'Écrit sur l’étiquette.']))['category'], $x['proposal']]);
        $this->assertNull($ask(['type' => '', 'notion_nouvelle' => 'Pisco', 'notion_pourquoi' => ''])['proposal']);
        $this->assertNull($ask(['type' => '', 'notion_nouvelle' => 'Pisco', 'notion_pourquoi' => 'Une raison assez longue.', 'identite_certaine' => false])['proposal']);
        $this->assertSame($before, Category::query()->count());
    }

    public function test_tasting_texts_are_exact_extracts_of_the_page_or_nothing(): void
    {
        $this->site('<html><head><title>Rhum Fictif</title></head><body><h1>Rhum Fictif</h1><p>Nez : vanille douce et poire mûre. Bouche ample.</p></body></html>');
        $f = fn ($field, $value, $origin) => ['field' => $field, 'value' => $value, 'confidence' => 0.9, 'origine' => $origin];
        $this->answer = $this->reply(['fields' => [$f('nose', 'Vanille douce et poire mûre', 'page'), $f('palate', 'Un cacao long et rond', 'page'), $f('finish', 'Finale épicée', 'etiquette'), $f('description', 'Un rhum rare', 'deduit')]]);
        $r = $this->read(['lien' => 'https://exemple-fictif.ch/a']);
        $this->assertSame([['nose', 'vanille douce et poire mûre.', 'page']], array_map(fn ($x) => [$x['field'], $x['value'], $x['origin']], $r['fields']));
        $this->answer = $this->reply(['fields' => [$f('nose', 'Vanille douce et poire mûre', 'page')], 'histoire' => ['passage' => 'Une longue histoire sans page']]);
        $this->assertSame([[], null], [($r = $this->read())['fields'], $r['story']]);
    }

    public function test_without_the_engine_nothing_is_fetched_nor_sent_and_the_reason_is_given(): void
    {
        TrialScope::close();
        $r = $this->read(['lien' => 'https://exemple-fictif.ch/a']);
        $this->assertStringContainsString('fermée', $r['message']);
        $this->assertSame([[], []], [$r['fields'], $this->calls]);
        Http::assertNothingSent();
        $this->post('/gestion/api/ia-directe/etiquettes', ['face' => UploadedFile::fake()->create('x.pdf', 10)], ['Accept' => 'application/json'])->assertUnprocessable();
        auth('web')->logout();
        $this->post('/gestion/api/ia-directe/etiquettes', ['face' => $this->photo()], ['Accept' => 'application/json'])->assertUnauthorized();
    }

    public function test_the_origin_of_untouched_values_is_kept_with_the_bottle(): void
    {
        $body = ['category' => 'rhum', 'name' => 'Rhum Fictif Ambré 12 ans', 'abv' => 43.5, 'cask' => 'Fût de tokay', 'published' => false, 'sources' => [],
            'ai_origins' => ['name' => 'etiquette', 'cask' => 'page', 'region' => 'deduit'], 'ai_page' => 'https://www.exemple-fictif.ch/rhum'];
        $id = $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $body)->assertCreated()->json('bottle.id');
        $bottle = Bottle::query()->where('uuid', $id)->firstOrFail();
        $rows = fn () => FieldProvenance::query()->where('bottle_id', $bottle->id)->orderBy('field')->pluck('certainty', 'field')->all();
        $this->assertSame(['identity.cask' => 'sourced', 'identity.name' => 'estimated'], $rows(), 'un champ vide n’a pas d’origine');
        $this->assertSame(['exemple-fictif.ch', 'Étiquette de la bouteille'], $bottle->sources()->orderByDesc('url')->pluck('title')->all());

        // Reprise après un échec de photo : même fiche, sans doublon de source ; une valeur vérifiée n'est pas rabaissée.
        FieldProvenance::query()->where('bottle_id', $bottle->id)->where('field', 'identity.name')->update(['certainty' => 'verified_by_owner']);
        $this->putJson("/gestion/api/collection/bottles/{$id}", $body)->assertOk();
        $this->assertSame(['identity.cask' => 'sourced', 'identity.name' => 'verified_by_owner'], $rows());
        $this->assertLessThanOrEqual(2, $bottle->sources()->count());
        $this->postJson('/gestion/api/collection/bottles', ['name' => 'Autre', 'ai_origins' => ['prix' => 'page']] + $body)->assertUnprocessable();
        $this->assertStringNotContainsString('ai_origins', (string) $this->getJson("/gestion/api/collection/bottles/{$id}")->getContent());
    }

    /** Décision 0104 : ce qui est écrit en toutes lettres sur les étiquettes est un fait sourcé ; le reste demeure à vérifier. */
    public function test_rich_labels_confirm_what_they_write_and_only_that(): void
    {
        $f = fn ($field, $value, $passage, $confidence = 0.95, $origin = 'etiquette') => ['field' => $field, 'value' => $value, 'confidence' => $confidence, 'origine' => $origin, 'passage' => $passage];
        $this->answer = $this->reply(['type' => 'whisky', 'fields' => [
            $f('name', 'Glen Fictif 16 ans', 'GLEN FICTIF · AGED 16 YEARS'), $f('abv', '43', '43% vol'), $f('volume_ml', '70 cl', '70 cl e'), $f('age_years', '16', 'AGED 16 YEARS'),
            $f('country', 'Écosse', 'Product of Scotland'), $f('region', 'Islay', 'Islay Single Malt'), $f('cask', 'Fûts de chêne américain', 'matured in American oak casks'),
            // Lecture hésitante, valeur absente du passage, absence lue comme un fait, et face contredite par le dos.
            $f('vintage', '2004', 'Distilled 2004', 0.6), $f('distillery', 'Distillerie Imaginaire', 'Glen Fictif Distillery'), $f('age_statement', 'Sans âge', 'Glen Fictif'),
            $f('batch', 'L12', 'Batch L12'), $f('batch', 'L21', 'Lot L21'),
            $f('nose', 'Fumée douce et agrumes.', 'Nose: gentle smoke and citrus'), $f('palate', 'Sel et 12 épices.', 'Palate: salt and spice'), $f('finish', 'Longue.', '', 0.9, 'deduit'),
        ], 'histoire' => ['origine' => 'etiquette', 'passage' => 'Founded in 1816 by two brothers on the shore of the bay', 'texte' => 'Deux frères ont fondé la distillerie en 1816, au bord de la baie.']]);
        $r = $this->read(['dos' => $this->photo('dos.jpg')]);
        $this->assertCount(1, $this->calls, 'un seul appel pour les deux étiquettes');
        $certain = collect($r['fields'])->mapWithKeys(fn ($x) => [$x['field'] => $x['certain']])->all();
        $this->assertEquals(['name' => true, 'abv' => true, 'volume_ml' => true, 'age_years' => true, 'country' => true, 'region' => true, 'cask' => true,
            'vintage' => false, 'distillery' => false, 'age_statement' => false, 'batch' => false, 'nose' => false], $certain, 'un nombre inventé dans une note l’écarte');
        $this->assertSame(['etiquette', 'Deux frères ont fondé la distillerie en 1816, au bord de la baie.'], [$r['story']['origin'], $r['story']['text']]);

        $by = collect($r['fields'])->keyBy('field');
        $send = ['name', 'abv', 'country', 'cask', 'vintage', 'distillery', 'nose'];
        $body = ['category' => 'whisky', 'published' => false, 'sources' => [], 'story_text' => $r['story']['text'], 'ai_origins' => array_fill_keys([...$send, 'story_text'], 'etiquette'),
            'ai_proofs' => $by->only($send)->map(fn ($x) => $x['passage'])->all() + ['story_text' => $r['story']['passage']],
            // Une confirmation annoncée à tort par l'écran est recontrôlée par le serveur.
            'ai_certain' => ['name', 'abv', 'country', 'cask', 'distillery']] + $by->only($send)->map(fn ($x) => $x['value'])->all();
        $id = $this->postJson('/gestion/api/collection/bottles', $body)->assertCreated()->json('bottle.id');
        $bottle = Bottle::query()->where('uuid', $id)->firstOrFail();
        $rows = fn () => FieldProvenance::query()->where('bottle_id', $bottle->id)->orderBy('field')->pluck('certainty', 'field')->all();
        $this->assertSame(['identity.abv' => 'sourced', 'identity.cask' => 'sourced', 'identity.country' => 'sourced', 'identity.distillery' => 'estimated', 'identity.name' => 'sourced', 'identity.vintage' => 'estimated',
            'story.text' => 'estimated', 'tasting.nose' => 'estimated'], $rows(), 'une traduction ne se prouve pas : elle reste à relire');
        $quality = collect($this->getJson("/gestion/api/collection/bottles/{$id}/qualite")->assertOk()->json('quality.fields'))->pluck('provenance', 'field');
        $this->assertSame(['label', 'label'], [$quality['name'], $quality['abv']]);
        $this->assertNull($bottle->story_validated_at, 'l’histoire attend la relecture de l’hôte');
        // Passage sans rapport et sans nombre : jamais sourcé. Mots recopiés de l'étiquette : sourcés.
        $this->putJson("/gestion/api/collection/bottles/{$id}", ['nose' => 'Cuir ancien et cacao amer.', 'palate' => 'Sel marin, épices.', 'ai_origins' => ['nose' => 'etiquette', 'palate' => 'etiquette', 'abv' => 'etiquette'],
            'ai_proofs' => ['nose' => 'Mis en bouteille au château', 'palate' => 'En bouche : SEL MARIN, épices', 'abv' => '43% vol']] + $body)->assertOk();
        $this->assertSame(['estimated', 'sourced', 'sourced'], [$rows()['tasting.nose'], $rows()['tasting.palate'], $rows()['identity.abv']]);
        // Une valeur que l'hôte a vérifiée n'est jamais rabaissée.
        FieldProvenance::query()->where('bottle_id', $bottle->id)->update(['certainty' => 'verified_by_owner']);
        $this->putJson("/gestion/api/collection/bottles/{$id}", $body)->assertOk();
        $this->assertSame(['verified_by_owner'], array_values(array_unique($rows())));
    }

    public function test_the_page_text_is_short_and_without_furniture(): void
    {
        $text = PageText::extract('<html><head><style>x</style></head><body><header>Menu</header><main>'.str_repeat('Texte utile. ', 900).'</main><footer>Pied</footer></body></html>');
        $this->assertStringStartsWith('Texte utile.', $text);
        $this->assertSame(PageText::MAX, mb_strlen($text));
        $this->assertStringNotContainsString('Menu', $text);
        $this->assertContains('page', BottleReading::ORIGINS);
    }
}
