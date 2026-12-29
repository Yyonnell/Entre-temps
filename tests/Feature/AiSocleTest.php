<?php

namespace Tests\Feature;

use App\Ai\AiBudget;
use App\Ai\AiLedger;
use App\Ai\AiPayload;
use App\Ai\AiProvider;
use App\Ai\AiSettings;
use App\Ai\ClaudeTaskProvider;
use App\Ai\ProposalWriter;
use App\Ai\SimulatedProvider;
use App\Backup\ExportFormat;
use App\Models\Acquisition;
use App\Models\AiJob;
use App\Models\AiProposal;
use App\Models\AiToken;
use App\Models\Bottle;
use App\Models\User;
use App\Support\RecentAuth;
use App\Support\WriteLock;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Lot 2a (décision 0017) : socle de la saisie assistée, sans IA réelle. Coût nul par défaut,
 * arrêt dur avant dépense, jeton à portée « propositions », aucune donnée privée transmise.
 */
class AiSocleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()]);
    }

    private function enable(array $extra = []): void
    {
        AiSettings::put(['enabled' => true] + $extra);
    }

    private function bottle(): Bottle
    {
        return Bottle::query()->whereNull('archived_at')->orderBy('id')->firstOrFail();
    }

    private function token(): string
    {
        return $this->admin()->postJson('/gestion/api/ia/jetons', ['name' => 'Tâche TEST'])->assertCreated()->json('token');
    }

    /** Déverrouillage réservé aux tests : en production, `task_unlocked` est figé à false. */
    private function unlockTask(): void
    {
        Config::set('entretemps.ai.task_unlocked', true);
        Config::set('entretemps.ai.task_fire_url', 'https://api.anthropic.com/v1/claude_code/routines/trig_01TEST/fire');
        Config::set('entretemps.ai.task_fire_token', 'jeton-fictif-de-test');
    }

    /** Demande envoyée à la tâche externe (appel /fire simulé par Http::fake). */
    private function sentJob(): AiJob
    {
        $this->enable(['provider' => 'tache_claude']);
        $this->unlockTask();
        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'routine_fire'], 200)]);
        $id = $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertCreated()->json('id');
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 1);

        return AiJob::query()->where('uuid', $id)->firstOrFail();
    }

    public function test_defaults_are_off_free_and_simulated(): void
    {
        // Lot 9A : plafond mensuel cible de 5 CHF, mais plafond par demande nul : aucun envoi facturable possible.
        $this->assertSame(['enabled' => false, 'provider' => 'simule', 'monthly_cap_chf' => 5.0, 'job_cap_chf' => 0.0], array_intersect_key(AiSettings::all(), array_flip(['enabled', 'provider', 'monthly_cap_chf', 'job_cap_chf'])));
        // IA coupée : aucune demande, aucun envoi ; l'application reste entièrement utilisable.
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertUnprocessable();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertUnprocessable();
        $this->admin()->getJson('/gestion/api/collection/bottles')->assertOk();
        $this->assertSame(0, AiJob::query()->count());
    }

    public function test_simulated_flow_produces_marked_proposals_without_touching_the_bottle(): void
    {
        $this->enable();
        $bottle = $this->bottle();
        $before = $bottle->getRawOriginal();
        $first = $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $bottle->uuid, 'kind' => 'identification'])->assertCreated()->json('id');
        // Pas de doublon : la demande ouverte est renvoyée.
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $bottle->uuid, 'kind' => 'identification'])->assertOk()->assertJsonPath('id', $first);

        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 1)->assertJsonPath('left', 0);
        $job = AiJob::query()->where('uuid', $first)->firstOrFail();
        $this->assertSame(AiJob::DONE, $job->status);
        $this->assertSame(0.0, $job->estimated_cost_chf);
        $this->assertSame(['abv', 'character', 'country', 'description', 'name'], $job->proposals()->orderBy('field')->pluck('field')->all());
        $this->assertTrue($job->proposals->every(fn (AiProposal $p) => str_starts_with($p->source_label, SimulatedProvider::SOURCE) && $p->status === 'proposee'));
        // Moteur simulé : toutes les propositions sont des estimations, sans adresse de source.
        $this->assertTrue($job->proposals->every(fn (AiProposal $p) => $p->is_estimate && $p->source_url === null));
        $this->assertSame($before, $bottle->fresh()->getRawOriginal());

        $this->admin()->getJson('/gestion/api/ia')->assertOk()
            ->assertJsonPath('usage.month_spent_chf', 0)
            ->assertJsonPath('provider.billable', false);
        $this->admin()->getJson('/gestion/api/ia/demandes')->assertOk()->assertJsonPath('jobs.0.pending', 5);
        $this->admin()->getJson("/gestion/api/ia/demandes/{$first}")->assertJsonPath('proposals.0.source_label', SimulatedProvider::SOURCE);
    }

    public function test_daily_limit_and_batch_size_are_enforced(): void
    {
        $this->enable(['daily_jobs' => 3, 'batch_size' => 2]);
        foreach (Bottle::query()->whereNull('archived_at')->orderBy('id')->limit(4)->get() as $b) {
            $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $b->uuid, 'kind' => 'identification'])->assertCreated();
        }
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 2)->assertJsonPath('left', 2);
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1)->assertJsonPath('left', 1);
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 0)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Limite du jour'));
        $this->assertSame(3, AiBudget::jobsToday());
    }

    public function test_billable_provider_is_stopped_before_any_spending(): void
    {
        $this->enable(['monthly_cap_chf' => 1.0, 'job_cap_chf' => 0.5]);
        $calls = 0;
        $paid = new class($calls) implements AiProvider
        {
            public function __construct(public int &$calls) {}

            public function name(): string
            {
                return 'simule';
            }

            public function billable(): bool
            {
                return true;
            }

            public function estimate(AiJob $job): float
            {
                return 0.4;
            }

            public function unavailableReason(): ?string
            {
                return null;
            }

            public function dispatch(array $jobs): void
            {
                $this->calls += count($jobs);
            }
        };
        $this->app->instance(SimulatedProvider::class, $paid);
        foreach (Bottle::query()->whereNull('archived_at')->orderBy('id')->limit(4)->get() as $b) {
            $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $b->uuid, 'kind' => 'identification'])->assertCreated();
        }
        // 0,4 + 0,4 ≤ 1 ; la troisième dépasserait le plafond mensuel : arrêt avant l'envoi.
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 2)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Plafond mensuel'));
        $this->assertSame(2, $calls);
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 0);
        $this->assertSame(2, $calls);
        $this->assertEqualsWithDelta(0.8, AiBudget::monthSpent(), 0.001);
        $this->assertTrue(AiBudget::summary()['alert']);
        // 0,8 sur 1 : seuil d'alerte (80 %) atteint, plafond pas encore atteint, reste 0,20.
        $this->assertFalse(AiBudget::summary()['reached']);
        $this->assertEqualsWithDelta(0.2, AiBudget::summary()['remaining_chf'], 0.001);
        AiSettings::put(['monthly_cap_chf' => 0.8]);
        $this->assertSame([true, 0.0], [AiBudget::summary()['reached'], AiBudget::summary()['remaining_chf']]);
        AiSettings::put(['monthly_cap_chf' => 1]);

        // Plafond par demande inférieur à l'estimation : aucun envoi.
        AiSettings::put(['job_cap_chf' => 0.3, 'monthly_cap_chf' => 100]);
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 0)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'plafond par demande'));
        $this->assertSame(2, $calls);

        // Demande encore ouverte : son engagement ne peut pas être réduit, seulement augmenté.
        $job = AiJob::query()->whereNotNull('dispatched_at')->firstOrFail();
        $this->admin()->putJson("/gestion/api/ia/demandes/{$job->uuid}/cout-reel", ['actual_cost_chf' => 0.1])->assertStatus(422)->assertJsonValidationErrors('actual_cost_chf');
        $this->assertEqualsWithDelta(0.8, AiBudget::monthSpent(), 0.001);

        // Coût réel saisi après clôture : il remplace l'estimation dans le coût engagé.
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/annulation")->assertOk();
        $this->assertEqualsWithDelta(0.8, AiBudget::monthSpent(), 0.001);
        // Annulation : pas une preuve du coût final ; seule une facture définitive confirmée réduit l'engagement.
        $this->admin()->putJson("/gestion/api/ia/demandes/{$job->uuid}/cout-reel", ['actual_cost_chf' => 0.1])->assertStatus(422)->assertJsonValidationErrors('final_invoice');
        $this->admin()->putJson("/gestion/api/ia/demandes/{$job->uuid}/cout-reel", ['actual_cost_chf' => 0.1, 'final_invoice' => true])->assertOk();
        $this->assertEqualsWithDelta(0.5, AiBudget::monthSpent(), 0.001);
    }

    public function test_failed_dispatch_is_retried_a_bounded_number_of_times_without_fallback(): void
    {
        $this->enable(['provider' => 'tache_claude', 'max_attempts' => 2]);
        $this->unlockTask();
        // 4xx : refus certain (la demande n'a pas été prise en compte).
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'x'], 429)]);
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertCreated();

        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 0)->assertJsonPath('failed', 0)->assertJsonPath('left', 1);
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('failed', 1)->assertJsonPath('left', 0);
        $job = AiJob::query()->firstOrFail();
        $this->assertSame([AiJob::FAILED, 2, null], [$job->status, $job->attempts, $job->dispatched_at]);
        $this->assertSame(0, AiJob::query()->where('provider', '!=', 'tache_claude')->count());
        // Refus certains : réservations libérées, rien ne compte dans le jour ni dans les coûts.
        $this->assertSame(0, AiBudget::jobsToday());
        $this->assertSame(['reservation', 'release', 'reservation', 'release'], DB::table('ai_ledger')->orderBy('id')->pluck('entry')->all());
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->hasHeader('anthropic-beta', ClaudeTaskProvider::BETA)
            && $r->hasHeader('Authorization', 'Bearer jeton-fictif-de-test')
            && preg_match('/^demandes: [0-9a-f-]{36}$/', $r['text']) === 1);
    }

    public function test_real_engine_stays_locked_whatever_the_credentials(): void
    {
        $this->assertFalse(config('entretemps.ai.task_unlocked'));
        $this->enable(['provider' => 'tache_claude']);
        Config::set('entretemps.ai.task_fire_url', 'https://api.anthropic.com/v1/claude_code/routines/trig_01TEST/fire');
        Config::set('entretemps.ai.task_fire_token', 'jeton-fictif-de-test');
        Http::fake();
        $this->admin()->getJson('/gestion/api/ia')->assertJsonPath('provider.unavailable', fn ($m) => str_contains($m, 'verrouillé'));
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertUnprocessable()->assertJsonPath('errors.launch.0', fn ($m) => str_contains($m, 'verrouillé'));
        // L'API de la tâche reste fermée elle aussi, même avec un jeton valide.
        $this->withToken($this->token())->getJson('/api/ia/demandes')->assertForbidden();
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('ai_ledger')->count());
    }

    public function test_claude_task_is_unavailable_until_configured(): void
    {
        $this->enable(['provider' => 'tache_claude']);
        Config::set('entretemps.ai.task_unlocked', true);
        Config::set('entretemps.ai.task_fire_url', '');
        Http::fake();
        $this->admin()->getJson('/gestion/api/ia')->assertJsonPath('provider.unavailable', fn ($m) => str_contains($m, 'non configurée'));
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertUnprocessable();
        Config::set('entretemps.ai.task_fire_url', 'https://exemple.invalid/fire');
        Config::set('entretemps.ai.task_fire_token', 'x');
        $this->admin()->postJson('/gestion/api/ia/envois')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_task_api_requires_a_valid_token_and_ai_enabled(): void
    {
        $job = $this->sentJob();
        $token = $this->token();
        $this->getJson('/api/ia/demandes')->assertUnauthorized();
        $this->withToken(str_repeat('x', 53))->getJson('/api/ia/demandes')->assertUnauthorized();
        $this->withToken($token)->getJson('/api/ia/demandes')->assertOk()->assertJsonPath('jobs.0.id', $job->uuid);

        // Aucune session ni cookie : la session d'administration ne donne pas accès à l'API de la tâche.
        $this->withoutToken()->admin()->getJson('/api/ia/demandes')->assertUnauthorized();

        AiSettings::put(['enabled' => false]);
        $this->withToken($token)->getJson('/api/ia/demandes')->assertForbidden();
        AiSettings::put(['enabled' => true]);

        // Un nouveau jeton révoque l'ancien ; la révocation coupe tout.
        $second = $this->token();
        $this->withToken($token)->getJson('/api/ia/demandes')->assertUnauthorized();
        $id = AiToken::query()->whereNull('revoked_at')->value('id');
        $this->admin()->postJson("/gestion/api/ia/jetons/{$id}/revocation")->assertOk();
        $this->withToken($second)->getJson('/api/ia/demandes')->assertUnauthorized();
        $this->assertSame(0, AiToken::query()->where('token_hash', $second)->count());
    }

    public function test_task_reads_only_whitelisted_fields_and_never_private_data(): void
    {
        $job = $this->sentJob();
        $bottle = $job->bottle;
        Acquisition::query()->create(['bottle_id' => $bottle->id, 'price_chf' => 123.45, 'acquired_on' => '2026-01-02']);
        $body = $this->withToken($this->token())->getJson("/api/ia/demandes/{$job->uuid}")->assertOk()->json('job');
        $this->assertSame(['uuid', 'category', ...AiPayload::FIELDS], array_keys($body['bottle']));
        $json = json_encode($body);
        foreach (['123.45', 'price', 'acquisition', 'rating', 'owner', 'published', 'market', 'story'] as $private) {
            $this->assertStringNotContainsStringIgnoringCase($private, $json);
        }
    }

    public function test_task_writes_only_valid_proposals_on_open_jobs(): void
    {
        $job = $this->sentJob();
        $token = $this->token();
        $before = $job->bottle->getRawOriginal();
        $post = fn (array $p, ?string $uuid = null) => $this->withToken($token)->postJson('/api/ia/demandes/'.($uuid ?? $job->uuid).'/propositions', ['proposals' => $p]);
        $ok = ['field' => 'description', 'value' => 'Texte sourcé.', 'source_label' => 'Site du producteur', 'source_url' => 'https://exemple.ch/fiche', 'confidence' => 0.8, 'estimate' => false];

        // Refus : champ privé ou inconnu, clé inconnue, type, source absente, URL non https, confiance.
        foreach ([
            ['field' => 'published_at'] + $ok,
            ['field' => 'price_chf'] + $ok,
            $ok + ['bottle_id' => 1],
            ['value' => 'quarante'] + ['field' => 'abv'] + $ok,
            ['source_label' => ''] + $ok,
            ['source_url' => 'http://exemple.ch'] + $ok,
            ['source_url' => 'javascript:alert(1)'] + $ok,
            ['confidence' => 2] + $ok,
            ['value' => str_repeat('a', 3001)] + $ok,
        ] as $bad) {
            $post([$bad])->assertUnprocessable();
        }
        $this->assertSame(0, AiProposal::query()->count());

        // Valide et idempotent : une proposition par champ, la dernière l'emporte.
        $post([$ok])->assertOk()->assertJsonPath('stored', 1);
        $post([['value' => 'Texte corrigé.'] + $ok, ['field' => 'abv', 'value' => 46, 'source_label' => 'Étiquette', 'confidence' => 0.9, 'estimate' => false]])->assertOk();
        $this->assertSame(2, AiProposal::query()->count());
        $this->assertSame('Texte corrigé.', AiProposal::query()->where('field', 'description')->value('value'));
        // Sans adresse de source, c'est une estimation.
        $this->assertTrue(AiProposal::query()->where('field', 'abv')->firstOrFail()->is_estimate);
        $this->assertSame(AiJob::RUNNING, $job->fresh()->status);
        $this->assertSame($before, $job->bottle->fresh()->getRawOriginal());

        // Demande close ou inconnue : rien (404), un UUID ne donne aucun droit.
        $this->withToken($token)->postJson("/api/ia/demandes/{$job->uuid}/fin")->assertOk();
        $post([$ok])->assertNotFound();
        $post([$ok], (string) Str::uuid())->assertNotFound();
        $this->withToken($token)->getJson("/api/ia/demandes/{$job->uuid}/photo")->assertNotFound();
        $this->assertSame(AiJob::DONE, $job->fresh()->status);
    }

    public function test_task_can_read_the_photo_of_an_open_job(): void
    {
        $job = $this->sentJob();
        $response = $this->withToken($this->token())->get("/api/ia/demandes/{$job->uuid}/photo");
        $response->assertOk();
        $this->assertStringStartsWith('image/', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_settings_and_token_require_recent_confirmation_and_are_validated(): void
    {
        $settings = AiSettings::DEFAULTS;
        $this->actingAs($this->admin)->putJson('/gestion/api/ia/reglages', $settings)->assertStatus(423);
        $this->actingAs($this->admin)->postJson('/gestion/api/ia/jetons', ['name' => 'x'])->assertStatus(423);
        // Un moteur facturable inconnu ne peut pas être choisi.
        $this->admin()->putJson('/gestion/api/ia/reglages', ['provider' => 'api_claude'] + $settings)->assertUnprocessable();
        $this->admin()->putJson('/gestion/api/ia/reglages', ['enabled' => true] + $settings)->assertOk()->assertJsonPath('settings.enabled', true);
        Auth::forgetGuards();
        $this->getJson('/gestion/api/ia')->assertUnauthorized();
    }

    public function test_committed_costs_survive_bottle_deletion_and_queue_purge(): void
    {
        $this->enable(['monthly_cap_chf' => 1.0, 'job_cap_chf' => 0.5]);
        $this->app->instance(SimulatedProvider::class, new class implements AiProvider
        {
            public function name(): string
            {
                return 'simule';
            }

            public function billable(): bool
            {
                return true;
            }

            public function estimate(AiJob $job): float
            {
                return 0.4;
            }

            public function unavailableReason(): ?string
            {
                return null;
            }

            public function dispatch(array $jobs): void {}
        });
        $bottles = Bottle::query()->whereNull('archived_at')->orderBy('id')->limit(3)->get();
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $bottles[0]->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1);
        $this->assertEqualsWithDelta(0.4, AiBudget::monthSpent(), 0.001);

        // Suppression de la bouteille (la demande disparaît en cascade) puis purge de la file
        // (comme une restauration) : le coût engagé reste, les plafonds aussi.
        DB::table('bottles')->where('id', $bottles[0]->id)->delete();
        DB::table('ai_proposals')->delete();
        DB::table('ai_jobs')->delete();
        $this->assertEqualsWithDelta(0.4, AiBudget::monthSpent(), 0.001);
        $this->assertSame(1, AiBudget::jobsToday());
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $bottles[1]->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $bottles[2]->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1)->assertJsonPath('message', fn ($m) => str_contains($m, 'Plafond mensuel'));
        $this->assertEqualsWithDelta(0.8, AiBudget::monthSpent(), 0.001);
    }

    public function test_uncertain_dispatch_keeps_the_reservation_and_is_not_retried(): void
    {
        $this->enable(['provider' => 'tache_claude', 'max_attempts' => 3]);
        $this->unlockTask();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('Délai dépassé');
        });
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 0)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'incertain'));
        $job = AiJob::query()->firstOrFail();
        $this->assertSame([AiJob::SENT, 1], [$job->status, $job->attempts]);
        $this->assertNotNull($job->dispatched_at);
        $this->assertSame(['reservation'], DB::table('ai_ledger')->pluck('entry')->all());
        $this->assertSame(1, AiBudget::jobsToday());
        // Pas de nouvel essai automatique : la demande n'est plus en file.
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 0)->assertJsonPath('left', 0);
        $this->assertSame(1, $calls);
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/annulation")->assertOk();
        $this->assertSame(1, AiBudget::jobsToday());
    }

    public function test_server_errors_are_uncertain_and_never_release_the_reservation(): void
    {
        foreach ([500, 502, 503, 408] as $status) {
            DB::table('ai_ledger')->delete();
            AiJob::query()->delete();
            $this->enable(['provider' => 'tache_claude', 'max_attempts' => 3]);
            $this->unlockTask();
            Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'x'], $status)]);
            $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertCreated();
            $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 0)
                ->assertJsonPath('message', fn ($m) => str_contains($m, 'incertain'));
            $job = AiJob::query()->firstOrFail();
            $this->assertSame(AiJob::SENT, $job->status, "HTTP $status");
            $this->assertSame(['reservation'], DB::table('ai_ledger')->pluck('entry')->all(), "HTTP $status");
            // Aucun nouvel essai automatique.
            $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 0)->assertJsonPath('left', 0);
            Http::assertSentCount(1);
        }
    }

    public function test_each_release_and_invoice_follows_its_own_attempt_day_and_month(): void
    {
        $this->enable(['provider' => 'tache_claude', 'max_attempts' => 5, 'daily_jobs' => 10]);
        $this->unlockTask();
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(10, 0));
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertCreated();
        $job = AiJob::query()->firstOrFail();
        $status = 200;
        Http::fake(function () use (&$status) {
            return Http::response([], $status);
        });
        $send = function (int $code) use (&$status) {
            $status = $code;
            $this->admin()->postJson('/gestion/api/ia/envois')->assertOk();
        };
        $period = fn () => DB::table('ai_ledger')->orderBy('id')->get()->map(fn ($r) => [$r->entry, substr((string) $r->period, 0, 10)])->all();

        // Tentative 1 (30.11) : refus certain, libérée sur SA réservation.
        $send(429);
        $this->assertSame(0, AiLedger::attemptsToday());

        // Tentative 2 le lendemain (1.12, autre mois) : refus certain ; la libération d'hier n'efface pas celle-ci du compte du jour.
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(9, 0));
        $send(429);
        $this->assertSame(0, AiLedger::attemptsToday());

        // Tentative 3 (même jour) : incertaine (503), réservation maintenue et comptée aujourd'hui.
        $send(503);
        $this->assertSame(1, AiLedger::attemptsToday());
        $this->assertSame([
            ['reservation', '2026-11-01'], ['release', '2026-11-01'],
            ['reservation', '2026-12-01'], ['release', '2026-12-01'],
            ['reservation', '2026-12-01'],
        ], $period());
        $engaged = AiLedger::totalFor($job->fresh());
        $this->assertSame((float) DB::table('ai_ledger')->orderByDesc('id')->value('amount_chf'), $engaged);

        // Le mois suivant : annulation (réservation maintenue), puis facture définitive confirmée,
        // imputée au mois de la tentative facturée (décembre), jamais au mois courant.
        $this->travelTo(now()->setDate(2027, 1, 3)->setTime(9, 0));
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/annulation")->assertOk();
        $this->assertEqualsWithDelta($engaged, (float) DB::table('ai_ledger')->where('period', '2026-12-01')->sum('amount_chf'), 0.0001);
        $this->admin()->putJson("/gestion/api/ia/demandes/{$job->uuid}/cout-reel", ['actual_cost_chf' => 0, 'final_invoice' => true])->assertOk();
        $this->assertSame(['actual', '2026-12-01'], $period()[5]);
        $this->assertEqualsWithDelta(0.0, AiBudget::monthSpent(), 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) DB::table('ai_ledger')->where('period', '2026-12-01')->sum('amount_chf'), 0.0001);

        // Une libération ne s'ajoute jamais après un coût réel (elle le fausserait).
        AiLedger::release($job->fresh(), 'tardive');
        $this->assertSame(6, DB::table('ai_ledger')->count());
    }

    public function test_existing_ledger_rows_are_paired_with_their_reservation_on_migration(): void
    {
        $uuid = (string) Str::uuid();
        $rows = [['reservation', 0.2, '2026-11-30 10:00:00'], ['release', -0.2, '2026-11-30 10:00:01'], ['reservation', 0.2, '2026-12-01 09:00:00'], ['actual', -0.1, '2027-01-03 09:00:00']];
        foreach ($rows as [$entry, $amount, $at]) {
            DB::table('ai_ledger')->insert(['job_uuid' => $uuid, 'provider' => 'tache_claude', 'entry' => $entry, 'amount_chf' => $amount, 'created_at' => $at]);
        }
        $migrations = ['2026_12_25_190000_add_reservation_link_to_ai_ledger', '2026_12_25_180000_add_period_to_ai_ledger'];
        foreach ($migrations as $name) {
            (require database_path("migrations/{$name}.php"))->down();
        }
        foreach (array_reverse($migrations) as $name) {
            (require database_path("migrations/{$name}.php"))->up();
        }
        $got = DB::table('ai_ledger')->orderBy('id')->get();
        $this->assertSame(['2026-11-01', '2026-11-01', '2026-12-01', '2026-12-01'], $got->map(fn ($r) => substr((string) $r->period, 0, 10))->all());
        $this->assertSame([null, $got[0]->id, null, $got[2]->id], $got->pluck('reservation_id')->map(fn ($v) => $v === null ? null : (int) $v)->all());
    }

    public function test_task_cannot_read_simulated_jobs_nor_write_late_or_concurrently(): void
    {
        $job = $this->sentJob();
        $token = $this->token();
        $ok = ['field' => 'description', 'value' => 'Texte.', 'source_label' => 'Producteur', 'confidence' => 0.5];
        $post = fn () => $this->withToken($token)->postJson("/api/ia/demandes/{$job->uuid}/propositions", ['proposals' => [$ok]]);

        // Écriture pendant une restauration (verrou des écritures détenu ailleurs) : 503, rien n'est écrit.
        Config::set('entretemps.write_lock_wait', 0);
        Config::set('database.connections.concurrente', config('database.connections.'.DB::getDefaultConnection()));
        $other = DB::connection('concurrente');
        $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS ok', [WriteLock::NAME])->ok);
        try {
            $post()->assertStatus(503);
        } finally {
            $other->selectOne('SELECT RELEASE_LOCK(?) AS ok', [WriteLock::NAME]);
            $other->disconnect();
        }
        $this->assertSame(0, AiProposal::query()->count());

        // Objet chargé avant une annulation : l'état est revérifié sous verrou de ligne.
        $stale = AiJob::query()->findOrFail($job->id);
        $this->admin()->postJson("/gestion/api/ia/demandes/{$job->uuid}/annulation")->assertOk();
        try {
            app(ProposalWriter::class)->store($stale, [$ok], ClaudeTaskProvider::NAME);
            $this->fail('Proposition tardive acceptée.');
        } catch (ValidationException) {
        }
        try {
            app(ProposalWriter::class)->finish($stale, null, null, ClaudeTaskProvider::NAME);
            $this->fail('État terminal écrasé.');
        } catch (ValidationException) {
        }
        $this->assertSame(AiJob::CANCELLED, $job->fresh()->status);
        $post()->assertNotFound();

        // Les demandes du moteur simulé ne sont jamais exposées à la tâche externe.
        DB::table('ai_jobs')->where('id', $job->id)->update(['status' => AiJob::SENT, 'provider' => 'simule']);
        $this->withToken($token)->getJson('/api/ia/demandes')->assertOk()->assertJsonCount(0, 'jobs');
        $this->withToken($token)->getJson("/api/ia/demandes/{$job->uuid}")->assertNotFound();
        $this->withToken($token)->get("/api/ia/demandes/{$job->uuid}/photo")->assertNotFound();
        $post()->assertNotFound();

        // Moteur changé dans les réglages : l'API se ferme.
        AiSettings::put(['provider' => 'simule']);
        $this->withToken($token)->getJson('/api/ia/demandes')->assertForbidden();
    }

    public function test_restore_purges_ai_queue_and_export_excludes_it(): void
    {
        $this->assertArrayHasKey('ai_tokens', ExportFormat::EXCLUDED);
        $this->assertSame(['ai_proposals', 'ai_jobs'], array_slice(ExportFormat::PURGED_ON_RESTORE, 0, 2));
        $this->assertNotContains('ai_ledger', ExportFormat::PURGED_ON_RESTORE);
        foreach (ExportFormat::PURGED_ON_RESTORE as $t) {
            $this->assertArrayHasKey($t, ExportFormat::EXCLUDED);
        }
    }
}
