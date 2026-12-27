<?php

namespace Tests\Feature;

use App\Hosts\CurrentHost;
use App\Models\Bottle;
use App\Models\Host;
use App\Models\OwnerRating;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Lot 9C (décision 0050) : lecture « sommelier » prudente, individuelle et minimisée, moteur simulé. */
class SommelierReadingTest extends TestCase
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

    private function reading(string $query = ''): array
    {
        return $this->actingAs($this->admin)->getJson('/gestion/api/conseils/lecture'.$query)->assertOk()->json();
    }

    public function test_reading_is_prudent_minimised_and_uses_tags_comments_and_feedback(): void
    {
        foreach (['Glen d’Or 18 ans' => 'Beaucoup de miel, chez Paul.', 'Port Royal Réserve' => 'Miel et vanille.'] as $name => $comment) {
            OwnerRating::query()->create(['bottle_id' => Bottle::query()->where('name', $name)->value('id'), 'rated_on' => '2026-12-01', 'score_100' => 90, 'comment' => $comment]);
        }
        $r = $this->reading();
        $ctx = $r['context'];
        $this->assertSame('individuel', $ctx['profile']);
        $this->assertTrue($ctx['enough']);
        $this->assertContains('miel', array_column($ctx['comment_words'], 'label'));
        $this->assertContains('Fruité', array_column($ctx['tags'], 'label'));
        $this->assertContains('axe:fume', array_column($ctx['conclusions'], 'key'));
        $this->assertSame('Moteur simulé (aucune IA, lecture déterministe de vos données)', $r['reading']['source']);
        $this->assertNotEmpty($r['reading']['sentences']);
        // Minimisation : ni texte libre, ni prix, ni identifiant, ni nom d'hôte dans ce que le moteur recevrait.
        $json = json_encode($ctx, JSON_UNESCAPED_UNICODE);
        foreach (['Paul', 'Beaucoup', 'price', 'prix', 'uuid', 'bottle_id', 'display_name', 'Hôte'] as $leak) {
            $this->assertStringNotContainsString($leak, $json, $leak);
        }
        // « À corriger » écarte la conclusion, « juste » la marque confirmée ; aucune évaluation ne change.
        $ratings = OwnerRating::query()->orderBy('id')->get()->toArray();
        $put = fn (string $key, string $verdict) => $this->actingAs($this->admin)->putJson('/gestion/api/conseils/retours', ['scope' => 'global', 'conclusion' => $key, 'statement' => $key, 'verdict' => $verdict])->assertOk();
        $put('axe:fume', 'wrong');
        $put('famille:fruite', 'right');
        $ctx = $this->reading()['context'];
        $this->assertNotContains('axe:fume', array_column($ctx['conclusions'], 'key'));
        $this->assertSame('axe:fume', $ctx['corrected'][0]['key']);
        $this->assertTrue(collect($ctx['conclusions'])->firstWhere('key', 'famille:fruite')['confirmed']);
        $this->assertSame($ratings, OwnerRating::query()->orderBy('id')->get()->toArray());
    }

    public function test_scarce_data_gives_no_conclusion_and_each_host_has_an_individual_reading(): void
    {
        config(['entretemps.hosts.second_enabled' => true]);
        $second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        Host::query()->create(['user_id' => $second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
        $this->app['auth']->forgetGuards();
        app()->forgetInstance(CurrentHost::class);
        $r = $this->actingAs($second)->getJson('/gestion/api/conseils/lecture')->assertOk()->json();
        $this->assertFalse($r['context']['enough']);
        $this->assertSame([], $r['context']['conclusions']);
        $this->assertSame([], $r['reading']['sentences']);
        $this->assertStringContainsString('Trop peu', $r['reading']['caveats'][0]);
        $this->assertSame(0, DB::table('taste_feedback')->count());
    }

    public function test_scope_is_validated_and_route_is_admin_only(): void
    {
        $this->assertSame('whisky', $this->reading('?categorie=whisky')['context']['scope']);
        $this->actingAs($this->admin)->getJson('/gestion/api/conseils/lecture?categorie=inconnue')->assertNotFound();
        $this->actingAs($this->admin)->getJson('/gestion/api/conseils/lecture?sous_categorie=single-malt')->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->getJson('/gestion/api/conseils/lecture')->assertUnauthorized();
    }
}
