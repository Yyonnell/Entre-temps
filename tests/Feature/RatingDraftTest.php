<?php

namespace Tests\Feature;

use App\Advice\TasteProfile;
use App\Models\Bottle;
use App\Models\Host;
use App\Models\OwnerRating;
use App\Models\RatingDraft;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Reprise des évaluations inachevées (décision 0073). */
class RatingDraftTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Bottle $bottle;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        $this->bottle = Bottle::query()->where('name', 'Kumo Harmony')->firstOrFail();
        $this->url = "/gestion/api/collection/bottles/{$this->bottle->uuid}";
    }

    private function values(array $over = []): array
    {
        return $over + ['rated_on' => '2026-12-20', 'score' => '91', 'value_for_money' => '', 'liked' => ['fruite'], 'disliked' => [], 'perceptions' => ['fume' => 2],
            'intent' => null, 'intent_touched' => false, 'comment' => 'Phrase secrète inachevée', 'detailed' => false, 'detail' => (object) []];
    }

    public function test_draft_is_kept_encrypted_and_never_counts_as_a_rating(): void
    {
        $before = OwnerRating::query()->count();
        $profile = TasteProfile::build();
        $stats = $this->actingAs($this->admin)->getJson('/gestion/api/statistiques')->json('tastes');
        $this->putJson("$this->url/brouillon", $this->values())->assertOk();
        // Même incomplète : une saisie sans note se garde aussi, à la même place.
        $this->putJson("$this->url/brouillon", $this->values(['score' => '']))->assertOk();
        $this->assertSame(1, RatingDraft::query()->count());
        $this->assertStringNotContainsString('secrète', DB::table('rating_drafts')->value('payload'));

        $draft = $this->getJson("$this->url/brouillon")->assertOk()->json('draft.values');
        $this->assertSame(['fruite'], $draft['liked']);
        $this->assertSame(['fume' => 2], $draft['perceptions']);
        $this->getJson('/gestion/api/collection/evaluations/brouillons')->assertOk()->assertJsonCount(1, 'drafts')
            ->assertJsonPath('drafts.0.bottle.name', 'Kumo Harmony')->assertDontSee('secrète');

        $this->assertSame($before, OwnerRating::query()->count());
        $this->assertEquals($profile, TasteProfile::build());
        $this->assertSame($stats, $this->getJson('/gestion/api/statistiques')->json('tastes'));
        $this->assertStringNotContainsString('secrète', $this->getJson($this->url)->assertOk()->getContent());
        [, $token] = $this->newLink();
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->openCardSession($token));
        $this->assertStringNotContainsString('secrète', $this->getJson('/api/card/bottles')->assertOk()->getContent());
    }

    public function test_saving_or_giving_up_forgets_the_draft_and_editing_has_its_own(): void
    {
        $rating = OwnerRating::query()->create(['bottle_id' => $this->bottle->id, 'rated_on' => '2026-05-01', 'score_100' => 70]);
        $this->actingAs($this->admin)->putJson("$this->url/brouillon", $this->values())->assertOk();
        $this->putJson("$this->url/brouillon?evaluation={$rating->id}", $this->values(['score' => '72']))->assertOk();
        $this->assertSame(2, RatingDraft::query()->count());

        $this->postJson("$this->url/ratings", ['rated_on' => '2026-12-20', 'score_100' => 91])->assertOk();
        $this->assertSame([$rating->id], RatingDraft::query()->pluck('rating_id')->all());
        // Un enregistrement refusé ne perd rien.
        $this->putJson("$this->url/ratings/{$rating->id}", ['rated_on' => '2026-12-20'])->assertUnprocessable();
        $this->assertSame(1, RatingDraft::query()->count());
        $this->putJson("$this->url/ratings/{$rating->id}", ['rated_on' => '2026-12-20', 'score_100' => 72])->assertOk();
        $this->assertSame(0, RatingDraft::query()->count());

        $this->putJson("$this->url/brouillon", $this->values())->assertOk();
        $this->deleteJson("$this->url/brouillon")->assertOk();
        $this->getJson("$this->url/brouillon")->assertOk()->assertJsonPath('draft', null);
    }

    public function test_draft_belongs_to_its_author_and_expires(): void
    {
        $this->actingAs($this->admin)->putJson("$this->url/brouillon", $this->values())->assertOk();
        $rating = OwnerRating::query()->create(['bottle_id' => $this->bottle->id, 'rated_on' => '2026-05-01', 'score_100' => 70]);

        config(['entretemps.hosts.second_enabled' => true]);
        $second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        Host::query()->create(['user_id' => $second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
        $this->actingAs($second)->getJson("$this->url/brouillon")->assertOk()->assertJsonPath('draft', null);
        $this->getJson('/gestion/api/collection/evaluations/brouillons')->assertOk()->assertJsonCount(0, 'drafts');
        $this->deleteJson("$this->url/brouillon")->assertOk();
        // L'évaluation d'un autre hôte ne se modifie pas, même en brouillon.
        $this->putJson("$this->url/brouillon?evaluation={$rating->id}", $this->values())->assertNotFound();
        $this->assertSame(1, RatingDraft::query()->count());

        $this->travel(RatingDraft::KEEP_DAYS + 1)->days();
        $this->actingAs($this->admin)->getJson("$this->url/brouillon")->assertOk()->assertJsonPath('draft', null);
        $this->getJson('/gestion/api/collection/evaluations/brouillons')->assertOk()->assertJsonCount(0, 'drafts');
        $this->assertSame(0, RatingDraft::query()->count());
    }

    public function test_guests_and_strangers_have_no_access(): void
    {
        $this->getJson("$this->url/brouillon")->assertUnauthorized();
        $this->putJson("$this->url/brouillon", $this->values())->assertUnauthorized();
        $this->actingAs($this->admin)->putJson("$this->url/brouillon", $this->values(['liked' => ['invente']]))->assertUnprocessable();
        $this->putJson("$this->url/brouillon", $this->values(['score' => '<b>']))->assertUnprocessable();
    }
}
