<?php

namespace Tests\Feature;

use App\Backup\ExportFormat;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Category;
use App\Models\Guest;
use App\Models\GuestProfile;
use App\Models\GuestSession;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 3d (décision 0022) : profil gustatif facultatif déduit de Mon carnet. */
class GuestProfileTest extends TestCase
{
    use RefreshDatabase;

    private string $card;

    protected function setUp(): void
    {
        parent::setUp();
        config(['entretemps.guest.notebook' => true]);
        $this->seed(DemoSeeder::class);
        [, $token] = $this->newLink();
        $this->card = $this->openCardSession($token);
    }

    private function identify(string $email): string
    {
        $guest = Guest::query()->firstOrCreate(['email' => $email], ['uuid' => (string) Str::uuid7()]);
        [$sessionId] = app(GuestIdentity::class)->openSession($guest);

        return $sessionId;
    }

    private function as(string $guestCookie): static
    {
        $this->unencryptedCookies = [];
        $this->withCredentials()
            ->withUnencryptedCookie(config('entretemps.card_cookie'), $this->card)
            ->withUnencryptedCookie(config('entretemps.guest.cookie'), $guestCookie);
        $guest = GuestSession::query()->where('session_hash', CardAccess::hash($guestCookie))->first()?->guest;
        $guest === null ? $this->withoutHeader('X-Carnet-Ref') : $this->withHeader('X-Carnet-Ref', $guest->interfaceRef());

        return $this;
    }

    /** @return list<Bottle> */
    private function onCard(int $n): array
    {
        return Bottle::query()->orderBy('id')->get()->filter->isOnCard()->take($n)->values()->all();
    }

    private function setAxis(Bottle $b, string $key, ?int $value): void
    {
        $axis = Axis::query()->where('key', $key)->sole();
        BottleAxisValue::query()->where('bottle_id', $b->id)->where('axis_id', $axis->id)->delete();
        BottleAxisValue::query()->insert(['bottle_id' => $b->id, 'axis_id' => $axis->id, 'value' => $value, 'certainty' => 'sourced']);
    }

    private function taste(string $cookie, Bottle $b, ?int $rating, array $flavors = []): void
    {
        $this->as($cookie)->postJson('/api/card/moi/carnet/degustations', [
            'bottle' => $b->uuid, 'tasted_on' => Carbon::now('Europe/Zurich')->format('Y-m-d'),
            'client_key' => (string) Str::uuid(), 'rating' => $rating, 'flavors' => $flavors,
        ])->assertCreated();
    }

    private function axis(array $profile, string $key): ?array
    {
        return collect($profile['axes'])->firstWhere('key', $key);
    }

