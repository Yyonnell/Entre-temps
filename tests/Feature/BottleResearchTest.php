<?php

namespace Tests\Feature;

use App\Ai\AiSettings;
use App\Ai\Api\ApiReply;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Label\EditionSection;
use App\Ai\TrialScope;
use App\Merchant\PublicFetch;
use App\Merchant\WebSearch;
use App\Models\Bottle;
use App\Models\FieldProvenance;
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
            'histoire' => ['titre' => 'Renaissance', 'texte' => 'La distillerie a rouvert en 1987.', 'passage' => 'a rouvert ses portes en 1987', 'source' => 2],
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
        $this->assertEquals(['cask' => ['Fût de tokay', 'https://www.un-fictif.ch/rhum'], 'nose' => ['Le nez évoque la vanille et la poire mûre.', 'https://deux-fictif.ch/rhum'], 'volume_ml' => [700, 'https://deux-fictif.ch/rhum']],
            collect($r['fields'])->mapWithKeys(fn ($f) => [$f['field'] => [$f['field'] === 'cask' ? ucfirst($f['value']) : $f['value'], $f['url']]])->all(),
            'ni valeur absente de la page, ni extrait inventé, ni champ déjà connu, ni nom changé, ni source inconnue');
        $this->assertSame([null, 'a rouvert ses portes en 1987.', 'https://deux-fictif.ch/rhum'], [$r['story']['title'], $r['story']['text'], $r['story']['url']]);
        $this->assertSame(['un-fictif.ch', 'deux-fictif.ch'], array_column($r['sources'], 'site'));
        $this->assertSame($before, Bottle::query()->count());

        // Au moteur de recherche : le nom et le type, rien d'autre. Un site qui refuse n'est pas lu.
        Http::assertSent(fn (Request $q) => str_contains($q->url(), 'tavily') && $q['query'] === self::NAME.' Rhum' && $q['search_depth'] === 'basic' && $q['include_answer'] === false && ! str_contains($q->body(), '43.5'));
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
        $this->assertSame([], $this->search()['fields']);

        $calls = count($this->calls);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*/robots.txt' => Http::response('', 404), 'api.tavily.com/*' => Http::response(['results' => [['url' => 'https://a-fictif.ch/a'], ['url' => 'https://b-fictif.ch/a']]]),
            'a-fictif.ch/*' => $this->page('Titre 43,5 %.'), 'b-fictif.ch/*' => $this->page('Titre 57 %.')]);
        $this->assertStringContainsString('plusieurs éditions', $this->search(['known' => []])['message']);
        $this->assertCount($calls, $this->calls);
    }

    public function test_at_most_three_pages_are_read_including_the_rejected_ones(): void
    {
        $links = array_map(fn (int $i) => "https://site{$i}-fictif.ch/a", range(1, 8));
        Http::fake(['*/robots.txt' => Http::response('', 404), 'api.tavily.com/*' => Http::response(['results' => array_map(fn ($u) => ['url' => $u], $links)]), '*' => $this->page('Un gin sans rapport.', 'Gin Inventé')]);
        $this->assertStringContainsString('Aucun site lisible', $this->search()['message']);
        $this->assertCount(3, Http::recorded(fn (Request $q) => str_ends_with($q->url(), '-fictif.ch/a')));
        $this->assertSame([], $this->calls);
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

        $section = 'Le Fictif Ambré est né en 1987. Le Fictif Brut a dormi en fût de sherry.';
        $this->assertTrue(EditionSection::speaksOf('Rhum Fictif Ambré', 'est né en 1987.', $section));
        $this->assertFalse(EditionSection::speaksOf('Rhum Fictif Ambré', 'fût de sherry.', $section));
    }
}
