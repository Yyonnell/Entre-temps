<?php

namespace Tests\Feature;

use App\Models\Acquisition;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\Host;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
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
        $c = $s['collection'];

        $this->assertSame($active, $c['kpis']['active']['count']);
        $this->assertCount($active, $c['kpis']['active']['ids']);
        $this->assertSame(Bottle::query()->where('status', '!=', Bottle::STATUS_AVAILABLE)->count(), $c['kpis']['finished']['count']);
        $this->assertContains($sierra->uuid, $c['kpis']['finished']['ids']);
        $this->assertContains($casa->uuid, $c['kpis']['unpublished']['ids']);
        $this->assertNotContains($casa->uuid, $c['kpis']['onCard']['ids']);
        foreach (['byCategory', 'byCountry', 'byAge'] as $chart) {
            $this->assertSame($active, array_sum(array_column($c[$chart], 'count')), $chart);
        }
        // Une donnée absente est une ligne « Non renseigné » à part, en dernier, jamais un zéro caché.
        foreach ($c['byAge'] as $i => $row) {
            if ($row['unknown'] ?? false) {
                $this->assertSame(count($c['byAge']) - 1, $i);
            }
        }
        // Entrée dans la collection = année du premier achat daté ; sans achat daté, compté à part.
        $years = collect($c['byYear'])->keyBy('label');
        $this->assertSame([$kumo->uuid], $years['2025']['ids']);
        $this->assertSame([$casa->uuid], $years['2026']['ids']);
        $this->assertSame(Bottle::query()->count() - 2, collect($c['byYear'])->firstWhere('unknown', true)['count']);
        $this->assertArrayHasKey($kumo->uuid, $s['bottles']);

        // Valeur d'achat : prix saisis des références disponibles seulement ; une référence sans prix n'est pas estimée.
        $p = $s['purchases'];
        $this->assertEquals(200.5, $p['activeTotalChf']);
        $this->assertSame(1, $p['activePricedBottles']);
        $this->assertSame($active - 1, $p['activeUnpricedBottles']);
        $this->assertEquals(260.5, $p['allTotalChf']);
        $this->assertSame(4, $p['count']);
        $this->assertSame(3, $p['pricedCount']);
        $this->assertSame(1, $p['undated']);
        $this->assertEquals(86.83, $p['meanPriceChf']);
        $this->assertSame([2026, 2025], array_column($p['byYear'], 'year'));
        $this->assertSame(['year' => 2026, 'count' => 2, 'totalChf' => 80, 'unpriced' => 1], array_diff_key($p['byYear'][0], ['ids' => 1]));
        $this->assertEqualsCanonicalizing([$kumo->uuid, $casa->uuid], $p['byYear'][0]['ids']);
        $this->assertSame(['2026-04', '2026-03', '2025-06'], array_column($p['byMonth'], 'month'));
        $this->assertNull($p['byMonth'][0]['totalChf'], 'mois sans aucun prix : total inconnu, pas zéro');
        $this->assertSame(['2026-04-01', '2026-03-10', '2025-06-01', null], array_column($p['history'], 'acquiredOn'));
        $this->assertFalse($p['history'][3]['bottle']['active']);

        // Dernière note de chaque référence (92, pas 70) ; favoris et intentions de rachat.
        $t = $s['tastes'];
        $this->assertSame('moi', $t['scope']);
        $this->assertFalse($t['coupleAvailable']);
        $this->assertSame(2, $t['kpis']['rated']['count']);
        $this->assertEquals(76.0, $t['mean']);
        $this->assertSame([1, 0, 0, 1], array_column($t['buckets'], 'count'));
        $this->assertSame([$kumo->uuid], $t['buckets'][0]['ids']);
        $this->assertSame([$kumo->uuid], $t['kpis']['favorites']['ids']);
        $this->assertSame(1, $t['kpis']['repurchaseYes']['count']);
        $this->assertSame([$casa->uuid], $t['kpis']['repurchaseMaybe']['ids']);
        $this->assertSame(['Kumo Harmony', 'Sierra de Niebla'], array_column($t['topRated'], 'name'));
        $this->assertSame([92, 60], array_column($t['topRated'], 'value'));

        // Les listes de contrôle qualité et les simulations ne figurent plus dans les statistiques.
        $this->assertArrayNotHasKey('toComplete', $s);
        $this->assertArrayNotHasKey('references', $s);
    }

    public function test_tastes_can_be_limited_to_one_type_without_touching_the_other_tabs(): void
    {
        $kumo = $this->bottle('Kumo Harmony');
        $sierra = $this->bottle('Sierra de Niebla');
        $this->assertNotSame($kumo->category_id, $sierra->category_id);
        OwnerRating::query()->create(['bottle_id' => $kumo->id, 'rated_on' => '2026-05-01', 'score_100' => 92, 'value_for_money' => 9, 'liked_signals' => ['belle_longueur']]);
        OwnerRating::query()->create(['bottle_id' => $sierra->id, 'rated_on' => '2026-02-01', 'score_100' => 60]);
        OwnerBottleNote::query()->create(['bottle_id' => $sierra->id, 'favorite' => true, 'repurchase_intent' => 'yes']);
        $admin = $this->makeAdmin();
        $get = fn (string $q = '') => $this->actingAs($admin)->getJson(self::URL.$q);

        $all = $get()->assertOk()->json();
        $one = $get('?type='.$kumo->category->slug)->assertOk()->json();
        $this->assertNull($all['tastes']['type']);
        $this->assertContains($kumo->category->slug, array_column($all['tastes']['types'], 'key'));

        $t = $one['tastes'];
        $this->assertSame($kumo->category->slug, $t['type']);
        $this->assertSame([$kumo->uuid], $t['kpis']['rated']['ids']);
        $this->assertEquals(92.0, $t['mean']);
        $this->assertSame(0, $t['kpis']['favorites']['count']);
        $this->assertSame(0, $t['kpis']['repurchaseYes']['count']);
        $this->assertSame([1, 0, 0, 0], array_column($t['buckets'], 'count'));
        $this->assertSame(['Kumo Harmony'], array_column($t['topRated'], 'name'));
        $this->assertSame(['Kumo Harmony'], array_column($t['bestValue'], 'name'));
        // Un type sans avis reste vide, sans reprendre les chiffres de l'ensemble.
        $none = collect($all['tastes']['types'])->pluck('key')->first(fn ($k) => ! in_array($k, [$kumo->category->slug, $sierra->category->slug], true));
        $empty = $get("?type=$none")->assertOk()->json('tastes');
        $this->assertNull($empty['mean']);
        $this->assertSame([], $empty['radar']['axes']);

        foreach (['collection', 'overview', 'purchases', 'guests', 'bottles'] as $other) {
            $this->assertSame($all[$other], $one[$other], $other);
        }
        $get('?type=inconnu')->assertStatus(422);
    }

    public function test_purchase_totals_are_unknown_without_prices_and_partial_when_some_are_missing(): void
    {
        $kumo = $this->bottle('Kumo Harmony');
        $admin = $this->makeAdmin();
        $get = fn () => $this->actingAs($admin)->getJson(self::URL)->assertOk()->json('purchases');

        // Aucun achat chiffré : la somme est inconnue, jamais CHF 0.
        Acquisition::query()->create(['bottle_id' => $kumo->id, 'price_chf' => null, 'acquired_on' => '2026-01-05']);
        $p = $get();
        $this->assertNull($p['activeTotalChf']);
        $this->assertNull($p['allTotalChf']);
        $this->assertNull($p['meanPriceChf']);
        $this->assertSame(1, $p['activeUnpricedPurchases']);
        $this->assertSame(1, $p['unpricedCount']);
        $this->assertNull($p['byYear'][0]['totalChf']);

        // Un prix réellement nul est un prix connu ; l'achat sans prix de la même référence rend la somme partielle.
        Acquisition::query()->create(['bottle_id' => $kumo->id, 'price_chf' => 0, 'acquired_on' => '2026-02-05']);
        $p = $get();
        $this->assertSame(0, (int) round($p['activeTotalChf'] * 100));
        $this->assertNotNull($p['activeTotalChf']);
        $this->assertSame(1, $p['activePricedBottles']);
        $this->assertSame(1, $p['activeUnpricedPurchases']);
        $this->assertSame(1, $p['unpricedCount']);
        $this->assertNotNull($p['byYear'][0]['totalChf']);
        $this->assertSame(1, $p['byYear'][0]['unpriced']);
        $this->assertEquals(0, $p['meanPriceChf']);
    }

    public function test_signals_value_for_money_and_guest_tab(): void
    {
        $kumo = $this->bottle('Kumo Harmony');
        $casa = $this->bottle('Casa Azur Reposado');
        OwnerRating::query()->create(['bottle_id' => $kumo->id, 'rated_on' => '2026-05-01', 'score_100' => 88, 'value_for_money' => 9, 'liked_signals' => ['fruite', 'boise']]);
        OwnerRating::query()->create(['bottle_id' => $casa->id, 'rated_on' => '2026-05-01', 'score_100' => 75, 'value_for_money' => 6, 'liked_signals' => ['fruite'], 'disliked_signals' => ['trop_sucre']]);

        $guests = collect(range(1, 3))->map(fn ($i) => Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => "invite{$i}@test.invalid"]));
        foreach ($guests as $i => $g) {
            GuestTasting::query()->create(['uuid' => (string) Str::uuid7(), 'guest_id' => $g->id, 'bottle_id' => $kumo->id, 'bottle_name' => $kumo->name,
                'tasted_on' => '2026-12-01', 'rating' => [5, 4, 4][$i], 'client_key' => (string) Str::uuid7()]);
        }
        GuestTasting::query()->create(['uuid' => (string) Str::uuid7(), 'guest_id' => $guests[0]->id, 'bottle_id' => $casa->id, 'bottle_name' => $casa->name,
            'tasted_on' => '2026-12-01', 'rating' => null, 'client_key' => (string) Str::uuid7()]);

        $s = $this->actingAs($this->makeAdmin())->getJson(self::URL)->assertOk()->json();
        $t = $s['tastes'];
        $this->assertSame(['fruite', 'boise'], array_column($t['liked'], 'key'));
        $this->assertSame(2, $t['liked'][0]['count']);
        $this->assertSame([$casa->uuid], $t['disliked'][0]['ids']);
        $this->assertSame([9, 6], array_column($t['bestValue'], 'value'));

        $g = $s['guests'];
        $this->assertSame(4, $g['kpis']['tastings']['count']);
        $this->assertSame(3, $g['kpis']['guests']['count']);
        $this->assertSame(1, $g['unrated'], 'une dégustation sans appréciation n\'est pas une note basse');
        $this->assertSame([1, 2, 0, 0, 0], array_column($g['ratings'], 'count'));
        $this->assertSame(['Kumo Harmony'], array_column($g['mostLiked'], 'name'), 'au moins deux appréciations');
        $this->assertEquals(4.3, $g['mostLiked'][0]['value']);
        $this->assertSame([['id' => $kumo->uuid, 'name' => 'Kumo Harmony', 'guestMean' => 4.3, 'guestCount' => 3, 'hostScore' => 88]], $g['comparison']);
        $this->assertStringNotContainsString('@test.invalid', json_encode($s));
    }

    public function test_ai_simulations_never_inflate_the_real_figures_but_true_drafts_count(): void
    {
        $before = $this->actingAs($this->makeAdmin())->getJson(self::URL)->assertOk()->json();
        $base = Bottle::query()->where('name', 'Kumo Harmony')->firstOrFail();

        // Une vraie référence non publiée (brouillon manuel) et une simulation IA, même pays « vide » écrit différemment.
        $make = fn (string $name, ?string $source, ?string $country) => tap($base->replicate(['uuid']), function (Bottle $b) use ($name, $source, $country) {
            $b->forceFill(['uuid' => (string) Str::uuid7(), 'name' => $name,
                'published_at' => null, 'draft_source' => $source, 'country' => $country])->saveQuietly();
        });
        $draft = $make('Brouillon manuel', null, '  ');
        $sim = $make('Simulation IA', Bottle::DRAFT_SIMULATION, 'Pays fictif');
        $make('Sans origine', null, null);
        Acquisition::query()->create(['bottle_id' => $sim->id, 'price_chf' => 999, 'acquired_on' => '2026-01-01']);
        OwnerRating::query()->create(['bottle_id' => $sim->id, 'rated_on' => '2026-01-01', 'score_100' => 10]);
        OwnerBottleNote::query()->create(['bottle_id' => $sim->id, 'favorite' => true, 'repurchase_intent' => 'yes']);
        Acquisition::query()->create(['bottle_id' => $draft->id, 'price_chf' => 50, 'acquired_on' => '2026-02-01']);

        $s = $this->getJson(self::URL)->assertOk()->json();
        $c = $s['collection'];
        $bc = $before['collection'];
        $this->assertSame($bc['kpis']['active']['count'] + 2, $c['kpis']['active']['count']);
        $this->assertSame($bc['kpis']['unpublished']['count'] + 2, $c['kpis']['unpublished']['count']);
        $this->assertArrayNotHasKey($sim->uuid, $s['bottles']);
        $this->assertStringNotContainsString('Simulation IA', json_encode($s));
        $this->assertSame($c['kpis']['active']['count'], array_sum(array_column($c['byCategory'], 'count')));
        $this->assertNotContains('Pays fictif', array_column($c['byCountry'], 'label'));
        $this->assertCount(1, array_filter($c['byCountry'], fn ($r) => $r['unknown'] ?? false));
        $this->assertSame($c['kpis']['active']['count'], array_sum(array_column($c['byCountry'], 'count')));
        $this->assertEquals(50, $s['purchases']['activeTotalChf']);
        $this->assertSame(1, $s['purchases']['count']);
        $this->assertSame(['Brouillon manuel'], array_column(array_column($s['purchases']['history'], 'bottle'), 'name'));
        $this->assertSame(0, $s['tastes']['kpis']['rated']['count']);
        $this->assertSame(0, $s['tastes']['kpis']['favorites']['count']);
        $this->assertNull($s['tastes']['mean'], 'aucune note : moyenne inconnue, pas zéro');
    }

    public function test_couple_view_is_explicit_and_only_with_an_active_second_host(): void
    {
        $owner = $this->makeAdmin();
        $second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $host = Host::query()->create(['user_id' => $second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
        $kumo = $this->bottle('Kumo Harmony');
        OwnerRating::query()->create(['bottle_id' => $kumo->id, 'rated_on' => '2026-05-01', 'score_100' => 90]);
        OwnerRating::query()->create(['bottle_id' => $kumo->id, 'host_id' => $host->id, 'rated_on' => '2026-05-01', 'score_100' => 70]);

        // Par défaut : chacun ses chiffres, aucune moyenne commune.
        $this->assertEquals(90.0, $this->actingAs($owner)->getJson(self::URL)->assertOk()->json('tastes.mean'));
        // Second hôte non activé : la vue couple n'est pas proposée et la demande retombe sur la vue individuelle.
        $t = $this->actingAs($owner)->getJson(self::URL.'?vue=couple')->assertOk()->json('tastes');
        $this->assertSame(['moi', false, 90.0], [$t['scope'], $t['coupleAvailable'], (float) $t['mean']]);

        config(['entretemps.hosts.second_enabled' => true]);
        $this->assertEquals(70.0, $this->actingAs($second)->getJson(self::URL)->assertOk()->json('tastes.mean'));
        $t = $this->actingAs($second)->getJson(self::URL.'?vue=couple')->assertOk()->json('tastes');
        $this->assertSame('couple', $t['scope']);
        $this->assertSame(['Hôte principal', 'Hôte fictif B'], $t['hosts']);
        $this->assertEquals(80.0, $t['mean']);
        $this->assertSame(1, $t['kpis']['rated']['count'], 'une référence, notée par les deux');
        $this->assertSame(['Hôte principal', 'Hôte fictif B'], array_column($t['topRated'], 'host'));
        // Un profil reste individuel, et la vue d'ensemble garde les chiffres de l'hôte connecté.
        $this->assertNull($t['radar']);
        $this->assertEquals(70.0, $this->actingAs($second)->getJson(self::URL.'?vue=couple')->assertOk()->json('overview.mean'));
        $this->actingAs($second)->getJson(self::URL.'?vue=tous')->assertUnprocessable();
    }

    public function test_overview_and_radar_only_use_known_data(): void
    {
        $admin = $this->makeAdmin();
        $s = $this->actingAs($admin)->getJson(self::URL)->assertOk()->json();
        $this->assertNull($s['overview']['mean'], 'aucune note : inconnue, pas zéro');
        $this->assertSame(0, $s['overview']['favorites']['count']);
        $this->assertSame([], $s['tastes']['radar']['axes']);
        $this->assertSame(Axis::query()->count(), $s['tastes']['radar']['missing']);

        $axis = Axis::query()->orderBy('sort_order')->firstOrFail();
        $other = Axis::query()->orderBy('sort_order')->skip(1)->firstOrFail();
        foreach (Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->orderBy('id')->take(3)->get() as $i => $b) {
            $b->axisValues()->delete();
            $b->axisValues()->create(['axis_id' => $axis->id, 'value' => [0, 3, 4][$i]]);
            if ($i < 2) {
                $b->axisValues()->create(['axis_id' => $other->id, 'value' => 5]);
            }
            OwnerRating::query()->create(['bottle_id' => $b->id, 'rated_on' => '2026-05-01', 'score_100' => 90]);
        }
        $s = $this->actingAs($admin)->getJson(self::URL)->assertOk()->json();
        $this->assertEquals(90, $s['overview']['mean']);
        $this->assertSame(3, $s['overview']['rated']['count']);
        // Un niveau 0 (absent) est une valeur ; un axe décrit par deux références seulement n'est pas dessiné.
        $this->assertSame([$axis->key], array_column($s['tastes']['radar']['axes'], 'key'));
        $this->assertEquals(2.3, $s['tastes']['radar']['axes'][0]['value']);
        $this->assertSame(Axis::query()->count() - 1, $s['tastes']['radar']['missing']);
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
