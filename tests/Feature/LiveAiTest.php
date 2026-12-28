<?php

namespace Tests\Feature;

use App\Ai\AiBudget;
use App\Ai\AiLedger;
use App\Ai\AiSettings;
use App\Ai\Api\ApiReply;
use App\Ai\DispatchRefused;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\GeminiLabelRequest;
use App\Ai\GeminiApiProvider;
use App\Ai\TrialScope;
use App\Models\AiJob;
use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Guest;
use App\Models\OwnerRating;
use App\Models\PurchaseIdea;
use App\Models\TastingEvent;
use App\Models\User;
use App\Quality\QualityActions;
use App\Support\RecentAuth;
use App\Support\WriteLock;
use App\Tasting\GroupTaste;
use App\Tasting\LiveRoute;
use Database\Seeders\E2eSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        TrialScope::open();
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

        return $reply instanceof ApiReply ? $reply : new ApiReply('end_turn', json_encode($reply), GeminiLabelRequest::MODEL, 1000, 200);
    }

    /** @param  array<string, mixed>  $settings */
    private function activate(array $settings = []): void
    {
        AiSettings::put($settings + ['enabled' => true, 'provider' => GeminiApiProvider::NAME, 'monthly_cap_chf' => 5, 'job_cap_chf' => 0.2, 'daily_jobs' => 50]);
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
        $this->assertSame('invites', DB::table('ai_ledger')->value('usage'));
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
            $event = TastingEvent::query()->create(['uuid' => (string) str()->uuid7(), 'title' => 'À l’aveugle', 'mode' => 'aveugle', 'status' => 'en_cours', 'exclude_from_suggestions' => true]);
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
        $this->reply = fn () => new ApiReply('end_turn', '{}', GeminiLabelRequest::MODEL, 1000, 200_000);
        $before = $this->spent();
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertEqualsWithDelta(GeminiApiProvider::cost(GeminiLabelRequest::MODEL, 1000, 200_000), $this->spent() - $before, 0.0001);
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
        DB::table('ai_ledger')->insert(['job_uuid' => (string) str()->uuid7(), 'usage' => 'enrichissement', 'provider' => 'api_gemini', 'entry' => 'reservation', 'amount_chf' => 4.88, 'period' => now()->startOfMonth()->toDateString(), 'created_at' => now()]);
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

    public function test_an_offer_opinion_sends_no_note_link_or_name_and_writes_nothing(): void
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
        $this->assertSame($before, $idea->fresh()->getAttributes());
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
        $this->reply = fn (array $sent) => ['steps' => $pick($sent, true)];
        $r = $this->admin()->postJson($url, ['nombre' => 3])->assertOk()->json();
        $this->assertNotSame(LiveRoute::SOURCE, $r['source']);
        $this->assertStringContainsString('ne respectait pas', end($r['notes']));
        $this->assertSame(0, TastingEvent::query()->where('uuid', $id)->firstOrFail()->items()->count(), 'rien n’est écrit');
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
        $job = fn (string $kind) => tap(new AiJob(['uuid' => (string) str()->uuid7(), 'bottle_id' => $bottle->id, 'kind' => $kind, 'provider' => GeminiApiProvider::NAME, 'status' => AiJob::SENT, 'attempts' => 1, 'estimated_cost_chf' => 0.14]), function (AiJob $j) {
            $j->save();
            AiLedger::reserve($j, 0.14);
        });
        $this->reply = fn () => ['fields' => [
            ['field' => 'country', 'value' => 'Écosse', 'confidence' => 0.9], ['field' => 'character', 'value' => 'Remplacement interdit', 'confidence' => 1],
        ]];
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

    public function test_every_bound_covers_the_model_limit_whatever_the_request(): void
    {
        $most = GeminiApiProvider::cost(GeminiLabelRequest::MODEL, 0, GeminiApiProvider::MODEL_OUTPUT_LIMIT);
        $provider = $this->app->make(GeminiApiProvider::class);
        foreach (['identification', QualityActions::COMPLETE, QualityActions::IMPROVE] as $kind) {
            $input = GeminiApiProvider::TEXT_BYTES_BOUND + ($kind === 'identification' ? GeminiApiProvider::IMAGE_TOKENS_BOUND : 0);
            $this->assertGreaterThanOrEqual($most + GeminiApiProvider::cost(GeminiLabelRequest::MODEL, $input, 0) - 0.0001, $provider->estimate(new AiJob(['kind' => $kind])));
        }
        // Texte trop long : aucun appel, réservation libérée.
        $bottle = Bottle::query()->firstOrFail();
        $bottle->forceFill(['country' => null, 'description' => str_repeat('é', GeminiApiProvider::TEXT_BYTES_BOUND)])->save();
        $job = new AiJob(['uuid' => (string) str()->uuid7(), 'bottle_id' => $bottle->id, 'kind' => QualityActions::COMPLETE, 'provider' => GeminiApiProvider::NAME, 'status' => AiJob::SENT, 'attempts' => 1, 'estimated_cost_chf' => 0.14]);
        $job->save();
        $provider->dispatch([$job]);
        $this->assertStringContainsString('trop longue', $job->refresh()->error);
        $this->assertSame([], $this->calls);
    }

    public function test_nothing_leaves_outside_an_open_trial_or_without_a_connected_host(): void
    {
        // Invité ordinaire : réponse locale, même pendant une recette.
        $this->askAsGuest('un rhum', host: false)->assertOk()->assertJsonPath('source', fn ($s) => str_contains($s, 'simulé'));
        $this->assertSame([], $this->calls);
        // Fiche réelle, antérieure à la recette : jamais transmise.
        Bottle::query()->where('name', 'Port Royal Réserve')->firstOrFail()->forceFill(['is_demo' => false, 'created_at' => now()->subDay()])->save();
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertCount(1, $this->calls);
        $this->assertStringNotContainsString('Port Royal Réserve', $this->sent());
        // La collection n'est plus entièrement fictive : ni verdict, ni lecture du profil.
        $idea = $this->idea();
        $this->admin()->postJson('/gestion/api/ia-directe/envies/'.$idea->uuid)->assertOk();
        $this->assertStringNotContainsString('analyse_locale', $this->sent());
        $this->admin()->postJson('/gestion/api/ia-directe/lecture', [])->assertOk();
        $this->assertCount(2, $this->calls);
        // Envie et dégustation antérieures à la recette.
        $idea->forceFill(['created_at' => now()->subDay()])->save();
        $this->admin()->postJson('/gestion/api/ia-directe/envies/'.$idea->uuid)->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'hors de la recette'));
        $id = $this->admin()->postJson('/gestion/api/degustations', ['title' => 'Ancienne', 'mode' => 'classique'])->assertCreated()->json('event.id');
        TastingEvent::query()->where('uuid', $id)->firstOrFail()->forceFill(['created_at' => now()->subDay()])->save();
        $r = $this->admin()->postJson('/gestion/api/ia-directe/degustations/'.$id, ['nombre' => 3])->assertOk()->json();
        $this->assertStringContainsString('hors de la recette', end($r['notes']));
        $this->assertCount(2, $this->calls);
        // Expirée ou refermée : plus rien, et les boutons disparaissent.
        $this->travel(TrialScope::HOURS)->hours();
        $this->admin()->getJson('/gestion/api/ia-directe')->assertOk()->assertJsonPath('active', false);
        $this->askAsGuest('un rhum')->assertOk();
        $this->assertCount(2, $this->calls);
    }

    public function test_a_trial_is_opened_with_a_statement_and_a_recent_confirmation_and_closed_at_once(): void
    {
        TrialScope::close();
        $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => 0])->postJson('/gestion/api/ia/recette', ['fictif' => true])->assertStatus(423);
        $this->admin()->postJson('/gestion/api/ia/recette', ['fictif' => false])->assertUnprocessable();
        $this->assertNull(TrialScope::since());
        $this->admin()->postJson('/gestion/api/ia/recette', ['fictif' => true])->assertOk()->assertJsonPath('trial.until', fn ($u) => $u !== null);
        $this->actingAs($this->admin)->deleteJson('/gestion/api/ia/recette')->assertOk()->assertJsonPath('trial.until', null);
        $this->assertSame([], $this->calls);
    }

    public function test_group_averages_need_two_profiles_on_the_same_axis_and_only_fictive_guests(): void
    {
        $id = $this->admin()->postJson('/gestion/api/degustations', ['title' => 'Groupe', 'mode' => 'classique'])->assertCreated()->json('event.id');
        $event = TastingEvent::query()->where('uuid', $id)->firstOrFail();
        // Un même souvenir apprécié fonde tous les axes ; chaque invité n'en garde que les siens.
        $loved = Bottle::query()->where('name', 'Port Royal Réserve')->firstOrFail();
        $axes = Axis::query()->whereIn('key', ['fruite', 'boise'])->pluck('id');
        BottleAxisValue::query()->where('bottle_id', $loved->id)->whereIn('axis_id', $axes)->delete();
        foreach ($axes as $axis) {
            BottleAxisValue::query()->insert(['bottle_id' => $loved->id, 'axis_id' => $axis, 'value' => 3, 'certainty' => 'sourced']);
        }
        $none = Axis::query()->pluck('key')->mapWithKeys(fn (string $k) => [$k => 'ignore'])->all();
        $add = function (string $name, array $corrections) use ($event, $loved, $none): Guest {
            $guest = Guest::query()->create(['uuid' => (string) str()->uuid7(), 'first_name' => $name, 'email' => strtolower($name).'@exemple.test']);
            $guest->profile()->create(['enabled' => true, 'shared' => true, 'corrections' => $corrections + $none]);
            $guest->tastings()->create(['uuid' => (string) str()->uuid7(), 'bottle_id' => $loved->id, 'bottle_name' => $loved->name, 'client_key' => (string) str()->uuid7(), 'tasted_on' => '2026-12-01', 'rating' => 5]);
            $event->participants()->create(['guest_id' => $guest->id, 'joined_at' => now()]);

            return $guest;
        };
        $first = $add('Alix', ['fruite' => 5]);
        $add('Sacha', ['boise' => 4]);
        $this->assertSame(2, GroupTaste::of($event)->used);
        $this->assertSame([], GroupTaste::of($event)->levels(), 'deux profils sur des axes différents : aucune valeur individuelle');
        $add('Noa', ['fruite' => 3]);
        $this->assertSame(['fruite' => 4.0], GroupTaste::of($event)->levels());

        $url = '/gestion/api/ia-directe/degustations/'.$id;
        $this->admin()->postJson($url, ['nombre' => 3, 'profils' => true])->assertOk();
        $this->assertStringContainsString('gouts_du_groupe', $this->sent());
        $this->assertStringNotContainsString('Alix', $this->sent());
        $this->calls = [];
        $first->forceFill(['created_at' => now()->subDay()])->save();
        $this->admin()->postJson($url, ['nombre' => 3, 'profils' => true])->assertOk();
        $this->assertCount(1, $this->calls);
        $this->assertStringNotContainsString('gouts_du_groupe', $this->sent());
    }
}
