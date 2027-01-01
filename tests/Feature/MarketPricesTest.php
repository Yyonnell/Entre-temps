<?php

namespace Tests\Feature;

use App\Ai\AiBudget;
use App\Ai\AiSettings;
use App\Ai\Api\ApiReply;
use App\Ai\DispatchRefused;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Label\BottleResearch;
use App\Ai\Label\EditionSection;
use App\Ai\TrialScope;
use App\Merchant\PageLink;
use App\Merchant\PageOffer;
use App\Merchant\PublicFetch;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    /** Refus à rendre avant toute réponse, dans l'ordre. @var list<DispatchRefused> */
    public array $refusals = [];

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
                if ($refused = array_shift($this->test->refusals)) {
                    throw $refused;
                }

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

    /** Revue de la PR 104 : un suffixe inconnu, un degré différent ou absent peut être une autre édition. */
    public function test_a_doubt_on_the_edition_never_becomes_a_range_nor_a_validated_budget(): void
    {
        $name = 'Fictif Collection';
        $this->market([
            'cave-a.ch' => $this->shop("$name 46% 70 cl", 70), 'cave-b.ch' => $this->shop("$name Zéphyr 46% 70 cl", 30),
            'cave-c.ch' => $this->shop("$name 70 cl", 40), 'cave-d.ch' => $this->shop("$name 43% 70 cl", 50), 'cave-e.ch' => $this->shop("Acheter $name, 46 % vol., 70 cl", 80),
        ]);
        $r = $this->prices(['name' => $name, 'abv' => 46, 'price_chf' => 60, 'price_volume_cl' => 70]);
        $this->assertSame(['cave-a.ch', 'cave-e.ch'], array_column($r['observations'], 'merchant'));
        $this->assertEquals([70, 80], [$r['range']['min'], $r['range']['max']]);
        $this->assertSame(['autre', 'degre', 'edition'], array_column(array_filter($r['sites'], fn ($s) => $s['state'] !== 'lu'), 'state'));

        // Degré non donné : deux degrés sous le même nom, donc ni fourchette ni budget validé avant de savoir laquelle.
        $r = $this->prices(['name' => $name, 'price_chf' => 60, 'price_volume_cl' => 70]);
        $this->assertSame([null, null], [$r['range'], $r['comparison']]);
        $this->assertStringContainsString('Plusieurs éditions portent ce nom (43 %, 46 %)', $r['message']);
        $budget = fn (array $names) => $this->postJson('/gestion/api/conseils/offre/budget', ['names' => $names, 'budget_chf' => 100])->assertOk()->json();
        // Une suggestion ne lit que trois pages : le prix sans degré ne valide rien, la bouteille au degré attesté si.
        $r = $budget([$name]);
        $this->assertSame([$name], array_column($r['within'], 'name'));
        $this->assertEquals([70, 46], [$r['within'][0]['offer']['amount_chf'], $r['within'][0]['offer']['abv']]);
        Cache::flush();
        $this->refreshHttp();
        $this->market(['cave-c.ch' => $this->shop("$name 70 cl", 40), 'cave-d.ch' => $this->shop("$name 43% 70 cl", 50), 'cave-a.ch' => $this->shop("$name 46% 70 cl", 70)]);
        $r = $budget([$name]);
        $this->assertSame([[], 'plusieurs éditions possibles sous ce nom'], [$r['within'], $r['unverified'][0]['why']]);
    }

    /** Revue de la PR 104 : un prix vaut avec SES conditions ; au même prix, des conditions différentes ne prouvent rien. */
    public function test_a_price_never_borrows_the_conditions_of_another_offer(): void
    {
        $one = fn (array $more = []) => $more + ['@type' => 'Offer', 'price' => 50, 'priceCurrency' => 'CHF', 'availability' => 'https://schema.org/InStock', 'itemCondition' => 'https://schema.org/NewCondition'] + $this->delivery(9);
        $used = ['itemCondition' => 'https://schema.org/UsedCondition'];
        $rate = fn (string $to, float $chf) => ['shippingDestination' => ['addressCountry' => $to], 'shippingRate' => ['value' => $chf, 'currency' => 'CHF']];
        $pages = [
            'pareil.ch' => [$one(), $one()], 'pays.ch' => [$one(['shippingDetails' => [$rate('DE', 25), $rate('CH', 7)]])], 'groupe.ch' => ['@type' => 'AggregateOffer', 'lowPrice' => 50, 'highPrice' => 50, 'priceCurrency' => 'CHF', 'offers' => [$one(), $one($used)]],
            'frais.ch' => [$one(), $one($this->delivery(0))], 'etat.ch' => [$one(), $one($used)], 'stock.ch' => [$one(['availability' => 'https://schema.org/OutOfStock']), $one()], 'tarifs.ch' => [$one(['shippingDetails' => [$rate('CH', 7), $rate('CH', 15)]])],
        ];
        $html = fn (array $offers) => (string) json_encode(['@type' => 'Product', 'name' => self::NAME.' 70 cl', 'offers' => $offers]);
        $read = fn (string $h) => PageOffer::shape('<html><head><script type="application/ld+json">'.$html($pages[$h]).'</script></head><body></body></html>', PageLink::parse("https://{$h}/x"));
        $this->assertSame([50.0, 9.0, false, 'en vente'], [($i = $read('pareil.ch')['items'][0])['price_chf'], $i['delivery_chf'], $i['mixed'], $read('pareil.ch')['status']]);
        $this->assertSame([7.0, false], [($i = $read('pays.ch')['items'][0])['delivery_chf'], $i['mixed']]);
        foreach (['groupe.ch', 'frais.ch', 'etat.ch', 'stock.ch', 'tarifs.ch'] as $h) {
            $this->assertTrue($read($h)['items'][0]['mixed'], $h);
        }
        $this->assertNull($read('stock.ch')['status']);
        $this->assertNull($read('frais.ch')['items'][0]['delivery_chf']);
        // Le même produit décrit deux fois par la page : ses offres sont confrontées aussi.
        $twice = '<html><head><title>'.self::NAME.' 70 cl</title><script type="application/ld+json">['.$html([$one()]).','.$html([$one($used)]).']</script></head><body></body></html>';
        $this->assertTrue(PageOffer::shape($twice, PageLink::parse('https://deux.ch/x'))['items'][0]['mixed']);

        $this->market(collect($pages)->only(['frais.ch', 'etat.ch', 'stock.ch'])->map(fn ($o) => fn () => Http::response('<html><head><script type="application/ld+json">'.$html($o).'</script></head><body></body></html>', 200, ['Content-Type' => 'text/html']))->all());
        $r = $this->prices(['price_chf' => 60, 'price_volume_cl' => 70]);
        $this->assertSame([[], null, ['incertain', 'incertain', 'incertain']], [$r['observations'], $r['range'], array_column($r['sites'], 'state')]);
        $r = $this->postJson('/gestion/api/conseils/offre/budget', ['names' => [self::NAME], 'budget_chf' => 100])->assertOk()->json();
        $this->assertSame([[], 1], [$r['within'], count($r['unverified'])]);
    }

    private function refreshHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    public function test_a_fruitless_or_closed_search_says_so_and_invents_nothing(): void
    {
        $this->market(['cave-c.ch' => $this->shop('Gin sans rapport', 30)]);
        $r = $this->prices(['price_chf' => 60, 'price_volume_cl' => 70]);
        $this->assertSame([true, [], null, null], [$r['searched'], $r['observations'], $r['range'], $r['comparison']]);
        $this->assertStringContainsString('Aucun prix', $r['message']);
        $this->assertStringContainsString('1 page trouvée mais écartée : autre bouteille (1).', $r['message']);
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
        // Sans plafond : simple relevé, rien n'est au-dessus.
        $free = $this->postJson('/gestion/api/conseils/offre/budget', ['budget_chf' => null] + $body)->assertOk()->json();
        $this->assertSame([], $free['over']);
    }

    /** Retour de recette du 30.12 : des titres de boutique ordinaires étaient pris pour d'autres éditions. */
    public function test_ordinary_shop_titles_name_the_same_bottle_and_real_variants_do_not(): void
    {
        $name = 'Glen Fictif 16 ans';
        foreach (['Glen Fictif 16 Years Old Single Malt Scotch Whisky 70cl', 'Glen Fictif Aged 16 Years', 'Glen Fictif 16 Jahre 0,7 Liter Geschenkbox', 'Whisky Glen Fictif 16 yo 43% vol. 70 cl'] as $title) {
            $this->assertTrue(EditionSection::same($name, $title, 43.0, 43.0), $title);
        }
        $this->assertTrue(EditionSection::same($name, 'Glen Fictif 16 Years Islay Single Malt', 43.0, 43.0), 'provenance admise à degré égal');
        $this->assertFalse(EditionSection::same($name, 'Glen Fictif 16 Years Islay Single Malt', null, 43.0), 'degré inconnu : dans le doute, non');
        foreach (['Glen Fictif 12 Years', 'Glen Fictif 16 Years Sherry Cask', 'Glen Fictif 16 Years Distillers Edition', 'Glen Fictif 16 Years Private Stock'] as $title) {
            $this->assertFalse(EditionSection::same($name, $title, 43.0, 43.0), $title);
        }
        $this->assertFalse(EditionSection::same($name, 'Glen Fictif 16 Years', 43.0, 46.0));
        $this->assertFalse(EditionSection::same($name, 'Glen Fictif 16 Years', 43.0, null));
    }

    public function test_a_vain_search_is_followed_by_one_other_on_new_sites_only(): void
    {
        $asked = [];
        Http::fake(['api.tavily.com/*' => function (Request $q) use (&$asked) {
            $asked[] = $q['query'];

            // Seconde formulation : la fiche du marchand passe avant sa page de rubrique.
            return Http::response(['results' => array_map(fn ($u) => ['url' => $u], count($asked) === 1 ? ['https://cave-c.ch/x'] : ['https://cave-c.ch/x', 'https://haendler.ch/rum', 'https://haendler.ch/rhum-fictif-ambre-12-ans'])]);
        }, '*/robots.txt' => Http::response('', 404),
            'cave-c.ch/*' => $this->shop('Rhum Fictif Ambré 18 ans', 150), 'haendler.ch/rhum-fictif-ambre-12-ans' => $this->shop('Rhum Fictif Ambré 12 Jahre 70cl', 72)]);
        $r = $this->prices(['price_chf' => 60, 'price_volume_cl' => 70]);
        $this->assertCount(2, $asked);
        $this->assertStringContainsString('kaufen', $asked[1]);
        $this->assertSame(['https://haendler.ch/rhum-fictif-ambre-12-ans'], array_column($r['observations'], 'source_url'));
        $this->assertSame(['autre', 'lu'], array_column($r['sites'], 'state'));
        $this->assertCount(1, Http::recorded(fn (Request $q) => $q->url() === 'https://cave-c.ch/x'), 'un site déjà lu n’est pas relu');
        $this->prices(['price_chf' => 61, 'price_volume_cl' => 70]);
        $this->assertCount(2, $asked, 'résultat gardé');
        $this->assertSame([], $this->calls, 'aucune IA');
    }

    /** Retour de recette du 30.12 : HTTP 400 sur la recherche d'une offre (décision 0086). */
    public function test_a_refused_structure_is_asked_once_more_without_it_then_the_refusal_is_said(): void
    {
        $this->assertStringNotContainsString('enum', $schema = (string) json_encode(BottleResearch::schema(['families' => ['a' => 'A'], 'tags' => ['x'], 'subcategories' => ['s' => 'S'], 'details' => ['d' => []], 'axes' => ['boise' => 'Boisé'], 'types' => ['rhum' => 'Rhum']])));
        $this->assertStringNotContainsString('maxItems', $schema);
        Log::spy();
        Http::fake(['api.tavily.com/*' => Http::response(['results' => [['url' => 'https://avis-fictif.ch/x']]]), '*/robots.txt' => Http::response('', 404),
            'avis-fictif.ch/*' => fn () => Http::response('<html><head><title>'.self::NAME.'</title></head><body><h1>'.self::NAME.'</h1><p>Un rhum ambré titrant 43 % vol. Bouche très boisée.</p></body></html>', 200, ['Content-Type' => 'text/html'])]);
        $refused = fn () => new DispatchRefused('API Gemini : refus HTTP 400 (INVALID_ARGUMENT).', 400, 'structure');
        $ask = fn (string $name = self::NAME) => $this->actingAs($this->admin)->postJson('/gestion/api/ia-directe/offre', ['name' => $name])->assertOk()->json();
        $this->answer = ['fields' => [], 'intensites' => [['cle' => 'boise', 'valeur' => 4, 'passage' => 'Bouche très boisée', 'source' => 1]]];

        $this->refusals = [$refused()];
        $r = $ask();
        $this->assertSame(['boise'], array_keys($r['offer']['axes']));
        $this->assertCount(2, $this->calls);
        $this->assertArrayHasKey('responseJsonSchema', $this->calls[0]['generationConfig']);
        $this->assertArrayNotHasKey('responseJsonSchema', $this->calls[1]['generationConfig']);
        $this->assertStringContainsString('"intensites"', $this->calls[1]['systemInstruction']['parts'][0]['text']);
        $this->assertSame(1, DB::table('ai_ledger')->distinct()->count('job_uuid'), 'une seule demande au registre');

        // Second refus : dit, sans détail technique, et ce que les pages disent sans IA reste acquis.
        Cache::flush();
        TrialScope::open($this->admin);
        $this->calls = [];
        $this->refusals = [$refused(), $refused()];
        $spent = AiBudget::monthSpent();
        $r = $ask();
        $this->assertCount(2, $this->calls, 'jamais un troisième envoi');
        $this->assertStringContainsString('erreur 400', $r['message']);
        $this->assertStringNotContainsString('states', (string) json_encode($r));
        $this->assertEquals([null, 'rhum', 43.0], [$r['offer'], $r['read']['category']['slug'], $r['read']['abv']['value']]);
        $this->assertEqualsWithDelta($spent, AiBudget::monthSpent(), 0.0001, 'rien n’est réservé pour un refus');
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c = []) => $m === 'IA : appel refusé.' && $c['motif'] === 'structure');

        // Un refus d'accès n'est pas renvoyé.
        Cache::flush();
        TrialScope::open($this->admin);
        [$this->calls, $this->refusals] = [[], [new DispatchRefused('API Gemini : refus HTTP 403 (PERMISSION_DENIED).', 403)]];
        $this->assertStringContainsString('erreur 403', $ask()['message']);
        $this->assertCount(1, $this->calls);
        // Ni une clé refusée en 400, ni un autre usage du moteur.
        foreach (['cle' => fn () => $ask(), 'structure' => fn () => $this->postJson('/gestion/api/ia-directe/suggestion', ['request' => 'Un rhum'])->assertOk()] as $motive => $go) {
            Cache::flush();
            TrialScope::open($this->admin);
            [$this->calls, $this->refusals] = [[], [new DispatchRefused('API Gemini : refus HTTP 400 (INVALID_ARGUMENT).', 400, $motive)]];
            $go();
            $this->assertCount(1, $this->calls, $motive);
        }
    }

    public function test_the_analysed_shop_alone_does_not_stop_the_second_search(): void
    {
        $asked = 0;
        Http::fake(['api.tavily.com/*' => function () use (&$asked) {
            return Http::response(['results' => [['url' => ++$asked === 1 ? 'https://cave-a.ch/x' : 'https://haendler.ch/x']]]);
        }, '*/robots.txt' => Http::response('', 404), 'cave-a.ch/*' => $this->shop(self::NAME.' 70cl', 60), 'haendler.ch/*' => $this->shop(self::NAME.' 70cl', 72)]);
        $r = $this->prices(['price_chf' => 60, 'price_volume_cl' => 70, 'url' => 'https://www.cave-a.ch/offre']);
        $this->assertSame([2, ['https://haendler.ch/x']], [$asked, array_column($r['observations'], 'source_url')]);
        // Sans offre analysée, le prix du premier marchand suffit : aucune autre recherche, et rien du marchand exclu n'est resté caché.
        $this->assertContains('https://cave-a.ch/x', array_column($this->prices()['observations'], 'source_url'));
        $this->assertSame(2, $asked);
    }

    public function test_plain_facts_keep_their_own_page_and_disagreement_gives_nothing(): void
    {
        $page = fn (string $text) => fn () => Http::response('<html><head><title>'.self::NAME.'</title></head><body><h1>'.self::NAME."</h1><p>{$text}</p></body></html>", 200, ['Content-Type' => 'text/html']);
        $ask = function (string $name, array $texts) use ($page) {
            Cache::flush();
            TrialScope::open($this->admin);
            $this->answer = ['fields' => []];
            Http::swap(new Factory);
            Http::preventStrayRequests();
            $this->market(['un-fictif.ch' => $page($texts[0]), 'deux-fictif.ch' => $page($texts[1])]);

            return $this->actingAs($this->admin)->postJson('/gestion/api/ia-directe/offre', ['name' => $name])->assertOk()->json('read');
        };
        $read = $ask(self::NAME, ['Un rhum ambré, élevé en fût.', 'Embouteillé à 43 % vol. dans la grande tradition.']);
        $this->assertSame(['rhum', 'https://deux-fictif.ch/x'], [$read['category']['slug'], $read['abv']['url']]);
        $this->assertEquals(43, $read['abv']['value']);
        $read = $ask(self::NAME, ['Un rhum ambré, élevé en fût.', 'Entre rhum et whisky, à 43 % vol.']);
        $this->assertNull($read['category'], 'une page qui nomme deux types contredit l’accord');
        $this->assertEquals(43, $read['abv']['value']);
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

    /** Recette « Distillerie Atlas – Récolte » (décision 0097) : un désaccord de degré n'efface pas ce qui est certain. */
    public function test_an_offer_keeps_certain_facts_when_the_producer_gives_another_degree(): void
    {
        $name = 'Distillerie Atlas Récolte 15 ans';
        $page = fn (string $title, string $text) => fn () => Http::response("<html><head><title>{$title}</title></head><body><h1>{$title}</h1><p>{$text}</p></body></html>", 200, ['Content-Type' => 'text/html']);
        $ask = function (array $known, string $producer) use ($name, $page): array {
            Cache::flush();
            TrialScope::open($this->admin);
            $this->calls = [];
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['api.tavily.com/*' => Http::response(['results' => [['url' => 'https://atlas-fictif.ch/recolte'], ['url' => 'https://maison-fictive.ch/port']]]), '*/robots.txt' => Http::response('', 404),
                'marchand-fictif.ch/*' => $page($name.' 100 cl', 'Whisky des Monts. Degré alcoolique : 46 vol. Élevé en fût de sherry. Bouche très boisée.'),
                'atlas-fictif.ch/*' => $page($name, $producer),
                'maison-fictive.ch/*' => $page('Atlas Port', 'Whisky fini en fût de porto, 50 % vol.')]);
            $this->answer = ['fields' => [
                ['field' => 'cask', 'value' => 'sherry', 'passage' => 'Élevé en fût de sherry', 'source' => 1, 'confidence' => 0.9],
                ['field' => 'country', 'value' => 'Écosse', 'passage' => 'distillé en Écosse', 'source' => 2, 'confidence' => 0.9],
                ['field' => 'nose', 'value' => 'Nez de miel.', 'passage' => 'Nez de miel et de cire', 'source' => 2, 'confidence' => 0.9],
            ], 'intensites' => [['cle' => 'boise', 'valeur' => 4, 'passage' => 'Bouche très boisée', 'source' => 1], ['cle' => 'fume', 'valeur' => 5, 'passage' => 'Nez de miel et de cire', 'source' => 2]]];

            return $this->actingAs($this->admin)->postJson('/gestion/api/ia-directe/offre', $known + ['name' => $name, 'category' => 'whisky', 'lien' => 'https://marchand-fictif.ch/recolte'])->assertOk()->json();
        };
        foreach ([['abv' => 46, 'volume_cl' => 100], []] as $known) {
            $r = $ask($known, 'Embouteillé à 43 % vol., distillé en Écosse. Nez de miel et de cire.');
            $this->assertCount(1, $this->calls);
            $this->assertStringNotContainsString('porto', (string) json_encode($this->calls, JSON_UNESCAPED_UNICODE), 'aucune donnée d’une autre bouteille de la maison');
            $this->assertEqualsCanonicalizing(['cask', 'country'], array_column($r['fields'], 'field'), 'le nez décrit par une page d’un autre degré n’est pas repris');
            $this->assertSame(['boise'], array_keys($r['offer']['axes']));
            $this->assertSame('abv', $r['conflicts'][0]['field']);
            $this->assertEquals([46, 43], array_column($r['conflicts'][0]['values'], 'value'));
        }
        // Sources concordantes : tout sert, sans désaccord.
        $r = $ask(['abv' => 46], 'Embouteillé à 46 % vol., distillé en Écosse. Nez de miel et de cire.');
        $this->assertSame([], $r['conflicts']);
        $this->assertContains('nose', array_column($r['fields'], 'field'));
    }

    public function test_the_second_search_names_the_known_format_only(): void
    {
        $asked = [];
        Http::fake(['api.tavily.com/*' => function (Request $r) use (&$asked) {
            $asked[] = (string) $r['query'];

            return Http::response(['results' => []]);
        }, '*/robots.txt' => Http::response('', 404)]);
        $this->prices(['price_chf' => 90, 'price_volume_cl' => 100]);
        $this->prices();
        $second = array_values(array_filter($asked, fn (string $q) => str_contains($q, 'kaufen')));
        $this->assertCount(2, $second);
        $this->assertStringContainsString('100cl', $second[0]);
        $this->assertStringNotContainsString('cl', str_replace('Schweiz', '', $second[1]), 'aucun format supposé');
    }
}
