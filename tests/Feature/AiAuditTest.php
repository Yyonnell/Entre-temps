<?php

namespace Tests\Feature;

use App\Ai\AiSettings;
use App\Ai\AuditRules;
use App\Models\AiJob;
use App\Models\Bottle;
use App\Models\FieldProvenance;
use App\Models\User;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    public function test_simulated_drafts_are_never_audited_and_a_mechanical_change_is_not_a_replacement(): void
    {
        AiSettings::put(['enabled' => true]);
        $draft = Bottle::query()->orderBy('id')->firstOrFail()->replicate();
        $draft->forceFill(['uuid' => (string) Str::uuid7(), 'name' => 'À identifier', 'draft_source' => Bottle::DRAFT_PHOTO, 'published_at' => null])->save();
        $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $draft->uuid, 'kind' => 'identification'])->assertCreated();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertJsonPath('sent', 1);
        $sim = AiJob::query()->where('bottle_id', $draft->id)->latest('id')->firstOrFail();
        $this->admin()->postJson("/gestion/api/ia/demandes/{$sim->uuid}/decisions", ['accept' => ['name'], 'refuse' => ['country', 'abv', 'character', 'description']])->assertOk();
        $draft->refresh();
        $this->assertSame(Bottle::DRAFT_SIMULATION, $draft->draft_source);

        // Valeur simulée « salie » d'espaces : jamais auditée.
        $simulated = $draft->name;
        $draft->forceFill(['name' => '  '.str_replace(' ', '   ', $simulated).' '])->save();
        $this->assertSame([], AuditRules::proposals($draft->fresh()));
        $this->admin()->postJson('/gestion/api/ia/audit', ['bottles' => [$draft->uuid]])->assertJsonPath('with_proposals', 0);

        // Une ancienne revue d'audit (avant la simulation) est refusée sous verrou de fiche.
        $old = AiJob::query()->create(['uuid' => (string) Str::uuid7(), 'bottle_id' => $draft->id, 'kind' => 'audit', 'provider' => AuditRules::NAME, 'status' => AiJob::DONE, 'attempts' => 1, 'estimated_cost_chf' => 0]);
        $old->proposals()->create(['bottle_id' => $draft->id, 'field' => 'name', 'value' => $simulated, 'source_label' => AuditRules::SOURCE, 'confidence' => 1, 'is_estimate' => true, 'status' => 'proposee']);
        $this->admin()->postJson("/gestion/api/ia/demandes/{$old->uuid}/decisions", ['accept' => ['name'], 'refuse' => []])
            ->assertUnprocessable()->assertJsonPath('errors.accept.0', fn ($m) => str_contains($m, 'simulé'));

        // Un changement purement mécanique n'est pas un remplacement : ni sortie ni publication.
        $this->admin()->postJson("/gestion/api/ia/brouillons/{$draft->uuid}/sortie-simulation")
            ->assertUnprocessable()->assertJsonPath('errors.bottle.0', fn ($m) => str_contains($m, 'name'));
        $this->admin()->putJson("/gestion/api/collection/bottles/{$draft->uuid}", ['category' => $draft->category->slug, 'name' => $draft->fresh()->name, 'published' => true])->assertUnprocessable();
        $this->assertNull($draft->fresh()->published_at);
        $this->assertSame(Bottle::DRAFT_SIMULATION, $draft->fresh()->draft_source);
    }

    /** Décision 0077 : les demandes se lisent et s'envoient depuis leur parcours d'origine ; aucune n'est perdue. */
    public function test_requests_are_listed_and_sent_from_their_own_bottle(): void
    {
        AiSettings::put(['enabled' => true]);
        [$a, $b] = Bottle::query()->orderBy('id')->limit(2)->get()->all();
        foreach ([$a, $b] as $x) {
            $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $x->uuid, 'kind' => 'identification'])->assertCreated();
        }
        $list = fn (string $q = '') => $this->admin()->getJson('/gestion/api/ia/demandes'.$q)->assertOk();
        $this->assertCount(2, $list()->json('jobs'));
        $list("?bottle={$a->uuid}")->assertJsonCount(1, 'jobs')->assertJsonPath('jobs.0.status', 'en_attente')->assertJsonPath('jobs.0.todo', true)->assertJsonPath('engine.billable', false);
        $list('?kind=audit')->assertJsonCount(0, 'jobs');
        $this->admin()->postJson('/gestion/api/ia/envois', ['bottle' => $a->uuid])->assertJsonPath('sent', 1)->assertJsonPath('left', 0);
        $list("?bottle={$b->uuid}")->assertJsonPath('jobs.0.status', 'en_attente');
        $pending = $list("?bottle={$a->uuid}")->assertJsonPath('jobs.0.todo', true)->json('jobs.0.pending');
        $this->assertGreaterThan(0, $pending);

        // Une ancienne demande encore à revoir reste accessible, même suivie de beaucoup d'autres closes.
        for ($i = 0; $i < 15; $i++) {
            AiJob::query()->create(['uuid' => (string) Str::uuid7(), 'bottle_id' => $b->id, 'kind' => 'identification', 'provider' => 'simule', 'status' => AiJob::CANCELLED, 'attempts' => 1, 'estimated_cost_chf' => 0]);
        }
        $jobs = collect($list()->json('jobs'));
        $this->assertSame([2, 10], [$jobs->where('todo', true)->count(), $jobs->where('todo', false)->count()]);
        $this->admin()->getJson('/gestion/api/ia')->assertJsonMissingPath('jobs');
    }

    /** Revue 1/2 de la PR 96 : un geste n'envoie que ses demandes, et toute demande active reste accessible. */
    public function test_a_gesture_sends_only_its_own_requests_and_every_open_one_can_be_reached(): void
    {
        AiSettings::put(['enabled' => true, 'batch_size' => 5, 'daily_jobs' => 100]);
        [$a, $b] = Bottle::query()->orderBy('id')->limit(2)->get()->all();
        $make = fn (Bottle $x, string $kind = 'verifier') => AiJob::query()->create(['uuid' => (string) Str::uuid7(), 'bottle_id' => $x->id, 'kind' => $kind, 'provider' => 'simule', 'status' => AiJob::PENDING, 'attempts' => 0, 'estimated_cost_chf' => 0]);
        [$other, $elsewhere] = [$make($a), $make($b)];
        $id = $this->admin()->postJson('/gestion/api/ia/demandes', ['bottle' => $a->uuid, 'kind' => 'identification'])->assertCreated()->json('id');
        $send = fn (array $scope) => $this->admin()->postJson('/gestion/api/ia/envois', $scope);
        $send(['jobs' => [$id]])->assertOk()->assertJsonPath('sent', 1)->assertJsonPath('left', 0);
        $this->assertSame([AiJob::PENDING, AiJob::PENDING], [$other->refresh()->status, $elsewhere->refresh()->status]);
        // Liste vide ou mal formée : refusée, jamais prise pour l'envoi global. Déjà envoyée : rien ne repart.
        $send(['jobs' => []])->assertUnprocessable();
        $send(['jobs' => null])->assertUnprocessable();
        $send(['jobs' => ['x']])->assertUnprocessable();
        $send(['jobs' => [$id]])->assertOk()->assertJsonPath('sent', 0);

        for ($i = 0; $i < 210; $i++) {
            $make($b);
        }
        $list = fn (string $q = '') => $this->admin()->getJson('/gestion/api/ia/demandes'.$q)->assertOk()->json();
        $first = $list();
        $this->assertSame([213, 212, 5, 5], [$first['todo_total'], $first['waiting'], $first['next'], $first['pages']]);
        $seen = collect(range(1, 5))->flatMap(fn (int $p) => collect($list("?page={$p}")['jobs'])->where('todo', true)->pluck('id'));
        $this->assertSame([213, 213], [$seen->count(), $seen->unique()->count()]);
        $this->assertTrue($seen->contains($other->uuid));
        // Aucune active parmi les closes, page trop lointaine ramenée à la dernière, périmètre d'une fiche respecté.
        $this->assertCount(0, collect($first['jobs'])->where('todo', false));
        $this->assertSame(5, $list('?page=99')['page']);
        $this->assertSame([1, 1], [$list("?bottle={$a->uuid}")['waiting'], $list("?bottle={$a->uuid}")['next']]);
        AiSettings::put(['daily_jobs' => 1]);
        $this->assertSame(0, $list()['next']);
        AiSettings::put(['daily_jobs' => 100]);
        $send([])->assertJsonPath('sent', 5)->assertJsonPath('left', 207);
    }
}
