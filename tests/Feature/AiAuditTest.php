<?php

namespace Tests\Feature;

use App\Ai\AuditRules;
use App\Models\AiJob;
use App\Models\Bottle;
use App\Models\FieldProvenance;
use App\Models\User;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Audit qualité par règles (lot 2d) : corrections mécaniques proposées, jamais appliquées seules. */
class AiAuditTest extends TestCase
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

    private function messy(): Bottle
    {
        $b = Bottle::query()->whereNotNull('published_at')->orderBy('id')->firstOrFail();
        $b->forceFill(['name' => '  Glen   Test ', 'region' => 'Speyside', 'description' => "Ligne  un \n\n\n\nLigne deux", 'age_years' => 12, 'age_statement' => null])->save();
        FieldProvenance::query()->create(['bottle_id' => $b->id, 'field' => 'identity.name', 'certainty' => 'sourced', 'confidence' => 'high']);

        return $b->fresh();
    }

    public function test_rules_propose_only_mechanical_corrections_and_never_touch_the_sheet(): void
    {
        $b = $this->messy();
        $raw = $b->getRawOriginal();
        $this->assertSame("Ligne un\n\nLigne deux", AuditRules::clean("Ligne  un \n\n\n\nLigne deux"));
        // Fonctionne même IA coupée : aucun moteur, aucun coût.
        $r = $this->admin()->postJson('/gestion/api/ia/audit', ['bottles' => [$b->uuid]])->assertOk()->assertJsonPath('audited', 1)->assertJsonPath('with_proposals', 1);
        $job = AiJob::query()->where('uuid', $r->json('jobs.0'))->firstOrFail();
        $this->assertSame(['audit', 'regles', AiJob::DONE], [$job->kind, $job->provider, $job->status]);
        $this->assertEquals(['age_statement' => '12 ans', 'description' => "Ligne un\n\nLigne deux", 'name' => 'Glen Test'], $job->proposals()->orderBy('field')->pluck('value', 'field')->all());
        $this->assertSame($raw, $b->fresh()->getRawOriginal());
        $this->assertSame(0, DB::table('ai_ledger')->count());
    }

    public function test_accepted_correction_keeps_provenance_and_stale_one_is_refused(): void
    {
        $b = $this->messy();
        $id = $this->admin()->postJson('/gestion/api/ia/audit', ['bottles' => [$b->uuid]])->json('jobs.0');
        $this->admin()->postJson("/gestion/api/ia/demandes/{$id}/decisions", ['accept' => ['name'], 'refuse' => ['age_statement']])->assertOk()->assertJsonPath('applied', ['name']);
        $b->refresh();
        $this->assertSame('Glen Test', $b->name);
        $this->assertNull($b->age_statement);
        $this->assertNotNull($b->published_at);
        $fp = FieldProvenance::query()->where('bottle_id', $b->id)->where('field', 'identity.name')->firstOrFail();
        $this->assertSame(['sourced', 'high'], [$fp->certainty, $fp->confidence]);
        $this->assertSame(0, FieldProvenance::query()->where('bottle_id', $b->id)->where('field', 'tasting.description')->count());

        // La fiche change après l'audit : la proposition restante est obsolète.
        $b->forceFill(['description' => 'Texte réécrit par Lionel.'])->save();
        $this->admin()->postJson("/gestion/api/ia/demandes/{$id}/decisions", ['accept' => ['description'], 'refuse' => []])
            ->assertUnprocessable()->assertJsonPath('errors.accept.0', fn ($m) => str_contains($m, 'changé'));
        $this->assertSame('Texte réécrit par Lionel.', $b->fresh()->description);
    }

    public function test_verified_fields_are_skipped_and_a_new_audit_replaces_the_open_review(): void
    {
        $b = $this->messy();
        FieldProvenance::query()->where('bottle_id', $b->id)->where('field', 'identity.name')->update(['certainty' => 'verified_by_owner']);
        $first = $this->admin()->postJson('/gestion/api/ia/audit', ['bottles' => [$b->uuid]])->json('jobs.0');
        $this->assertNotContains('name', AiJob::query()->where('uuid', $first)->firstOrFail()->proposals()->pluck('field')->all());
        $second = $this->admin()->postJson('/gestion/api/ia/audit', ['bottles' => [$b->uuid]])->json('jobs.0');
        $this->assertNotSame($first, $second);
        $this->assertSame(AiJob::CANCELLED, AiJob::query()->where('uuid', $first)->value('status'));
        $this->admin()->postJson("/gestion/api/ia/demandes/{$first}/decisions", ['accept' => ['age_statement'], 'refuse' => []])->assertUnprocessable();
    }

    public function test_whole_collection_audit_and_access_control(): void
    {
        $this->messy();
        $this->postJson('/gestion/api/ia/audit')->assertUnauthorized();
        $r = $this->admin()->postJson('/gestion/api/ia/audit')->assertOk();
        $this->assertSame(Bottle::query()->whereNull('archived_at')->count(), $r->json('audited'));
        $this->assertGreaterThanOrEqual(1, $r->json('with_proposals'));
        $this->admin()->postJson('/gestion/api/ia/audit', ['bottles' => ['pas-un-uuid']])->assertUnprocessable();
    }
}
