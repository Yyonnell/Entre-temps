<?php

namespace Tests\Feature;

use App\Backup\ExportFormat;
use App\Models\Bottle;
use App\Models\Guest;
use App\Models\GuestSession;
use App\Models\TastingEvent;
use App\Models\User;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 6e-2 (CDC v0.17 §6, décision 0038) : participation des invités identifiés aux dégustations organisées. */
class TastingParticipationTest extends TestCase
{
    use RefreshDatabase;

    private string $card;

    private User $admin;

    private string $base = '/api/card/moi/degustations-organisees';

    protected function setUp(): void
    {
        parent::setUp();
        config(['entretemps.guest.notebook' => true]);
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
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
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->unencryptedCookies = [];
        $this->withCredentials()
            ->withUnencryptedCookie(config('entretemps.card_cookie'), $this->card)
            ->withUnencryptedCookie(config('entretemps.guest.cookie'), $guestCookie);
        $guest = GuestSession::query()->where('session_hash', CardAccess::hash($guestCookie))->firstOrFail()->guest;
        $this->withHeader('X-Carnet-Ref', $guest->interfaceRef());

        return $this;
    }

    private function admin(): static
    {
        $this->unencryptedCookies = [];

        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()]);
    }

    /** Événement à l'aveugle de deux références, en cours, et l'URL de son lien de participation. */
    private function event(string $mode = 'aveugle'): array
    {
        $a = '/gestion/api/degustations';
        $e = $this->admin()->postJson($a, ['title' => 'Soirée', 'held_on' => now('Europe/Zurich')->toDateString(), 'mode' => $mode])->assertCreated()->json('event');
        foreach (['Glen d’Or 18 ans', 'Kumo Harmony'] as $name) {
            $this->admin()->postJson("{$a}/{$e['id']}/bouteilles", ['bottle' => Bottle::query()->where('name', $name)->value('uuid')])->assertCreated();
        }
        $this->admin()->putJson("{$a}/{$e['id']}", ['title' => 'Soirée', 'mode' => $mode, 'status' => 'en_cours'])->assertOk();
        $link = $this->admin()->postJson("{$a}/{$e['id']}/lien")->assertCreated();
        $this->assertStringContainsString('<svg', $link->json('qr'));
        $token = Str::after($link->json('url'), '#degustation=');

        return [$e['id'], $token];
    }

    public function test_joining_needs_a_valid_link_and_shows_no_identity_before_reveal(): void
    {
        [$id, $token] = $this->event();
        $ana = $this->identify('ana@exemple.ch');
        // Un identifiant d'événement n'est pas une autorisation : sans inscription, 404.
        $this->as($ana)->getJson("{$this->base}/{$id}")->assertNotFound();
        $this->as($ana)->postJson("{$this->base}/rejoindre", ['token' => str_repeat('a', 43)])->assertUnprocessable();

        $r = $this->as($ana)->postJson("{$this->base}/rejoindre", ['token' => $token])->assertCreated();
        $this->assertSame([1, 2], array_column($r->json('event.glasses'), 'position'));
        $body = $r->getContent();
        foreach (['Glen d’Or', 'Kumo', Bottle::query()->where('name', 'Kumo Harmony')->value('uuid')] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertSame(['Soirée'], array_column($this->as($ana)->getJson($this->base)->assertOk()->json('events'), 'title'));
        // Rejoindre deux fois ne crée qu'une inscription.
        $this->as($ana)->postJson("{$this->base}/rejoindre", ['token' => $token])->assertCreated();
        $this->assertSame(1, TastingEvent::query()->where('uuid', $id)->firstOrFail()->participants()->count());

        // Le catalogue ne liste pas une référence encore masquée ; « Me conseiller » est suspendu.
        $this->as($ana)->getJson('/api/card/bottles')->assertOk()->assertJsonPath('suggestion_exclusions', [])->assertJsonPath('advisor_paused', true);
        config(['entretemps.guest.notebook' => false]);
        $this->getJson('/api/card/bottles')->assertOk()->assertJsonPath('advisor_paused', false);
        $this->getJson('/api/card/conseil')->assertOk()->assertExactJson(['advisor_paused' => false, 'suggestion_exclusions' => [], 'ai_advisor' => false, 'ai_advisor_paused' => false]);
        config(['entretemps.guest.notebook' => true]);
        // État léger revérifié par « Me conseiller » : la pause seule, sans aucune donnée de bouteille.
        $this->getJson('/api/card/conseil')->assertOk()->assertExactJson(['advisor_paused' => true, 'suggestion_exclusions' => [], 'ai_advisor' => false, 'ai_advisor_paused' => false]);
        // Lot 9D : « Demander au sommelier » est suspendu de même, sans rien dévoiler de la sélection.
        config(['entretemps.guest_ai.enabled' => true]);
        $r = $this->postJson('/api/card/conseil/sommelier', ['text' => 'un whisky japonais'])->assertStatus(409);
        $this->assertStringNotContainsString('Kumo', $r->getContent());
    }

    public function test_the_advisor_state_requires_the_card_session(): void
    {
        $this->getJson('/api/card/conseil')->assertUnauthorized();
    }

    public function test_ratings_are_private_until_the_end_then_shown_as_group_results(): void
    {
        [$id, $token] = $this->event();
        $ana = $this->identify('ana@exemple.ch');
        $ben = $this->identify('ben@exemple.ch');
        foreach ([$ana, $ben] as $g) {
            $this->as($g)->postJson("{$this->base}/rejoindre", ['token' => $token])->assertCreated();
        }
        $this->as($ana)->putJson("{$this->base}/{$id}/verres/1", ['rating' => 5, 'comment' => ' Superbe '])->assertOk()
            ->assertJsonPath('event.glasses.0.rating', 5)->assertJsonPath('event.glasses.0.comment', 'Superbe');
        $this->as($ben)->putJson("{$this->base}/{$id}/verres/1", ['rating' => 3])->assertOk()
            ->assertJsonPath('event.glasses.0.rating', 3)->assertJsonMissingPath('event.glasses.0.results');
        $this->as($ben)->putJson("{$this->base}/{$id}/verres/9", ['rating' => 3])->assertNotFound();
        $this->as($ben)->putJson("{$this->base}/{$id}/verres/1", ['rating' => 9])->assertUnprocessable();

        // Lionel voit les résultats du groupe, sans nom ; ses propres évaluations ne sont pas touchées.
        $admin = $this->admin()->getJson("/gestion/api/degustations/{$id}")->assertOk();
        $this->assertSame(['count' => 2, 'unrated' => 0, 'average' => 4, 'favourites' => 1, 'skipped' => 0, 'missing' => 0, 'aromas' => [], 'comments' => ['Superbe']], $admin->json('event.items.0.results'));
        $this->assertSame(2, $admin->json('event.participants'));
        $this->assertStringNotContainsString('ana@exemple.ch', $admin->getContent());

        // Fin : tout est dévoilé, résultats visibles des participants, appréciations closes, lien révoqué.
        $this->admin()->putJson("/gestion/api/degustations/{$id}", ['title' => 'Soirée', 'mode' => 'aveugle', 'status' => 'terminee'])->assertOk()->assertJsonPath('event.link_active', false);
        $end = $this->as($ben)->getJson("{$this->base}/{$id}")->assertOk();
        $end->assertJsonPath('event.glasses.0.name', 'Glen d’Or 18 ans')->assertJsonPath('event.glasses.0.results.count', 2)
            // Deux notes : une moyenne donnerait à chacun celle de l'autre, même la soirée finie.
            ->assertJsonPath('event.glasses.0.results.average', null)->assertJsonPath('event.glasses.0.results.favourites', 0);
        $this->assertArrayNotHasKey('comments', $end->json('event.glasses.0.results'));
        $this->as($ben)->putJson("{$this->base}/{$id}/verres/1", ['rating' => 4])->assertUnprocessable();
        $this->as($this->identify('cleo@exemple.ch'))->postJson("{$this->base}/rejoindre", ['token' => $token])->assertUnprocessable()
            ->assertJsonPath('errors.token.0', 'Cette dégustation est terminée.')->assertJsonMissing(['title' => 'Soirée']);
        // Un participant déjà inscrit la retrouve en scannant de nouveau le même QR.
        $this->as($ben)->postJson("{$this->base}/rejoindre", ['token' => $token])->assertCreated()->assertJsonPath('event.status', 'terminee');
    }

    public function test_a_renewed_link_refuses_newcomers_but_not_participants(): void
    {
        [$id, $token] = $this->event();
        $ana = $this->identify('ana@exemple.ch');
        $this->as($ana)->postJson("{$this->base}/rejoindre", ['token' => $token])->assertCreated();
        $this->admin()->postJson("/gestion/api/degustations/{$id}/lien")->assertCreated();

        $this->as($this->identify('cleo@exemple.ch'))->postJson("{$this->base}/rejoindre", ['token' => $token])->assertUnprocessable()
            ->assertJsonPath('errors.token.0', 'Ce QR de dégustation n’est plus valable. Demande le nouveau à ton hôte.');
        $this->as($ana)->postJson("{$this->base}/rejoindre", ['token' => $token])->assertCreated();
        $this->assertSame(1, TastingEvent::query()->where('uuid', $id)->firstOrFail()->participants()->count());
    }

    public function test_finished_events_cannot_be_reopened_or_remasked(): void
    {
        [$id] = $this->event('progressive');
        $a = "/gestion/api/degustations/{$id}";
        $item = $this->admin()->getJson($a)->json('event.items.0.item');
        $this->admin()->putJson($a, ['title' => 'Soirée', 'mode' => 'progressive', 'status' => 'terminee'])->assertOk();
        $this->admin()->putJson($a, ['title' => 'Soirée', 'mode' => 'progressive', 'status' => 'en_cours'])->assertUnprocessable();
        $this->admin()->putJson($a, ['title' => 'Soirée', 'mode' => 'aveugle', 'status' => 'terminee'])->assertUnprocessable();
        $this->admin()->putJson("{$a}/bouteilles/{$item}/revelation", ['revealed' => false])->assertUnprocessable();
        $this->admin()->postJson("{$a}/lien")->assertUnprocessable();
        $this->assertTrue($this->admin()->getJson($a)->json('event.items.0.revealed'));
        // Le titre et les notes restent modifiables.
        $this->admin()->putJson($a, ['title' => 'Soirée tourbe', 'mode' => 'progressive', 'status' => 'terminee', 'notes' => 'Belle soirée'])->assertOk();
    }

    public function test_revealed_glass_joins_the_notebook_on_explicit_request_and_leaves_suggestions(): void
    {
        [$id, $token] = $this->event();
        $ana = $this->identify('ana@exemple.ch');
        $this->as($ana)->postJson("{$this->base}/rejoindre", ['token' => $token])->assertCreated();
        $this->as($ana)->putJson("{$this->base}/{$id}/verres/1", ['rating' => 4, 'comment' => 'Fumé'])->assertOk();
        // Joindre ne crée aucune dégustation ; un verre masqué ne peut pas rejoindre le carnet.
        $this->assertSame(0, Guest::query()->where('email', 'ana@exemple.ch')->firstOrFail()->tastings()->count());
        $this->as($ana)->postJson("{$this->base}/{$id}/verres/1/carnet")->assertUnprocessable();

        $this->admin()->postJson("/gestion/api/degustations/{$id}/revelation-suivante")->assertOk();
        $glen = Bottle::query()->where('name', 'Glen d’Or 18 ans')->value('uuid');
        $this->as($ana)->getJson('/api/card/bottles')->assertOk()->assertJsonPath('suggestion_exclusions', [$glen]);
        // Ordre changé depuis l'affichage : le repère d'un autre verre est refusé. Le verre dévoilé, déjà apprécié, est entré de lui-même (décision 0076).
        $keys = array_column($this->as($ana)->getJson("{$this->base}/{$id}")->assertOk()->json('event.glasses'), 'key');
        $this->as($ana)->postJson("{$this->base}/{$id}/verres/1/carnet", ['glass' => $keys[1]])->assertUnprocessable()->assertJsonValidationErrors('glass');
        $r = $this->as($ana)->postJson("{$this->base}/{$id}/verres/1/carnet", ['glass' => $keys[0]])->assertOk()->assertJsonPath('event.glasses.0.in_notebook', true);
        $r->assertJsonPath('event.glasses.0.bottle', $glen);
        $this->as($ana)->postJson("{$this->base}/{$id}/verres/1/carnet")->assertOk();
        $tastings = Guest::query()->where('email', 'ana@exemple.ch')->firstOrFail()->tastings()->get();
        $this->assertCount(1, $tastings);
        $this->assertSame([4, 'Fumé', 'Glen d’Or 18 ans'], [$tastings[0]->rating, $tastings[0]->comment, $tastings[0]->bottle_name]);
        // Repère stable de la soirée, ouvert à son participant seulement (décision 0089).
        $this->as($ana)->getJson('/api/card/moi/carnet')->assertOk()->assertJsonPath('tastings.0.eventId', $id)->assertJsonPath('tastings.0.eventOpen', true);
        $bob = $this->identify('bob@exemple.ch');
        $copy = $tastings[0]->replicate(['uuid', 'guest_id']);
        $copy->forceFill(['uuid' => (string) Str::uuid7(), 'guest_id' => Guest::query()->where('email', 'bob@exemple.ch')->value('id')])->save();
        $this->as($bob)->getJson('/api/card/moi/carnet')->assertOk()->assertJsonPath('tastings.0.eventOpen', false);
        $this->as($bob)->getJson("{$this->base}/{$id}")->assertNotFound();

        // Tout dévoilé : « Me conseiller » reprend, sans les références de la dégustation.
        $this->admin()->postJson("/gestion/api/degustations/{$id}/revelation-suivante")->assertOk();
        $this->as($ana)->getJson('/api/card/bottles')->assertOk()->assertJsonPath('advisor_paused', false)->assertJsonCount(2, 'suggestion_exclusions');
        // Ancien réglage sans effet : l'exclusion vaut pour toute dégustation en cours (décision 0089).
        TastingEvent::query()->where('uuid', $id)->update(['exclude_from_suggestions' => false]);
        $this->as($ana)->getJson('/api/card/bottles')->assertOk()->assertJsonCount(2, 'suggestion_exclusions');
        // Fin : ses références sont de nouveau proposées.
        $this->admin()->putJson("/gestion/api/degustations/{$id}", ['title' => 'Soirée', 'mode' => 'aveugle', 'status' => 'terminee'])->assertOk();
        $this->as($ana)->getJson('/api/card/bottles')->assertOk()->assertJsonPath('suggestion_exclusions', []);
        // Servi ou seulement prévu : dit au bilan, d'après l'état réel.
        $glasses = $this->as($ana)->getJson("{$this->base}/{$id}")->assertOk()->json('event.glasses');
        $this->assertArrayHasKey('served', $glasses[0]);
    }

    public function test_notebook_off_hides_everything_and_backup_keeps_tokens_out(): void
    {
        [, $token] = $this->event();
        $ana = $this->identify('ana@exemple.ch');
        config(['entretemps.guest.notebook' => false]);
        $this->as($ana)->postJson("{$this->base}/rejoindre", ['token' => $token])->assertNotFound();
        $this->as($ana)->getJson($this->base)->assertNotFound();
        // Même une dégustation classique en cours ne change pas les suggestions de la carte.
        config(['entretemps.guest.notebook' => true]);
        [$classic] = $this->event('classique');
        $this->assertNotEmpty($this->as($ana)->getJson('/api/card/bottles')->json('suggestion_exclusions'));
        config(['entretemps.guest.notebook' => false]);
        $this->as($ana)->getJson('/api/card/bottles')->assertOk()->assertJsonPath('suggestion_exclusions', []);
        $this->assertNotNull($classic);

        $this->assertContains('tasting_event_ratings', ExportFormat::TABLES);
        $this->assertContains('tasting_event_participants', ExportFormat::CLEARED_WHEN_ABSENT);
        $this->assertArrayHasKey('tasting_event_links', ExportFormat::EXCLUDED);
        $this->assertContains('tasting_event_links', ExportFormat::PURGED_ON_RESTORE);
        $this->assertNotContains('tasting_event_links', ExportFormat::TABLES);
    }
}
