<?php

namespace Tests\Feature;

use App\Models\Acquisition;
use App\Models\Bottle;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Lot 4d (décision 0027) : Plus › Statistiques, tableau de bord privé en lecture seule. */
class StatisticsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/gestion/api/statistiques';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        Acquisition::query()->delete();
        OwnerRating::query()->delete();
        OwnerBottleNote::query()->delete();
    }

    private function bottle(string $name): Bottle
    {
        return Bottle::query()->where('name', $name)->firstOrFail();
    }

    public function test_requires_an_administrator_with_confirmed_two_factor(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs($this->makeAdmin(twoFactor: false))->getJson(self::URL)->assertStatus(403);
    }

    public function test_counts_purchase_value_ratings_and_fiches_to_complete_are_exact(): void
    {
        $kumo = $this->bottle('Kumo Harmony');
        $sierra = $this->bottle('Sierra de Niebla');
        $casa = $this->bottle('Casa Azur Reposado');
        $sierra->forceFill(['status' => Bottle::STATUS_FINISHED, 'archived_at' => now()])->save();
        $casa->forceFill(['published_at' => null, 'description' => null])->save();

        Acquisition::query()->create(['bottle_id' => $kumo->id, 'price_chf' => 120.50, 'acquired_on' => '2025-06-01', 'supplier' => 'Caviste A']);
        Acquisition::query()->create(['bottle_id' => $kumo->id, 'price_chf' => 80, 'acquired_on' => '2026-03-10']);
        Acquisition::query()->create(['bottle_id' => $casa->id, 'price_chf' => null, 'acquired_on' => '2026-04-01']);
        Acquisition::query()->create(['bottle_id' => $sierra->id, 'price_chf' => 60, 'acquired_on' => null]);
        OwnerRating::query()->create(['bottle_id' => $kumo->id, 'rated_on' => '2026-01-01', 'score_100' => 70]);
        OwnerRating::query()->create(['bottle_id' => $kumo->id, 'rated_on' => '2026-05-01', 'score_100' => 92]);
        OwnerRating::query()->create(['bottle_id' => $sierra->id, 'rated_on' => '2026-02-01', 'score_100' => 60]);
        OwnerBottleNote::query()->create(['bottle_id' => $kumo->id, 'favorite' => true, 'repurchase_intent' => 'yes']);
        OwnerBottleNote::query()->create(['bottle_id' => $casa->id, 'favorite' => false, 'repurchase_intent' => 'maybe']);

        $s = $this->actingAs($this->makeAdmin())->getJson(self::URL)->assertOk()->json();
        $active = Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->count();

        $this->assertSame($active, $s['references']['active']);
        $this->assertSame(Bottle::query()->where('status', '!=', Bottle::STATUS_AVAILABLE)->count(), $s['references']['finished']);
        $this->assertSame($active, $s['references']['published'] + $s['references']['drafts']);
        $this->assertSame($active, array_sum(array_column($s['byCategory'], 'active')));
        $this->assertSame($active, array_sum(array_column($s['byCountry'], 'count')));

        // Valeur d'achat : prix saisis des références disponibles seulement ; une référence sans prix n'est pas estimée.
        $this->assertEquals(200.5, $s['purchases']['activeTotalChf']);
        $this->assertSame(1, $s['purchases']['activePricedBottles']);
        $this->assertSame($active - 1, $s['purchases']['activeUnpricedBottles']);
        $this->assertEquals(260.5, $s['purchases']['allTotalChf']);
        $this->assertSame(4, $s['purchases']['count']);
        $this->assertSame([2026, 2025], array_column($s['purchases']['byYear'], 'year'));
        $this->assertSame(['year' => 2026, 'count' => 2, 'totalChf' => 80, 'unpriced' => 1], $s['purchases']['byYear'][0]);
        $this->assertSame(['2026-04-01', '2026-03-10', '2025-06-01', null], array_column($s['purchases']['history'], 'acquiredOn'));
        $this->assertFalse($s['purchases']['history'][3]['bottle']['active']);

        // Dernière note de chaque référence (92, pas 70) ; favoris et intentions de rachat.
        $this->assertSame(2, $s['ratings']['rated']);
        $this->assertEquals(76.0, $s['ratings']['mean']);
        $this->assertSame([1, 0, 0, 1], array_column($s['ratings']['buckets'], 'count'));
        $this->assertSame(1, $s['ratings']['favorites']);
        $this->assertSame(1, $s['ratings']['repurchaseYes']);
        $this->assertSame(1, $s['ratings']['repurchaseMaybe']);

        // Fiches à compléter : références disponibles seulement.
        $casaItem = collect($s['toComplete']['items'])->firstWhere('name', 'Casa Azur Reposado');
        $this->assertContains('draft', $casaItem['missing']);
        $this->assertContains('description', $casaItem['missing']);
        $this->assertContains('rating', $casaItem['missing']);
        $this->assertNull(collect($s['toComplete']['items'])->firstWhere('name', 'Sierra de Niebla'));
        $this->assertNotContains('rating', collect($s['toComplete']['items'])->firstWhere('name', 'Kumo Harmony')['missing'] ?? []);
        $this->assertSame($active - 1, $s['toComplete']['counts']['rating']);
    }

    public function test_nothing_from_the_dashboard_reaches_the_card(): void
    {
        Acquisition::query()->create(['bottle_id' => $this->bottle('Kumo Harmony')->id, 'price_chf' => 123.45, 'supplier' => 'Caviste secret']);
        [, $token] = $this->newLink();
        $card = $this->openCardSession($token);
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $card);
        $body = $this->getJson('/api/card/bottles')->assertOk()->getContent();
        $this->assertStringNotContainsString('123.45', $body);
        $this->assertStringNotContainsString('Caviste secret', $body);
        $this->getJson(self::URL)->assertUnauthorized();
    }
}
