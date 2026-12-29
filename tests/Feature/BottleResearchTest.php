<?php

namespace Tests\Feature;

use App\Ai\AiSettings;
use App\Ai\Api\ApiReply;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Label\BottleResearch;
use App\Ai\TrialScope;
use App\Merchant\PublicFetch;
use App\Merchant\WebSearch;
use App\Models\Bottle;
use App\Models\FieldProvenance;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            'fields' => [$f('cask', 'fût de tokay', 1), $f('region', 'Vallée inventée', 1), $f('nose', 'Vanille et poire.', 2, 'le nez évoque la vanille et la poire mûre'), $f('palate', 'Cacao.', 2, 'des notes de cacao imaginées ici'),
                $f('abv', '43,5', 1), $f('name', 'Autre rhum', 1), $f('age_years', '12', 9), $f('volume_ml', '70 cl', 2)],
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
        return $this->actingAs($this->admin)->postJson('/gestion/api/ia-directe/recherche', $data + ['name' => self::NAME, 'category' => 'rhum', 'known' => ['abv' => 43.5, 'cask' => null]])->assertOk()->json();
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
        $this->postJson('/gestion/api/collection/bottles', ['name' => 'Autre', 'ai_sources' => ['cask' => 'http://un-fictif.ch']] + $body)->assertUnprocessable();
    }

    public function test_a_page_must_name_the_bottle(): void
    {
        $this->assertTrue(BottleResearch::about('Rhum Fictif Ambré 12 ans', 'Le rhum FICTIF ambre, 12 ans d’âge'));
        $this->assertFalse(BottleResearch::about('Rhum Fictif Ambré 12 ans', 'Le rhum Fictif blanc'));
        // Édition voisine : mot distinctif absent, ou degré différent.
        $this->assertFalse(BottleResearch::about('Rhum Fictif Ambré Brut', 'Le rhum Fictif Ambré'));
        $this->assertFalse(BottleResearch::about('Rhum Fictif Ambré', 'Rhum Fictif Ambré, 40 % vol.', 46.0));
        $this->assertTrue(BottleResearch::about('Rhum Fictif Ambré', 'Rhum Fictif Ambré, 46,0 % vol. Existe aussi à 40 %.', 46.0));
        $this->assertFalse(BottleResearch::about('', 'x'));
    }
}
