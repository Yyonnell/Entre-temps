<?php

namespace Tests\Feature;

use App\Ai\ProposalApplier;
use App\Models\AiJob;
use App\Models\AiProposal;
use App\Models\Bottle;
use App\Models\TastingEvent;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 9F (décision 0053) : corrections sourcées sans écrasement automatique, parcours de dégustation proposé. */
class QualityTastingRouteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    private function correction(Bottle $bottle, array $proposals): AiJob
    {
        $job = AiJob::query()->create(['uuid' => (string) Str::uuid7(), 'bottle_id' => $bottle->id, 'kind' => 'verifier', 'provider' => 'moteur_reel_factice', 'status' => AiJob::DONE, 'attempts' => 1, 'estimated_cost_chf' => 0]);
        foreach ($proposals as $field => [$value, $url, $estimate]) {
            AiProposal::query()->create(['ai_job_id' => $job->id, 'bottle_id' => $bottle->id, 'field' => $field, 'value' => $value, 'source_label' => 'Site du producteur', 'source_url' => $url, 'confidence' => 0.9, 'is_estimate' => $estimate]);
        }

        return $job;
    }

    private function decide(AiJob $job, array $accept, array $replace = [])
    {
        return $this->actingAs($this->admin)->postJson("/gestion/api/ia/demandes/{$job->uuid}/decisions", ['accept' => $accept, 'refuse' => [], 'replace' => $replace]);
    }

    public function test_an_existing_value_is_replaced_only_by_a_sourced_correction_explicitly_confirmed(): void
    {
        $bottle = Bottle::query()->where('name', 'Glen d’Or 18 ans')->firstOrFail();
        $bottle->forceFill(['country' => null, 'character' => 'Caractère d’origine', 'description' => 'Description d’origine'])->save();
        $before = $bottle->character;
        $this->assertNotEmpty($before);
        $job = $this->correction($bottle, [
            'character' => ['Caractère corrigé (sourcé)', 'https://producteur.exemple.test/glen', false],
            'description' => ['Texte estimé', null, true],
            'country' => ['Écosse', null, true],
        ]);

        $show = $this->actingAs($this->admin)->getJson("/gestion/api/ia/demandes/{$job->uuid}")->assertOk()->json();
        $this->assertTrue($show['replacing']['character']['sourced']);
        $this->assertFalse($show['replacing']['description']['sourced']);
        $this->assertArrayNotHasKey('country', $show['replacing'], 'un champ vide se complète sans remplacement');

        // Non sourcée : jamais par-dessus une valeur existante.
        $this->decide($job, ['description'])->assertUnprocessable()->assertJsonPath('errors.accept.0', fn ($m) => str_contains($m, 'non sourcée'));
        // Sourcée mais sans confirmation, ou avec le jeton d'une autre valeur : refusée, rien n'est écrit.
        $this->decide($job, ['character'])->assertUnprocessable();
        $this->decide($job, ['character'], ['character' => ProposalApplier::token('autre valeur')])->assertUnprocessable();
        $this->assertSame($before, $bottle->fresh()->character);
        // Valeur modifiée entre l'affichage et la décision : le jeton vu ne vaut plus.
        $token = $show['replacing']['character']['token'];
        $bottle->forceFill(['character' => 'Modifié entre-temps'])->save();
        $this->decide($job, ['character'], ['character' => $token])->assertUnprocessable();
        $bottle->forceFill(['character' => $before])->save();

        $this->decide($job, ['character', 'country'], ['character' => $token])->assertOk()->assertJsonPath('applied', ['character', 'country']);
        $fresh = $bottle->fresh();
        $this->assertSame('Caractère corrigé (sourcé)', $fresh->character);
        $this->assertSame('Écosse', $fresh->country);
    }

    public function test_route_is_proposed_from_authorised_references_light_to_intense_smoky_last(): void
    {
        $event = $this->actingAs($this->admin)->postJson('/gestion/api/degustations', ['title' => 'Découverte', 'mode' => 'classique'])->assertCreated()->json('event.id');
        $archived = Bottle::query()->where('name', 'Port Royal Réserve')->firstOrFail();
        $archived->forceFill(['status' => Bottle::STATUS_FINISHED])->save();

        $r = $this->getJson("/gestion/api/degustations/{$event}/parcours?nombre=5")->assertOk()->json();
        $this->assertTrue($r['applicable']);
        $names = array_column($r['steps'], 'name');
        $this->assertCount(5, $names);
        $this->assertNotContains('Port Royal Réserve', $names, 'référence terminée : non autorisée');
        $this->assertSame('Sierra de Niebla', end($names), 'le fumé ferme le parcours');
        $this->assertStringStartsWith('Ouverture', $r['steps'][0]['reason']);
        $this->assertDatabaseCount('tasting_event_bottles', 0);

        // Application explicite, dans l'ordre vu.
        $ids = array_column($r['steps'], 'bottle');
        $applied = $this->postJson("/gestion/api/degustations/{$event}/parcours", ['bottles' => $ids])->assertCreated()->json('event.items');
        $this->assertSame($names, array_column($applied, 'name'));
        // Jamais par-dessus une sélection existante.
        $this->postJson("/gestion/api/degustations/{$event}/parcours", ['bottles' => array_reverse($ids)])->assertStatus(409)->assertJsonPath('code', 'parcours_existant');
        $this->assertFalse($this->getJson("/gestion/api/degustations/{$event}/parcours")->json('applicable'));
        // Ajout manuel après le parcours : sous le même verrou, sans doublon et à la position suivante.
        $this->postJson("/gestion/api/degustations/{$event}/bouteilles", ['bottle' => $ids[0]])->assertUnprocessable();
    }

    /** Décision 0076 : la catégorie est stricte, dans la proposition comme à l'application. */
    public function test_a_chosen_category_is_never_completed_by_another(): void
    {
        $event = $this->actingAs($this->admin)->postJson('/gestion/api/degustations', ['title' => 'Rhums', 'mode' => 'classique'])->assertCreated()->json('event.id');
        $categories = collect($this->getJson('/gestion/api/degustations')->assertOk()->json('categories'));
        $this->assertSame(Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->whereHas('category', fn ($q) => $q->where('slug', 'rhum'))->count(), $categories->firstWhere('key', 'rhum')['count']);
        $this->assertFalse($categories->contains('count', 0));

        $url = "/gestion/api/degustations/{$event}/parcours";
        $r = $this->getJson($url.'?nombre=8&categorie=rhum')->assertOk()->json();
        $this->assertNotSame([], $r['steps']);
        $this->assertSame(['Rhum'], array_values(array_unique(array_column($r['steps'], 'category'))));
        $this->assertStringContainsString('Aucune autre catégorie', implode(' ', $r['notes']));
        $rums = array_column($r['steps'], 'bottle');
        $other = Bottle::query()->where('name', 'Kumo Harmony')->value('uuid');
        $this->postJson($url, ['bottles' => [...$rums, $other], 'categorie' => 'rhum'])->assertUnprocessable()->assertJsonValidationErrors('bottles');
        $this->postJson($url, ['bottles' => $rums, 'categorie' => 'inventee'])->assertUnprocessable();
        $this->postJson($url, ['bottles' => $rums, 'categorie' => 'rhum'])->assertCreated()->assertJsonCount(count($rums), 'event.items');
    }

    public function test_intensity_never_drops_and_smoky_references_close_the_route(): void
    {
        $event = $this->actingAs($this->admin)->postJson('/gestion/api/degustations', ['title' => 'Progression', 'mode' => 'classique'])->assertCreated()->json('event.id');
        // Port Royal (intensité 5, non fumé) est plus intense que la finale fumée (Sierra, 4/5) : laissé de côté.
        $r = $this->getJson("/gestion/api/degustations/{$event}/parcours?nombre=8")->assertOk()->json();
        $intensities = [];
        foreach ($r['steps'] as $step) {
            $intensities[] = (int) preg_replace('/^\D*intensité (\d)\/5.*$/u', '$1', $step['reason']);
        }
        $sorted = $intensities;
        sort($sorted);
        $this->assertSame($sorted, $intensities, 'l’intensité ne redescend jamais');
        $this->assertSame('Sierra de Niebla', end($r['steps'])['name']);
        $this->assertNotContains('Port Royal Réserve', array_column($r['steps'], 'name'));
        $this->assertContains('1 référence plus intense que la finale fumée laissée de côté, pour que l’intensité ne redescende pas.', $r['notes']);
        foreach ($r['steps'] as $i => $step) {
            if ($i > 0 && $i < count($r['steps']) - 1 && $intensities[$i] === $intensities[$i - 1]) {
                $this->assertStringStartsWith('Même palier', $step['reason'], 'pas de « montée » annoncée sans montée');
            }
        }

        // Au plus 8 étapes appliquées par un parcours, comme proposé.
        $nine = array_map(fn () => (string) Str::uuid(), range(1, 9));
        $this->postJson("/gestion/api/degustations/{$event}/parcours", ['bottles' => $nine])->assertUnprocessable()->assertJsonValidationErrors('bottles');
        $this->assertSame(0, TastingEvent::query()->where('uuid', $event)->firstOrFail()->items()->count());
    }

    public function test_route_and_manual_changes_share_one_lock_and_reread_their_conditions(): void
    {
        $event = $this->actingAs($this->admin)->postJson('/gestion/api/degustations', ['title' => 'Verrou', 'mode' => 'classique'])->assertCreated()->json('event');
        $ids = array_column($this->getJson("/gestion/api/degustations/{$event['id']}/parcours?nombre=3")->json('steps'), 'bottle');
        // Ajout manuel arrivé avant : le parcours relit la sélection après le verrou et ne l'écrase pas.
        $this->postJson("/gestion/api/degustations/{$event['id']}/bouteilles", ['bottle' => $ids[0]])->assertCreated();
        $this->postJson("/gestion/api/degustations/{$event['id']}/parcours", ['bottles' => $ids])->assertStatus(409);
        $this->assertSame(1, TastingEvent::query()->where('uuid', $event['id'])->firstOrFail()->items()->count());

        // Clôture arrivée avant : ni parcours ni ajout ne passent.
        $other = $this->postJson('/gestion/api/degustations', ['title' => 'Clôturée', 'mode' => 'classique'])->assertCreated()->json('event');
        $this->putJson("/gestion/api/degustations/{$other['id']}", ['title' => 'Clôturée', 'mode' => 'classique', 'status' => 'terminee'])->assertOk();
        $this->postJson("/gestion/api/degustations/{$other['id']}/parcours", ['bottles' => $ids])->assertUnprocessable();
        $this->postJson("/gestion/api/degustations/{$other['id']}/bouteilles", ['bottle' => $ids[1]])->assertUnprocessable();
        $this->assertSame(0, TastingEvent::query()->where('uuid', $other['id'])->firstOrFail()->items()->count());
    }

    public function test_route_refuses_unauthorised_references_and_guests(): void
    {
        $event = $this->actingAs($this->admin)->postJson('/gestion/api/degustations', ['title' => 'Test', 'mode' => 'classique'])->assertCreated()->json('event.id');
        $finished = Bottle::query()->where('name', 'Port Royal Réserve')->firstOrFail();
        $finished->forceFill(['status' => Bottle::STATUS_FINISHED])->save();
        $ok = Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->whereNull('draft_source')->limit(2)->pluck('uuid')->all();
        $this->postJson("/gestion/api/degustations/{$event}/parcours", ['bottles' => [...$ok, $finished->uuid]])->assertUnprocessable();
        $this->postJson("/gestion/api/degustations/{$event}/parcours", ['bottles' => [$ok[0], $ok[0], $ok[1]]])->assertUnprocessable();
        $this->assertSame(0, TastingEvent::query()->where('uuid', $event)->firstOrFail()->items()->count());

        $this->app['auth']->forgetGuards();
        $this->getJson("/gestion/api/degustations/{$event}/parcours")->assertUnauthorized();
        $this->postJson("/gestion/api/degustations/{$event}/parcours", ['bottles' => $ok])->assertUnauthorized();
    }
}
