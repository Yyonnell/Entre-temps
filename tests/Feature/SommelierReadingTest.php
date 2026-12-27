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
        $this->assertContains('axe:fume:disliked', array_column($ctx['conclusions'], 'key'));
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
        $put('axe:fume:disliked', 'wrong');
        $put('famille:fruite:liked', 'right');
        $ctx = $this->reading()['context'];
        $this->assertNotContains('axe:fume:disliked', array_column($ctx['conclusions'], 'key'));
        $this->assertSame('axe:fume:disliked', $ctx['corrected'][0]['key']);
        $this->assertTrue(collect($ctx['conclusions'])->firstWhere('key', 'famille:fruite:liked')['confirmed']);
        $this->assertSame($ratings, OwnerRating::query()->orderBy('id')->get()->toArray());
    }

    public function test_feedback_follows_the_judged_direction_and_old_feedback_without_direction_has_no_effect(): void
    {
        $put = fn (string $key, string $verdict) => $this->actingAs($this->admin)->putJson('/gestion/api/conseils/retours', ['scope' => 'global', 'conclusion' => $key, 'statement' => $key, 'verdict' => $verdict])->assertOk();
        // Retour antérieur, sans sens : sans effet sur la conclusion actuelle.
        $put('axe:fume', 'wrong');
        // Retour sur la conclusion inverse : sans effet non plus.
        $put('axe:fume:liked', 'right');
        $fume = collect($this->reading()['context']['conclusions'])->firstWhere('key', 'axe:fume:disliked');
        $this->assertNotNull($fume, 'la conclusion actuelle n’est ni masquée ni confirmée par un autre verdict');
        $this->assertFalse($fume['confirmed']);

        // Inversion de tendance après de nouvelles évaluations : l'ancien « à corriger » ne masque pas la nouvelle conclusion.
        $put('axe:fume:disliked', 'wrong');
        $niebla = Bottle::query()->where('name', 'Sierra de Niebla')->value('id');
        OwnerRating::query()->create(['bottle_id' => $niebla, 'rated_on' => '2026-12-20', 'score_100' => 96]);
        foreach (Bottle::query()->whereNull('draft_source')->where('id', '<>', $niebla)->whereHas('axisValues', fn ($q) => $q->whereHas('axis', fn ($a) => $a->where('key', 'fume'))->where('value', '<=', 1))->pluck('id') as $id) {
            OwnerRating::query()->create(['bottle_id' => $id, 'rated_on' => '2026-12-21', 'score_100' => 50]);
        }
        $ctx = $this->reading()['context'];
        $keys = array_column($ctx['conclusions'], 'key');
        $this->assertContains('axe:fume:liked', $keys, json_encode($keys));
        $this->assertTrue(collect($ctx['conclusions'])->firstWhere('key', 'axe:fume:liked')['confirmed'], 'le « juste » donné à ce sens-là s’applique');
        $this->assertSame([], $ctx['corrected'], 'le « à corriger » de l’ancien sens ne vise plus rien');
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
