<?php

namespace Tests\Feature;

use App\Backup\CollectionCsv;
use App\Backup\TableDump;
use App\Models\Bottle;
use App\Models\Host;
use App\Models\HostBottleNote;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Lot 8b-2 : « L'avis des hôtes » sur la carte. Réglages indépendants par hôte (notes, commentaires,
 * favoris), privés par défaut ; exclusion d'une évaluation ; jamais d'adresse ni de moyenne ; second hôte
 * invisible tant qu'il n'est pas activé et relié. Identités fictives uniquement.
 */
class HostsCardOpinionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $second;

    private Host $secondHost;

    private Bottle $bottle;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(DemoSeeder::class);
        $this->owner = $this->makeAdmin();
        $this->second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $this->secondHost = Host::query()->create(['user_id' => $this->second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
        $this->bottle = Bottle::query()->onCard()->orderBy('name')->firstOrFail();
        // Une évaluation fictive par hôte, plus récente que l'historique de démonstration.
        OwnerRating::query()->create(['bottle_id' => $this->bottle->id, 'host_id' => null, 'rated_on' => now()->toDateString(), 'score_100' => 81, 'comment' => 'CANARI-HOTE-A']);
        OwnerRating::query()->create(['bottle_id' => $this->bottle->id, 'host_id' => $this->secondHost->id, 'rated_on' => now()->toDateString(), 'score_100' => 67, 'comment' => 'CANARI-HOTE-B']);
        HostBottleNote::query()->create(['bottle_id' => $this->bottle->id, 'host_id' => $this->secondHost->id, 'favorite' => true, 'notes' => 'CANARI-NOTE-B']);
        OwnerBottleNote::query()->updateOrCreate(['bottle_id' => $this->bottle->id], ['favorite' => true, 'notes' => 'CANARI-NOTE-A']);
    }

    /** @return array<int, array<string, mixed>>|null */
    private function opinions(): ?array
    {
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $json = $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->getJson('/api/card/bottles')->assertOk();
        $body = $json->getContent();
        foreach (['@test.invalid', 'CANARI-NOTE-A', 'CANARI-NOTE-B', 'repurchase', 'host_id', 'hiddenFromCard'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }

        return collect($json->json('bottles'))->firstWhere('id', $this->bottle->uuid)['hosts'] ?? null;
    }

    private function enableSecond(): void
    {
        config(['entretemps.hosts.second_enabled' => true]);
    }

    public function test_everything_is_private_by_default_for_both_hosts(): void
    {
        $this->enableSecond();
        $this->assertNull($this->opinions());
        $this->actingAs($this->second)->getJson('/gestion/api/hotes')->assertOk()
            ->assertJsonPath('myCard', ['scores' => false, 'comments' => false, 'favorites' => false]);
    }

    public function test_each_host_publishes_independently_under_their_name_without_average(): void
    {
        $this->enableSecond();
        $this->actingAs($this->owner)->putJson('/gestion/api/hotes/moi', ['card' => ['scores' => true]])->assertOk()
            ->assertJsonPath('myCard.scores', true);
        $this->assertSame([['key' => 'h1', 'name' => 'ton hôte', 'score' => 81, 'comment' => null, 'favorite' => null]], $this->opinions());
        // Le réglage du propriétaire reste celui de la v0.18 (compatibilité des sauvegardes et des écrans).
        $this->assertTrue(Setting::bool('show_owner_scores'));

        $this->actingAs($this->second)->putJson('/gestion/api/hotes/moi', ['card' => ['comments' => true, 'favorites' => true]])->assertOk();
        $this->assertSame([
            ['key' => 'h1', 'name' => 'ton hôte', 'score' => 81, 'comment' => null, 'favorite' => null],
            ['key' => 'h2', 'name' => 'Hôte fictif B', 'score' => null, 'comment' => 'CANARI-HOTE-B', 'favorite' => true],
        ], $this->opinions());
        // Le choix du second hôte ne touche pas ceux du propriétaire.
        $this->assertFalse(Setting::bool('show_owner_comments'));
        $this->assertFalse(Setting::bool('show_owner_favorites'));
    }

    public function test_the_second_host_disappears_when_disabled_or_unlinked(): void
    {
        $this->secondHost->update(['card_scores' => true, 'card_comments' => true, 'card_favorites' => true]);
        $this->assertNull($this->opinions(), 'second hôte non activé : rien sur la carte');

        $this->enableSecond();
        $this->assertSame('Hôte fictif B', $this->opinions()[0]['name']);

        $this->secondHost->update(['user_id' => null]);
        $this->assertNull($this->opinions(), 'compte délié (désactivation, restauration) : rien sur la carte');
    }

    public function test_one_rating_can_be_excluded_and_only_by_its_author(): void
    {
        $this->enableSecond();
        Setting::put('show_owner_scores', true);
        Setting::put('show_owner_comments', true);
        $latest = OwnerRating::query()->whereNull('host_id')->where('bottle_id', $this->bottle->id)->where('comment', 'CANARI-HOTE-A')->firstOrFail();
        $other = OwnerRating::query()->where('host_id', $this->secondHost->id)->firstOrFail();

        // Un hôte ne peut pas exclure (ni réintégrer) l'évaluation de l'autre.
        $this->actingAs($this->second)->putJson("/gestion/api/collection/bottles/{$this->bottle->uuid}/ratings/{$latest->id}/carte", ['hidden' => true])->assertNotFound();
        $this->actingAs($this->owner)->putJson("/gestion/api/collection/bottles/{$this->bottle->uuid}/ratings/{$other->id}/carte", ['hidden' => true])->assertNotFound();
        $this->assertFalse($latest->fresh()->hidden_from_card);

        $this->actingAs($this->owner)->putJson("/gestion/api/collection/bottles/{$this->bottle->uuid}/ratings/{$latest->id}/carte", ['hidden' => true])->assertOk()
            ->assertJsonPath('bottle.private.ratings.0.hiddenFromCard', true);
        $shown = $this->opinions();
        $this->assertNotSame('CANARI-HOTE-A', $shown[0]['comment'] ?? null, 'l\'évaluation exclue n\'apparaît plus');

        OwnerRating::query()->whereNull('host_id')->where('bottle_id', $this->bottle->id)->update(['hidden_from_card' => true]);
        $this->assertNull($this->opinions(), 'toutes exclues : plus rien pour cette bouteille');
    }

    public function test_a_host_cannot_change_the_other_hosts_settings(): void
    {
        $this->enableSecond();
        $this->actingAs($this->second)->putJson('/gestion/api/hotes/moi', ['card' => ['scores' => true], 'host_id' => Host::owner()->id, 'is_owner' => true])->assertOk();
        $this->assertFalse(Setting::bool('show_owner_scores'));
        $this->assertTrue($this->secondHost->fresh()->card_scores);
        $this->actingAs($this->second)->putJson('/gestion/api/hotes/moi', ['card' => ['email' => true]])->assertUnprocessable();
    }

    public function test_admin_preview_shows_both_hosts_but_never_the_private_notes(): void
    {
        $this->enableSecond();
        $preview = $this->actingAs($this->owner)->getJson("/gestion/api/collection/bottles/{$this->bottle->uuid}")->assertOk();
        $names = array_column($preview->json('bottle.card.hosts'), 'name');
        $this->assertSame(['ton hôte', 'Hôte fictif B'], $names);
        $this->assertStringNotContainsString('CANARI-NOTE-B', json_encode($preview->json('bottle.card')));
    }

    public function test_the_hosts_card_lists_every_reference_with_ones_own_state_and_no_free_notes(): void
    {
        $this->enableSecond();
        $url = '/gestion/api/collection/carte';
        $this->bottle->forceFill(['published_at' => null])->save();
        $finished = Bottle::query()->whereKeyNot($this->bottle->id)->firstOrFail();
        $finished->forceFill(['status' => Bottle::STATUS_FINISHED, 'archived_at' => now()])->save();

        $mine = $this->actingAs($this->owner)->getJson($url)->assertOk();
        $this->assertCount(Bottle::query()->count(), $mine->json('bottles'));
        $this->assertSame(['status' => 'available', 'published' => false, 'score' => 81, 'favorite' => true], $mine->json('own.'.$this->bottle->uuid));
        $this->assertSame('finished', $mine->json("own.{$finished->uuid}.status"));
        foreach (['CANARI-NOTE-A', 'CANARI-NOTE-B', '@test.invalid', 'priceChf', 'repurchase'] as $private) {
            $this->assertStringNotContainsString($private, $mine->getContent());
        }
        // Chaque hôte y voit sa propre note, jamais une moyenne.
        $this->assertSame(67, $this->actingAs($this->second)->getJson($url)->assertOk()->json("own.{$this->bottle->uuid}.score"));

        // Une session de carte n'y a pas accès.
        auth()->logout();
        [, $token] = $this->newLink();
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->openCardSession($token))->getJson($url)->assertUnauthorized();
    }

    public function test_visibility_choices_and_exclusions_are_in_the_backup(): void
    {
        $this->secondHost->update(['card_comments' => true]);
        OwnerRating::query()->where('host_id', $this->secondHost->id)->update(['hidden_from_card' => true]);
        $dump = new TableDump(DB::connection(), storage_path('app/private'));
        $host = collect($dump->rows('hosts'))->firstWhere('id', $this->secondHost->id);
        $this->assertSame(1, (int) $host['card_comments']);
        $this->assertNull($dump->neutral('hosts', $host)['user_id']);
        $this->assertContains(1, array_map('intval', array_column($dump->rows('owner_ratings'), 'hidden_from_card')));
    }

    public function test_the_spreadsheet_export_carries_both_hosts_ratings_but_not_the_second_hosts_free_notes(): void
    {
        HostBottleNote::query()->where('host_id', $this->secondHost->id)->update(['repurchase_intent' => 'maybe']);
        $csv = (new CollectionCsv(DB::connection()))->build();
        $lines = array_map(fn ($l) => str_getcsv($l, ';', '"', ''), array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF"))));
        $header = $lines[0];
        $row = collect($lines)->first(fn ($l) => in_array($this->bottle->uuid, $l, true));
        $cell = fn (string $name) => $row[array_search($name, $header, true)];
        $this->assertSame('81', $cell('Dernière note /100'));
        $this->assertSame('67', $cell('Second hôte : dernière note /100'));
        $this->assertSame('CANARI-HOTE-B', $cell('Second hôte : commentaire'));
        $this->assertSame('oui', $cell('Second hôte : favori'));
        $this->assertSame('peut-être', $cell('Second hôte : intention de racheter'));
        $this->assertSame('Identifiant', $header[20], 'colonnes existantes à leur place');
        $this->assertStringNotContainsString('CANARI-NOTE-B', $csv);
        $this->assertStringNotContainsString('@test.invalid', $csv);
    }

    public function test_the_legacy_settings_route_is_reserved_to_the_principal_host(): void
    {
        $this->enableSecond();
        $this->actingAs($this->second)->putJson('/gestion/api/collection/settings', ['show_owner_scores' => true])->assertForbidden();
        $this->actingAs($this->second)->getJson('/gestion/api/collection/settings')->assertForbidden();
        $this->assertFalse(Setting::bool('show_owner_scores'));
        $this->actingAs($this->owner)->putJson('/gestion/api/collection/settings', ['show_owner_scores' => true])->assertOk();
        $this->assertTrue(Setting::bool('show_owner_scores'));
        // Le second hôte ne masque pas non plus l'avis du principal par cette voie.
        $this->actingAs($this->second)->putJson('/gestion/api/collection/settings', ['show_owner_scores' => false])->assertForbidden();
        $this->assertTrue(Setting::bool('show_owner_scores'));
    }

    public function test_two_identical_display_names_stay_two_distinct_authors(): void
    {
        $this->enableSecond();
        Host::owner()->update(['display_name' => 'Hôte fictif B']);
        Setting::put('show_owner_comments', true);
        $this->secondHost->update(['card_scores' => true]);
        $this->assertSame([
            ['key' => 'h1', 'name' => 'Hôte fictif B', 'score' => null, 'comment' => 'CANARI-HOTE-A', 'favorite' => null],
            ['key' => 'h2', 'name' => 'Hôte fictif B', 'score' => 67, 'comment' => null, 'favorite' => null],
        ], $this->opinions());
    }
}
