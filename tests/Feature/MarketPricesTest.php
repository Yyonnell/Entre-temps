<?php

namespace Tests\Feature;

use App\Ai\AiSettings;
use App\Ai\Api\ApiReply;
use App\Ai\Gemini\GeminiClient;
use App\Ai\TrialScope;
use App\Merchant\PublicFetch;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Décision 0085 : prix relevés, budget vérifié et offre jugée sur des pages lues. Marchands, moteur et recherche fictifs. */
class MarketPricesTest extends TestCase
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
            public function __construct(private MarketPricesTest $test) {}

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
    }

    /** @param  array<string, mixed>  $offer */
    private function shop(string $name, float $price, array $offer = []): \Closure
    {
        $ld = ['@type' => 'Product', 'name' => $name, 'offers' => $offer + ['@type' => 'Offer', 'price' => $price, 'priceCurrency' => 'CHF', 'availability' => 'https://schema.org/InStock']];

        return fn () => Http::response('<html><head><script type="application/ld+json">'.json_encode($ld).'</script></head><body></body></html>', 200, ['Content-Type' => 'text/html']);
    }

    private function delivery(float $chf): array
    {
        return ['shippingDetails' => ['shippingRate' => ['value' => $chf, 'currency' => 'CHF']]];
    }

    /** @param  array<string, \Closure>  $shops  hôte => page */
    private function market(array $shops): void
    {
        Http::fake(['api.tavily.com/*' => fn () => Http::response(['results' => array_map(fn ($h) => ['url' => "https://{$h}/x"], array_keys($shops))]), '*/robots.txt' => Http::response('', 404)]
            + collect($shops)->mapWithKeys(fn ($page, $h) => ["{$h}/*" => $page])->all());
    }

    private function prices(array $data = []): array
    {
        return $this->actingAs($this->admin)->postJson('/gestion/api/conseils/offre/prix', $data + ['name' => self::NAME, 'category' => 'rhum'])->assertOk()->json();
    }

    public function test_the_price_of_the_host_is_placed_among_real_prices_for_the_same_volume(): void
    {
        $this->market([
            'euro-fictif.fr' => $this->shop(self::NAME.' 70 cl', 45, ['priceCurrency' => 'EUR']),
            'cave-a.ch' => $this->shop(self::NAME.' 70 cl', 70, $this->delivery(9)),
            'cave-b.ch' => $this->shop(self::NAME.' 100 cl', 110),
            'cave-c.ch' => $this->shop('Rhum Fictif Ambré 18 ans 70 cl', 150),
            'cave-d.ch' => $this->shop(self::NAME.' 70 cl', 20, ['availability' => 'https://schema.org/OutOfStock']),
        ]);
        $r = $this->prices(['price_chf' => 60, 'price_volume_cl' => 70]);
        $this->assertEquals([70, 77, 2], [$r['range']['min'], $r['range']['max'], $r['range']['sources']]);
        $this->assertSame('sous la fourchette relevée', $r['position']);
        $this->assertEquals(['reference' => 'moyenne des 2 prix relevés', 'reference_chf' => 73.5, 'seen_chf' => 60, 'gap_chf' => -13.5, 'gap_percent' => -18.4, 'sources' => 2, 'unit' => 'pour 70 cl'], $r['comparison']);
        $by = collect($r['observations'])->keyBy('source_url');
        $this->assertEquals([9, null], [$by['https://cave-a.ch/x']['delivery_chf'], $by['https://cave-b.ch/x']['delivery_chf']]);
        $this->assertFalse($by['https://cave-d.ch/x']['comparable'], 'épuisée : montrée, jamais comptée');
        $this->assertFalse($by->has('https://euro-fictif.fr/x') || $by->has('https://cave-c.ch/x'), 'ni autre monnaie, ni autre édition');
        $this->assertSame([], $this->calls, 'aucune IA');

        // Même bouteille : rien n'est relu. Format inconnu : pas d'écart. Le marchand de l'offre n'est pas son propre repère.
        $sent = count(Http::recorded());
        $r = $this->prices(['price_chf' => 60]);
        $this->assertSame([null, null], [$r['comparison']['gap_chf'], $r['position']]);
        $r = $this->prices(['price_chf' => 110, 'price_volume_cl' => 100, 'url' => 'https://www.cave-b.ch/autre']);
        $this->assertNull($r['range'], 'une seule source ne fait pas une fourchette');
        $this->assertSame('seul prix relevé', $r['comparison']['reference']);
        $this->assertCount($sent, Http::recorded());
        Http::assertSent(fn (Request $q) => str_contains($q->url(), 'tavily') && $q['country'] === 'switzerland' && ! str_contains($q->body(), '60'));
    }

    public function test_a_fruitless_or_closed_search_says_so_and_invents_nothing(): void
    {
        $this->market(['cave-c.ch' => $this->shop('Gin sans rapport', 30)]);
        $r = $this->prices(['price_chf' => 60, 'price_volume_cl' => 70]);
        $this->assertSame([true, [], null, null], [$r['searched'], $r['observations'], $r['range'], $r['comparison']]);
        $this->assertStringContainsString('Aucun prix', $r['message']);
        config(['entretemps.ai.web_search_key' => '']);
        $r = $this->prices(['name' => 'Autre rhum fictif']);
        $this->assertFalse($r['searched']);
        $this->assertNotNull($r['message']);
        auth('web')->logout();
        foreach (['conseils/offre/prix' => ['name' => self::NAME], 'conseils/offre/budget' => ['names' => [self::NAME], 'budget_chf' => 50], 'ia-directe/offre' => ['name' => self::NAME]] as $url => $data) {
            $this->postJson('/gestion/api/'.$url, $data)->assertUnauthorized();
        }
    }

    public function test_a_budget_is_a_ceiling_on_the_price_really_asked(): void
    {
        $shops = ['Rhum Exact' => ['exact.ch', 50, 70, []], 'Rhum Livré' => ['livre.ch', 45, 70, $this->delivery(9)], 'Rhum Petit' => ['petit.ch', 50.05, 50, []], 'Rhum Mini' => ['mini.ch', 8, 5, []], 'Rhum Absent' => null];
        $fake = ['api.tavily.com/*' => function (Request $q) use ($shops) {
            foreach ($shops as $name => $s) {
                if (str_contains($q['query'], $name)) {
                    return Http::response(['results' => $s === null ? [] : [['url' => "https://{$s[0]}/x"]]]);
                }
            }

            return Http::response(['results' => []]);
        }, '*/robots.txt' => Http::response('', 404)];
        foreach (array_filter($shops) as $name => [$host, $price, $cl, $more]) {
            $fake["{$host}/*"] = $this->shop("{$name} {$cl} cl", $price, $more);
        }
        Http::fake($fake);
        $body = ['names' => array_keys($shops), 'budget_chf' => 50];
        $r = $this->actingAs($this->admin)->postJson('/gestion/api/conseils/offre/budget', $body)->assertOk()->json();
        $this->assertSame(['Rhum Exact'], array_column($r['within'], 'name'));
        $this->assertEquals(['Rhum Livré' => 54, 'Rhum Petit' => 50.05], collect($r['over'])->mapWithKeys(fn ($o) => [$o['name'] => $o['offer']['payable_chf']])->all());
        $this->assertEquals(70.07, collect($r['over'])->firstWhere('name', 'Rhum Petit')['offer']['per_70cl']);
        $this->assertSame(['Rhum Mini', 'Rhum Absent'], array_column($r['unverified'], 'name'));
        $this->assertSame('Écartées : 2 au-dessus du budget, 2 sans prix vérifiable.', $r['message']);
        $this->assertSame([], $this->calls);
        Cache::flush();
        config(['entretemps.ai.web_search_monthly_max' => 0]);
        $r = $this->postJson('/gestion/api/conseils/offre/budget', $body)->assertOk()->json();
        $this->assertSame([[], [], 5], [$r['within'], $r['over'], count($r['unverified'])]);
        $this->assertStringStartsWith('Aucune bouteille dont le prix vérifié respecte 50.00 CHF', $r['message']);
        $this->postJson('/gestion/api/conseils/offre/budget', ['budget_chf' => 0] + $body)->assertUnprocessable();
    }

    public function test_an_offer_is_judged_on_pages_with_their_proof(): void
    {
        $text = 'Un rhum ambré. Nez de fruits mûrs et de vanille. Bouche très boisée. Vieilli douze ans en fût de chêne. Vendu 59 CHF chez nous.';
        Http::fake(['api.tavily.com/*' => Http::response(['results' => [['url' => 'https://avis-fictif.ch/x']]]), '*/robots.txt' => Http::response('', 404),
            'avis-fictif.ch/*' => fn () => Http::response('<html><head><title>'.self::NAME.'</title></head><body><h1>'.self::NAME."</h1><p>{$text}</p></body></html>", 200, ['Content-Type' => 'text/html'])]);
        $this->answer = ['fields' => [], 'histoire' => ['texte' => 'Hors sujet ici.', 'passage' => 'Nez de fruits mûrs', 'source' => 1],
            'types' => [['cle' => 'rhum', 'passage' => 'Un rhum ambré', 'source' => 1], ['cle' => 'gin', 'passage' => 'gin sec', 'source' => 1]],
            'intensites' => [['cle' => 'boise', 'valeur' => 4, 'passage' => 'Bouche très boisée', 'source' => 1], ['cle' => 'fume', 'valeur' => 5, 'passage' => 'fumée de tourbe', 'source' => 1], ['cle' => 'fruite', 'valeur' => 9, 'passage' => 'fruits mûrs', 'source' => 1]],
            'qualites' => [['texte' => 'Longue maturation en fût de chêne.', 'passage' => 'Vieilli douze ans en fût de chêne', 'source' => 1], ['texte' => 'Seulement 59 CHF.', 'passage' => 'Vendu 59 CHF chez nous', 'source' => 1]],
            'vigilance' => [['texte' => 'Peut être sec.', 'passage' => 'finale asséchante', 'source' => 1]]];
        $r = $this->actingAs($this->admin)->postJson('/gestion/api/ia-directe/offre', ['name' => self::NAME])->assertOk()->json();
        $this->assertCount(1, $this->calls);
        $this->assertSame('rhum', $r['offer']['category']['slug'], 'type dit par la page, seulement s’il manquait');
        $this->assertSame(['boise'], array_keys($r['offer']['axes']), 'ni passage inventé, ni valeur hors échelle');
        $this->assertSame([['qualite', 'Longue maturation en fût de chêne.', 'avis-fictif.ch']], array_map(fn ($p) => [$p['side'], $p['text'], $p['site']], $r['offer']['points']));
        $this->assertNull($r['story']);
        $this->assertSame('sommelier', DB::table('ai_ledger')->value('usage'));
        $this->assertStringContainsString('Recherche sur une offre', (string) DB::table('ai_ledger')->whereNotNull('note')->value('note'));
        foreach ([$this->admin->name, $this->admin->email, 'Port Royal'] as $leak) {
            $this->assertStringNotContainsString($leak, (string) json_encode($this->calls, JSON_UNESCAPED_UNICODE));
        }
    }
}
