<?php

namespace Tests\Feature;

use App\Backup\ExportFormat;
use App\Hosts\CurrentHost;
use App\Models\Bottle;
use App\Models\Host;
use App\Models\OwnerRating;
use App\Models\PurchaseIdea;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Mon sommelier en trois entrées (mandat ergonomie du 27.12) : retours « juste / à corriger » par auteur
 * sur les conclusions du profil, et suggestion locale (sans IA ni recherche externe).
 */
class SommelierEntriesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        OwnerRating::query()->create(['bottle_id' => Bottle::query()->where('name', 'Sierra de Niebla')->value('id'), 'rated_on' => '2026-11-02', 'score_100' => 60]);
    }

    private function feedback(array $over = []): array
    {
        return ['scope' => 'global', 'conclusion' => 'axe:fume', 'statement' => 'Fumé : plutôt discret dans ce que vous appréciez', 'verdict' => 'right', ...$over];
    }

    public function test_feedback_is_kept_per_author_replaced_and_removable_without_touching_ratings(): void
    {
        $ratings = OwnerRating::query()->orderBy('id')->get()->toArray();
        $this->actingAs($this->admin)->putJson('/gestion/api/conseils/retours', $this->feedback(['comment' => 'ignoré si juste']))->assertOk()
            ->assertJsonPath('feedback.0.verdict', 'right')->assertJsonPath('feedback.0.comment', null);
        $this->actingAs($this->admin)->putJson('/gestion/api/conseils/retours', $this->feedback(['verdict' => 'wrong', 'comment' => 'J’aime le fumé léger.']))->assertOk()
            ->assertJsonCount(1, 'feedback')->assertJsonPath('feedback.0.verdict', 'wrong')->assertJsonPath('feedback.0.comment', 'J’aime le fumé léger.');
        $this->actingAs($this->admin)->getJson('/gestion/api/conseils/profil')->assertOk()->assertJsonPath('feedback.0.statement', 'Fumé : plutôt discret dans ce que vous appréciez');

        // Second hôte (activé pour l'essai seulement) : il ne voit ni ne modifie les retours du premier.
        config(['entretemps.hosts.second_enabled' => true]);
        $second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        Host::query()->create(['user_id' => $second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
        $this->app['auth']->forgetGuards();
        app()->forgetInstance(CurrentHost::class);
        $this->actingAs($second)->getJson('/gestion/api/conseils/profil')->assertOk()->assertJsonCount(0, 'feedback');
        $this->actingAs($second)->putJson('/gestion/api/conseils/retours', $this->feedback())->assertOk()->assertJsonCount(1, 'feedback');
        $this->assertSame(2, DB::table('taste_feedback')->count());

        $this->app['auth']->forgetGuards();
        app()->forgetInstance(CurrentHost::class);
        $this->actingAs($this->admin)->putJson('/gestion/api/conseils/retours', $this->feedback(['verdict' => null]))->assertOk()->assertJsonCount(0, 'feedback');
        $this->assertSame(1, DB::table('taste_feedback')->count());
        // Les évaluations historiques ne sont ni modifiées ni réinterprétées.
        $this->assertSame($ratings, OwnerRating::query()->orderBy('id')->get()->toArray());
        $this->assertContains('taste_feedback', ExportFormat::TABLES);
        $this->assertContains('taste_feedback', ExportFormat::CLEARED_WHEN_ABSENT);
    }

    public function test_feedback_is_strictly_validated_and_admin_only(): void
    {
        foreach ([['scope' => 'Global!'], ['conclusion' => 'note:1'], ['verdict' => 'peut-être'], ['statement' => str_repeat('x', 301)]] as $bad) {
            $this->actingAs($this->admin)->putJson('/gestion/api/conseils/retours', $this->feedback($bad))->assertUnprocessable();
        }
        $this->app['auth']->forgetGuards();
        $this->putJson('/gestion/api/conseils/retours', $this->feedback())->assertUnauthorized();
        $this->postJson('/gestion/api/conseils/suggestion', [])->assertUnauthorized();
        $this->assertSame(0, DB::table('taste_feedback')->count());
    }

    public function test_suggestion_is_local_explained_and_filters_wishes_by_category_and_budget(): void
    {
        foreach ([['Rhum envie A', 'rhum', 40], ['Rhum envie B', 'rhum', 120], ['Whisky envie', 'whisky', 30], ['Rhum sans prix', 'rhum', null]] as [$name, $cat, $price]) {
            PurchaseIdea::query()->create(['uuid' => (string) Str::uuid7(), 'name' => $name, 'criteria' => ['name' => $name, 'category' => $cat, 'price_chf' => $price], 'analysis' => [], 'analysed_at' => now(), 'status' => 'envie']);
        }
        $s = $this->actingAs($this->admin)->postJson('/gestion/api/conseils/suggestion', ['request' => 'Un rhum pour l’apéritif', 'category' => 'rhum', 'budget_chf' => 50])
            ->assertOk()->json('suggestion');
        $this->assertSame('Un rhum pour l’apéritif', $s['request']);
        $this->assertEqualsCanonicalizing(['Rhum envie A', 'Rhum sans prix'], collect($s['wishes'])->pluck('name')->all());
        $this->assertStringContainsString('ce ne sont pas des bouteilles', $s['limits']);
        $this->assertNotEmpty($s['basis_note']);
        // Ce que le profil global apprécie moins (le fumé de Sierra de Niebla) est signalé comme piste à éviter.
        $global = $this->actingAs($this->admin)->postJson('/gestion/api/conseils/suggestion', [])->assertOk()->json('suggestion');
        $this->assertStringContainsString('Fumé', implode(' ', $global['avoid']));
        $this->assertCount(4, $global['wishes'], 'sans catégorie ni budget, toutes les envies (5 au plus)');
        $this->actingAs($this->admin)->postJson('/gestion/api/conseils/suggestion', ['category' => 'inconnue'])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/gestion/api/conseils/suggestion', ['budget_chf' => -1])->assertUnprocessable();
    }

    public function test_the_three_entries_are_admin_pages(): void
    {
        foreach (['/gestion/sommelier', '/gestion/sommelier/gouts', '/gestion/sommelier/conseils', '/gestion/sommelier/envies', '/gestion/conseils'] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
        }
        $this->actingAs($this->admin)->get('/gestion/sommelier/autre')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->get('/gestion/sommelier/gouts')->assertRedirect();
    }
}
