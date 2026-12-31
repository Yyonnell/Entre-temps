<?php

namespace Tests\Feature;

use App\Backup\ExportFormat;
use App\Models\Bottle;
use App\Models\Guest;
use App\Models\GuestSession;
use App\Models\GuestTasting;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 3c (décision 0021) : dégustations et favoris de Mon carnet, isolés par invité. */
class GuestNotebookTest extends TestCase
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

    /** Identité ouverte directement (le parcours par lien est couvert par GuestIdentityTest). */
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

    private function bottle(string $name = 'Glen d’Or 18 ans'): Bottle
    {
        return Bottle::query()->where('name', $name)->firstOrFail();
    }

    private function today(): string
    {
        return Carbon::now('Europe/Zurich')->format('Y-m-d');
    }

    private function taste(string $cookie, Bottle $bottle, array $extra = [])
    {
        return $this->as($cookie)->postJson('/api/card/moi/carnet/degustations', $extra + [
            'bottle' => $bottle->uuid, 'tasted_on' => $this->today(), 'client_key' => (string) Str::uuid(),
        ]);
    }

    public function test_notebook_requires_card_access_and_identity(): void
    {
        $this->getJson('/api/card/moi/carnet')->assertUnauthorized()->assertJson(['error' => 'card_access_required']);
        $this->unencryptedCookies = [];
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->card)
            ->getJson('/api/card/moi/carnet')->assertUnauthorized()->assertJson(['error' => 'guest_identity_required']);

        config(['entretemps.guest.notebook' => false]);
        $this->as($this->identify('a@exemple.ch'))->getJson('/api/card/moi/carnet')->assertNotFound();
    }

    public function test_tasting_without_rating_then_completed_and_a_second_distinct_opinion(): void
    {
        $cookie = $this->identify('invite@exemple.ch');
        $glen = $this->bottle();

        $first = $this->taste($cookie, $glen, ['tasted_on' => '2025-12-20'])->assertCreated()
            ->assertJsonPath('tasting.rating', null)->assertJsonPath('tasting.bottle.state', 'available')->json('tasting.id');

        // Compléter l'avis manquant : la même dégustation est modifiée, pas dupliquée.
        $this->as($cookie)->putJson("/api/card/moi/carnet/degustations/{$first}", [
            'tasted_on' => '2025-12-20', 'rating' => 4, 'comment' => '  Superbe finale.  ', 'flavors' => ['fruite', 'boise'],
        ])->assertOk()->assertJsonPath('tasting.rating', 4)->assertJsonPath('tasting.comment', 'Superbe finale.');

        // Nouvel avis un an plus tard : distinct, l'ancien est conservé.
        $this->taste($cookie, $glen, ['rating' => 5])->assertCreated();

        $list = $this->as($cookie)->getJson('/api/card/moi/carnet')->assertOk()->json('tastings');
        $this->assertCount(2, $list);
        $this->assertSame([5, 4], array_column($list, 'rating'));
        $this->assertSame([$this->today(), '2025-12-20'], array_column($list, 'tastedOn'));
        $this->assertSame(2, GuestTasting::query()->count());
    }

    /** Décision 0094 : toute nouvelle évaluation est visible des hôtes, sans choix ; ce qui était privé le reste. */
    public function test_a_new_evaluation_is_shown_to_the_hosts_and_an_older_private_one_stays_private(): void
    {
        $alice = $this->identify('alice@exemple.ch');
        [$a, $b] = [$this->bottle(), $this->bottle('Kumo Harmony')];
        $url = '/api/card/moi/carnet/degustations';
        $entry = fn (string $id) => GuestTasting::query()->where('uuid', $id)->sole();
        $today = '2026-12-01';

        // Bouteille gardée sans avis : rien à montrer. Évaluée ensuite par une page qui l'annonce : visible, quel que soit un ancien choix resté dans la saisie.
        $kept = $this->as($alice)->postJson($url, ['bottle' => $a->uuid, 'client_key' => (string) Str::uuid(), 'tasted_on' => $today])->assertCreated()->json('tasting');
        $this->assertTrue($kept['isPrivate']);
        $this->assertSame(0, GuestTasting::query()->visibleToHosts()->count());
        $this->as($alice)->putJson("{$url}/{$kept['id']}", ['tasted_on' => $today, 'rating' => 4, 'private' => true, 'informed' => true])->assertOk()->assertJsonPath('tasting.isPrivate', false);
        $this->as($alice)->putJson("{$url}/{$kept['id']}", ['tasted_on' => $today, 'rating' => 5, 'informed' => true])->assertOk()->assertJsonPath('tasting.isPrivate', false);
        // Avis effacé : la bouteille reste au carnet, plus rien n'est montré.
        $this->as($alice)->putJson("{$url}/{$kept['id']}", ['tasted_on' => $today])->assertOk()->assertJsonPath('tasting.isPrivate', true);

        // « J'ai dégusté » du même jour complète l'entrée en attente et la rend visible.
        $again = $this->as($alice)->postJson($url, ['bottle' => $a->uuid, 'client_key' => (string) Str::uuid(), 'tasted_on' => $today, 'comment' => 'Miel', 'informed' => true])->assertOk()->json('tasting');
        $this->assertSame([$kept['id'], false], [$again['id'], $again['isPrivate']]);

        // Évaluation privée d'avant : la corriger ne la montre pas.
        $old = $this->as($alice)->postJson($url, ['bottle' => $b->uuid, 'client_key' => (string) Str::uuid(), 'tasted_on' => $today, 'rating' => 2])->assertCreated()->assertJsonPath('tasting.isPrivate', false)->json('tasting');
        $entry($old['id'])->forceFill(['is_private' => true])->save();
        $this->as($alice)->putJson("{$url}/{$old['id']}", ['tasted_on' => $today, 'rating' => 3, 'private' => false, 'informed' => true])->assertOk()->assertJsonPath('tasting.isPrivate', true);
        $this->assertSame([$a->id], GuestTasting::query()->visibleToHosts()->pluck('bottle_id')->all());
    }

    /** Décision 0094 : une page chargée avant la règle n'a pas annoncé que l'avis serait vu ; elle ne le montre jamais contre sa promesse. */
    public function test_a_page_loaded_before_the_rule_never_shows_what_it_promised_to_hide(): void
    {
        $alice = $this->identify('alice@exemple.ch');
        $url = '/api/card/moi/carnet/degustations';
        $day = '2026-12-01';
        $keep = fn (Bottle $b, array $extra = []) => $this->as($alice)->postJson($url, $extra + ['bottle' => $b->uuid, 'client_key' => (string) Str::uuid(), 'tasted_on' => $day])->assertSuccessful()->json('tasting');
        $put = fn (string $id, array $d) => $this->as($alice)->putJson("{$url}/{$id}", $d + ['tasted_on' => $day]);
        [$a, $b, $c] = [$this->bottle(), $this->bottle('Kumo Harmony'), $this->bottle('Casa Azur Reposado')];

        // Première évaluation demandée privée : refusée avec un message que l'ancienne page affiche, rien n'est enregistré.
        $id = $keep($a)['id'];
        $put($id, ['rating' => 4, 'private' => true])->assertUnprocessable()->assertJsonValidationErrors(['private' => 'Recharge la page']);
        $this->assertNull(GuestTasting::query()->where('uuid', $id)->sole()->rating);
        // Sans choix exprimé : gardée comme elle était. Choix explicite de la montrer : suivi.
        $put($id, ['rating' => 4])->assertOk()->assertJsonPath('tasting.isPrivate', true);
        $put($id, ['rating' => 5, 'private' => true])->assertOk()->assertJsonPath('tasting.isPrivate', true);
        $put($id, ['rating' => 5, 'private' => false])->assertOk()->assertJsonPath('tasting.isPrivate', false);
        // Déjà visible, demandée privée : refusée, jamais ignorée en silence.
        $put($id, ['rating' => 1, 'private' => true])->assertUnprocessable();
        $this->assertSame(5, GuestTasting::query()->where('uuid', $id)->sole()->rating);

        // Entrée en attente complétée par « J'ai dégusté » : visible seulement si la page l'annonce.
        $keep($b);
        $this->assertTrue($keep($b, ['rating' => 3])['isPrivate']);
        $keep($c);
        $this->assertFalse($keep($c, ['rating' => 3, 'informed' => true])['isPrivate']);
    }

    public function test_repeated_submission_with_the_same_device_key_creates_no_duplicate(): void
    {
        $cookie = $this->identify('invite@exemple.ch');
        $key = (string) Str::uuid();
        $payload = ['bottle' => $this->bottle()->uuid, 'tasted_on' => $this->today(), 'client_key' => $key];

        $id = $this->as($cookie)->postJson('/api/card/moi/carnet/degustations', $payload)->assertCreated()->json('tasting.id');
        $this->as($cookie)->postJson('/api/card/moi/carnet/degustations', $payload)->assertOk()->assertJsonPath('tasting.id', $id);
        $this->assertSame(1, GuestTasting::query()->count());
    }

    public function test_validation_of_date_rating_flavors_and_availability(): void
    {
        $cookie = $this->identify('invite@exemple.ch');
        $glen = $this->bottle();
        $tomorrow = Carbon::now('Europe/Zurich')->addDay()->format('Y-m-d');

        $this->taste($cookie, $glen, ['tasted_on' => $tomorrow])->assertUnprocessable()->assertJsonValidationErrors('tasted_on');
        $this->taste($cookie, $glen, ['rating' => 6])->assertUnprocessable()->assertJsonValidationErrors('rating');
        $this->taste($cookie, $glen, ['flavors' => ['inconnu']])->assertUnprocessable()->assertJsonValidationErrors('flavors.0');
        $this->taste($cookie, $glen, ['comment' => str_repeat('x', 2001)])->assertUnprocessable();

        $glen->forceFill(['status' => Bottle::STATUS_FINISHED])->save();
        $this->taste($cookie, $glen)->assertNotFound();
        $this->as($cookie)->putJson('/api/card/moi/carnet/favoris/'.$glen->uuid)->assertNotFound();
        $this->as($cookie)->postJson('/api/card/moi/carnet/degustations', [
            'bottle' => (string) Str::uuid(), 'tasted_on' => $this->today(), 'client_key' => (string) Str::uuid(),
        ])->assertNotFound();
    }

    public function test_finished_reference_stays_in_the_notebook_marked_without_exposing_its_id(): void
    {
        $cookie = $this->identify('invite@exemple.ch');
        $glen = $this->bottle();
        $this->taste($cookie, $glen, ['rating' => 3])->assertCreated();
        $this->as($cookie)->putJson('/api/card/moi/carnet/favoris/'.$glen->uuid)->assertOk();
        $this->as($cookie)->putJson('/api/card/moi/carnet/favoris/'.$glen->uuid)->assertOk();
        $this->assertSame(1, \DB::table('guest_favorites')->count());

        // Repère opaque : le même avant et après, pour réunir ses évaluations.
        $key = $this->as($cookie)->getJson('/api/card/moi/carnet')->assertOk()->json('tastings.0.bottle.key');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $key);
        $glen->forceFill(['status' => Bottle::STATUS_FINISHED])->save();

        $carnet = $this->as($cookie)->getJson('/api/card/moi/carnet')->assertOk();
        $carnet->assertJsonPath('tastings.0.bottle', ['id' => null, 'key' => $key, 'name' => 'Glen d’Or 18 ans', 'state' => 'finished']);
        $carnet->assertJsonPath('favorites.0.bottle', ['id' => null, 'key' => $key, 'name' => 'Glen d’Or 18 ans', 'state' => 'finished']);
        $this->assertStringNotContainsString($glen->uuid, $carnet->getContent());

        // Le favori d'une référence terminée se retire par son identifiant propre, par son seul propriétaire.
        $favorite = $carnet->json('favorites.0.id');
        $other = $this->identify('autre@exemple.ch');
        $this->as($other)->deleteJson('/api/card/moi/carnet/favoris-enregistres/'.$favorite)->assertNotFound();
        $this->as($cookie)->deleteJson('/api/card/moi/carnet/favoris/'.$glen->uuid)->assertNotFound();
        $this->as($cookie)->deleteJson('/api/card/moi/carnet/favoris-enregistres/'.$favorite)->assertOk();
        $this->as($cookie)->getJson('/api/card/moi/carnet')->assertJson(['favorites' => []]);
    }

    public function test_deleted_reference_keeps_its_name_in_the_notebook(): void
    {
        $cookie = $this->identify('invite@exemple.ch');
        $glen = $this->bottle();
        $this->taste($cookie, $glen)->assertCreated();
        GuestTasting::query()->update(['bottle_id' => null]);

        $this->as($cookie)->getJson('/api/card/moi/carnet')
            ->assertJsonPath('tastings.0.bottle', ['id' => null, 'key' => null, 'name' => 'Glen d’Or 18 ans', 'state' => 'removed']);
    }

    public function test_two_guests_never_see_or_change_each_other(): void
    {
        $alice = $this->identify('alice@exemple.ch');
        $bob = $this->identify('bob@exemple.ch');
        $glen = $this->bottle();

        $id = $this->taste($alice, $glen, ['rating' => 5, 'comment' => 'Commentaire privé d’Alice'])->json('tasting.id');
        $this->as($alice)->putJson('/api/card/moi/carnet/favoris/'.$glen->uuid)->assertOk();

        $bobView = $this->as($bob)->getJson('/api/card/moi/carnet')->assertOk()->assertJson(['tastings' => [], 'favorites' => []]);
        $this->assertStringNotContainsString('Alice', $bobView->getContent());

        $this->as($bob)->putJson("/api/card/moi/carnet/degustations/{$id}", ['tasted_on' => $this->today(), 'rating' => 1])->assertNotFound();
        $this->as($bob)->deleteJson("/api/card/moi/carnet/degustations/{$id}")->assertNotFound();
        $this->as($bob)->getJson('/api/card/moi/carnet/export')->assertOk()->assertJson(['email' => 'bob@exemple.ch', 'tastings' => []]);

        $this->assertSame(5, GuestTasting::query()->where('uuid', $id)->value('rating'));
        // La carte publique ne révèle rien des carnets.
        $card = $this->as($bob)->getJson('/api/card/bottles')->assertOk()->getContent();
        $this->assertStringNotContainsString('Alice', $card);
    }

    public function test_delete_and_export_my_notebook(): void
    {
        $cookie = $this->identify('invite@exemple.ch');
        $id = $this->taste($cookie, $this->bottle(), ['comment' => 'À revoir'])->json('tasting.id');

        $export = $this->as($cookie)->get('/api/card/moi/carnet/export')->assertOk();
        $this->assertStringContainsString('attachment', (string) $export->headers->get('Content-Disposition'));
        $this->assertSame('entre-temps-mon-carnet', $export->json('format'));
        $this->assertSame('À revoir', $export->json('tastings.0.comment'));

        $this->as($cookie)->deleteJson("/api/card/moi/carnet/degustations/{$id}")->assertOk();
        $this->assertSame(0, GuestTasting::query()->count());
    }

    public function test_erasing_the_guest_erases_tastings_and_favorites(): void
    {
        $cookie = $this->identify('invite@exemple.ch');
        $glen = $this->bottle();
        $this->taste($cookie, $glen)->assertCreated();
        $this->as($cookie)->putJson('/api/card/moi/carnet/favoris/'.$glen->uuid)->assertOk();

        $this->as($cookie)->deleteJson('/api/card/moi')->assertOk();
        $this->assertSame(0, GuestTasting::query()->count());
        $this->assertSame(0, \DB::table('guest_favorites')->count());
    }

    public function test_a_tab_showing_another_notebook_can_neither_read_nor_write(): void
    {
        $alice = $this->identify('alice@exemple.ch');
        $aliceRef = Guest::query()->where('email', 'alice@exemple.ch')->sole()->interfaceRef();
        $bob = $this->identify('bob@exemple.ch');
        $glen = $this->bottle();

        // L'onglet affiche encore le carnet d'Alice, mais le cookie désigne désormais Bob.
        $this->as($bob)->withHeader('X-Carnet-Ref', $aliceRef)->getJson('/api/card/moi/carnet')->assertStatus(409)->assertJson(['error' => 'guest_changed']);
        $this->as($bob)->withHeader('X-Carnet-Ref', $aliceRef)->postJson('/api/card/moi/carnet/degustations', [
            'bottle' => $glen->uuid, 'tasted_on' => $this->today(), 'client_key' => (string) Str::uuid(),
        ])->assertStatus(409);
        $this->as($bob)->withoutHeader('X-Carnet-Ref')->get('/api/card/moi/carnet/export?ref='.$aliceRef)->assertStatus(409);
        $this->as($bob)->withoutHeader('X-Carnet-Ref')->get('/api/card/moi/carnet/export')->assertStatus(409);
        $this->assertSame(0, GuestTasting::query()->count());

        // Le bon repère passe ; il n'authentifie pas pour autant (cookie toujours exigé).
        $this->as($alice)->withHeader('X-Carnet-Ref', $aliceRef)->getJson('/api/card/moi/carnet')->assertOk();
        $this->unencryptedCookies = [];
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->card)
            ->withHeader('X-Carnet-Ref', $aliceRef)->getJson('/api/card/moi/carnet')->assertUnauthorized();
    }

    public function test_notebook_survives_backups(): void
    {
        $this->assertContains('guest_tastings', ExportFormat::TABLES);
        $this->assertContains('guest_favorites', ExportFormat::TABLES);
        $this->assertNotContains('guest_tastings', ExportFormat::PURGED_ON_RESTORE);
    }
}