    public function test_profile_is_on_by_default_but_not_shown_to_hosts_without_notice_and_requires_identity(): void
    {
        $alice = $this->identify('alice@exemple.ch');
        [$a] = $this->onCard(1);
        $this->taste($alice, $a, 5);

        $this->as($alice)->getJson('/api/card/moi/carnet/profil')->assertOk()->assertJson(['enabled' => true, 'shared' => false])->assertJsonPath('basis.liked', 1);
        $this->unencryptedCookies = [];
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->card)
            ->getJson('/api/card/moi/carnet/profil')->assertUnauthorized();
        $this->assertSame(0, GuestProfile::query()->count());
    }

    public function test_deduction_cites_its_references_ignores_unrated_and_unknown_values(): void
    {
        $alice = $this->identify('alice@exemple.ch');
        [$a, $b, $c, $d] = $this->onCard(4);
        $this->setAxis($a, 'fruite', 5);
        $this->setAxis($b, 'fruite', 3);
        $this->setAxis($c, 'fruite', 1);
        $this->setAxis($d, 'fruite', 0);
        $this->setAxis($a, 'fume', null); // inconnu : jamais pris pour faible

        $this->taste($alice, $a, 5, ['fruite']);
        $this->taste($alice, $b, 4, ['fruite']);
        $this->taste($alice, $c, 1);
        $this->taste($alice, $d, null); // dégustée sans note : ni appréciée ni moins appréciée

        $p = $this->as($alice)->putJson('/api/card/moi/carnet/profil', ['enabled' => true])->assertOk()->json();
        $this->assertTrue($p['enabled']);
        $this->assertSame(['liked' => 2, 'disliked' => 1, 'unrated' => 1, 'tastings' => 4], $p['basis']);
        $fruit = $this->axis($p, 'fruite');
        $this->assertSame(4, $fruit['suggested']); // moyenne 4 → « marqué »
        $this->assertSame('up', $fruit['trend']);
        $this->assertSame('moyenne', $fruit['confidence']);
        $this->assertEqualsCanonicalizing([$a->name, $b->name], $fruit['liked']);
        $this->assertSame([$c->name], $fruit['disliked']);
        $this->assertNotContains($d->name, array_column($p['liked'], 'name'));
        $this->assertNotContains($d->name, array_column($p['disliked'], 'name'));
        $this->assertNotContains($a->name, $this->axis($p, 'fume')['liked'] ?? []);
        $this->assertSame('fruite', $p['families']['liked'][0]['key']);
        $this->assertStringNotContainsString($a->uuid, json_encode($p));
    }

    public function test_corrections_change_the_profile_not_the_ratings_and_disabling_forgets_them(): void
    {
        $alice = $this->identify('alice@exemple.ch');
        [$a] = $this->onCard(1);
        $this->setAxis($a, 'fruite', 5);
        $this->setAxis($a, 'boise', 3);
        $this->taste($alice, $a, 5);

        $p = $this->as($alice)->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'corrections' => ['fruite' => 2, 'boise' => 'ignore']])->assertOk()->json();
        $this->assertSame(5, $this->axis($p, 'fruite')['suggested']);
        $this->assertSame(2, $this->axis($p, 'fruite')['effective']);
        $this->assertNull($this->axis($p, 'boise')['effective']);
        $this->assertSame(5, \DB::table('guest_tastings')->value('rating'));

        $this->as($alice)->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'corrections' => ['inconnu' => 2]])->assertUnprocessable();
        $this->as($alice)->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'corrections' => ['fruite' => 9]])->assertUnprocessable();

        $this->as($alice)->putJson('/api/card/moi/carnet/profil', ['enabled' => false])->assertOk()->assertExactJson(['enabled' => false]);
        $this->assertNull(GuestProfile::query()->sole()->corrections);
    }

    public function test_a_type_of_spirit_has_its_own_view_from_its_own_opinions_only(): void
    {
        $alice = $this->identify('alice@exemple.ch');
        $bob = $this->identify('bob@exemple.ch');
        $b = $this->onCard(8);
        [$whisky, $rum] = array_map(fn (string $slug) => Category::query()->where('slug', $slug)->sole(), ['whisky', 'rhum']);
        foreach ($b as $i => $bottle) {
            $bottle->forceFill(['category_id' => ($i < 4 ? $whisky : $rum)->id, 'subcategory_id' => null])->save();
        }
        // Tourbé en whisky, jamais en rhum ; un whisky sans valeur connue et un verre sans avis ne pèsent rien.
        foreach ([[0, 5], [1, 4], [2, null], [3, 0], [4, 0], [5, 0]] as [$i, $peat]) {
            $this->setAxis($b[$i], 'fume', $peat);
        }
        foreach ([0 => 5, 1 => 5, 2 => 4, 3 => null, 4 => 5, 5 => 4] as $i => $rating) {
            $this->taste($alice, $b[$i], $rating);
        }
        $this->taste($bob, $b[6], 5);
        Guest::query()->where('email', 'alice@exemple.ch')->sole()->tastings()->create(['uuid' => (string) Str::uuid7(), 'client_key' => (string) Str::uuid(), 'bottle_id' => $b[7]->id, 'bottle_name' => 'Prévu', 'tasted_on' => '2026-01-01', 'planned' => true, 'is_private' => true]);
        $url = '/api/card/moi/carnet/profil';

        $all = $this->as($alice)->getJson($url)->assertOk()->assertJsonMissingPath('type')->json();
        $this->assertSame(['liked' => 5, 'disliked' => 0, 'unrated' => 1, 'tastings' => 6], $all['basis']);
        $this->assertSame(['whisky', 'rhum'], array_column($all['types'], 'key'));
        $this->as($alice)->putJson($url, ['enabled' => true, 'shared' => false, 'corrections' => ['fruite' => 4]])->assertOk();

        // Pour « Me conseiller » : seul le whisky a son propre goût ; la correction y vaut aussi.
        $all = $this->as($alice)->getJson($url)->assertOk()->json();
        $this->assertSame(['whisky'], array_keys($all['by_type']));
        $this->assertSame([4, 5], [$all['by_type']['whisky']['fruite'], $all['by_type']['whisky']['fume']]);

        $w = $this->as($alice)->getJson("{$url}?type=whisky")->assertOk()->json();
        $this->assertArrayNotHasKey('by_type', $w);
        $this->assertSame([3, 4, 3], [$w['basis']['liked'], $w['basis']['tastings'], $w['type']['min']]);
        $this->assertSame(5, $this->axis($w, 'fume')['suggested']);
        $r = $this->as($alice)->getJson("{$url}?type=rhum")->assertOk()->json();
        $this->assertSame(['liked' => 2, 'disliked' => 0, 'unrated' => 0, 'tastings' => 2], $r['basis']);
        $this->assertSame(1, $this->axis($r, 'fume')['suggested']);
        $this->assertStringNotContainsString('Prévu', json_encode($r));

        // Type sans dégustation : rien, et surtout pas des zéros. Type inconnu : refusé.
        $none = $this->as($alice)->getJson("{$url}?type=gin")->assertOk()->json();
        $this->assertSame([0, [], []], [$none['basis']['tastings'], $none['axes'], $none['families']['liked']]);
        $this->as($alice)->getJson("{$url}?type=inconnu")->assertNotFound();
        // Regarder ne change ni les corrections ni le partage ; chacun ne voit que ses avis, et rien une fois le profil coupé.
        $kept = Guest::query()->where('email', 'alice@exemple.ch')->sole()->profile;
        $this->assertSame([['fruite' => 4], false], [$kept->corrections, $kept->shared]);
        $this->assertSame(1, $this->as($bob)->getJson("{$url}?type=rhum")->assertOk()->json('basis.tastings'));
        $this->as($alice)->putJson($url, ['enabled' => false])->assertOk();
        $this->as($alice)->getJson("{$url}?type=whisky")->assertOk()->assertExactJson(['enabled' => false]);
        $this->as(str_repeat('x', 43))->getJson("{$url}?type=whisky")->assertUnauthorized();
    }

    public function test_profiles_are_private_to_their_guest_and_erased_with_it(): void
    {
        $alice = $this->identify('alice@exemple.ch');
        $bob = $this->identify('bob@exemple.ch');
        [$a] = $this->onCard(1);
        $this->setAxis($a, 'fruite', 5);
        $this->taste($alice, $a, 5);
        $this->as($alice)->putJson('/api/card/moi/carnet/profil', ['enabled' => true])->assertOk();

        $this->as($bob)->getJson('/api/card/moi/carnet/profil')->assertOk()->assertJsonPath('basis.liked', 0);
        $this->as($bob)->putJson('/api/card/moi/carnet/profil', ['enabled' => true])->assertOk()->assertJsonPath('basis.liked', 0);

        $export = $this->as($alice)->get('/api/card/moi/carnet/export?ref='.Guest::query()->where('email', 'alice@exemple.ch')->sole()->interfaceRef())->assertOk()->json();
        $this->assertTrue($export['profile']['enabled']);

        $this->as($alice)->deleteJson('/api/card/moi')->assertOk();
        $this->assertSame(1, GuestProfile::query()->count());
        $this->assertContains('guest_profiles', ExportFormat::TABLES);
    }
}
