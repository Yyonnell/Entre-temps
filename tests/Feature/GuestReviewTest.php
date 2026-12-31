<?php

namespace Tests\Feature;

use App\Models\Bottle;
use App\Models\Guest;
use App\Models\GuestProfile;
use App\Services\GuestIdentity;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 3e (CDC §5) : Plus › Avis invités, lecture seule par l'administrateur. */
class GuestReviewTest extends TestCase
{
    use RefreshDatabase;

    private function guest(string $email): Guest
    {
        return Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => $email]);
    }

    private function taste(Guest $g, Bottle $b, string $on, ?int $rating, ?string $comment = null): void
    {
        DB::table('guest_tastings')->insert([
            'uuid' => (string) Str::uuid7(), 'guest_id' => $g->id, 'bottle_id' => $b->id, 'bottle_name' => $b->name,
            'tasted_on' => $on, 'rating' => $rating, 'comment' => $comment, 'client_key' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_requires_an_administrator_with_confirmed_two_factor(): void
    {
        $this->getJson('/gestion/api/avis')->assertUnauthorized();
        $this->actingAs($this->makeAdmin(twoFactor: false))->getJson('/gestion/api/avis')->assertStatus(403);
    }

    public function test_lists_and_filters_by_guest_bottle_and_date_with_only_enabled_profiles(): void
    {
        $this->seed(DemoSeeder::class);
        [$a, $b] = Bottle::query()->orderBy('id')->take(2)->get()->all();
        $alice = $this->guest('alice@exemple.ch');
        $bob = $this->guest('bob@exemple.ch');
        $this->taste($alice, $a, '2026-12-20', 5, 'Superbe');
        $this->taste($alice, $b, '2026-11-02', null);
        $this->taste($bob, $a, '2026-12-24', 2);
        DB::table('guest_favorites')->insert(['uuid' => (string) Str::uuid7(), 'guest_id' => $bob->id, 'bottle_id' => $b->id, 'bottle_name' => $b->name, 'created_at' => now(), 'updated_at' => now()]);
        GuestProfile::query()->create(['guest_id' => $alice->id, 'enabled' => true]);
        GuestProfile::query()->create(['guest_id' => $bob->id, 'enabled' => false]);

        $admin = $this->makeAdmin();
        $all = $this->actingAs($admin)->getJson('/gestion/api/avis')->assertOk()->json();
        $this->assertCount(3, $all['tastings']);
        $this->assertSame('2026-12-24', $all['tastings'][0]['tastedOn']);
        $this->assertCount(1, $all['favorites']);
        $this->assertSame(['alice@exemple.ch'], array_column(array_column($all['profiles'], 'guest'), 'email'));
        $this->assertEqualsCanonicalizing([$a->uuid, $b->uuid], array_column($all['filters']['bottles'], 'id'));

        $byGuest = $this->actingAs($admin)->getJson('/gestion/api/avis?invite='.$alice->uuid)->json();
        $this->assertSame(['alice@exemple.ch'], array_values(array_unique(array_column(array_column($byGuest['tastings'], 'guest'), 'email'))));
        $this->assertCount(0, $byGuest['favorites']);

        $byBottle = $this->actingAs($admin)->getJson('/gestion/api/avis?bouteille='.$a->uuid)->json();
        $this->assertCount(2, $byBottle['tastings']);

        // Profil global : avec un filtre de bouteille ou de période, seuls les invités concernés.
        $byBottleB = $this->actingAs($admin)->getJson('/gestion/api/avis?bouteille='.$b->uuid)->json();
        $this->assertSame(['alice@exemple.ch'], array_column(array_column($byBottleB['profiles'], 'guest'), 'email'));
        $late = $this->actingAs($admin)->getJson('/gestion/api/avis?du=2026-12-22')->json();
        $this->assertSame([], $late['profiles']); // seule la dégustation de Bob (profil désactivé) est dans la période

        $byDate = $this->actingAs($admin)->getJson('/gestion/api/avis?du=2026-12-01&au=2026-12-21')->json();
        $this->assertSame(['Superbe'], array_column($byDate['tastings'], 'comment'));

        $this->actingAs($admin)->getJson('/gestion/api/avis?du=2026-12-21&au=2026-12-01')->assertUnprocessable();
        $this->actingAs($admin)->getJson('/gestion/api/avis?invite='.Str::uuid())->assertNotFound();
    }

    /** Décision 0090 : la nature d'une soirée est dite, jamais son titre ; un profil par type seulement s'il y a assez d'avis. */
    public function test_an_organised_tasting_shows_its_nature_only_and_types_need_enough_reviews(): void
    {
        $this->seed(DemoSeeder::class);
        [$a, $b] = Bottle::query()->orderBy('id')->take(2)->get()->all();
        $alice = $this->guest('alice@exemple.ch');
        $this->taste($alice, $a, '2026-12-20', 5);
        $this->taste($alice, $b, '2026-12-21', 4);
        DB::table('guest_tastings')->where('bottle_id', $a->id)->update(['event_title' => 'Soirée-secrète-41']);
        GuestProfile::query()->create(['guest_id' => $alice->id, 'enabled' => true]);

        $r = $this->actingAs($this->makeAdmin())->getJson('/gestion/api/avis')->assertOk()->assertDontSee('secrète-41', false)->assertDontSee('event_', false);
        $this->assertSame([false, true], array_column($r->json('tastings'), 'organised'));
        $this->assertSame($b->category->name, $r->json('tastings.0.bottle.category'));
        $this->assertSame(['id', 'name', 'category', 'thumb'], array_keys($r->json('tastings.0.bottle')));
        $this->assertSame([], $r->json('profiles.0.byType'));
    }

    public function test_reading_reviews_changes_nothing(): void
    {
        $this->seed(DemoSeeder::class);
        $b = Bottle::query()->firstOrFail();
        $alice = $this->guest('alice@exemple.ch');
        $this->taste($alice, $b, '2026-12-20', 4);
        $before = DB::table('guest_tastings')->get()->toJson();
        $this->actingAs($this->makeAdmin())->getJson('/gestion/api/avis')->assertOk();
        $this->assertSame($before, DB::table('guest_tastings')->get()->toJson());
        $this->assertSame(0, GuestProfile::query()->count());
    }

    public function test_a_disabled_profile_or_an_erased_guest_disappears_from_the_view(): void
    {
        $this->seed(DemoSeeder::class);
        $b = Bottle::query()->firstOrFail();
        $alice = $this->guest('alice@exemple.ch');
        $this->taste($alice, $b, '2026-12-20', 5);
        $profile = GuestProfile::query()->create(['guest_id' => $alice->id, 'enabled' => true]);
        $admin = $this->makeAdmin();
        $this->assertCount(1, $this->actingAs($admin)->getJson('/gestion/api/avis')->json('profiles'));

        $profile->update(['enabled' => false, 'corrections' => null]);
        $this->assertSame([], $this->actingAs($admin)->getJson('/gestion/api/avis')->json('profiles'));

        app(GuestIdentity::class)->erase('alice@exemple.ch');
        $after = $this->actingAs($admin)->getJson('/gestion/api/avis')->json();
        $this->assertSame([], $after['tastings']);
        $this->assertSame([], $after['filters']['guests']);
    }
}
