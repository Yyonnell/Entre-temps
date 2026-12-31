<?php

namespace Tests\Feature;

use App\Ai\AiSettings;
use App\Ai\Api\ApiReply;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Label\EditionSection;
use App\Ai\TrialScope;
use App\Http\Resources\PublicBottleResource;
use App\Merchant\PublicFetch;
use App\Merchant\WebSearch;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\FieldProvenance;
use App\Models\Tag;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Décision 0079 : recherche sur plusieurs sites. Aucun appel réel : moteur, recherche et pages fictifs. */
class BottleResearchTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'Rhum Fictif Ambré 12 ans';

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
        config(['entretemps.ai.gemini_environments' => ['testing'], 'entretemps.ai.gemini_api_key' => 'cle-fictive-de-test',
            'entretemps.ai.web_search_unlocked' => true, 'entretemps.ai.web_search_environments' => ['testing'], 'entretemps.ai.web_search_key' => 'recherche-fictive']);
        AiSettings::put(['enabled' => true, 'provider' => 'api_gemini', 'monthly_cap_chf' => 5, 'job_cap_chf' => 0.5, 'daily_jobs' => 20]);
        TrialScope::open($this->admin);
        $test = $this;
        $this->app->bind(GeminiClient::class, fn () => new class($test) implements GeminiClient
        {
            public function __construct(private BottleResearchTest $test) {}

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
                return $host === 'prive-fictif.ch' ? ['10.0.0.1'] : ['93.184.216.34'];
            }

            protected function peer(Response $response): ?string
            {
                return '93.184.216.34';
            }
        });
        $f = fn ($field, $value, $source, $quote = '') => ['field' => $field, 'value' => $value, 'confidence' => 0.9, 'source' => $source, 'passage' => $quote];
        $this->answer = [
            'fields' => [$f('cask', 'fût de tokay', 1, 'Affiné en fût de Tokay'), $f('region', 'Vallée inventée', 1, 'Vallée inventée'), $f('nose', 'Vanille et poire.', 2, 'le nez évoque la vanille et la poire mûre'), $f('palate', 'Cacao.', 2, 'des notes de cacao imaginées ici'),
                $f('abv', '43,5', 1, '43,5 %'), $f('name', 'Autre rhum', 1), $f('age_years', '12', 9), $f('volume_ml', '70 cl', 2, 'Bouteille de 70 cl')],
            'histoire' => ['titre' => 'Renaissance', 'texte' => 'Elle a repris vie en 1987.', 'passage' => 'a rouvert ses portes en 1987', 'source' => 2],
        ];
    }

    private function page(string $body, string $title = self::NAME): \Closure
    {
        return fn () => Http::response("<html><head><title>$title</title></head><body><h1>$title</h1><p>$body</p></body></html>", 200, ['Content-Type' => 'text/html']);
    }

    /** @param  list<string>|null  $links */
    private function web(?array $links = null, int $status = 200): void
    {
        $links ??= ['http://sans-tls-fictif.ch/a', 'https://interdit-fictif.ch/a', 'https://prive-fictif.ch/a', 'https://autre-fictif.ch/a', 'https://www.un-fictif.ch/rhum', 'https://un-fictif.ch/doublon', 'https://deux-fictif.ch/rhum'];
        Http::fake([
            'api.tavily.com/*' => Http::response(['results' => array_map(fn ($u) => ['url' => $u, 'title' => 'x', 'content' => 'EXTRAIT DU MOTEUR'], $links)], $status),
            'interdit-fictif.ch/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']),
            '*/robots.txt' => Http::response('', 404),
            'autre-fictif.ch/*' => $this->page('Un gin sans rapport.', 'Gin Inventé'),
            'www.un-fictif.ch/*' => $this->page('Affiné en fût de Tokay, 43,5 %.'),
            'deux-fictif.ch/*' => $this->page('Le nez évoque la vanille et la poire mûre. Bouteille de 70 cl. La distillerie a rouvert ses portes en 1987.'),
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function search(array $data = []): array
    {
        return $this->actingAs($this->admin)->postJson('/gestion/api/ia-directe/recherche', $data + ['name' => self::NAME, 'category' => 'rhum', 'known' => ['abv' => 43.5, 'cask' => null, 'edition' => 'Fictive', 'batch' => 'L1']])->assertOk()->json();
    }

    public function test_a_record_gets_estimated_intensities_and_the_same_search_is_not_paid_twice(): void
    {
        $this->web();
        $this->answer['intensites'] = [
            ['cle' => 'fruite', 'valeur' => 3, 'source' => 2, 'passage' => 'la poire mûre'],
            ['cle' => 'fume', 'valeur' => 4, 'source' => 2, 'passage' => 'une fumée absente de la page'],
            ['cle' => 'inconnu', 'valeur' => 4, 'source' => 2, 'passage' => 'la poire mûre'],
        ];
        $r = $this->search();
        $this->assertSame(['fruite' => 3], array_map(fn ($a) => $a['value'], $r['offer']['axes']));
        $this->assertEmpty($r['offer']['qualities'] ?? []);
        $properties = $this->calls[0]['generationConfig']['responseSchema']['properties'] ?? $this->calls[0]['generationConfig']['responseJsonSchema']['properties'];
        $this->assertArrayHasKey('intensites', $properties);
        $this->assertArrayNotHasKey('qualites', $properties, 'qualités et vigilance restent propres à une offre');
        $this->assertSame($r['fields'], $this->search()['fields']);
        $this->assertCount(1, $this->calls, 'recherche reprise à l’identique : aucun nouvel appel');
    }

    public function test_several_sites_are_read_and_only_facts_found_in_the_cited_page_are_kept(): void
    {
        $this->web();
        $before = Bottle::query()->count();
        $r = $this->search();
        $this->assertCount(1, $this->calls, 'un seul appel pour toutes les pages');
        $sent = $this->calls[0]['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('poire mûre', $sent);
        $this->assertStringNotContainsString('sans rapport', $sent);
        $this->assertStringNotContainsString('EXTRAIT DU MOTEUR', $sent);
        $this->assertEquals(['cask' => ['Fût de tokay', 'https://www.un-fictif.ch/rhum'], 'nose' => ['Vanille et poire.', 'https://deux-fictif.ch/rhum'], 'volume_ml' => [700, 'https://deux-fictif.ch/rhum']],
            collect($r['fields'])->mapWithKeys(fn ($f) => [$f['field'] => [$f['field'] === 'cask' ? ucfirst($f['value']) : $f['value'], $f['url']]])->all(),
            'ni valeur absente de la page, ni extrait inventé, ni champ déjà connu, ni nom changé, ni source inconnue');
        $this->assertSame(['Renaissance', 'Elle a repris vie en 1987.', 'a rouvert ses portes en 1987.', 'https://deux-fictif.ch/rhum'], [$r['story']['title'], $r['story']['text'], $r['story']['passage'], $r['story']['url']]);
        $this->assertSame(['un-fictif.ch', 'deux-fictif.ch'], array_column($r['sources'], 'site'));
        $this->assertSame($before, Bottle::query()->count());

        // Au moteur de recherche : le nom, le type et les repères d'édition utiles, rien d'autre. Un site qui refuse n'est pas lu.
        Http::assertSent(fn (Request $q) => str_contains($q->url(), 'tavily') && $q['query'] === self::NAME.' Fictive 43.5% Rhum' && $q['search_depth'] === 'basic' && $q['include_answer'] === false && ! str_contains($q->body(), 'L1'));
        $this->assertContains(['site' => 'interdit-fictif.ch', 'state' => 'refuse'], $r['sites']);
        $this->assertContains(['site' => 'autre-fictif.ch', 'state' => 'autre'], $r['sites']);
        Http::assertNotSent(fn (Request $q) => $q->url() === 'https://interdit-fictif.ch/a' || str_contains($q->url(), 'prive-fictif') || str_contains($q->url(), 'doublon'));
    }

    public function test_nothing_is_billed_when_no_page_or_no_quota(): void
    {
        $this->web(['https://autre-fictif.ch/a']);
        $this->assertStringContainsString('Aucun site lisible', $this->search()['message']);
        config(['entretemps.ai.web_search_monthly_max' => 1]);
        $this->assertStringContainsString('du mois est atteint', $this->search()['message']);
        $this->assertSame([], $this->calls);
        $this->assertSame(0, DB::table('ai_ledger')->count());
        Http::assertSentCount(3); // une recherche, robots.txt, une page
    }

    public function test_the_free_quota_of_the_search_service_is_a_plain_message(): void
    {
        $this->web([], 432);
        $this->assertStringContainsString('quota gratuit', $this->search()['message']);
        $this->assertSame([], $this->calls);
    }

    public function test_the_search_stays_closed_without_unlock_key_engine_or_host(): void
    {
        foreach ([['web_search_unlocked' => false], ['web_search_environments' => ['test']], ['web_search_key' => '']] as $change) {
            $old = config('entretemps.ai');
            config(['entretemps.ai' => $change + $old]);
            $this->assertFalse(WebSearch::available());
            $this->assertFalse($this->actingAs($this->admin)->getJson('/gestion/api/ia-directe')->json('web'));
            $this->assertStringContainsString('pas ouverte', $this->search()['message']);
            config(['entretemps.ai' => $old]);
        }
        $this->assertStringNotContainsString('recherche-fictive', (string) $this->getJson('/gestion/api/ia-directe')->getContent());
        $this->postJson('/gestion/api/ia-directe/recherche', ['name' => 'Rhum https://exemple-fictif.ch'])->assertUnprocessable();
        $this->postJson('/gestion/api/ia-directe/recherche', ['name' => self::NAME, 'known' => ['prix' => 50]])->assertUnprocessable();
        TrialScope::close();
        $this->assertStringContainsString('fermée', $this->search()['message']);
        Http::assertNothingSent();
        auth('web')->logout();
        $this->postJson('/gestion/api/ia-directe/recherche', ['name' => self::NAME])->assertUnauthorized();
    }

    public function test_each_value_keeps_its_own_page_as_source(): void
    {
        $body = ['category' => 'rhum', 'name' => self::NAME, 'cask' => 'Fût de tokay', 'nose' => 'Vanille.', 'published' => false, 'sources' => [],
            'ai_origins' => ['name' => 'etiquette', 'cask' => 'page', 'nose' => 'page'], 'ai_sources' => ['cask' => 'https://un-fictif.ch/rhum', 'nose' => 'https://deux-fictif.ch/rhum']];
        $id = $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $body)->assertCreated()->json('bottle.id');
        $bottle = Bottle::query()->where('uuid', $id)->firstOrFail();
        $url = fn (string $field) => FieldProvenance::query()->where('bottle_id', $bottle->id)->where('field', $field)->firstOrFail()->sources()->value('url');
        $this->assertSame(['https://un-fictif.ch/rhum', 'https://deux-fictif.ch/rhum', null], [$url('identity.cask'), $url('tasting.nose'), $url('identity.name')]);
        // L'anecdote garde aussi son adresse, retrouvée à la réouverture de la fiche ; elle n'est jamais « lue sur l'étiquette ».
        $story = ['name' => 'Avec anecdote', 'story_text' => 'Rouverte en 1987.', 'ai_origins' => ['story_text' => 'page'], 'ai_sources' => ['story_text' => 'https://trois-fictif.ch/rhum']] + $body;
        $id = $this->postJson('/gestion/api/collection/bottles', $story)->assertCreated()->json('bottle.id');
        $kept = collect($this->getJson("/gestion/api/collection/bottles/{$id}")->assertOk()->json('bottle.form.sources'))->firstWhere('url', 'https://trois-fictif.ch/rhum');
        $this->assertSame('Source de l’anecdote', $kept['notes']);
        $this->assertSame('sourced', FieldProvenance::query()->where('field', 'story.text')->whereHas('sources', fn ($q) => $q->where('url', 'https://trois-fictif.ch/rhum'))->sole()->certainty);
        $this->postJson('/gestion/api/collection/bottles', ['name' => 'Encore', 'ai_origins' => ['story_text' => 'etiquette']] + $story)->assertUnprocessable();
        $this->postJson('/gestion/api/collection/bottles', ['name' => 'Autre', 'ai_sources' => ['cask' => 'http://un-fictif.ch']] + $body)->assertUnprocessable();
    }

    /** Revue de la PR 98 : une page qui présente deux éditions ne prête pas à l'une le fût ou l'anecdote de l'autre. */
    public function test_a_page_with_two_editions_only_lends_the_section_of_the_right_one(): void
    {
        $two = fn (string $a, string $b) => ['un-fictif.ch/robots.txt' => Http::response('', 404), 'api.tavily.com/*' => Http::response(['results' => [['url' => 'https://un-fictif.ch/a']]]),
            'un-fictif.ch/*' => Http::response("<html><head><title>La gamme Fictif</title></head><body><h1>Rhums Fictif</h1><h2>Rhum Fictif Ambré 12 ans</h2><p>$a</p><h2>Rhum Fictif Ambré 12 ans Brut</h2><p>$b</p></body></html>", 200, ['Content-Type' => 'text/html'])];
        $f = fn ($field, $value, $quote) => ['field' => $field, 'value' => $value, 'confidence' => 0.9, 'source' => 1, 'passage' => $quote];
        $this->answer = ['fields' => [$f('cask', 'fût de sherry', 'Affiné en fût de sherry'), $f('volume_ml', '70 cl', 'Bouteille de 70 cl')], 'histoire' => ['passage' => 'Cette cuvée célèbre la réouverture de 1987.', 'source' => 1]];
        Http::fake($two('Bouteille de 70 cl, 43,5 %.', 'Affiné en fût de sherry, 57 %. Cette cuvée célèbre la réouverture de 1987.'));
        $r = $this->search();
        $this->assertStringNotContainsString('sherry', $this->calls[0]['contents'][0]['parts'][0]['text']);
        $this->assertSame(['volume_ml'], array_column($r['fields'], 'field'));
        $this->assertNull($r['story']);
    }

    public function test_contradicting_pages_leave_the_field_and_unknown_editions_are_not_billed(): void
    {
        $f = fn ($value, $source, $quote) => ['field' => 'cask', 'value' => $value, 'confidence' => 0.9, 'source' => $source, 'passage' => $quote];
        $this->answer['fields'] = [$f('fût de tokay', 1, 'Affiné en fût de Tokay'), $f('vanille', 2, 'la vanille')];
        $this->web(['https://www.un-fictif.ch/a', 'https://deux-fictif.ch/a']);
        $r = $this->search();
        $this->assertSame([], $r['fields']);
        $this->assertSame([['cask', ['Fût de tokay', 'vanille']]], array_map(fn ($c) => [$c['field'], array_map(fn ($v) => $v['value'] === 'vanille' ? 'vanille' : ucfirst($v['value']), $c['values'])], $r['conflicts']), 'l’hôte voit les deux valeurs');

        $calls = count($this->calls);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*/robots.txt' => Http::response('', 404), 'api.tavily.com/*' => Http::response(['results' => [['url' => 'https://a-fictif.ch/a'], ['url' => 'https://b-fictif.ch/a']]]),
            'a-fictif.ch/*' => $this->page('Titre 43,5 %.'), 'b-fictif.ch/*' => $this->page('Titre 57 %.')]);
        $this->assertStringContainsString('plusieurs éditions', $this->search(['known' => []])['message']);
        $this->assertCount($calls, $this->calls);
    }

    public function test_at_most_six_pages_are_read_including_the_rejected_ones(): void
    {
        $links = array_map(fn (int $i) => "https://site{$i}-fictif.ch/a", range(1, 8));
        Http::fake(['*/robots.txt' => Http::response('', 404), 'api.tavily.com/*' => Http::response(['results' => array_map(fn ($u) => ['url' => $u], $links)]), '*' => $this->page('Un gin sans rapport.', 'Gin Inventé')]);
        $this->assertStringContainsString('Aucun site lisible', $this->search()['message']);
        $this->assertCount(6, Http::recorded(fn (Request $q) => str_ends_with($q->url(), '-fictif.ch/a')));
        $this->assertSame([], $this->calls);
    }

    /** Décision 0084 : une fiche entière, chaque synthèse et chaque classement tenus par un passage lu. */
    public function test_a_whole_sheet_is_filled_with_short_syntheses_and_known_classifications(): void
    {
        $long = 'Ce whisky fictif repose dans un chai de pierre au bord de la mer inventée, où le vent salé entre par les volets et marque lentement chaque barrique pendant des hivers longs et doux.';
        Http::fake(['*/robots.txt' => Http::response('', 404), 'api.tavily.com/*' => Http::response(['results' => [['url' => 'https://boutique-fictif.ch/a'], ['url' => 'https://glenfictif.com/a']]]),
            'boutique-fictif.ch/*' => $this->page('Rien de plus. 46 %.', 'Glenfictif Sherry'),
            'glenfictif.com/*' => $this->page("Scotland, Highland. 46% vol. No age statement. Matured in oloroso sherry casks. 20 % de rabais. Nose: dried fruit and dark chocolate. Palate: rich and spicy. A single malt, non chill filtered. $long", 'Glenfictif Sherry')]);
        $tag = Tag::query()->firstOrCreate(['label' => 'Fruits secs']);
        Bottle::query()->whereNotNull('published_at')->firstOrFail()->tags()->syncWithoutDetaching([$tag->id]);
        Tag::query()->create(['label' => 'Cadeau privé']);
        // Publiée, mais plus dans le périmètre visible de la carte : son mot-clé ne part pas non plus.
        $hidden = Bottle::query()->onCard()->latest('id')->firstOrFail();
        $hidden->tags()->attach(Tag::query()->create(['label' => 'Hors carte'])->id);
        $hidden->update(['status' => Bottle::STATUS_FINISHED]);
        $sub = Category::query()->firstOrCreate(['slug' => 'single-malt'], ['name' => 'Single malt', 'parent_id' => Category::query()->where('slug', 'whisky')->value('id')]);
        $f = fn ($field, $value, $quote) => ['field' => $field, 'value' => $value, 'confidence' => 0.9, 'source' => 1, 'passage' => $quote];
        $c = fn ($key, $quote, $more = []) => ['cle' => $key, 'source' => 1, 'passage' => $quote] + $more;
        $this->answer = [
            'fields' => [$f('country', 'Écosse', 'Scotland'), $f('region', 'Highland', 'Scotland, Highland'), $f('age_statement', 'NAS', 'No age statement'), $f('cask', 'Fût de sherry oloroso', 'Matured in oloroso sherry casks'),
                $f('nose', 'Fruits secs et chocolat noir.', 'dried fruit and dark chocolate'), $f('palate', 'Riche, 92 points.', 'rich and spicy'), $f('finish', 'Longue.', 'very long finish'), $f('description', $long, $long), $f('batch', 'Lot inventé', 'rich and spicy')],
            'histoire' => ['titre' => '', 'texte' => 'Fondée en 1824.', 'source' => 1, 'passage' => 'repose dans un chai de pierre'],
            'familles' => [$c('fruite', 'dried fruit'), $c('fume', 'thick smoke'), $c('inconnue', 'dried fruit')],
            'mots_cles' => [$c('Fruits secs', 'dried fruit'), $c('Nouveau mot', 'rich and spicy'), $c('Cadeau privé', 'rich and spicy')],
            'sous_types' => [$c($sub->slug, 'A single malt')],
            'caracteristiques' => [$c('non_chill_filtered', 'non chill filtered', ['valeur' => 'oui']), $c('whisky_style', 'A single malt', ['valeur' => 'single_malt']), $c('peat_level', 'rich and spicy', ['valeur' => 'inventé'])],
        ];
        $r = $this->search(['name' => 'Glenfictif Sherry', 'category' => 'whisky', 'known' => ['abv' => 46]]);
        $sent = $this->calls[0]['contents'][0]['parts'][0]['text'];
        $this->assertLessThan(strpos($sent, 'boutique-fictif.ch'), strpos($sent, 'glenfictif.com'), 'le producteur est lu d’abord');
        $this->assertStringNotContainsString('Cadeau privé', $sent);
        $this->assertStringNotContainsString('Hors carte', $sent, 'mot-clé d’une bouteille publiée mais masquée de la carte');
        $got = collect($r['fields'])->keyBy('field');
        $this->assertSame(['country', 'region', 'age_statement', 'cask', 'nose', 'description'], $got->keys()->all(), 'ni chiffre inventé, ni passage absent, ni lot déduit');
        $this->assertSame(['Écosse', 'deduit'], [$got['country']['value'], $got['country']['origin']], 'traduit : à relire');
        $this->assertSame(['Sans âge', 'page'], [$got['age_statement']['value'], $got['age_statement']['origin']]);
        $this->assertSame('dried fruit and dark chocolate.', $got['nose']['passage']);
        $this->assertLessThanOrEqual(200, mb_strlen($got['description']['value']), 'aucun long texte recopié');
        $this->assertNull($r['story'], 'date absente du passage');
        $this->assertSame([['fruite'], ['Fruits secs'], $sub->slug, ['non_chill_filtered' => true, 'whisky_style' => 'single_malt']],
            array_map(fn ($k) => $r['classification'][$k]['value'], ['families', 'tags', 'subcategory', 'type_details']));

        // Enregistrées, les déductions restent des estimations, avec leur page et leur passage ; rien de cela sur la carte.
        $id = $this->postJson('/gestion/api/collection/bottles', ['category' => 'whisky', 'name' => 'Glenfictif Sherry', 'subcategory' => $sub->slug, 'families' => ['fruite'], 'tags' => ['Fruits secs'], 'nose' => 'Fruits secs et chocolat noir.', 'published' => true, 'sources' => [],
            'ai_choices' => ['families' => [['key' => 'fruite', 'url' => 'https://glenfictif.com/a', 'passage' => 'dried fruit']]],
            'ai_origins' => ['families' => 'deduit', 'tags' => 'deduit', 'subcategory' => 'deduit', 'nose' => 'page'], 'ai_sources' => array_fill_keys(['families', 'tags', 'subcategory', 'nose'], 'https://glenfictif.com/a'), 'ai_proofs' => ['nose' => 'dried fruit and dark chocolate']])->assertCreated()->json('bottle.id');
        $rows = FieldProvenance::query()->whereHas('sources', fn ($q) => $q->where('url', 'https://glenfictif.com/a'))->pluck('certainty', 'field')->all();
        ksort($rows);
        $this->assertSame(['aromas.families' => 'estimated', 'aromas.families.fruite' => 'estimated', 'aromas.tags' => 'estimated', 'identity.subcategory' => 'estimated', 'tasting.nose' => 'sourced'], $rows);
        $this->assertStringContainsString('dried fruit and dark chocolate', (string) FieldProvenance::query()->where('field', 'tasting.nose')->whereHas('sources', fn ($q) => $q->where('url', 'https://glenfictif.com/a'))->value('note'));
        $this->assertStringNotContainsString('dried fruit', json_encode((new PublicBottleResource(Bottle::query()->where('uuid', $id)->firstOrFail()))->resolve()));
    }

    /** Revue de la PR 103 : chaque valeur garde son site et son passage ; deux sites qui se contredisent ne posent rien. */
    public function test_each_classified_value_keeps_its_own_site_and_disputes_are_shown(): void
    {
        $c = fn (string $key, int $source, string $quote, array $more = []) => ['cle' => $key, 'source' => $source, 'passage' => $quote] + $more;
        $this->answer = ['fields' => [], 'familles' => [$c('fruite', 1, 'des fruits secs'), $c('boise', 2, 'un boisé net')], 'caracteristiques' => [
            $c('peat_level', 1, 'sans tourbe', ['valeur' => 'none']), $c('peat_level', 2, 'très tourbé', ['valeur' => 'heavy']), $c('non_chill_filtered', 1, 'non filtré à froid', ['valeur' => 'oui']), $c('cask_strength', 2, 'brut de fût', ['valeur' => 'oui'])]];
        Http::fake(['*/robots.txt' => Http::response('', 404), 'api.tavily.com/*' => Http::response(['results' => [['url' => 'https://un-fictif.ch/a'], ['url' => 'https://deux-fictif.ch/a']]]),
            'un-fictif.ch/*' => $this->page('46 %. Fumé sans tourbe, avec des fruits secs, non filtré à froid.', 'Glenfictif'), 'deux-fictif.ch/*' => $this->page('46 %. Il est très tourbé, avec un boisé net, brut de fût.', 'Glenfictif')]);
        $r = $this->search(['name' => 'Glenfictif', 'category' => 'whisky', 'known' => ['abv' => 46]]);
        $by = fn (string $field) => array_map(fn ($p) => [$p['key'], $p['site'], $p['passage']], $r['classification'][$field]['proofs']);
        $this->assertSame([['fruite', 'un-fictif.ch', 'des fruits secs'], ['boise', 'deux-fictif.ch', 'un boisé net']], array_map(fn ($p) => [$p[0], $p[1], rtrim($p[2], ',')], $by('families')));
        $this->assertSame(['non_chill_filtered' => true, 'cask_strength' => true], $r['classification']['type_details']['value']);
        $this->assertSame(['un-fictif.ch', 'deux-fictif.ch'], array_column($by('type_details'), 1));
        $this->assertSame([['type_details', 'peat_level', ['un-fictif.ch', 'deux-fictif.ch']]], array_map(fn ($x) => [$x['field'], $x['detail'], array_column($x['values'], 'site')], $r['conflicts']));

        $choices = array_map(fn ($p) => ['key' => $p['key'], 'url' => $p['url'], 'passage' => $p['passage']], $r['classification']['type_details']['proofs']);
        $body = ['category' => 'whisky', 'name' => 'Glenfictif', 'type_details' => ['non_chill_filtered' => true, 'cask_strength' => true], 'published' => false, 'sources' => [], 'ai_origins' => ['type_details' => 'deduit'], 'ai_sources' => ['type_details' => $choices[0]['url']], 'ai_choices' => ['type_details' => $choices]];
        $id = $this->postJson('/gestion/api/collection/bottles', $body)->assertCreated()->json('bottle.id');
        $rows = FieldProvenance::query()->where('bottle_id', Bottle::query()->where('uuid', $id)->value('id'))->with('sources')->get()->keyBy('field');
        $this->assertSame(['estimated', 2], [$rows['identity.type_details']->certainty, $rows['identity.type_details']->sources->count()]);
        $own = $rows['identity.type_details.cask_strength'];
        $this->assertSame(['estimated', ['https://deux-fictif.ch/a']], [$own->certainty, $own->sources->pluck('url')->all()]);
        $this->assertStringContainsString('brut de fût', $own->note);
        $this->postJson('/gestion/api/collection/bottles', ['name' => 'Autre', 'ai_choices' => ['type_details' => [['key' => 'x', 'url' => 'http://un-fictif.ch', 'passage' => 'y']]]] + $body)->assertUnprocessable();
    }

    /** Revue de la PR 107 : la preuve d'une intensité ne vaut que pour elle, et disparaît avec l'estimation. */
    public function test_each_estimated_axis_keeps_its_own_proof_and_a_verified_one_is_left_alone(): void
    {
        $proof = fn (string $key, string $site, string $quote) => ['key' => $key, 'url' => "https://{$site}/a", 'passage' => $quote];
        $axis = fn (int $value, string $certainty = 'estimated') => ['value' => $value, 'certainty' => $certainty];
        $body = ['category' => 'whisky', 'name' => 'Glenfictif Axes', 'published' => false, 'sources' => []];
        $id = $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $body + ['axes' => ['fruite' => $axis(4), 'fume' => $axis(1), 'boise' => $axis(3, 'verified_by_owner')],
            'ai_choices' => ['axes' => [$proof('fruite', 'un-fictif.ch', 'fruit confit'), $proof('fume', 'deux-fictif.ch', 'à peine fumé'), $proof('boise', 'un-fictif.ch', 'chêne')]]])->assertCreated()->json('bottle.id');
        $rows = fn () => FieldProvenance::query()->where('bottle_id', Bottle::query()->where('uuid', $id)->value('id'))->where('field', 'like', 'axes.%')->with('sources')->get()->keyBy('field');
        $this->assertEqualsCanonicalizing(['axes.fruite', 'axes.fume'], $rows()->keys()->all(), 'une intensité vérifiée ne reçoit pas de preuve d’IA');
        $this->assertSame([['https://un-fictif.ch/a'], ['https://deux-fictif.ch/a']], [$rows()['axes.fruite']->sources->pluck('url')->all(), $rows()['axes.fume']->sources->pluck('url')->all()]);
        $this->assertStringContainsString('à peine fumé', $rows()['axes.fume']->note);
        $form = $this->getJson("/gestion/api/collection/bottles/{$id}")->assertOk()->json('bottle.form');
        $this->assertSame([4, 'estimated', 3, 'verified_by_owner'], [$form['axes']['fruite']['value'], $form['axes']['fruite']['certainty'], $form['axes']['boise']['value'], $form['axes']['boise']['certainty']]);

        // Enregistrée de nouveau sans changement, la preuve reste ; corrigée par l'hôte, elle disparaît.
        $sources = ['sources' => $form['sources']] + $body;
        $this->putJson("/gestion/api/collection/bottles/{$id}", ['axes' => $form['axes']] + $sources)->assertOk();
        $this->assertCount(2, $rows());
        $this->putJson("/gestion/api/collection/bottles/{$id}", ['axes' => ['fruite' => $axis(2, 'verified_by_owner')] + $form['axes']] + $sources)->assertOk();
        $this->assertSame(['axes.fume'], $rows()->keys()->all());
    }

    public function test_a_retry_asks_only_what_is_missing_on_other_sites_and_the_pasted_page_comes_first(): void
    {
        $this->web(['https://www.un-fictif.ch/rhum', 'https://deux-fictif.ch/rhum']);
        $this->answer['fields'][2]['source'] = 1;
        $r = $this->search(['seulement' => ['nose', 'cask'], 'deja' => ['un-fictif.ch']]);
        $sent = $this->calls[0]['contents'][0]['parts'][0]['text'];
        $this->assertStringNotContainsString('un-fictif.ch', $sent);
        $this->assertSame(['nose', 'cask'], json_decode($sent, true)['champs_voulus']);
        $this->assertSame([['nose'], null], [array_column($r['fields'], 'field'), $r['story']]);
        Http::assertSent(fn (Request $q) => str_contains($q->url(), 'tavily') && str_contains($q['query'], 'nez bouche finale'));
        $this->search(['lien' => 'https://deux-fictif.ch/rhum']);
        $this->assertSame('deux-fictif.ch', json_decode($this->calls[1]['contents'][0]['parts'][0]['text'], true)['pages'][0]['site']);
        $this->postJson('/gestion/api/ia-directe/recherche', ['name' => self::NAME, 'seulement' => ['prix']])->assertUnprocessable();
    }

    /** Mandat du 31.12 (8250387990) : une référence sans âge sur l'étiquette, dont les sites disent l'âge, est complétée ; sa voisine jamais. */
    public function test_a_page_that_says_more_than_the_label_fills_the_sheet_without_mixing_editions(): void
    {
        $sheet = fn (string $title, string $abv, string $more = '') => fn () => Http::response("<html><head><title>$title</title><meta name=\"description\" content=\"Né sur la Côte inventée, tiré à $abv %.\"></head><body><main><header><h1>$title</h1></header><p>70 cl.</p>
            <h2>How it is made: the production process</h2><p>Matured with 30% new oak and 70% refill casks.</p><h2>Customer reviews</h2><p>Livré vite, 5 étoiles.</p><h2>Geschmack und Nase</h2><p>Nose: ripe pear and honey. Palate: baked apple. Finish: long and spicy.</p>$more</main></body></html>", 200, ['Content-Type' => 'text/html']);
        Http::fake(['*/robots.txt' => Http::response('', 404), 'api.tavily.com/*' => Http::response(['results' => [['url' => 'https://voisine-fictif.ch/equinoxe'], ['url' => 'https://a-fictif.ch/equinoxe-19'], ['url' => 'https://b-fictif.ch/equinoxe-14']]]),
            'voisine-fictif.ch/*' => $sheet('Distillerie Boréale Équinoxe', '46'), 'a-fictif.ch/*' => $sheet('Équinoxe 19 years 57%', '57', '<h2>Vous aimerez aussi</h2><p>Un gin.</p>'), 'b-fictif.ch/*' => $sheet('Boréale Équinoxe Zéphyr', '57')]);
        // La maison absente du titre est nommée ailleurs dans la page.
        $f = fn ($field, $value, $quote) => ['field' => $field, 'value' => $value, 'confidence' => 0.9, 'source' => 1, 'passage' => $quote];
        $this->answer = ['fields' => [$f('age_years', '19', 'Équinoxe 19 years'), $f('nose', 'Poire mûre et miel.', 'ripe pear and honey'), $f('volume_ml', '700 ml', '70 cl'), $f('finish', 'Longue et épicée.', 'long and spicy'), $f('cask', 'Fût inventé', 'absent de la page')]];
        $known = ['abv' => 57, 'distillery' => 'Distillerie Boréale'];
        $r = $this->search(['name' => 'Équinoxe', 'category' => 'whisky', 'known' => $known]);
        $sent = $this->calls[0]['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('Côte inventée', $sent, 'résumé de la page gardé');
        $this->assertStringContainsString('ripe pear', $sent, 'rubrique en langue étrangère, après les avis');
        foreach (['5 étoiles', 'Un gin', 'voisine-fictif', 'Zéphyr'] as $absent) {
            $this->assertStringNotContainsString($absent, $sent);
        }
        $this->assertEquals(['age_years' => 19, 'nose' => 'Poire mûre et miel.', 'volume_ml' => 700, 'finish' => 'Longue et épicée.'], collect($r['fields'])->pluck('value', 'field')->all());
        $this->assertSame([['cask'], 'trouve'], [$r['refused'], $r['outcome']]);
        $this->assertCount(1, $this->calls);
    }

    public function test_what_a_title_may_add_or_leave_out_stays_bounded(): void
    {
        $page = fn (string $title, string $text = 'Distillerie Boréale. 57 % vol.') => [['level' => 1, 'title' => $title, 'text' => $text]];
        $of = EditionSection::of(...);
        $this->assertNotNull($of('Boréale Équinoxe', $page('Équinoxe'), 57.0, ['brand' => 'Boréale']), 'maison tue par le titre, dite par la page');
        $this->assertNull($of('Boréale Équinoxe', $page('Équinoxe', '57 % vol.'), 57.0, ['brand' => 'Boréale']), 'maison jamais nommée');
        $this->assertNull($of('Boréale Équinoxe', $page('Équinoxe'), null, ['brand' => 'Boréale']), 'degré inconnu');
        $this->assertNull($of('Boréale Cask Finish', $page('Cask Finish'), 57.0, ['brand' => 'Boréale']), 'il ne resterait qu’une gamme');
        $this->assertNull($of('Boréale Équinoxe', $page('Boréale Équinoxe 19 ans'), null), 'âge ajouté sans degré pour le confirmer');
        $this->assertNull($of('Boréale Équinoxe', $page('Boréale Équinoxe 19 ans'), 57.0, ['age_years' => 14]));
        $this->assertNull($of('Boréale Équinoxe', $page('Boréale Équinoxe 2009'), 57.0), 'un millésime désigne une autre bouteille');
        $two = [['level' => 2, 'title' => 'Boréale Équinoxe 14 ans', 'text' => '57 % vol.'], ['level' => 2, 'title' => 'Boréale Équinoxe 19 ans', 'text' => '57 % vol.']];
        $this->assertNull($of('Boréale Équinoxe', $two, 57.0), 'deux âges possibles');
        $this->assertSame([57.0], EditionSection::degrees('57 % vol. 30% new oak, 25% malted barley, 40 % rye'));
        $this->assertSame([57.0], EditionSection::degrees('57% American oak cask'));
        // Une longue présentation ne fait pas disparaître les notes de bas de page.
        $long = [['level' => 1, 'title' => 'Boréale Équinoxe', 'text' => str_repeat('Récit. ', 1500)], ['level' => 2, 'title' => 'Dégustation', 'text' => 'Poire mûre.']];
        $this->assertStringEndsWith('Poire mûre.', (string) $of('Boréale Équinoxe', $long));
        $this->assertStringNotContainsString('Canne', (string) $of('Boréale Équinoxe', [['level' => 2, 'title' => 'Boréale Équinoxe', 'text' => 'Miel.'], ['level' => 2, 'title' => 'Origine Gin', 'text' => 'Canne.']]));
    }

    /** Type inconnu : la page le dit, avec sa preuve ; une réponse vide n'est pas confondue avec un refus. */
    public function test_an_unknown_type_is_read_and_each_outcome_is_told_apart(): void
    {
        $this->web(['https://www.un-fictif.ch/rhum']);
        $this->answer = ['fields' => []];
        $r = $this->search(['category' => null, 'known' => []]);
        $this->assertSame(['rhum', 43.5, 'rien'], [$r['read']['category']['slug'], $r['read']['abv']['value'], $r['outcome']]);
        $this->assertStringContainsString('43,5 %', $r['read']['abv']['passage']);
        $this->assertSame('aucune-page', $this->search(['name' => 'Bouteille jamais vue'])['outcome']);
        config(['entretemps.ai.web_search_monthly_max' => 0]);
        $this->assertSame('arrete', $this->search(['name' => 'Encore une autre'])['outcome']);
        $body = ['category' => 'rhum', 'name' => 'Type lu', 'published' => false, 'sources' => [], 'ai_origins' => ['category' => 'deduit'], 'ai_sources' => ['category' => 'https://un-fictif.ch/rhum']];
        $this->postJson('/gestion/api/collection/bottles', $body)->assertCreated();
        $this->assertSame('estimated', FieldProvenance::query()->where('field', 'identity.category')->latest('id')->value('certainty'));
    }

    public function test_the_section_of_a_page_belongs_to_one_edition(): void
    {
        $page = fn (string ...$titles) => array_map(fn (string $t, int $i) => ['level' => min($i, 2), 'title' => $t, 'text' => "Texte $i."], $titles, array_keys($titles));
        $of = EditionSection::of(...);
        $this->assertSame('Le Rhum FICTIF ambre, 12 ans 70 cl Texte 1. Dégustation Texte 2.', $of('Rhum Fictif Ambré 12 ans', [...$page('Boutique', 'Le Rhum FICTIF ambre, 12 ans 70 cl'), ['level' => 2, 'title' => 'Dégustation', 'text' => 'Texte 2.'], ['level' => 2, 'title' => 'Vous aimerez aussi', 'text' => 'Gin.']]));
        $this->assertNull($of('Rhum Fictif Ambré 12 ans', $page('Rhum Fictif blanc')));
        $this->assertNull($of('Rhum Fictif Ambré Brut', $page('Rhum Fictif Ambré')));
        $this->assertNull($of('Rhum Fictif Ambré', $page('Rhum Fictif Ambré Brut')), 'autre édition');
        $this->assertNull($of('Rhum Fictif', $page('Rhum Fictif 15 ans')), 'autre âge');
        $this->assertNull($of('Rhum Fictif', [['level' => 0, 'title' => 'Rhum Fictif', 'text' => '40 % vol.']], 46.0));
        $this->assertNull($of('Rhum Fictif', [['level' => 0, 'title' => 'Rhum Fictif', 'text' => '46 % vol. Existe aussi à 40 %.']], 46.0), 'deux degrés');
        $this->assertNull($of('', $page('x')));

        // Décision 0084 : écritures voisines, rubriques de même niveau et pourcentages qui ne sont pas des degrés.
        $this->assertNotNull($of('Rhum Fictif Tokaj Cask Finish', $page('Rhum Fictif affiné Tokay')));
        $this->assertNull($of('Rhum Fictif Tokaj Cask Strength', $page('Rhum Fictif Tokaj')), 'brut de fût');
        $this->assertStringContainsString('Vanille.', (string) $of('Rhum Fictif Ambré', [['level' => 2, 'title' => 'Rhum Fictif Ambré', 'text' => ''], ['level' => 2, 'title' => 'Notes de dégustation', 'text' => 'Vanille.'], ['level' => 2, 'title' => 'Rhum Fictif Blanc', 'text' => 'Canne.']]));
        $this->assertStringNotContainsString('Canne.', (string) $of('Rhum Fictif Ambré', [['level' => 2, 'title' => 'Rhum Fictif Ambré', 'text' => ''], ['level' => 2, 'title' => 'Rhum Fictif Blanc', 'text' => 'Canne.']]));
        $this->assertSame([46.0], EditionSection::degrees('46 % vol., -20 % cette semaine, 30 % de fûts neufs, 25% off'));
        $close = fn (string $text) => [['level' => 1, 'title' => 'Fictif Ambré Vieux', 'text' => $text]];
        $this->assertNotNull($of('Rhum Fictif Ambré Vieux Habitation', $close('46 % vol.'), 46.0), 'un mot sans portée manque, le degré concorde');
        $this->assertNull($of('Rhum Fictif Ambré Vieux Habitation', $close('Sans degré.'), 46.0));

        // Revue de la PR 103 : même maison, même degré, deux éditions. Dans le doute, rien.
        $at46 = fn (string $title, string $text = '46 % vol.') => [['level' => 1, 'title' => $title, 'text' => $text]];
        $this->assertNotNull($of('Fictif Collection Blue', $at46('Fictif Collection Blue'), 46.0));
        foreach (['Fictif Collection Red', 'Fictif Collection Zéphyr', 'Fictif Collection'] as $other) {
            $this->assertNull($of('Fictif Collection Blue', $at46($other), 46.0), $other);
            $this->assertNull($of('Fictif Collection Boréal', $at46($other), 46.0), $other);
        }
        $this->assertNull($of('Fictif Collection', $at46('Fictif Collection Red'), 46.0, ['edition' => 'Blue']));
        $this->assertNull($of('Fictif Collection', $at46('Fictif Collection Zéphyr'), 46.0, ['edition' => 'Boréal']));
        $this->assertNotNull($of('Fictif Collection', $at46('Fictif Collection Blue'), 46.0, ['edition' => 'Blue']), 'l’édition connue dans le titre');
        $this->assertNull($of('Fictif Collection', $at46('Fictif Collection', '46 % vol. Vieilli 15 ans.'), 46.0, ['age_years' => 12]), 'autre âge');
        $this->assertNotNull($of('Fictif Collection', $at46('Fictif Collection', '46 % vol. Vieilli 12 ans.'), 46.0, ['age_years' => 12]));
        $this->assertNull($of('Fictif Collection', $at46('Fictif Collection', '46 % vol. Millésime 2009.'), 46.0, ['vintage' => 2011]), 'autre millésime');

        // Revue de la PR 104 : un suffixe inconnu écarte la page, degré connu ou non ; le nom du site, un mot de boutique ou « single malt », non.
        $this->assertNull($of('Fictif Collection', $at46('Fictif Collection Zéphyr')));
        $this->assertNull($of('Fictif Collection', $at46('Fictif Collection Zéphyr'), 46.0));
        $this->assertNotNull($of('Fictif Collection', $at46('Acheter Fictif Collection Single Malt en ligne | Cave Exemple'), null, [], 'cave-exemple.ch'));
        $this->assertNull($of('Fictif Collection', $at46('Fictif Collection | Zéphyr'), null, [], 'cave-exemple.ch'));
        $this->assertNotNull($of('Fictif Collection', $at46('Fictif Collection Martinique'), 46.0), 'provenance, au degré connu');
        $this->assertNull($of('Fictif Collection', $at46('Fictif Collection Martinique', 'Sans degré.'), 46.0));

        $section = 'Le Fictif Ambré est né en 1987. Le Fictif Brut a dormi en fût de sherry.';
        $this->assertTrue(EditionSection::speaksOf('Rhum Fictif Ambré', 'est né en 1987.', $section));
        $this->assertFalse(EditionSection::speaksOf('Rhum Fictif Ambré', 'fût de sherry.', $section));
    }
}
