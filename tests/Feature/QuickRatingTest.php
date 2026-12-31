<?php

namespace Tests\Feature;

use App\Hosts\CardHosts;
use App\Http\Resources\PublicBottleResource;
use App\Models\Bottle;
use App\Models\OwnerRating;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Évaluation rapide et « Mes dégustations » (mandat du 27.12, lot 7b). */
class QuickRatingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    private function bottle(string $name): Bottle
    {
        return Bottle::query()->where('name', $name)->firstOrFail();
    }

    private function rate(string $name, array $body): TestResponse
    {
        return $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$this->bottle($name)->uuid}/ratings", $body + ['rated_on' => '2026-12-20']);
    }

    public function test_quick_rating_stores_signals_and_intent_without_the_detail_on_twenty(): void
    {
        $r = $this->rate('Glen d’Or 18 ans', [
            'score_100' => 88, 'liked_signals' => ['fruite', 'longueur'], 'disliked_signals' => ['trop_boise'],
            'value_for_money_10' => 7, 'repurchase_intent' => 'maybe', 'comment' => 'Belle finale.',
        ])->assertOk();
        $rating = $r->json('bottle.private.ratings.0');
        $this->assertSame(88, $rating['score100']);
        $this->assertNull($rating['detail20']);
        $this->assertSame(['fruite', 'longueur'], $rating['likedSignals']);
        $this->assertSame(['trop_boise'], $rating['dislikedSignals']);
        $this->assertSame('maybe', $r->json('bottle.private.repurchaseIntent'));

        // Sans signal : rien n'est enregistré (une absence n'est pas un rejet) ; l'intention reste si elle n'est pas envoyée.
        $this->rate('Glen d’Or 18 ans', ['score_100' => 80])->assertOk()->assertJsonPath('bottle.private.repurchaseIntent', 'maybe');
        $this->assertNull(OwnerRating::query()->where('score_100', 80)->value('liked_signals'));
    }

    public function test_signals_are_a_closed_list_without_duplicates(): void
    {
        $this->rate('Kumo Harmony', ['score_100' => 70, 'liked_signals' => ['inventé']])->assertUnprocessable()->assertJsonValidationErrors('liked_signals.0');
        $this->rate('Kumo Harmony', ['score_100' => 70, 'disliked_signals' => ['trop_sec', 'trop_sec']])->assertUnprocessable();
        $this->rate('Kumo Harmony', ['score_100' => 70, 'liked_signals' => ['trop_sec']])->assertUnprocessable();
        $this->rate('Kumo Harmony', ['liked_signals' => ['fruite']])->assertUnprocessable()->assertJsonValidationErrors('score_100');
        // Revue ChatGPT de la PR 62 : un tableau associatif (objet JSON) est refusé, seule une liste est admise.
        $this->rate('Kumo Harmony', ['score_100' => 70, 'liked_signals' => ['a' => 'fruite']])->assertUnprocessable()->assertJsonValidationErrors('liked_signals');
        $this->rate('Kumo Harmony', ['score_100' => 70, 'disliked_signals' => [1 => 'trop_sec']])->assertUnprocessable()->assertJsonValidationErrors('disliked_signals');
        $this->assertSame(0, OwnerRating::query()->where('bottle_id', $this->bottle('Kumo Harmony')->id)->where('score_100', 70)->count());
    }

    public function test_a_historical_detailed_rating_is_kept_unchanged_when_edited(): void
    {
        $b = $this->bottle('Kumo Harmony');
        $old = OwnerRating::query()->create(['bottle_id' => $b->id, 'rated_on' => '2026-10-01', 'score_100' => 86,
            'detail_20' => ['nose' => 17.5, 'palate' => 17, 'finish' => 17, 'balance' => 17, 'pleasure' => 17.5]]);
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}/ratings/{$old->id}", [
            'rated_on' => '2026-10-01', 'detail_20' => $old->detail_20, 'liked_signals' => ['complexite'],
        ])->assertOk();
        $old->refresh();
        $this->assertSame(86, $old->score_100);
        $this->assertEquals(17.5, $old->detail_20['nose']);
        $this->assertSame(['complexite'], $old->liked_signals);
    }

    public function test_my_tastings_lists_my_dated_ratings_and_is_private(): void
    {
        $this->rate('Glen d’Or 18 ans', ['score_100' => 90, 'liked_signals' => ['fruite']])->assertOk();
        $this->rate('Glen d’Or 18 ans', ['score_100' => 84, 'rated_on' => '2026-12-21'])->assertOk();
        $list = $this->actingAs($this->admin)->getJson('/gestion/api/collection/evaluations')->assertOk()->json('ratings');
        $glen = collect($list)->where('bottle.name', 'Glen d’Or 18 ans')->where('ratedOn', '>=', '2026-12-20');
        $this->assertCount(2, $glen);
        $this->assertSame([84, 90], $glen->pluck('score100')->all());

        auth()->logout();
        $this->getJson('/gestion/api/collection/evaluations')->assertUnauthorized();
        // La carte n'expose jamais les signaux.
        $this->assertStringNotContainsString('liked', json_encode((new PublicBottleResource($this->bottle('Glen d’Or 18 ans')->load(['ownerRatings', 'ownerNote', 'hostNotes']), CardHosts::preview()))->toArray(request())));
    }

    public function test_signals_feed_the_profile_as_trends_counted_per_bottle_and_the_purchase_advice(): void
    {
        foreach (['Glen d’Or 18 ans', 'Kumo Harmony'] as $name) {
            $this->rate($name, ['score_100' => 82, 'disliked_signals' => ['trop_boise'], 'liked_signals' => ['fruite']])->assertOk();
        }
        // Deux évaluations de la même bouteille ne font pas une tendance.
        $this->rate('Sierra de Niebla', ['score_100' => 60, 'disliked_signals' => ['trop_fume']])->assertOk();
        $this->rate('Sierra de Niebla', ['score_100' => 62, 'rated_on' => '2026-12-21', 'disliked_signals' => ['trop_fume']])->assertOk();

        $signals = collect($this->actingAs($this->admin)->getJson('/gestion/api/conseils/profil')->assertOk()->json('profile.signals'));
        $boise = $signals->firstWhere('key', 'trop_boise');
        $this->assertSame(['disliked', 2, true], [$boise['side'], $boise['count'], $boise['trend']]);
        $fume = $signals->firstWhere('key', 'trop_fume');
        $this->assertSame([1, false], [$fume['count'], $fume['trend']]);
        $this->assertNull($signals->firstWhere('key', 'vanille'));

        $a = $this->actingAs($this->admin)->postJson('/gestion/api/conseils/analyse', [
            'name' => 'Boisé de test', 'category' => 'whisky', 'axes' => ['boise' => 5, 'fruite' => 4, 'fume' => 5],
        ])->assertOk()->json('analysis');
        $this->assertStringContainsString('« trop boisé »', implode(' ', $a['counter']));
        $this->assertStringContainsString('apprécié : fruité', implode(' ', $a['reasons']));
        // Un cas isolé (trop fumé, une seule bouteille) n'influence pas le conseil.
        $this->assertStringNotContainsString('trop fumé', implode(' ', $a['counter']));
    }
}
