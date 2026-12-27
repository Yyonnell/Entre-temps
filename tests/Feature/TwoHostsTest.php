<?php

namespace Tests\Feature;

use App\Backup\ExportFormat;
use App\Backup\TableDump;
use App\Models\Bottle;
use App\Models\Host;
use App\Models\HostBottleNote;
use App\Models\Media;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lot 8b (mandat du 27.12) : deux hôtes, une même collection. Données personnelles par auteur authentifié
 * côté serveur, historique rattaché au propriétaire, aucune publication de l'avis du second hôte.
 * Identités fictives uniquement.
 */
class TwoHostsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $second;

    private Host $secondHost;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Activation simulée pour les essais ; désactivé par défaut (voir les tests de verrouillage).
        config(['entretemps.hosts.second_enabled' => true]);
        $this->seed(DemoSeeder::class);
        $this->owner = $this->makeAdmin();
        $this->second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $this->secondHost = Host::query()->create(['user_id' => $this->second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
    }

    private function bottle(string $name = 'Glen d’Or 18 ans'): Bottle
    {
        return Bottle::query()->where('name', $name)->firstOrFail();
    }

    private function api(User $as, string $method, string $uri, array $body = []): TestResponse
    {
        return $this->actingAs($as)->json($method, "/gestion/api/collection{$uri}", $body);
    }

    public function test_migration_keeps_the_history_with_the_historical_owner_and_links_the_oldest_account(): void
    {
        $owner = Host::owner();
        $this->assertTrue($owner->is_owner);
        $history = OwnerRating::query()->count();
        $this->assertGreaterThan(0, $history);
        $this->assertSame($history, OwnerRating::query()->whereNull('host_id')->count());

        // Première requête du plus ancien compte : il est rattaché au propriétaire historique.
        $mine = $this->api($this->owner, 'GET', '/evaluations')->assertOk()->json('ratings');
        $this->assertSame($this->owner->id, $owner->fresh()->user_id);
        $this->assertNotEmpty($mine);
        // Le second hôte ne voit pas cet historique comme le sien.
        $this->assertSame([], $this->api($this->second, 'GET', '/evaluations')->assertOk()->json('ratings'));
    }

    public function test_author_is_the_authenticated_host_never_a_client_supplied_identifier(): void
    {
        $b = $this->bottle();
        $ownerId = Host::owner()->id;
        $r = $this->api($this->second, 'POST', "/bottles/{$b->uuid}/ratings", [
            'rated_on' => '2026-12-26', 'score_100' => 61, 'comment' => 'Avis du second hôte', 'host_id' => $ownerId, 'user_id' => $this->owner->id,
        ])->assertOk();
        $this->assertSame(61, $r->json('bottle.private.ratings.0.score100'));
        $stored = OwnerRating::query()->where('score_100', 61)->firstOrFail();
        $this->assertSame($this->secondHost->id, $stored->host_id);

        // Fiche du propriétaire : ses évaluations seulement ; celle du second hôte en lecture seule, nommée.
        $fiche = $this->api($this->owner, 'GET', "/bottles/{$b->uuid}")->assertOk();
        $this->assertNotContains(61, array_column($fiche->json('bottle.private.ratings'), 'score100'));
        $this->assertSame('Hôte fictif B', $fiche->json('bottle.private.otherHosts.0.name'));
        $this->assertSame(61, $fiche->json('bottle.private.otherHosts.0.ratings.0.score100'));
        $this->assertStringNotContainsString('second@test.invalid', $fiche->getContent());
    }

    public function test_a_host_never_modifies_or_deletes_the_other_hosts_rating(): void
    {
        $b = $this->bottle();
        $ownerRating = OwnerRating::query()->where('bottle_id', $b->id)->whereNull('host_id')->firstOrFail();
        $this->api($this->second, 'PUT', "/bottles/{$b->uuid}/ratings/{$ownerRating->id}", ['rated_on' => '2026-12-26', 'score_100' => 1])->assertNotFound();
        $this->api($this->second, 'DELETE', "/bottles/{$b->uuid}/ratings/{$ownerRating->id}")->assertNotFound();
        $this->assertNotSame(1, $ownerRating->fresh()->score_100);

        $this->api($this->second, 'POST', "/bottles/{$b->uuid}/ratings", ['rated_on' => '2026-12-26', 'score_100' => 62])->assertOk();
        $theirs = OwnerRating::query()->where('host_id', $this->secondHost->id)->firstOrFail();
        $this->api($this->owner, 'PUT', "/bottles/{$b->uuid}/ratings/{$theirs->id}", ['rated_on' => '2026-12-26', 'score_100' => 2])->assertNotFound();
        $this->api($this->owner, 'DELETE', "/bottles/{$b->uuid}/ratings/{$theirs->id}")->assertNotFound();
        $this->assertSame(62, $theirs->fresh()->score_100);
        // Chacun modifie la sienne.
        $this->api($this->second, 'PUT', "/bottles/{$b->uuid}/ratings/{$theirs->id}", ['rated_on' => '2026-12-26', 'score_100' => 63])->assertOk();
        $this->assertSame(63, $theirs->fresh()->score_100);
    }

    public function test_favorite_intent_and_notes_are_personal_market_price_stays_common(): void
    {
        $b = $this->bottle();
        $personal = fn () => [(bool) OwnerBottleNote::query()->where('bottle_id', $b->id)->value('favorite'), OwnerBottleNote::query()->where('bottle_id', $b->id)->value('repurchase_intent'), OwnerBottleNote::query()->where('bottle_id', $b->id)->value('notes')];
        $before = $personal();
        $this->api($this->second, 'PUT', "/bottles/{$b->uuid}/owner-note", ['favorite' => true, 'repurchase_intent' => 'no', 'notes' => 'Note privée B', 'market_price_chf' => 123])
            ->assertOk()->assertJsonPath('bottle.private.favorite', true)->assertJsonPath('bottle.private.notes', 'Note privée B');
        $this->assertSame($before, $personal());
        $this->assertSame('no', HostBottleNote::query()->where('host_id', $this->secondHost->id)->value('repurchase_intent'));

        $fiche = $this->api($this->owner, 'GET', "/bottles/{$b->uuid}")->assertOk();
        $this->assertEquals(123, $fiche->json('bottle.private.marketPriceChf'));
        $this->assertNotSame('Note privée B', $fiche->json('bottle.private.notes'));
        // Les notes libres de l'autre hôte ne sont jamais montrées ; son favori et son intention le sont, en lecture seule.
        $this->assertStringNotContainsString('Note privée B', $fiche->getContent());
        $this->assertTrue($fiche->json('bottle.private.otherHosts.0.favorite'));
        $this->assertSame('no', $fiche->json('bottle.private.otherHosts.0.repurchaseIntent'));

        // Intention saisie avec l'évaluation rapide : attribuée au même hôte.
        $this->api($this->second, 'POST', "/bottles/{$b->uuid}/ratings", ['rated_on' => '2026-12-26', 'score_100' => 70, 'repurchase_intent' => 'yes'])->assertOk();
        $this->assertSame('yes', HostBottleNote::query()->where('host_id', $this->secondHost->id)->value('repurchase_intent'));
        $this->assertSame($before, $personal());
    }

    public function test_profile_advice_and_statistics_are_individual(): void
    {
        $ownerProfile = $this->actingAs($this->owner)->getJson('/gestion/api/conseils/profil')->assertOk()->json('profile.basis');
        $secondProfile = $this->actingAs($this->second)->getJson('/gestion/api/conseils/profil')->assertOk()->json('profile.basis');
        $this->assertGreaterThan(0, $ownerProfile);
        $this->assertSame(0, $secondProfile);

        $ownerStats = $this->actingAs($this->owner)->getJson('/gestion/api/statistiques')->assertOk()->json('tastes.kpis.rated.count');
        $this->assertGreaterThan(0, $ownerStats);
        $this->assertSame(0, $this->actingAs($this->second)->getJson('/gestion/api/statistiques')->assertOk()->json('tastes.kpis.rated.count'));
    }

    public function test_the_card_never_shows_the_second_hosts_opinion(): void
    {
        Setting::put('show_owner_scores', true);
        Setting::put('show_owner_comments', true);
        $b = $this->bottle();
        $this->api($this->second, 'POST', "/bottles/{$b->uuid}/ratings", ['rated_on' => now()->toDateString(), 'score_100' => 64, 'comment' => 'CANARI-SECOND-HOTE'])->assertOk();
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $json = $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->getJson('/api/card/bottles')->assertOk()->getContent();
        $this->assertStringNotContainsString('CANARI-SECOND-HOTE', $json);
        $this->assertStringNotContainsString('"score":64', $json);
        $this->assertStringNotContainsString('Hôte fictif B', $json);
    }

    public function test_an_account_without_host_is_refused_and_hosts_list_shows_no_email(): void
    {
        $third = User::query()->create(['name' => 'X', 'email' => 'third@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $third->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($third)->getJson('/gestion/api/collection/evaluations')->assertForbidden();

        $list = $this->actingAs($this->second)->getJson('/gestion/api/hotes')->assertOk();
        $this->assertStringNotContainsString('@test.invalid', $list->getContent());
        $this->assertSame([true, false], array_column($list->json('hosts'), 'isOwner'));
        $this->assertSame([false, true], array_column($list->json('hosts'), 'me'));
        $this->assertTrue($list->json('secondEnabled'));

        // Chacun ne renomme que lui-même.
        $this->actingAs($this->second)->putJson('/gestion/api/hotes/moi', ['display_name' => 'Hôte B renommé', 'is_owner' => true])->assertOk();
        $this->assertSame('Hôte B renommé', $this->secondHost->fresh()->display_name);
        $this->assertFalse($this->secondHost->fresh()->is_owner);
        $this->assertNull(Host::owner()->display_name);
    }

    public function test_second_host_command_is_closed_by_default_and_bounded_when_opened(): void
    {
        config(['entretemps.hosts.second_enabled' => false]);
        $this->actingAs($this->owner)->getJson('/gestion/api/hotes')->assertOk(); // hôte principal rattaché
        $this->artisan('admin:add-host', ['email' => 'nouveau@test.invalid'])->assertFailed();
        $this->assertFalse(User::query()->where('email', 'nouveau@test.invalid')->exists());

        config(['entretemps.hosts.second_enabled' => true]);
        // Deux hôtes existent déjà : limite atteinte.
        $this->artisan('admin:add-host', ['email' => 'nouveau@test.invalid'])->assertFailed();

        // Après une restauration (liens remis à zéro), un compte existant est relié à l'hôte libre, sans recréer ses données.
        $this->secondHost->update(['user_id' => null]);
        $this->artisan('admin:add-host', ['email' => 'second@test.invalid'])
            ->expectsConfirmation('Relier le compte existant second@test.invalid au second hôte ?', 'yes')->assertSuccessful();
        $this->assertSame($this->second->id, $this->secondHost->fresh()->user_id);
        $this->assertSame(2, Host::query()->count());
    }

    public function test_recovery_commands_require_the_target_account_when_there_are_two(): void
    {
        $this->artisan('admin:passkeys:list')->assertFailed();
        $this->artisan('admin:passkeys:list', ['--email' => 'second@test.invalid'])->assertSuccessful();
    }

    public function test_backups_carry_hosts_without_any_account_link(): void
    {
        $this->assertContains('hosts', ExportFormat::TABLES);
        $this->assertContains('host_bottle_notes', ExportFormat::TABLES);
        $this->assertArrayHasKey('users', ExportFormat::EXCLUDED);
        $rows = (new TableDump(DB::connection(), storage_path('app/private')))->rows('hosts');
        $this->assertCount(2, $rows);
        $this->assertSame([null, null], array_column($rows, 'user_id'));
    }

    public function test_an_unlinked_or_disabled_account_is_refused_before_any_read_write_or_private_media(): void
    {
        $third = User::query()->create(['name' => 'X', 'email' => 'third@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $third->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $b = $this->bottle();
        $before = DB::table('acquisitions')->count();
        $media = Media::query()->firstOrFail();

        foreach ([$third, $this->second] as $i => $user) {
            if ($i === 1) {
                config(['entretemps.hosts.second_enabled' => false]); // second hôte verrouillé tant qu'il n'est pas activé
            }
            $this->actingAs($user)->getJson('/gestion/api/collection/bottles')->assertForbidden();
            $this->actingAs($user)->getJson('/gestion/api/statistiques')->assertForbidden();
            $this->actingAs($user)->postJson("/gestion/api/collection/bottles/{$b->uuid}/acquisitions", ['price_chf' => 10, 'acquired_on' => '2026-12-01'])->assertForbidden();
            $this->actingAs($user)->get('/gestion/collection')->assertForbidden();
            $this->actingAs($user)->get("/media/{$media->uuid}")->assertNotFound();
        }
        $this->assertSame($before, DB::table('acquisitions')->count(), 'aucune écriture commune avant le refus');
        // L'hôte principal garde son accès, y compris aux médias privés.
        $this->actingAs($this->owner)->getJson('/gestion/api/collection/bottles')->assertOk();
        $this->actingAs($this->owner)->get("/media/{$media->uuid}")->assertOk();
    }

    public function test_add_host_never_links_the_principal_account_and_a_host_is_never_deleted_into_the_history(): void
    {
        // Après une restauration : liens neutralisés, hôte principal pas encore rattaché.
        Host::query()->update(['user_id' => null]);
        $this->artisan('admin:add-host', ['email' => $this->owner->email])->assertFailed();
        $this->artisan('admin:add-host', ['email' => $this->second->email])->assertFailed();
        $this->assertNull($this->secondHost->fresh()->user_id);

        // Première connexion du compte principal : il reprend l'hôte principal ; le second se relie ensuite.
        $this->actingAs($this->owner)->getJson('/gestion/api/hotes')->assertOk();
        $this->artisan('admin:add-host', ['email' => $this->owner->email])->assertFailed();
        $this->artisan('admin:add-host', ['email' => $this->second->email])->expectsConfirmation("Relier le compte existant {$this->second->email} au second hôte ?", 'yes')->assertSuccessful();
        $this->assertSame($this->second->id, $this->secondHost->fresh()->user_id);

        OwnerRating::query()->create(['bottle_id' => $this->bottle()->id, 'host_id' => $this->secondHost->id, 'rated_on' => '2026-12-01', 'score_100' => 55]);
        try {
            $this->secondHost->delete();
            $this->fail('un hôte ayant des évaluations ne peut pas être supprimé');
        } catch (QueryException) {
            $this->assertSame(0, OwnerRating::query()->whereNull('host_id')->where('score_100', 55)->count());
        }
    }
}
