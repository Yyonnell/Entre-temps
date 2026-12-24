<?php

namespace Tests\Feature;

use App\Ai\AiBudget;
use App\Ai\AiPayload;
use App\Ai\AiProvider;
use App\Ai\AiSettings;
use App\Ai\ClaudeTaskProvider;
use App\Ai\SimulatedProvider;
use App\Backup\ExportFormat;
use App\Models\Acquisition;
use App\Models\AiJob;
use App\Models\AiProposal;
use App\Models\AiToken;
use App\Models\Bottle;
use App\Models\User;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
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
        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => time()]);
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

    /** Demande créée puis envoyée à une tâche externe simulée par un moteur qui ne fait rien. */
    private function sentJob(): AiJob
    {
        $this->enable();
        $this->app->instance(SimulatedProvider::class, new class implements AiProvider
        {
            public function name(): string
            {
                return 'simule';
            }

            public function billable(): bool
            {
                return false;
            }

            public function estimate(AiJob $job): float
            {
                return 0.0;
            }

            public function unavailableReason(): ?string
            {
                return null;
            }

            public function dispatch(array $jobs): void {}
        });
        $id = $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertCreated()->json('id');
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 1);

        return AiJob::query()->where('uuid', $id)->firstOrFail();
    }

    public function test_defaults_are_off_free_and_simulated(): void
    {
        $this->assertSame(['enabled' => false, 'provider' => 'simule', 'monthly_cap_chf' => 0.0, 'job_cap_chf' => 0.0], array_intersect_key(AiSettings::all(), array_flip(['enabled', 'provider', 'monthly_cap_chf', 'job_cap_chf'])));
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
        $this->assertSame(['character', 'description'], $job->proposals()->orderBy('field')->pluck('field')->all());
        $this->assertTrue($job->proposals->every(fn (AiProposal $p) => $p->is_estimate && $p->source_label === SimulatedProvider::SOURCE && $p->status === 'proposee'));
        $this->assertSame($before, $bottle->fresh()->getRawOriginal());

        $this->admin()->getJson('/gestion/api/ia')->assertOk()
            ->assertJsonPath('jobs.0.proposals.0.source_label', SimulatedProvider::SOURCE)
            ->assertJsonPath('usage.month_spent_chf', 0)
            ->assertJsonPath('provider.billable', false);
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

        // Plafond par demande inférieur à l'estimation : aucun envoi.
        AiSettings::put(['job_cap_chf' => 0.3, 'monthly_cap_chf' => 100]);
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 0)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'plafond par demande'));
        $this->assertSame(2, $calls);

        // Coût réel saisi : il remplace l'estimation dans le coût engagé.
        $job = AiJob::query()->whereNotNull('dispatched_at')->firstOrFail();
        $this->admin()->putJson("/gestion/api/ia/demandes/{$job->uuid}/cout-reel", ['actual_cost_chf' => 0.1])->assertOk();
        $this->assertEqualsWithDelta(0.5, AiBudget::monthSpent(), 0.001);
    }

    public function test_failed_dispatch_is_retried_a_bounded_number_of_times_without_fallback(): void
    {
        $this->enable(['provider' => 'tache_claude', 'max_attempts' => 2]);
        Config::set('entretemps.ai.task_fire_url', 'https://api.anthropic.com/v1/claude_code/routines/trig_01TEST/fire');
        Config::set('entretemps.ai.task_fire_token', 'jeton-fictif-de-test');
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'x'], 500)]);
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $this->bottle()->uuid, 'kind' => 'identification'])->assertCreated();

        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 0)->assertJsonPath('failed', 0)->assertJsonPath('left', 1);
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('failed', 1)->assertJsonPath('left', 0);
        $job = AiJob::query()->firstOrFail();
        $this->assertSame([AiJob::FAILED, 2, null], [$job->status, $job->attempts, $job->dispatched_at]);
        $this->assertSame(0, AiJob::query()->where('provider', '!=', 'tache_claude')->count());
        $this->assertSame(0, AiBudget::jobsToday());
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->hasHeader('anthropic-beta', ClaudeTaskProvider::BETA)
            && $r->hasHeader('Authorization', 'Bearer jeton-fictif-de-test')
            && preg_match('/^demandes: [0-9a-f-]{36}$/', $r['text']) === 1);
    }

    public function test_claude_task_is_unavailable_until_configured(): void
    {
        $this->enable(['provider' => 'tache_claude']);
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

    public function test_restore_purges_ai_queue_and_export_excludes_it(): void
    {
        $this->assertArrayHasKey('ai_tokens', ExportFormat::EXCLUDED);
        $this->assertSame(['ai_proposals', 'ai_jobs'], ExportFormat::PURGED_ON_RESTORE);
        foreach (ExportFormat::PURGED_ON_RESTORE as $t) {
            $this->assertArrayHasKey($t, ExportFormat::EXCLUDED);
        }
    }
}
