<?php

namespace Tests\Feature;

use App\Advice\GuestAiAdvisor;
use App\Advice\OwnedReference;
use App\Advice\PurchaseSuggestion;
use App\Ai\AiBudget;
use App\Ai\AiLedger;
use App\Ai\AiSettings;
use App\Ai\AiUsage;
use App\Ai\Api\ApiReply;
use App\Ai\DispatchRefused;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\GeminiLabelRequest;
use App\Ai\Gemini\HttpGeminiClient;
use App\Ai\GeminiApiProvider;
use App\Ai\Live\LiveEngine;
use App\Ai\TrialScope;
use App\Hosts\CurrentHost;
use App\Models\AiJob;
use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Category;
use App\Models\Guest;
use App\Models\Host;
use App\Models\OwnerRating;
use App\Models\PurchaseIdea;
use App\Models\TastingEvent;
use App\Models\User;
use App\Quality\QualityActions;
use App\Services\GuestIdentity;
use App\Support\RecentAuth;
use App\Support\WriteLock;
use App\Tasting\LiveRoute;
use Database\Seeders\E2eSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Appels directs du moteur réel (décision 0065) : plafonds réservés avant l'appel, contexte minimisé, réponse
 * validée, repli local. Aucun appel réseau : le client est remplacé par un faux.
 */
class LiveAiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var list<array<string, mixed>> corps reçus par le faux moteur */
    private array $calls = [];

    /** @var \Closure(array<string, mixed>): (ApiReply|array<string, mixed>) réponse selon les données reçues */
    private \Closure $reply;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->seed(E2eSeeder::class);
        $this->admin = User::query()->whereNotNull('two_factor_confirmed_at')->firstOrFail();
        config(['entretemps.guest_ai.enabled' => true, 'entretemps.ai.gemini_environments' => ['testing'], 'entretemps.ai.gemini_api_key' => 'cle-fictive-de-test']);
        $this->activate();
        TrialScope::open($this->admin);
        $this->reply = fn () => [];
        $test = $this;
        $this->app->bind(GeminiClient::class, fn () => new class($test) implements GeminiClient
        {
            public function __construct(private LiveAiTest $test) {}

            public function generate(string $model, array $body, ?int $timeout = null): ApiReply
            {
                return $this->test->record($body);
            }
        });
    }

    /** @param  array<string, mixed>  $body */
    public function record(array $body): ApiReply
    {
        $this->calls[] = $body;
        $reply = ($this->reply)(json_decode($body['contents'][0]['parts'][0]['text'], true));

        return $reply instanceof ApiReply ? $reply : new ApiReply('end_turn', json_encode($reply), GeminiLabelRequest::MODEL, 1000, 200, true);
    }

    /** @param  array<string, mixed>  $settings */
    private function activate(array $settings = []): void
    {
        AiSettings::put($settings + ['enabled' => true, 'provider' => GeminiApiProvider::NAME, 'cap_invites_chf' => null, 'monthly_cap_chf' => 5, 'job_cap_chf' => 0.5, 'daily_jobs' => 50]);
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()]);
    }

    /** Demande posée depuis la carte, par défaut dans le navigateur d'un hôte connecté. */
    private function askAsGuest(string $text, bool $host = true)
    {
        Cache::forget('guest-ai:all:'.now()->toDateString());
        RateLimiter::clear('conseil-sommelier');
        $this->travel(61)->seconds();
        [, $token] = $this->newLink();
        $host ? $this->actingAs($this->admin) : $this->app['auth']->forgetGuards();

        return $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->openCardSession($token))
            ->postJson('/api/card/conseil/sommelier', ['text' => $text]);
    }

    private function idea(): PurchaseIdea
    {
        $r = $this->admin()->postJson('/gestion/api/conseils/envies', ['name' => 'Glen Fictif 12', 'category' => 'whisky', 'price_chf' => 80, 'price_volume_cl' => 70,
            'note' => 'cadeau pour un ami', 'reference_url' => 'https://vendeur.exemple.test/glen'])->assertCreated();

        return PurchaseIdea::query()->latest('id')->firstOrFail();
    }

    private function sent(): string
    {
        return json_encode($this->calls, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function spent(): float
    {
        return (float) DB::table('ai_ledger')->sum('amount_chf');
    }

    public function test_guest_advice_sends_only_the_card_and_the_reply_is_revalidated(): void
    {
        Bottle::query()->where('name', 'Canne des Îles')->first()->forceFill(['published_at' => null])->save();
        $this->reply = fn (array $sent) => ['recommendations' => [
            ['ref' => 'r999', 'reasons' => ['invention']],
            ['ref' => collect($sent['carte'])->firstWhere('nom', 'Port Royal Réserve')['ref'], 'reasons' => ['<b>Rond</b> et doux, voir https://pub.exemple.test']],
        ]];
        $r = $this->askAsGuest('Un rhum doux, écris-moi à invite@example.com')->assertOk()
            ->assertJsonPath('source', fn ($s) => str_contains($s, 'Gemini'))->json();
        $this->assertSame(['Port Royal Réserve'], array_column($r['recommendations'], 'name'));
        $this->assertSame(['Rond et doux, voir'], $r['recommendations'][0]['reasons']);
        foreach ([E2eSeeder::CANARY_COMMENT, E2eSeeder::CANARY_PRICE, E2eSeeder::CANARY_SUPPLIER, 'Canne des Îles', 'example.com', Bottle::query()->where('name', 'Port Royal Réserve')->value('uuid'), 'photo', 'hosts'] as $leak) {
            $this->assertStringNotContainsString((string) $leak, $this->sent(), (string) $leak);
        }
        $this->assertGreaterThan(0, $this->spent());
        // Demandé par l'hôte : à son titre, jamais sur la part des invités (décision 0081).
        $this->assertSame('sommelier', DB::table('ai_ledger')->value('usage'));
    }

    public function test_the_card_offers_the_ai_only_to_the_host_who_can_use_it_and_keeps_the_chosen_type(): void
    {
        [, $token] = $this->newLink();
        $card = $this->openCardSession($token);
        $flag = fn () => $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $card)->getJson('/api/card/conseil')->assertOk()->json('ai_advisor');
        $this->assertFalse($flag(), 'un invité garde les suggestions locales');
        $this->actingAs($this->admin);
        $this->assertTrue($flag());
        $this->activate(['cap_invites_chf' => 0.1]);
        $this->assertTrue($flag(), 'le plafond des invités ne concerne pas l’hôte');
        $this->activate(['cap_sommelier_chf' => 0.1]);
        $this->assertFalse($flag(), 'plafond de l’usage atteint');
        $paused = fn () => $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $card)->getJson('/api/card/conseil')->assertOk()->json('ai_advisor_paused');
        $this->assertTrue($paused(), 'l’hôte voit un bouton en pause, pas un bouton disparu');
        TrialScope::close();
        $this->assertTrue($paused());
        auth('web')->logout();
        $this->assertFalse($paused(), 'un invité n’en voit rien');
        $this->actingAs($this->admin);
        TrialScope::open($this->admin);
        $this->activate(['cap_sommelier_chf' => null]);
        // Texte de l'invité : jamais retenu, donc un nouvel appel à chaque demande.
        $this->reply = fn () => ['recommendations' => []];
        $this->askAsGuest('quelque chose de doux')->assertOk()->assertJsonPath('engine_note', null);
        $this->askAsGuest('quelque chose de doux')->assertOk();
        $this->assertCount(2, $this->calls);
        $this->postJson('/api/card/conseil/sommelier', ['text' => 'quelque chose de doux', 'category' => 'rhum'])->assertOk();
        $types = array_unique(array_column(json_decode($this->calls[2]['contents'][0]['parts'][0]['text'], true)['carte'], 'type'));
        $this->assertSame(['Rhum'], $types);
        // Motif du repli dit à l'hôte, jamais à un invité.
        $this->reply = fn () => throw new DispatchRefused('API Gemini : refus HTTP 403 (PERMISSION_DENIED).');
        $this->askAsGuest('un rhum')->assertJsonPath('engine_note', fn ($m) => str_contains($m, '403'));
        $this->askAsGuest('un rhum', host: false)->assertJsonPath('engine_note', null);
    }

    public function test_the_state_names_the_first_obstacle_without_any_call_or_secret(): void
    {
        $state = fn () => $this->admin()->getJson('/gestion/api/ia-directe')->assertOk()->json();
        $this->assertSame('disponible', $state()['status']);
        foreach ([['enabled' => false], ['provider' => 'simule'], ['job_cap_chf' => 0], ['daily_jobs' => 0]] as $i => $settings) {
            $this->activate($settings);
            $r = $state();
            $this->assertFalse($r['active']);
            $this->assertSame(['coupee', 'simule', 'budget', 'jour'][$i], $r['status']);
        }
        $this->activate();
        TrialScope::open((new User)->forceFill(['id' => $this->admin->id + 1000]));
        $this->assertStringContainsString('autre hôte', $state()['message']);
        TrialScope::close();
        $this->assertSame('recette', $state()['status']);
        $this->assertStringContainsString('fermée', $state()['message']);
        config(['entretemps.ai.gemini_api_key' => '']);
        $this->assertSame('verrouille', $state()['status']);
        $this->assertStringContainsString('absente', $state()['message']);
        $this->assertSame([], $this->calls);
    }

    public function test_an_accepted_answer_is_reused_until_the_data_changes_and_never_for_another_host(): void
    {
        $idea = $this->idea();
        $url = '/gestion/api/ia-directe/envies/'.$idea->uuid;
        $this->reply = fn () => ['summary' => 'Avis nuancé.', 'for' => [], 'against' => [], 'unknown' => []];
        $this->admin()->postJson($url)->assertOk()->assertJsonPath('source', fn ($s) => ! str_contains($s, 'déjà obtenue'));
        $this->admin()->postJson($url)->assertOk()->assertJsonPath('summary', 'Avis nuancé.')->assertJsonPath('source', fn ($s) => str_contains($s, 'aucun nouvel appel'));
        $this->assertCount(1, $this->calls);
        // Rien de lisible dans le cache.
        $this->assertStringNotContainsString('nuancé', serialize(DB::table('cache')->get()));
        // Un prix changé, puis le compte : nouvel appel à chaque fois.
        $idea->forceFill(['criteria' => ['price_chf' => 95] + $idea->criteria])->save();
        $this->admin()->postJson($url)->assertOk();
        $this->assertCount(2, $this->calls);
        // Recette refermée : même une réponse déjà obtenue n'est plus servie.
        TrialScope::close();
        $this->admin()->postJson($url)->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'fermée'));
        // Réponse vide : dite inexploitable, jamais retenue.
        TrialScope::open($this->admin);
        $idea->forceFill(['criteria' => ['price_chf' => 96] + $idea->criteria])->save();
        $this->reply = fn () => ['summary' => '', 'for' => [], 'against' => [], 'unknown' => []];
        $this->admin()->postJson($url)->assertJsonPath('message', fn ($m) => str_contains($m, 'inexploitable'));
        $this->admin()->postJson($url)->assertOk();
        $this->assertCount(4, $this->calls);
        config(['entretemps.hosts.second_enabled' => true]);
        $second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        Host::query()->create(['user_id' => $second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
        $keys = [];
        foreach ([$this->admin, $second] as $user) {
            $this->actingAs($user);
            TrialScope::open($user);
            $this->reply = fn () => ['ok' => 1];
            $keys[] = $this->app->make(LiveEngine::class)->ask('avis_offre', 's', ['a' => 1], [], repeatable: true)->key;
        }
        $this->assertNotContains(null, $keys);
        $this->assertNotSame($keys[0], $keys[1]);
    }

    public function test_recent_calls_show_measured_cost_and_the_reason_of_a_refusal(): void
    {
        $this->askAsGuest('un rhum doux')->assertOk();
        $this->reply = fn () => throw new DispatchRefused('API Gemini : refus HTTP 400 (INVALID_ARGUMENT).');
        $this->askAsGuest('un rhum doux')->assertOk();
        $r = $this->admin()->getJson('/gestion/api/ia')->assertOk()->json();
        $this->assertCount(2, $r['calls']);
        $this->assertStringContainsString('Demander au sommelier · API Gemini : refus HTTP 400', $r['calls'][0]['outcome']);
        $this->assertEqualsWithDelta(0, $r['calls'][0]['reserved_chf'], 0.0001);
        $cost = GeminiApiProvider::cost(GeminiLabelRequest::MODEL, 1000, 200);
        $this->assertEqualsWithDelta($cost, $r['calls'][1]['measured_chf'], 0.0001);
        $this->assertEqualsWithDelta($cost, $r['usage']['month_measured_chf'], 0.0001);
        // Réponse complète et mesurée : le montant engagé garde le coût et une marge de moitié (décision 0080).
        $this->assertEqualsWithDelta($cost * 1.5, AiBudget::monthSpent(), 0.0002);
        $this->assertEqualsWithDelta($cost * 1.5, $r['calls'][1]['reserved_chf'], 0.0002);
        $this->assertStringNotContainsString('rhum', json_encode($r['calls'], JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('cle-fictive-de-test', json_encode($r));
    }

    public function test_the_criteria_chosen_on_the_card_are_sent_without_any_other_field(): void
    {
        [, $token] = $this->newLink();
        $card = $this->openCardSession($token);
        $this->reply = fn () => ['recommendations' => []];
        $this->actingAs($this->admin)->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $card)
            ->postJson('/api/card/conseil/sommelier', ['text' => '', 'axes' => ['fruite' => 4, 'inventé' => 5], 'profil' => ['fume' => 1], 'approche' => 'x'])
            ->assertOk()->assertJsonPath('live', true);
        $sent = json_decode($this->calls[0]['contents'][0]['parts'][0]['text'], true);
        $this->assertSame(['intensites_voulues_sur_5', 'carte'], array_keys($sent));
        $this->assertSame(['fruite' => 3.75], $sent['intensites_voulues_sur_5']);
    }

    /** Décision 0081 : IA de la carte pour les invités, choisie par un hôte, sans rien qui identifie. */
    public function test_guests_use_the_engine_only_once_a_host_opened_it_to_them(): void
    {
        $this->assertSame(['test'], config('entretemps.ai.guests_environments'));
        $this->admin()->postJson('/gestion/api/ia/invites', ['accord' => true])->assertNotFound();
        config(['entretemps.ai.lasting_opening_environments' => ['testing'], 'entretemps.ai.guests_environments' => ['testing']]);
        $open = fn (bool $yes = true) => $this->admin()->postJson('/gestion/api/ia/invites', ['accord' => $yes]);
        // L'hôte doit utiliser l'IA lui-même, et accepter expressément.
        $open()->assertUnprocessable();
        TrialScope::open($this->admin);
        $open(false)->assertUnprocessable();
        $this->askAsGuest('un rhum', host: false)->assertOk()->assertJsonPath('live', false);
        $this->assertSame([], $this->calls);

        $open()->assertOk()->assertJsonPath('guests', ['allowed' => true, 'on' => true, 'active' => true]);
        $this->reply = fn (array $sent) => ['recommendations' => [['ref' => $sent['carte'][0]['ref'], 'reasons' => ['Fruité.']]]];
        // Les demandes des hôtes déjà épuisées pour la journée ne privent pas la carte, et inversement.
        $this->activate(['daily_jobs' => 0]);
        $this->askAsGuest('un rhum', host: false)->assertOk()->assertJsonPath('live', true)->assertJsonPath('engine_note', null);
        $this->assertCount(1, $this->calls);
        $this->assertSame(0, AiLedger::attemptsToday());
        $this->getJson('/api/card/conseil')->assertOk()->assertJsonPath('ai_advisor', true);
        // Un réglage enregistré ailleurs ne ferme ni n'ouvre rien.
        $this->admin()->putJson('/gestion/api/ia/reglages', ['guests_enabled' => false] + AiSettings::all())->assertOk()->assertJsonPath('guests.on', true);

        // Plafond des invités atteint : l'hôte garde l'IA, l'invité ses suggestions locales, sans motif.
        $this->activate(['cap_invites_chf' => 0.1]);
        $this->askAsGuest('un rhum', host: false)->assertOk()->assertJsonPath('live', false)->assertJsonPath('engine_note', null);
        $this->getJson('/api/card/conseil')->assertJsonPath('ai_advisor', false)->assertJsonPath('ai_advisor_paused', false);
        $this->activate();
        // Coupure par l'hôte, puis dernier accord d'hôte retiré : aussitôt fermé.
        $this->admin()->deleteJson('/gestion/api/ia/invites')->assertOk()->assertJsonPath('guests.active', false);
        $this->askAsGuest('un rhum', host: false)->assertJsonPath('live', false);
        $open()->assertOk();
        $this->admin()->deleteJson('/gestion/api/ia/recette')->assertOk()->assertJsonPath('guests', ['allowed' => true, 'on' => true, 'active' => false]);
        $this->askAsGuest('un rhum', host: false)->assertJsonPath('live', false);
        $this->assertCount(1, $this->calls);
        $this->app['auth']->forgetGuards();
        $this->postJson('/gestion/api/ia/invites', ['accord' => true])->assertUnauthorized();
    }

    public function test_a_guest_request_carries_tastes_but_nothing_that_identifies(): void
    {
        config(['entretemps.ai.lasting_opening_environments' => ['testing'], 'entretemps.ai.guests_environments' => ['testing']]);
        TrialScope::open($this->admin);
        AiSettings::put(['guests_enabled' => true]);
        $this->reply = fn () => ['recommendations' => []];
        [$guest, $ask] = $this->guestWithTastes();
        $guest->update(['first_name' => 'rose']);
        $ask(['text' => 'Rose veut un rhum aux notes de rose, je m’appelle camille Durand un peu fumé, je suis Alex et je suis amateur de gin, invitee@example.test',
            'profile' => true, 'explore' => true, 'name' => 'Rose', 'email' => 'invitee@example.test', 'notes' => ['secret']])->assertOk();
        $sent = json_decode($this->calls[0]['contents'][0]['parts'][0]['text'], true);
        $this->assertSame(['envie', 'gouts_habituels_sur_5', 'portee_des_gouts', 'approche', 'carte'], array_keys($sent));
        $this->assertSame('[retiré] veut un rhum aux notes de rose, je m’appelle [retiré] un peu fumé, je suis [retiré] et je suis amateur de gin, [retiré]', $sent['envie']);
        $this->assertSame(['fruite' => 3.75], $sent['gouts_habituels_sur_5']);
        $this->assertSame(['découvrir autre chose', 'tous types confondus'], [$sent['approche'], $sent['portee_des_gouts']]);
        // Les goûts seuls suffisent ; des niveaux envoyés par la page sont refusés.
        $ask(['text' => '', 'profile' => true])->assertOk()->assertJsonPath('live', true);
        $ask(['text' => '', 'profile' => ['fruite' => 4]])->assertUnprocessable();
        $this->assertStringNotContainsString('invitee', $this->sent().json_encode(DB::table('ai_ledger')->get()));
    }

    /** Décision 0083 : goûts opposés en whisky et en rhum, chacun jugé avec le bon. */
    public function test_a_guest_request_uses_the_tastes_of_the_type_in_question(): void
    {
        config(['entretemps.ai.lasting_opening_environments' => ['testing'], 'entretemps.ai.guests_environments' => ['testing']]);
        TrialScope::open($this->admin);
        AiSettings::put(['guests_enabled' => true]);
        $this->reply = fn () => ['recommendations' => []];
        [$guest, $ask] = $this->guestWithTastes();
        $this->oppositeTastes(fn (Bottle $b, int $rating) => $guest->tastings()->create(['uuid' => (string) str()->uuid7(), 'client_key' => (string) str()->uuid(), 'bottle_id' => $b->id, 'bottle_name' => $b->name, 'tasted_on' => '2026-12-01', 'rating' => $rating, 'is_private' => true]));
        $sent = function (array $data) use ($ask) {
            $ask($data + ['profile' => true])->assertOk()->assertJsonPath('live', true);

            return json_decode(end($this->calls)['contents'][0]['parts'][0]['text'], true);
        };
        // Type choisi, ou seul type nommé : ses goûts pour lui. Un type refusé n'est pas le type demandé.
        foreach ([[['text' => '', 'category' => 'whisky'], 5], [['text' => 'un rhum, pas de whisky'], 0.5], [['text' => 'un bon scotch'], 5]] as [$data, $peat]) {
            $s = $sent($data);
            $this->assertEquals([$peat, 'ce type de spiritueux'], [$s['gouts_habituels_sur_5']['fume'], $s['portee_des_gouts']]);
            $this->assertArrayNotHasKey('accord_avec_ses_gouts', $s['carte'][0]);
        }
        // Trop peu d'avis sur ce type : tous types confondus, et c'est dit.
        $this->assertSame('tous types confondus', $sent(['text' => 'un gin'])['portee_des_gouts']);
        // Plusieurs types en jeu : chaque bouteille est jugée avec son type, et les niveaux ne partent pas.
        $s = $sent(['text' => 'un whisky ou un rhum']);
        $this->assertArrayNotHasKey('gouts_habituels_sur_5', $s);
        $rows = collect($s['carte'])->whereIn('type', ['Whisky', 'Rhum'])->keyBy('nom');
        $this->assertSame(['proche', 'proche'], [$rows['Fictif whisky 0']['accord_avec_ses_gouts'], $rows['Fictif rhum 0']['accord_avec_ses_gouts']]);
        $this->assertEqualsCanonicalizing(['Whisky', 'Rhum'], array_values(array_unique(array_column($s['carte'], 'type'))), 'seulement les types nommés');
        // Aucun type nommé : toute la carte, et un accord seulement indicatif pour un type trop peu évalué.
        $s = $sent(['text' => 'surprends-moi']);
        $this->assertContains('Gin', array_column($s['carte'], 'type'));
        $this->assertStringEndsWith('indicatif', collect($s['carte'])->first(fn ($r) => $r['type'] === 'Gin' && isset($r['accord_avec_ses_gouts']))['accord_avec_ses_gouts'] ?? 'indicatif');
        // Axe réglé pour la demande : retiré partout. Partage coupé : plus rien.
        $this->assertArrayNotHasKey('accord_avec_ses_gouts', $sent(['text' => 'surprends-moi', 'skip' => ['fume', 'fruite']])['carte'][0]);
        $guest->profile()->update(['shared' => false]);
        $s = $sent(['text' => 'un whisky ou un rhum']);
        $this->assertStringNotContainsString('gouts', json_encode($s));
        $this->assertArrayNotHasKey('approche', $s);
    }

    /** Revue de la PR 102 : un type nommé borne la carte envoyée, la réponse acceptée et le repli local. */
    public function test_a_type_named_in_the_wish_bounds_the_card_and_the_answer(): void
    {
        config(['entretemps.ai.lasting_opening_environments' => ['testing'], 'entretemps.ai.guests_environments' => ['testing']]);
        TrialScope::open($this->admin);
        AiSettings::put(['guests_enabled' => true]);
        [, $ask] = $this->guestWithTastes();
        // Le moteur renvoie tout ce qu'il a reçu, et une référence qu'il n'a pas reçue.
        $this->reply = fn (array $sent) => ['recommendations' => [...array_map(fn ($r) => ['ref' => $r['ref'], 'reasons' => ['Fictif']], $sent['carte']), ['ref' => 'r999', 'reasons' => ['Hors liste']]]];
        $types = function (string $text, bool $live = true) use ($ask) {
            $r = $ask(['text' => $text])->assertOk()->assertJsonPath('live', $live)->json('recommendations');

            return collect($r)->pluck('category')->unique()->sort()->values()->all();
        };
        $this->assertSame(['Whisky'], $types('un bon scotch'));
        $this->assertSame(['Rhum'], $types('un rum fruité, pas de whisky'));
        $this->assertSame(['Rhum', 'Whisky'], $types('un whiskey ou un rhum'));
        $this->assertGreaterThan(1, count($types('quelque chose de fruité')));
        AiSettings::put(['guests_enabled' => false]);
        $this->assertSame([], array_diff($types('un scotch fruité', false), ['Whisky']), 'repli local, même borne');
    }

    public function test_a_host_suggestion_keeps_the_tastes_of_each_type_apart(): void
    {
        OwnerRating::query()->delete();
        $this->oppositeTastes(fn (Bottle $b, int $rating) => OwnerRating::query()->create(['bottle_id' => $b->id, 'rated_on' => '2026-12-01', 'score_100' => $rating * 18]), contrast: true);
        $this->reply = fn () => ['idees' => [['nom' => 'Fictive', 'raison' => 'x', 'a_verifier' => 'y']]];
        $ask = function (string $request) {
            $r = $this->admin()->postJson('/gestion/api/ia-directe/suggestion', ['request' => $request])->assertOk();

            return [$r->json('basis_note'), json_decode(end($this->calls)['contents'][0]['parts'][0]['text'], true)];
        };
        $peat = fn (array $s) => collect($s['gouts'])->filter(fn ($g) => str_starts_with($g['conclusion'], 'Fumé'))->map(fn ($g) => ($g['type'] ?? '').$g['sens'])->values()->all();
        [$note, $s] = $ask('Whisky rare');
        $this->assertSame(['apprécié'], $peat($s));
        $this->assertStringContainsString('Whisky', $note);
        $this->assertSame(['moins apprécié'], $peat($ask('Un rhum, sans whisky')[1]));
        [$note, $s] = $ask('Un whisky ou un rhum');
        $this->assertEqualsCanonicalizing(['Whiskyapprécié', 'Rhummoins apprécié'], $peat($s));
        $this->assertSame('Whisky ou Rhum', $s['type']);
        [$note, $s] = $ask('Un gin');
        $this->assertStringContainsString('Trop peu d’évaluations en Gin', $note);
        $this->assertSame('tous types confondus', $s['portee_des_gouts'] ?? 'tous types confondus');
        // Un type étayé, l'autre non : ses goûts pour l'un, le profil global en simple indice pour l'autre seulement.
        // (Sans les rhums, dont les goûts opposés annulent toute tendance générale.)
        $rhums = Bottle::query()->where('name', 'like', 'Fictif rhum%')->pluck('id');
        $kept = OwnerRating::query()->whereIn('bottle_id', $rhums)->get();
        OwnerRating::query()->whereIn('bottle_id', $rhums)->delete();
        [$note, $s] = $ask('Un whisky ou un gin');
        $this->assertStringContainsString('D’après vos évaluations en Whisky', $note);
        $this->assertStringContainsString('Trop peu d’évaluations en Gin : pour ce type, votre profil global sert seulement d’indication', $note);
        [$hints, $own] = collect($s['gouts'])->partition(fn ($g) => isset($g['portee']));
        $this->assertSame(['Whisky'], $own->pluck('type')->unique()->values()->all());
        $this->assertNotEmpty($hints);
        $this->assertSame(['tous types confondus, simple indice pour : Gin'], $hints->pluck('portee')->unique()->values()->all());
        $this->assertSame([], $hints->pluck('type')->filter()->all(), 'jamais attribué au gin');
        $this->assertLessThanOrEqual(12, count($s['gouts']));
        OwnerRating::query()->insert($kept->map(fn (OwnerRating $r) => $r->getAttributes())->all());

        // Même règle sans IA.
        $local = $this->admin()->postJson('/gestion/api/conseils/suggestion', ['request' => 'Un whisky ou un rhum'])->assertOk()->json('suggestion');
        $this->assertStringContainsString('Whisky : Fumé présent', implode('|', $local['seek']));
        $this->assertStringContainsString('Rhum : Fumé marqué', implode('|', $local['avoid']));
        $this->assertStringNotContainsString('Rhum : Fumé présent', implode('|', $local['seek']));
    }

    /** Trois whiskys tourbés et trois rhums sans tourbe appréciés ; avec `$contrast`, l'inverse est moins apprécié. */
    private function oppositeTastes(\Closure $rate, bool $contrast = false): void
    {
        $peat = Axis::query()->where('key', 'fume')->value('id');
        foreach (['whisky' => 5, 'rhum' => 0] as $slug => $value) {
            for ($i = 0; $i < ($contrast ? 6 : 3); $i++) {
                $b = Bottle::query()->create(['uuid' => (string) str()->uuid7(), 'name' => "Fictif {$slug} {$i}", 'category_id' => Category::query()->where('slug', $slug)->value('id'), 'status' => 'available', 'published_at' => now()]);
                BottleAxisValue::query()->insert(['bottle_id' => $b->id, 'axis_id' => $peat, 'value' => $i < 3 ? $value : 5 - $value, 'certainty' => 'sourced']);
                $rate($b, $i < 3 ? 5 : 2);
            }
        }
    }

    /** Revue de la PR 100 : l'accord de partage est relu dans le carnet ouvert, à chaque demande. */
    public function test_tastes_leave_only_from_a_notebook_shared_right_now(): void
    {
        config(['entretemps.ai.lasting_opening_environments' => ['testing'], 'entretemps.ai.guests_environments' => ['testing']]);
        TrialScope::open($this->admin);
        AiSettings::put(['guests_enabled' => true]);
        $this->reply = fn () => ['recommendations' => []];
        [$guest, $ask] = $this->guestWithTastes();
        $wish = ['text' => 'un rhum', 'axes' => ['boise' => 2], 'profile' => true];
        $tastes = function (array $data = [], ?string $ref = null) use ($ask, $wish) {
            $ask($data + $wish, $ref)->assertOk()->assertJsonPath('live', true);
            $sent = json_decode(end($this->calls)['contents'][0]['parts'][0]['text'], true);
            // Les intensités saisies pour la demande restent utilisables dans tous les cas.
            $this->assertArrayHasKey('boise', $sent['intensites_voulues_sur_5'] ?? []);

            return $sent['gouts_habituels_sur_5'] ?? null;
        };
        $this->assertSame(['fruite' => 3.75], $tastes());
        // Sans le signe, axe réglé ou écarté pour cette demande, page restée sur le carnet d'une autre personne.
        $this->assertNull($tastes(['profile' => false]));
        $this->assertNull($tastes(['axes' => ['boise' => 2, 'fruite' => 1]]));
        $this->assertNull($tastes(['skip' => ['fruite']]));
        $this->assertNull($tastes([], 'autre-carnet'));
        // Partage retiré sur un autre appareil : la page affichée croit encore pouvoir s'en servir.
        $guest->profile()->update(['shared' => false]);
        $this->assertNull($tastes());
        $guest->profile()->update(['shared' => true, 'enabled' => false]);
        $this->assertNull($tastes());
        $ask(['text' => '', 'profile' => true])->assertUnprocessable();
        // Carnet sans réglage (antérieur au partage), puis Mon carnet coupé.
        $guest->profile()->delete();
        $this->assertNull($tastes());
        $guest->profile()->create(['enabled' => true, 'shared' => true]);
        $this->assertSame(['fruite' => 3.75], $tastes());
        config(['entretemps.guest.notebook' => false]);
        $this->assertNull($tastes());
    }

    public function test_known_first_names_are_removed_whatever_their_spelling(): void
    {
        foreach (['Chloé', 'Jean-Marc', 'Rose', 'Aimé', 'Łukasz'] as $i => $name) {
            Guest::query()->create(['uuid' => (string) str()->uuid7(), 'email' => "invite{$i}@example.test", 'first_name' => $name]);
        }
        foreach (['Chloé', 'chloé', 'CHLOÉ', 'chLoe', "Chloe\u{0301}", "CHLOE\u{0301}", "ch\u{200B}lo\u{00AD}é", 'Ｃｈｌｏé', 'jean-marc', 'Jean Marc', 'JEAN‑MARC', 'jeanmarc', 'Rose', 'ROSE', 'rosE', 'lukasz', 'ŁUKASZ'] as $written) {
            $this->assertSame('pour [retiré], un rhum', GuestAiAdvisor::anonymize("pour {$written}, un rhum"), $written);
        }
        // Mots courants en minuscules et mots plus longs : l'envie reste lisible.
        $wish = 'j’aime les notes de rose, un rosé ou des roses, et l’œillet boisé';
        $this->assertSame($wish, GuestAiAdvisor::anonymize($wish));

        $this->askAsGuest('chloé et JEAN MARC veulent un rhum')->assertOk();
        $this->assertSame('[retiré] et [retiré] veulent un rhum', json_decode($this->calls[0]['contents'][0]['parts'][0]['text'], true)['envie']);
    }

    public function test_hosts_and_guests_on_the_card_never_use_each_others_quotas(): void
    {
        config(['entretemps.ai.lasting_opening_environments' => ['testing'], 'entretemps.ai.guests_environments' => ['testing'], 'entretemps.guest_ai.per_day' => 1]);
        TrialScope::open($this->admin);
        AiSettings::put(['guests_enabled' => true]);
        $this->reply = fn () => ['recommendations' => []];
        [, $token] = $this->newLink();
        $card = $this->openCardSession($token);
        $ask = function (bool $host) use ($card) {
            RateLimiter::clear('conseil-sommelier');
            $this->travel(61)->seconds();
            $host ? $this->actingAs($this->admin) : $this->app['auth']->forgetGuards();

            return $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $card)->postJson('/api/card/conseil/sommelier', ['text' => 'un rhum']);
        };
        // L'hôte ne prend pas la place d'un invité, et sa demande compte dans les siennes.
        $ask(true)->assertOk()->assertJsonPath('live', true);
        $this->assertSame([1, 1], [AiLedger::attemptsToday(), DB::table('ai_ledger')->where('entry', 'reservation')->where('usage', 'sommelier')->count()]);
        $ask(false)->assertOk()->assertJsonPath('live', true);
        $this->assertSame(1, AiLedger::attemptsToday());
        // Quota des invités épuisé : l'hôte demande encore. Son propre nombre du jour atteint : l'invité aussi, s'il lui en reste.
        $ask(false)->assertStatus(429);
        $ask(true)->assertOk()->assertJsonPath('live', true);
        config(['entretemps.guest_ai.per_day' => 2]);
        $this->activate(['daily_jobs' => 2]);
        $ask(true)->assertOk()->assertJsonPath('live', false)->assertJsonPath('engine_note', fn ($m) => str_contains((string) $m, 'demandes du jour'));
        $ask(false)->assertOk()->assertJsonPath('live', true);
        // Plafond des invités atteint : sans effet pour l'hôte. Plafond mensuel : commun aux deux.
        config(['entretemps.guest_ai.per_day' => 50]);
        $this->activate(['cap_invites_chf' => 0]);
        $ask(false)->assertOk()->assertJsonPath('live', false);
        $ask(true)->assertOk()->assertJsonPath('live', true);
        $this->activate(['monthly_cap_chf' => 0.1]);
        $ask(true)->assertOk()->assertJsonPath('live', false);
        $ask(false)->assertOk()->assertJsonPath('live', false);
    }

    /** @return array{0: Guest, 1: \Closure} invité qui partage son profil (fruité marqué), et ses demandes depuis la carte */
    private function guestWithTastes(): array
    {
        config(['entretemps.guest.notebook' => true]);
        $guest = Guest::query()->create(['uuid' => (string) str()->uuid7(), 'email' => 'invitee@example.test', 'first_name' => 'Camille']);
        $guest->profile()->create(['enabled' => true, 'shared' => true]);
        $bottle = Bottle::query()->onCard()->firstOrFail();
        BottleAxisValue::query()->where('bottle_id', $bottle->id)->delete();
        BottleAxisValue::query()->insert(['bottle_id' => $bottle->id, 'axis_id' => Axis::query()->where('key', 'fruite')->value('id'), 'value' => 4, 'certainty' => 'sourced']);
        $guest->tastings()->create(['uuid' => (string) str()->uuid7(), 'bottle_id' => $bottle->id, 'bottle_name' => $bottle->name, 'client_key' => (string) str()->uuid7(), 'tasted_on' => now()->toDateString(), 'rating' => 5]);
        [$notebook] = app(GuestIdentity::class)->openSession($guest);
        [, $token] = $this->newLink();
        $card = $this->openCardSession($token);
        $this->app['auth']->forgetGuards();

        return [$guest, function (array $data, ?string $ref = null) use ($guest, $notebook, $card) {
            Cache::flush();
            RateLimiter::clear('conseil-sommelier');
            $this->travel(61)->seconds();

            return $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $card)->withUnencryptedCookie(config('entretemps.guest.cookie'), $notebook)
                ->postJson('/api/card/conseil/sommelier', $data, ['X-Carnet-Ref' => $ref ?? $guest->interfaceRef()]);
        }];
    }

    public function test_guest_exclusions_are_applied_before_sending(): void
    {
        $this->askAsGuest('Un whisky sans tourbe')->assertOk();
        $this->assertStringNotContainsString('Kumo Harmony', $this->sent());
        $this->assertStringContainsString('Glen d’Or 18 ans', $this->sent());
    }

    public function test_a_blind_tasting_started_during_the_call_stops_the_advice_and_a_running_one_prevents_the_call(): void
    {
        config(['entretemps.guest.notebook' => true]);
        $this->reply = function () {
            $event = TastingEvent::query()->create(['uuid' => (string) str()->uuid7(), 'title' => 'À l’aveugle', 'mode' => 'aveugle', 'status' => 'en_cours']);
            $event->items()->create(['bottle_id' => Bottle::query()->value('id'), 'bottle_name' => 'Référence secrète', 'position' => 1]);

            return ['recommendations' => []];
        };
        $this->askAsGuest('un rhum')->assertStatus(409);
        $this->assertCount(1, $this->calls);
        $this->askAsGuest('un rhum')->assertStatus(409);
        $this->assertCount(1, $this->calls);
    }

    public function test_failures_fall_back_to_the_local_advice_and_only_a_certain_refusal_frees_the_reservation(): void
    {
        $this->reply = fn () => throw new DispatchRefused('PERMISSION_DENIED');
        $this->askAsGuest('un rhum')->assertOk()->assertJsonPath('source', fn ($s) => str_contains($s, 'simulé'));
        $this->assertEqualsWithDelta(0, $this->spent(), 0.0001);
        $this->reply = fn () => throw new \RuntimeException('délai dépassé');
        $this->askAsGuest('un rhum')->assertOk()->assertJsonPath('source', fn ($s) => str_contains($s, 'simulé'));
        $kept = $this->spent();
        $this->assertGreaterThan(0, $kept);
        $this->reply = fn () => new ApiReply('max_tokens', '{"recomm', GeminiLabelRequest::MODEL, 1000, 1500);
        $this->askAsGuest('un rhum')->assertOk()->assertJsonPath('source', fn ($s) => str_contains($s, 'simulé'));
        $this->assertGreaterThan($kept, $this->spent());
        // Coût mesuré au-delà de la borne : le registre est relevé et l'IA coupée aussitôt.
        $this->reply = fn () => new ApiReply('end_turn', '{}', GeminiLabelRequest::MODEL, 1000, 400_000);
        $before = $this->spent();
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertEqualsWithDelta(GeminiApiProvider::cost(GeminiLabelRequest::MODEL, 1000, 400_000), $this->spent() - $before, 0.0001);
        $this->assertFalse(AiSettings::all()['enabled']);
        $this->assertSame(1, AuditLog::query()->where('action', 'ai.overrun_stopped')->count());
        $count = count($this->calls);
        $this->askAsGuest('un rhum')->assertOk()->assertJsonPath('source', fn ($s) => str_contains($s, 'simulé'));
        $this->assertCount($count, $this->calls);
    }

    public function test_the_caps_stop_every_call_before_it_leaves(): void
    {
        // Réglage plus haut que le plafond figé : CHF 5 s'appliquent quand même.
        $this->activate(['monthly_cap_chf' => 50]);
        $this->assertSame(5.0, AiBudget::monthlyCap());
        DB::table('ai_ledger')->insert(['job_uuid' => (string) str()->uuid7(), 'usage' => 'enrichissement', 'provider' => 'api_gemini', 'entry' => 'reservation', 'amount_chf' => 4.86, 'period' => now()->startOfMonth()->toDateString(), 'created_at' => now()]);
        $this->askAsGuest('un rhum')->assertOk()->assertJsonPath('source', fn ($s) => str_contains($s, 'simulé'));
        $this->assertSame([], $this->calls);
        DB::table('ai_ledger')->delete();
        foreach ([['job_cap_chf' => 0], ['job_cap_chf' => 0.1], ['monthly_cap_chf' => 0], ['daily_jobs' => 0], ['enabled' => false], ['provider' => 'simule']] as $settings) {
            $this->activate($settings);
            $this->askAsGuest('un rhum')->assertOk()->assertJsonPath('source', fn ($s) => str_contains($s, 'simulé'));
            $this->assertSame([], $this->calls, json_encode($settings));
        }
        $this->activate();
        config(['entretemps.ai.gemini_environments' => ['test']]);
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertSame([], $this->calls, 'hors TEST, aucun appel');
        $this->assertEqualsWithDelta(0, $this->spent(), 0.0001);
    }

    public function test_the_daily_quota_counts_direct_calls_and_the_write_lock_is_free_during_the_call(): void
    {
        $this->activate(['daily_jobs' => 1]);
        $held = null;
        $this->reply = function () use (&$held) {
            $held = DB::selectOne('SELECT IS_USED_LOCK(?) AS u', [WriteLock::NAME])->u;

            return ['sentences' => []];
        };
        $url = '/gestion/api/ia-directe/envies/'.$this->idea()->uuid;
        $this->admin()->postJson($url)->assertOk();
        $this->assertCount(1, $this->calls);
        $this->assertNull($held, 'aucune écriture ne doit attendre la réponse du moteur');
        $this->admin()->postJson($url)->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'du jour'));
        $this->assertCount(1, $this->calls);
    }

    public function test_an_offer_opinion_sends_no_note_link_or_name_and_only_keeps_the_dated_opinion(): void
    {
        $idea = $this->idea();
        // Points citant une note sur 100 ou une intention de rachat : ils ne sortent jamais.
        $idea->forceFill(['analysis' => ['reasons' => ['Proche de Référence Intime (82/100), terminée avec une intention de rachat.'], 'counter' => ['Réserve : Référence Tiède (41/100).']] + $idea->analysis])->save();
        $before = $idea->fresh()->getAttributes();
        $this->reply = fn () => ['summary' => 'Avis <i>nuancé</i>.', 'for' => ['Doux', 3], 'against' => [], 'unknown' => ['Prix à comparer']];
        $this->admin()->postJson('/gestion/api/ia-directe/envies/'.$idea->uuid)->assertOk()
            ->assertJsonPath('summary', 'Avis nuancé.')->assertJsonPath('for', ['Doux'])->assertJsonPath('unknown', ['Prix à comparer'])->assertJsonPath('message', null);
        foreach (['cadeau', '/100', 'rachat', 'Référence Intime', 'Référence Tiède', 'vendeur.exemple', $idea->uuid, $this->admin->name, $this->admin->email] as $leak) {
            $this->assertStringNotContainsString($leak, $this->sent(), $leak);
        }
        $after = $idea->fresh();
        $this->assertSame(Arr::except($before, ['enrichment', 'updated_at']), Arr::except($after->getAttributes(), ['enrichment', 'updated_at']));
        $this->assertSame('Avis nuancé.', $after->enrichment['advice']['summary']);
        $this->assertNotNull($after->enrichment['advice']['at']);
    }

    public function test_a_name_alone_gets_estimated_candidates_that_only_use_known_codes(): void
    {
        $candidate = ['nom' => 'Rhum Fictif Tokaj Cask Finish', 'type' => 'rhum', 'pays' => 'Martinique', 'degre' => 46.2, 'familles' => ['fruite', 'inconnue'], 'intensites' => ['fruite' => 4, 'boise' => 9, 'fume' => null, 'inventé' => 3], 'certitude' => 'moyenne',
            'caracteristiques' => 'Rhum agricole affiné en fût de Tokaj.', 'qualites' => ['Fruité', 'Vendu 80 CHF', 4], 'vigilance' => ['Édition à <b>vérifier</b>']];
        $this->reply = fn () => ['candidats' => [$candidate, ['nom' => '<b></b>'], ['type' => 'fusée', 'degre' => 400, 'nom' => 'Autre https://pub.exemple.test', 'certitude' => 'certaine'] + $candidate]];
        $url = '/gestion/api/ia-directe/identification';
        $r = $this->admin()->postJson($url, ['name' => 'Rhum Fictif Rokaj, vu par ami@example.com'])->assertOk()->assertJsonPath('message', null)->json();
        $this->assertCount(2, $r['candidates']);
        $this->assertSame('rhum', $r['candidates'][0]['category']['slug']);
        $this->assertEquals(['fruite' => 4], $r['candidates'][0]['axes']);
        $this->assertNotContains('inconnue', $r['candidates'][0]['families']);
        $this->assertSame([null, null, 'Autre', 'faible'], [$r['candidates'][1]['category'], $r['candidates'][1]['abv'], $r['candidates'][1]['name'], $r['candidates'][1]['confidence']]);
        $this->assertSame(['Rhum agricole affiné en fût de Tokaj.', ['Fruité'], ['Édition à vérifier']], [$r['candidates'][0]['about'], $r['candidates'][0]['qualities'], $r['candidates'][0]['cautions']]);
        $payload = fn (int $i) => json_decode($this->calls[$i]['contents'][0]['parts'][0]['text'], true);
        $this->assertArrayNotHasKey('presentation_vendeur', $payload(0));
        $this->assertStringContainsString('à confirmer', $r['source']);
        foreach (['example.com', 'Port Royal', $this->admin->name] as $leak) {
            $this->assertStringNotContainsString($leak, $this->sent(), $leak);
        }
        // Même nom : aucun nouvel appel. Recette fermée : motif clair, aucun appel.
        $this->admin()->postJson($url, ['name' => 'Rhum Fictif Rokaj, vu par ami@example.com'])->assertOk();
        $this->assertCount(1, $this->calls);
        $this->reply = fn () => ['candidats' => []];
        $this->admin()->postJson($url, ['name' => 'Bouteille mystère'])->assertJsonPath('candidates', [])->assertJsonPath('message', fn ($m) => str_contains($m, 'ne reconnaît pas'));
        // Présentation du vendeur : transmise nettoyée, dans le même appel.
        $this->admin()->postJson($url, ['name' => 'Bouteille mystère', 'about' => 'Affiné, voir https://pub.example.com ou ami@example.com'])->assertOk();
        $this->assertStringStartsWith('Affiné, voir', $payload(2)['presentation_vendeur']);
        $this->assertStringNotContainsString('example.com', $this->sent());
        TrialScope::close();
        $this->admin()->postJson($url, ['name' => 'Rhum Fictif Rokaj'])->assertJsonPath('candidates', [])->assertJsonPath('message', fn ($m) => str_contains($m, 'fermée'));
        $this->assertCount(3, $this->calls);
    }

    public function test_a_capture_is_reencoded_read_and_forgotten(): void
    {
        $this->reply = fn () => ['nom' => 'Gin <i>Fictif</i>', 'prix_chf' => 49.9, 'format_cl' => 70, 'degre' => 500, 'vendeur' => 'Boutique fictive', 'lot' => false];
        $file = UploadedFile::fake()->image('capture.png', 2400, 1200);
        $before = [Bottle::query()->count(), DB::table('media')->count()];
        $r = $this->admin()->post('/gestion/api/ia-directe/capture', ['image' => $file], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertEquals(['name' => 'Gin Fictif', 'price_chf' => 49.9, 'volume_cl' => 70, 'abv' => null, 'bundle' => false], $r['item']);
        $image = $this->calls[0]['contents'][0]['parts'][1]['inlineData'];
        $this->assertSame('image/jpeg', $image['mimeType']);
        $this->assertSame(1600, getimagesizefromstring(base64_decode($image['data']))[0]);
        $this->assertSame($before, [Bottle::query()->count(), DB::table('media')->count()], 'rien n’est enregistré');
        $this->assertGreaterThan(0, $this->spent());
        $this->admin()->post('/gestion/api/ia-directe/capture', ['image' => UploadedFile::fake()->create('x.png', 3, 'image/png')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertCount(1, $this->calls);
    }

    public function test_purchase_ideas_carry_no_price_and_owned_bottles_stay_here(): void
    {
        $this->reply = fn () => ['idees' => [
            ['nom' => 'Rhum Fictif Rare', 'raison' => 'Fruité comme vous aimez.', 'a_verifier' => 'Vendu environ 120 CHF.'],
            ['nom' => 'Port Royal Réserve', 'raison' => 'Rond.', 'a_verifier' => 'Le millésime.'], ['nom' => 'rhum fictif rare', 'raison' => 'doublon', 'a_verifier' => ''],
        ]];
        $url = '/gestion/api/ia-directe/suggestion';
        // Budget sans recherche de prix possible : rien ne serait vérifiable, donc aucun appel.
        $this->admin()->postJson($url, ['request' => 'Rhum rare', 'budget_chf' => 150])->assertOk()->assertJsonPath('ideas', [])
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'prix ne peuvent pas être vérifiés'));
        $this->assertSame([], $this->calls);
        config(['entretemps.ai.web_search_unlocked' => true, 'entretemps.ai.web_search_environments' => ['testing'], 'entretemps.ai.web_search_key' => 'recherche-fictive']);
        $r = $this->admin()->postJson($url, ['request' => 'Rhum rare', 'budget_chf' => 150])->assertOk()->json();
        // Une bouteille déjà dans la collection est écartée ici, après la réponse ; un doublon aussi.
        $this->assertSame(['Rhum Fictif Rare'], array_column($r['ideas'], 'name'));
        $this->assertSame(1, $r['owned']);
        $this->assertNull($r['ideas'][0]['check'], 'un prix sans source est retiré');
        $sent = json_decode($this->calls[0]['contents'][0]['parts'][0]['text'], true);
        $this->assertSame(['Rhum rare', 'Rhum', 'selon ses goûts'], [$sent['demande'], $sent['type'], $sent['approche']]);
        $this->assertEquals(150, $sent['budget_max_chf']);
        $this->assertArrayNotHasKey('peu_presents_chez_lui', $sent);
        $this->admin()->postJson($url, ['request' => 'Rhum rare', 'budget_chf' => 150, 'approche' => 'decouvrir'])->assertOk();
        $sent = json_decode($this->calls[1]['contents'][0]['parts'][0]['text'], true);
        $this->assertSame('découvrir autre chose', $sent['approche']);
        $this->assertNotEmpty($sent['peu_presents_chez_lui']);
        foreach (['Port Royal', '/100', E2eSeeder::CANARY_COMMENT, $this->admin->name] as $leak) {
            $this->assertStringNotContainsString($leak, $this->sent(), $leak);
        }
        // Redemander en propose d'autres : une idée déjà montrée ne revient pas, même si le moteur la répète.
        $n = count($this->calls);
        $again = $this->admin()->postJson($url, ['request' => 'Rhum rare', 'budget_chf' => 150, 'deja' => ['rhum fictif RARE']])->assertOk()->json();
        $this->assertSame([], $again['ideas']);
        $this->assertSame(['rhum fictif RARE'], json_decode($this->calls[$n]['contents'][0]['parts'][0]['text'], true)['deja_proposees']);
        // Dernière note de l'hôte connecté, seulement pour la bouteille exacte.
        $this->assertNull($r['ideas'][0]['last_score']);
        // Un rachat demandé garde la bouteille, signalée comme possédée.
        $r = $this->admin()->postJson($url, ['request' => 'Racheter un rhum que j’ai aimé'])->assertOk()->json();
        $this->assertSame([null, 'collection'], array_column($r['ideas'], 'known'));
        $mine = Bottle::query()->where('name', 'Port Royal Réserve')->firstOrFail();
        $this->assertSame(CurrentHost::get()->restrict(OwnerRating::query())->where('bottle_id', $mine->id)->whereNotNull('score_100')->orderByDesc('rated_on')->orderByDesc('id')->value('score_100'), $r['ideas'][1]['last_score']);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson($url, ['request' => 'x'])->assertUnauthorized();
    }

    public function test_a_malformed_idea_is_ignored_and_the_valid_ones_remain(): void
    {
        $url = '/gestion/api/ia-directe/suggestion';
        $bad = [['raison' => 'Sans nom.', 'a_verifier' => ''], ['nom' => null], ['nom' => ['x']], ['nom' => ' … '], 'texte', null];
        $this->reply = fn () => ['idees' => $bad];
        $this->admin()->postJson($url, ['request' => 'Rhum rare'])->assertOk()->assertJsonPath('ideas', [])->assertJsonPath('owned', 0)
            ->assertJsonPath('message', 'L’IA n’a trouvé aucune bouteille assez sûre pour cette demande.');

        $this->reply = fn () => ['idees' => [$bad[0], ['nom' => 'Rhum Fictif Rare', 'raison' => 'Fruité.', 'a_verifier' => 'Le degré.'], $bad[2], $bad[3], ['nom' => 'Rhum Fictif Ambré'], $bad[4]]];
        $r = $this->admin()->postJson($url, ['request' => 'Rhum ambré'])->assertOk()->json();
        $this->assertSame(['Rhum Fictif Rare', 'Rhum Fictif Ambré'], array_column($r['ideas'], 'name'));
        $this->assertNull($r['ideas'][1]['why']);
        $this->assertStringNotContainsString('Port Royal', $this->sent());
    }

    /** Revue de la PR 107 : une demande identique encore sans réponse n'est jamais envoyée ni réservée une seconde fois. */
    public function test_an_identical_request_in_flight_is_never_paid_twice(): void
    {
        config(['entretemps.ai.in_flight_wait_seconds' => 0]);
        $this->admin();
        $engine = $this->app->make(LiveEngine::class);
        $ask = fn (string $text) => $engine->ask(AiUsage::SUGGEST, 'Consigne', ['demande' => $text], ['type' => 'object'], repeatable: true);
        $during = [];
        $this->reply = function () use ($ask, &$during) {
            if ($during === []) {
                $during[] = null;
                $during = [$ask('même'), $ask('autre')];
            }

            return ['ok' => true];
        };
        $first = $ask('même');
        // Pendant le premier envoi : la même attend sans partir, une autre demande passe.
        $this->assertNull($during[0]->data);
        $this->assertStringContainsString('déjà en cours', $during[0]->why);
        $this->assertSame(['ok' => true], $during[1]->data);
        $this->assertCount(2, $this->calls);
        // Réponse validée : reprise telle quelle, sans nouvel envoi.
        $engine->remember($first);
        $again = $ask('même');
        $this->assertSame([['ok' => true], true], [$again->data, $again->repeated]);
        $this->assertCount(2, $this->calls);
        // Après un refus, la demande peut repartir.
        $this->reply = fn () => throw new DispatchRefused('Refus fictif.', 429);
        $this->assertNull($ask('refusée')->data);
        $this->reply = fn () => ['ok' => true];
        $this->assertSame(['ok' => true], $ask('refusée')->data);
    }

    public function test_only_the_same_edition_counts_as_owned(): void
    {
        $b = Bottle::query()->where('status', 'available')->firstOrFail();
        $b->forceFill(['name' => 'Distillerie Fictive 12 ans', 'brand' => null, 'expression' => null, 'edition' => 'Port Cask', 'age_years' => 12, 'vintage' => null, 'abv' => 46.0])->save();
        $owned = new OwnedReference;
        $state = fn (string $n) => $owned->of($n)['state'] ?? null;
        $this->assertSame('collection', $state('Distillerie Fictive 12 ans Port Cask'));
        $this->assertSame('collection', $state('distillerie fictive port cask 12 ans 46%'));
        $this->assertNull($state('Distillerie Fictive 12 ans Port Cask 52 %'), 'autre degré');
        $this->assertNull($state('Distillerie Fictive 18 ans Port Cask'), 'autre âge');
        $this->assertNull($state('Distillerie Fictive 12 ans Sherry Cask'), 'autre finition');
        $this->assertSame('voisine', $state('Distillerie Fictive Port Cask'), 'âge non dit : à vérifier');
        $b->update(['status' => 'finished']);
        $this->assertSame('terminee', (new OwnedReference)->of('Distillerie Fictive 12 ans Port Cask')['state']);
    }

    public function test_completing_the_collection_needs_real_gaps(): void
    {
        $url = '/gestion/api/ia-directe/suggestion';
        $this->reply = fn () => ['idees' => [['nom' => 'Whisky Fictif Tourbé', 'raison' => 'Apporte un style absent.', 'a_verifier' => '']]];
        $whisky = Category::query()->where('slug', 'whisky')->firstOrFail();
        Bottle::query()->update(['status' => 'finished']);
        // Rien à compléter avec certitude : dit, sans appel.
        $r = $this->admin()->postJson($url, ['request' => 'Un whisky', 'approche' => 'completer'])->assertOk()->json();
        $this->assertSame([[], []], [$r['ideas'], $this->calls]);
        $this->assertStringContainsString('trop peu pour parler de lacune', $r['message']);
        $local = $this->postJson('/gestion/api/conseils/suggestion', ['category' => 'whisky', 'approche' => 'completer'])->assertOk()->json('suggestion');
        $this->assertSame(['completer', []], [$local['approach'], $local['seek']]);

        foreach (range(1, 4) as $n) {
            Bottle::query()->create(['uuid' => (string) str()->uuid7(), 'name' => "Secret prive {$n}", 'category_id' => $whisky->id, 'status' => 'available', 'country' => 'Écosse']);
        }
        ['gaps' => $gaps, 'note' => $note] = PurchaseSuggestion::gapsIn([$whisky]);
        $this->assertContains('Origines autres que Écosse (4 bouteilles sur 4)', $gaps);
        $this->assertStringContainsString('Familles aromatiques trop peu renseignées', $note);
        $this->assertSame([], array_filter($gaps, fn ($g) => str_starts_with($g, 'Famille ')), 'une fiche muette n’est pas une lacune');
        $r = $this->postJson($url, ['request' => 'Un whisky', 'approche' => 'completer'])->assertOk()->json();
        $this->assertSame(['Whisky Fictif Tourbé'], array_column($r['ideas'], 'name'));
        $sent = json_decode($this->calls[0]['contents'][0]['parts'][0]['text'], true);
        $this->assertSame(['compléter sa collection', $gaps], [$sent['approche'], $sent['peu_presents_chez_lui']]);
        $this->assertStringNotContainsString('Secret prive', $this->sent());
        $this->assertCount(1, $this->calls);
    }

    public function test_a_route_out_of_order_is_replaced_by_the_local_one(): void
    {
        $id = $this->admin()->postJson('/gestion/api/degustations', ['title' => 'Découverte', 'mode' => 'classique'])->assertCreated()->json('event.id');
        $pick = fn (array $sent, bool $down) => collect($sent['references'])->filter(fn ($r) => ($r['intensites_sur_5']['fume'] ?? 0) < 3)
            ->sortBy(fn ($r) => $r['intensites_sur_5']['intensite'], descending: $down)->take($sent['nombre'])->map(fn ($r) => ['ref' => $r['ref'], 'reason' => 'Une étape'])->values()->all();
        $this->reply = fn (array $sent) => ['steps' => $pick($sent, false)];
        $url = "/gestion/api/ia-directe/degustations/{$id}";
        $r = $this->admin()->postJson($url, ['nombre' => 3])->assertOk()->json();
        $this->assertSame(LiveRoute::SOURCE, $r['source']);
        $this->assertSame([1, 2, 3], array_column($r['steps'], 'position'));
        // Même demande : la composition validée est reprise sans nouvel appel ; un autre thème en relance un.
        $this->assertStringContainsString('aucun nouvel appel', $this->admin()->postJson($url, ['nombre' => 3])->json('source'));
        $this->assertCount(1, $this->calls);
        TastingEvent::query()->where('uuid', $id)->update(['theme' => 'Autre thème']);
        $this->reply = fn (array $sent) => ['steps' => $pick($sent, true)];
        $r = $this->admin()->postJson($url, ['nombre' => 3])->assertOk()->json();
        $this->assertNotSame(LiveRoute::SOURCE, $r['source']);
        $this->assertStringContainsString('ne respectait pas', end($r['notes']));
        $this->assertSame(0, TastingEvent::query()->where('uuid', $id)->firstOrFail()->items()->count(), 'rien n’est écrit');

        // Trois références admissibles pour cinq demandées : le motif reste, même composé par l'IA.
        $keep = Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->whereHas('axisValues', fn ($q) => $q->whereNotNull('value')->whereHas('axis', fn ($a) => $a->where('key', 'intensite')))
            ->whereDoesntHave('axisValues', fn ($q) => $q->where('value', '>=', 3)->whereHas('axis', fn ($a) => $a->where('key', 'fume')))->limit(3)->pluck('id');
        $this->assertCount(3, $keep);
        Bottle::query()->whereNotIn('id', $keep)->update(['status' => Bottle::STATUS_FINISHED]);
        $this->reply = fn (array $sent) => ['steps' => $pick($sent, false)];
        $r = $this->admin()->postJson($url, ['nombre' => 5])->assertOk()->json();
        $this->assertSame(LiveRoute::SOURCE, $r['source']);
        $this->assertCount(3, $r['steps']);
        $this->assertStringContainsString('plus court que demandé', implode(' ', $r['notes']));
    }

    public function test_profile_reading_without_enough_data_makes_no_call_and_routes_are_admin_only(): void
    {
        OwnerRating::query()->delete();
        $this->admin()->postJson('/gestion/api/ia-directe/lecture', [])->assertOk();
        $this->assertSame([], $this->calls);
        $this->admin()->getJson('/gestion/api/ia-directe')->assertOk()->assertJsonPath('active', true);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson('/gestion/api/ia-directe/lecture', [])->assertUnauthorized();
    }

    public function test_quality_actions_fill_only_empty_fields_as_estimates_and_verify_is_refused(): void
    {
        $this->activate(['daily_jobs' => 10]);
        $bottle = Bottle::query()->where('name', 'Glen d’Or 18 ans')->firstOrFail();
        $bottle->forceFill(['country' => null, 'character' => 'Écrit par l’hôte'])->save();
        $job = fn (string $kind) => tap(new AiJob(['uuid' => (string) str()->uuid7(), 'bottle_id' => $bottle->id, 'kind' => $kind, 'provider' => GeminiApiProvider::NAME, 'status' => AiJob::SENT, 'attempts' => 1, 'estimated_cost_chf' => 0.46]), function (AiJob $j) {
            $j->save();
            AiLedger::reserve($j, 0.46);
        });
        $this->reply = fn () => ['fields' => [
            ['field' => 'country', 'value' => 'Écosse', 'confidence' => 0.9], ['field' => 'character', 'value' => 'Remplacement interdit', 'confidence' => 1],
        ]];
        $this->admin();
        $complete = $job(QualityActions::COMPLETE);
        $this->app->make(GeminiApiProvider::class)->dispatch([$complete]);
        $this->assertSame(AiJob::DONE, $complete->refresh()->status);
        $this->assertSame(['country'], $complete->proposals()->pluck('field')->all());
        $this->assertTrue((bool) $complete->proposals()->first()->is_estimate);
        $this->assertNull($bottle->fresh()->country, 'rien n’est appliqué sans relecture');

        $verify = $job(QualityActions::VERIFY);
        $this->app->make(GeminiApiProvider::class)->dispatch([$verify]);
        $this->assertSame(AiJob::FAILED, $verify->refresh()->status);
        $this->assertStringContainsString('recherche non activée', $verify->error);
        $this->assertCount(1, $this->calls);
    }

    public function test_every_call_reserves_what_it_may_cost_and_a_long_text_is_refused(): void
    {
        $most = GeminiApiProvider::cost(GeminiLabelRequest::MODEL, GeminiApiProvider::MAX_TEXT_BYTES + GeminiApiProvider::MAX_IMAGES * GeminiApiProvider::IMAGE_TOKENS_BOUND, GeminiApiProvider::MODEL_OUTPUT_LIMIT);
        $provider = $this->app->make(GeminiApiProvider::class);
        foreach (['identification', QualityActions::COMPLETE, QualityActions::IMPROVE] as $kind) {
            $this->assertGreaterThanOrEqual($most, $provider->estimate(new AiJob(['kind' => $kind])));
        }
        // Sans relevé de jetons, rien n'est régularisé.
        $this->reply = fn () => new ApiReply('end_turn', '{}', GeminiLabelRequest::MODEL, 0, 0);
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertCount(1, $this->calls);
        $this->assertGreaterThanOrEqual($most, $this->spent());
        // Au plafond : le nombre d'appels est borné, le suivant ne part pas.
        $max = (int) floor(5 / GeminiApiProvider::bound());
        for ($i = 0; $i < $max + 2; $i++) {
            $this->askAsGuest('un rhum')->assertOk();
        }
        $this->assertCount($max, $this->calls);
        $this->assertLessThanOrEqual(5.0, $this->spent());

        // Blocage ou relevé partiel : toute la réserve reste ; réponse coupée mais mesurée : régularisée.
        foreach ([['refusal', 900, 5, false], ['end_turn', 900, 0, false], [null, 900, 5, false], ['max_tokens', 900, 1500, true]] as [$stop, $in, $out, $settled]) {
            DB::table('ai_ledger')->delete();
            $this->reply = fn () => new ApiReply($stop, '{}', GeminiLabelRequest::MODEL, $in, $out, true);
            $this->askAsGuest('un rhum')->assertOk();
            $this->assertSame($settled, $this->spent() < GeminiApiProvider::bound(), (string) $stop);
            $this->assertGreaterThan(GeminiApiProvider::cost(GeminiLabelRequest::MODEL, $in, $out), $this->spent());
        }

        // Relevé non vérifié par le client : jamais régularisé, même plausible.
        DB::table('ai_ledger')->delete();
        $this->reply = fn () => new ApiReply('end_turn', '{}', GeminiLabelRequest::MODEL, 900, 50);
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertEqualsWithDelta(GeminiApiProvider::bound(), $this->spent(), 0.0001);

        // Total incohérent, décodé comme une vraie réponse : toute la réserve reste.
        DB::table('ai_ledger')->delete();
        $this->reply = fn () => HttpGeminiClient::reply(GeminiLabelRequest::MODEL, ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{}']]]]],
            'usageMetadata' => ['promptTokenCount' => 900, 'candidatesTokenCount' => 50, 'totalTokenCount' => 4000]]);
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertEqualsWithDelta(GeminiApiProvider::bound(), $this->spent(), 0.0001);

        $this->calls = [];
        DB::table('ai_ledger')->delete();
        $this->admin();
        $bottle = Bottle::query()->firstOrFail();
        $bottle->forceFill(['country' => null, 'description' => str_repeat('é', GeminiApiProvider::TEXT_BYTES_BOUND)])->save();
        $job = new AiJob(['uuid' => (string) str()->uuid7(), 'bottle_id' => $bottle->id, 'kind' => QualityActions::COMPLETE, 'provider' => GeminiApiProvider::NAME, 'status' => AiJob::SENT, 'attempts' => 1, 'estimated_cost_chf' => 0.46]);
        $job->save();
        $provider->dispatch([$job]);
        $this->assertStringContainsString('trop longue', $job->refresh()->error);
        $this->assertSame([], $this->calls);
    }

    public function test_a_call_settled_after_midnight_of_the_month_stays_in_its_own_month(): void
    {
        $this->travelTo('2027-01-31 23:59:58');
        $job = new AiJob(['kind' => QualityActions::COMPLETE, 'provider' => GeminiApiProvider::NAME]);
        $job->uuid = (string) str()->uuid7();
        AiLedger::reserve($job, 0.148);
        $this->travelTo('2027-02-01 00:00:05');
        AiLedger::settle($job, 0.01);
        $february = AiBudget::summary();
        $this->assertEqualsWithDelta(0, $february['month_estimated_chf'], 0.0001);
        $this->assertEqualsWithDelta(0, $february['month_spent_chf'], 0.0001);
        $this->travelTo('2027-01-31 23:59:59');
        $this->assertEqualsWithDelta(0.01, AiBudget::summary()['month_estimated_chf'], 0.0001);
    }

    public function test_only_the_host_who_opened_the_trial_can_trigger_a_call(): void
    {
        $this->askAsGuest('un rhum', host: false)->assertOk()->assertJsonPath('source', fn ($s) => str_contains($s, 'simulé'));
        $this->assertSame([], $this->calls);
        // Ouverte par quelqu'un d'autre : rien ne part pour cet hôte.
        TrialScope::open((new User)->forceFill(['id' => $this->admin->id + 1000]));
        $this->askAsGuest('un rhum')->assertOk();
        $this->admin()->getJson('/gestion/api/ia-directe')->assertOk()->assertJsonPath('active', false);
        $this->assertSame([], $this->calls);
        TrialScope::open($this->admin);
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertCount(1, $this->calls);
        $this->travel(TrialScope::HOURS)->hours();
        $this->admin()->getJson('/gestion/api/ia-directe')->assertOk()->assertJsonPath('active', false);
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertCount(1, $this->calls);
    }

    public function test_a_trial_is_opened_with_consent_and_a_recent_confirmation_and_closed_at_once(): void
    {
        TrialScope::close();
        $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => 0])->postJson('/gestion/api/ia/recette', ['accord' => true])->assertStatus(423);
        $this->admin()->postJson('/gestion/api/ia/recette', ['accord' => false])->assertUnprocessable();
        $this->assertNull(TrialScope::until());
        $this->admin()->postJson('/gestion/api/ia/recette', ['accord' => true])->assertOk()->assertJsonPath('trial.mine', true);
        $this->actingAs($this->admin)->deleteJson('/gestion/api/ia/recette')->assertOk()->assertJsonPath('trial.until', null);
        $this->assertSame([], $this->calls);
    }

    /** Décision 0077 : ouverture durable, propre à chaque hôte, sans nouvelle confirmation, et coupée aussitôt. */
    public function test_a_lasting_opening_belongs_to_one_host_and_stops_at_once(): void
    {
        TrialScope::close();
        $open = fn (User $u) => $this->actingAs($u)->withSession([RecentAuth::CONFIRMED => 0])->postJson('/gestion/api/ia/recette', ['accord' => true]);
        $state = fn (User $u) => $this->actingAs($u)->getJson('/gestion/api/ia')->assertOk()->json('live.status');
        // Accord de Lionel pour TEST seulement ; ailleurs, confirmation récente et quelques heures.
        $this->assertSame(['test'], config('entretemps.ai.lasting_opening_environments'));
        $open($this->admin)->assertStatus(423);

        config(['entretemps.ai.lasting_opening_environments' => ['testing'], 'entretemps.hosts.second_enabled' => true]);
        $second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        Host::query()->create(['user_id' => $second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
        $this->actingAs($this->admin)->postJson('/gestion/api/ia/recette', ['accord' => false])->assertUnprocessable();
        $open($this->admin)->assertOk()->assertJsonPath('trial', ['until' => null, 'mine' => true, 'hours' => TrialScope::HOURS, 'lasting' => true]);
        $this->travel(40)->days();
        $this->assertSame(['disponible', 'recette'], [$state($this->admin), $state($second)]);

        // Un invité et l'autre hôte ne déclenchent rien ; le plafond, l'interrupteur et la clé restent contrôlés.
        $this->reply = fn () => ['recommendations' => []];
        auth('web')->logout();
        $this->askAsGuest('un rhum', host: false)->assertOk();
        $this->assertSame([], $this->calls);
        $this->activate(['job_cap_chf' => 0]);
        $this->assertSame('budget', $state($this->admin->fresh()));
        $this->activate(['enabled' => false]);
        $this->assertSame('coupee', $state($this->admin->fresh()));
        $this->activate();

        // Chacun son accord ; l'un coupe, l'autre reste ouvert.
        $open($second)->assertOk();
        $this->actingAs($this->admin->fresh())->deleteJson('/gestion/api/ia/recette')->assertOk()->assertJsonPath('trial.mine', false);
        $this->assertSame(['recette', 'disponible'], [$state($this->admin->fresh()), $state($second->fresh())]);
        // Mode durable refermé par la configuration : les accords durables ne valent plus rien.
        config(['entretemps.ai.lasting_opening_environments' => ['test']]);
        $this->assertSame('recette', $state($second->fresh()));
    }

    public function test_guest_profiles_never_leave_even_as_an_average(): void
    {
        $id = $this->admin()->postJson('/gestion/api/degustations', ['title' => 'Groupe', 'mode' => 'classique'])->assertCreated()->json('event.id');
        $event = TastingEvent::query()->where('uuid', $id)->firstOrFail();
        $loved = Bottle::query()->where('name', 'Port Royal Réserve')->firstOrFail();
        foreach (['Alix', 'Sacha'] as $name) {
            $guest = Guest::query()->create(['uuid' => (string) str()->uuid7(), 'first_name' => $name, 'email' => strtolower($name).'@exemple.test']);
            $guest->profile()->create(['enabled' => true, 'shared' => true]);
            $guest->tastings()->create(['uuid' => (string) str()->uuid7(), 'bottle_id' => $loved->id, 'bottle_name' => $loved->name, 'client_key' => (string) str()->uuid7(), 'tasted_on' => '2026-12-01', 'rating' => 5]);
            $event->participants()->create(['guest_id' => $guest->id, 'joined_at' => now()]);
        }
        $url = '/gestion/api/ia-directe/degustations/'.$id;
        // Profils demandés : le parcours qui en tient compte est rendu, même si l'IA en aurait composé un autre, valable ; aucun appel.
        $this->reply = fn (array $sent) => ['steps' => collect($sent['references'])->filter(fn ($r) => ($r['intensites_sur_5']['fume'] ?? 0) < 3)->sortBy(fn ($r) => $r['intensites_sur_5']['intensite'])->take($sent['nombre'])->map(fn ($r) => ['ref' => $r['ref'], 'reason' => 'Une étape'])->values()->all()];
        $mine = $this->admin()->postJson($url, ['nombre' => 3, 'profils' => true])->assertOk()->json();
        $local = $this->admin()->getJson('/gestion/api/degustations/'.$id.'/parcours?nombre=3&profils=1')->assertOk()->json();
        $this->assertSame([$local['source'], $local['steps']], [$mine['source'], $mine['steps']]);
        $this->assertStringContainsString('ne lui sont jamais envoyés', implode(' ', $mine['notes']));
        $this->assertSame([], $this->calls);
        $this->assertSame(LiveRoute::SOURCE, $this->admin()->postJson($url, ['nombre' => 3, 'profils' => false])->assertOk()->json('source'));
        $this->assertCount(1, $this->calls);
        $this->assertStringNotContainsString('Alix', $this->sent());
    }
}
