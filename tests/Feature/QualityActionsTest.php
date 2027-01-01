<?php

namespace Tests\Feature;

use App\Ai\AiProvider;
use App\Ai\AiSettings;
use App\Ai\SimulatedProvider;
use App\Models\AiJob;
use App\Models\Bottle;
use App\Models\User;
use App\Quality\QualityActions;
use App\Quality\QualityReport;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Lot 6g (CDC v0.17 §4.2) : compléter, vérifier, améliorer, avec estimation du coût avant validation. */
class QualityActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    /** @return list<string> */
    private function uuids(int $n = 3): array
    {
        return Bottle::query()->whereNull('archived_at')->orderBy('id')->limit($n)->pluck('uuid')->all();
    }

    private function paid(float $each = 0.4): AiProvider
    {
        return new class($each) implements AiProvider
        {
            public function __construct(private float $each) {}

            public function name(): string
            {
                return 'factice';
            }

            public function billable(): bool
            {
                return true;
            }

            public function estimate(AiJob $job): float
            {
                return $this->each;
            }

            public function unavailableReason(): ?string
            {
                return 'Moteur verrouillé (test).';
            }

            public function dispatch(array $jobs): void {}
        };
    }

    public function test_the_report_suggests_actions_from_the_issues(): void
    {
        $this->assertSame(['completer', 'verifier'], QualityActions::suggested(['no_source', 'description_missing', 'photo_missing']));
        $this->assertSame([], QualityActions::suggested(['photo_missing', 'duplicate']));
        $report = QualityReport::build();
        $this->assertSame(QualityActions::LABELS, $report['actions']['labels']);
        foreach ($report['items'] as $item) {
            $this->assertSame(QualityActions::suggested(array_column($item['issues'], 'code')), $item['actions']);
        }
    }

    public function test_the_estimate_is_read_only_and_reports_cost_budget_and_lock(): void
    {
        AiSettings::put(['enabled' => true, 'monthly_cap_chf' => 1, 'job_cap_chf' => 0.3, 'daily_jobs' => 2]);
        $this->app->instance(SimulatedProvider::class, $this->paid());
        $r = $this->actingAs($this->admin)->postJson('/gestion/api/ia/qualite/estimation', ['action' => 'verifier', 'bottles' => $this->uuids()])->assertOk();
        $r->assertJsonPath('count', 3)->assertJsonPath('total_chf', 1.2)->assertJsonPath('billable', true)->assertJsonPath('label', 'Vérifier');
        $warnings = implode(' ', $r->json('warnings'));
        foreach (['verrouillé', 'plafond par demande', 'budget restant', 'limite du jour'] as $w) {
            $this->assertStringContainsString($w, $warnings);
        }
        $this->assertSame(0, AiJob::query()->count());
    }

    public function test_preparing_requires_the_estimate_seen_and_creates_pending_jobs_only(): void
    {
        AiSettings::put(['enabled' => true]);
        $this->app->instance(SimulatedProvider::class, $this->paid(0.25));
        $ids = $this->uuids();
        $url = '/gestion/api/ia/qualite/demandes';
        // Sans estimation, ou avec une estimation périmée : rien n'est préparé.
        $this->actingAs($this->admin)->postJson($url, ['action' => 'completer', 'bottles' => $ids])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson($url, ['action' => 'completer', 'bottles' => $ids, 'estimate_chf' => 0.5])
            ->assertStatus(409)->assertJsonPath('estimation.total_chf', 0.75);
        $this->assertSame(0, AiJob::query()->count());

        $this->actingAs($this->admin)->postJson($url, ['action' => 'completer', 'bottles' => $ids, 'estimate_chf' => 0.75])
            ->assertCreated()->assertJsonPath('prepared', 3);
        $this->assertSame(3, AiJob::query()->where('kind', 'completer')->where('status', AiJob::PENDING)->count());
        // Aucune dépense ni envoi : seules des demandes en attente existent.
        $this->assertSame(0, DB::table('ai_ledger')->count());

        // Une fiche déjà en file n'est ni recomptée ni dupliquée.
        $again = $this->actingAs($this->admin)->postJson('/gestion/api/ia/qualite/estimation', ['action' => 'completer', 'bottles' => $ids])->assertOk();
        $again->assertJsonPath('count', 0)->assertJsonPath('total_chf', 0);
        $this->actingAs($this->admin)->postJson($url, ['action' => 'completer', 'bottles' => $ids, 'estimate_chf' => 0])->assertCreated()->assertJsonPath('prepared', 0);
        $this->assertSame(3, AiJob::query()->count());
    }

    public function test_direct_launch_only_concerns_the_jobs_just_created_and_the_bottles_seen(): void
    {
        $ids = $this->uuids(3);
        AiSettings::put(['enabled' => true]);
        $url = '/gestion/api/ia/qualite/demandes';
        // Une demande antérieure, jamais lancée par cet écran.
        $this->actingAs($this->admin)->postJson($url, ['action' => 'completer', 'bottles' => [$ids[0]], 'estimate_chf' => 0])->assertCreated();
        $old = AiJob::query()->value('uuid');
        // Les fiches éligibles vues à l'écran ne sont plus celles d'aujourd'hui : rien n'est créé, même au même prix.
        $this->postJson($url, ['action' => 'completer', 'bottles' => $ids, 'estimate_chf' => 0, 'eligible' => $ids])->assertStatus(409);
        $this->assertSame(1, AiJob::query()->count());
        $r = $this->postJson($url, ['action' => 'completer', 'bottles' => $ids, 'estimate_chf' => 0, 'eligible' => [$ids[1], $ids[2]]])->assertCreated();
        $this->assertCount(2, $r->json('jobs'));
        $this->assertNotContains($old, $r->json('jobs'));
        $this->assertEqualsCanonicalizing(AiJob::query()->where('uuid', '<>', $old)->pluck('uuid')->all(), $r->json('jobs'));
    }

    public function test_disabled_ai_archived_bottles_and_access_are_guarded(): void
    {
        $ids = $this->uuids(2);
        $this->actingAs($this->admin)->postJson('/gestion/api/ia/qualite/demandes', ['action' => 'ameliorer', 'bottles' => $ids, 'estimate_chf' => 0])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/gestion/api/ia/qualite/estimation', ['action' => 'supprimer', 'bottles' => $ids])->assertUnprocessable();
        Bottle::query()->whereIn('uuid', $ids)->update(['archived_at' => now()]);
        $this->actingAs($this->admin)->postJson('/gestion/api/ia/qualite/estimation', ['action' => 'ameliorer', 'bottles' => $ids])->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson('/gestion/api/ia/qualite/estimation', ['action' => 'ameliorer', 'bottles' => $this->uuids(1)])->assertUnauthorized();
    }

    public function test_the_simulated_engine_answers_a_quality_action_with_text_proposals_only(): void
    {
        AiSettings::put(['enabled' => true]);
        $id = $this->uuids(1);
        $this->actingAs($this->admin)->postJson('/gestion/api/ia/qualite/demandes', ['action' => 'ameliorer', 'bottles' => $id, 'estimate_chf' => 0])->assertCreated();
        $this->actingAs($this->admin)->postJson('/gestion/api/ia/envois')->assertOk();
        $job = AiJob::query()->where('kind', 'ameliorer')->firstOrFail();
        $this->assertSame(AiJob::DONE, $job->status);
        $this->assertSame(['description'], $job->proposals()->pluck('field')->all());
        $this->assertSame(0, $job->bottle->media()->where('kind', 'ai_visual')->count());
    }

    /** Revue ChatGPT de la PR 58 : l'ancienne route des demandes n'ouvre pas les actions qualité. */
    public function test_the_generic_request_route_cannot_bypass_the_estimate(): void
    {
        AiSettings::put(['enabled' => true]);
        $id = $this->uuids(1)[0];
        foreach (QualityActions::KINDS as $kind) {
            $this->actingAs($this->admin)->postJson('/gestion/api/ia/demandes', ['bottle' => $id, 'kind' => $kind])->assertUnprocessable();
        }
        $this->assertSame(0, AiJob::query()->count());
        $this->actingAs($this->admin)->postJson('/gestion/api/ia/demandes', ['bottle' => $id, 'kind' => 'identification'])->assertCreated();
    }
}
