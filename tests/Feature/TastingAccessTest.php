<?php

namespace Tests\Feature;

use App\Mail\GuestWelcomeMail;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\TastingEvent;
use App\Models\TastingEventParticipant;
use App\Models\TastingEventRating;
use App\Models\TastingEventSession;
use App\Models\User;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use App\Support\RecentAuth;
use App\Tasting\Participation;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Décisions 0062 et 0063 : dégustation ouverte par son seul QR, invités choisis, accès révocable, goûts du groupe. */
class TastingAccessTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = '/api/card/degustation';

    private const DESK = '/gestion/api/degustations';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['entretemps.guest.notebook' => true]);
        Mail::fake();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    /** @param  array<string, string>  $cookies */
    private function device(array $cookies = [], ?Guest $guest = null): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->unencryptedCookies = [];
        $this->withoutHeader('X-Carnet-Ref')->withCredentials();
        foreach ($cookies as $name => $value) {
            $this->withUnencryptedCookie(config("entretemps.{$name}"), $value);
        }
        $guest && $this->withHeader('X-Carnet-Ref', $guest->interfaceRef());

        return $this;
    }

    private function desk(): static
    {
        $this->unencryptedCookies = [];

        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()]);
    }

    /** @return array{0: string, 1: string} identifiant et jeton du QR */
    private function event(string $mode = 'aveugle', array $guests = []): array
    {
        $id = $this->desk()->postJson(self::DESK, ['title' => 'Soirée', 'mode' => $mode, 'guests' => $guests])->assertCreated()->json('event.id');
        foreach (['Glen d’Or 18 ans', 'Kumo Harmony'] as $name) {
            $this->desk()->postJson(self::DESK."/{$id}/bouteilles", ['bottle' => Bottle::query()->where('name', $name)->value('uuid')])->assertCreated();
        }
        $this->move($id, 'en_cours', $mode);

        return [$id, $this->qr($id)];
    }

    private function move(string $id, string $status, string $mode = 'aveugle'): void
    {
        $this->desk()->putJson(self::DESK."/{$id}", ['title' => 'Soirée', 'mode' => $mode, 'status' => $status])->assertOk();
    }

    private function qr(string $id): string
    {
        return Str::after($this->desk()->postJson(self::DESK."/{$id}/lien")->assertCreated()->json('url'), '#degustation=');
    }

    private function scan(string $token, array $cookies = []): TestResponse
    {
        return $this->device($cookies)->postJson(self::EVENT.'/rejoindre', ['token' => $token]);
    }

    private function cookie(TestResponse $r, string $name = 'event_cookie'): string
    {
        return (string) $r->getCookie(config("entretemps.{$name}"), false)?->getValue();
    }

    private function account(string $email, ?array $profile = null): Guest
    {
        $guest = Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => $email, 'first_name' => 'Ana']);
        $profile && $guest->profile()->create($profile);

        return $guest;
    }

    public function test_one_scan_opens_only_this_event_without_card_nor_account(): void
    {
        [$id, $token] = $this->event();
        [$other] = $this->event();
        $r = $this->scan($token)->assertCreated()->assertJsonPath('event.participants', 1)->assertJsonPath('event.account', false);
        foreach (['Glen d’Or', 'Kumo', Bottle::query()->where('name', 'Kumo Harmony')->value('uuid')] as $secret) {
            $this->assertStringNotContainsString($secret, $r->getContent());
        }
        $cookie = $r->getCookie(config('entretemps.event_cookie'), false);
        $this->assertTrue($cookie->isHttpOnly());
        $me = ['event_cookie' => $cookie->getValue()];
        $this->assertSame(0, TastingEventSession::query()->where('session_hash', $cookie->getValue())->count());

        // Contexte retrouvé après rechargement ; rien d'autre n'est ouvert.
        $this->device($me)->getJson(self::EVENT)->assertOk()->assertJsonCount(1, 'events')->assertJsonPath('events.0.id', $id);
        $this->device($me)->getJson(self::EVENT."/{$id}")->assertOk();
        $this->device($me)->getJson(self::EVENT."/{$other}")->assertNotFound();
        $this->device($me)->getJson('/api/card/bottles')->assertUnauthorized();
        $this->device($me)->getJson('/api/card/conseil')->assertUnauthorized();
        $this->device($me)->getJson('/api/card/moi/carnet')->assertUnauthorized();
        $this->device($me)->postJson('/api/card/moi/avis-anonymes', [])->assertUnauthorized();
        $this->device($me)->getJson('/gestion/api/degustations')->assertUnauthorized();
        $this->device()->getJson(self::EVENT)->assertOk()->assertJsonCount(0, 'events');
        $this->device()->getJson(self::EVENT."/{$id}")->assertUnauthorized();
        $this->device(['event_cookie' => str_repeat('x', 64)])->getJson(self::EVENT."/{$id}")->assertUnauthorized();

        // Un cookie choisi par le client n'est jamais adopté.
        $this->assertNotSame(str_repeat('x', 64), $this->cookie($this->scan($token, ['event_cookie' => str_repeat('x', 64)])->assertCreated()));
        config(['entretemps.guest.notebook' => false]);
        $this->scan($token)->assertNotFound();
    }

    public function test_devices_are_separate_and_a_second_scan_keeps_the_same_participation(): void
    {
        [$id, $token] = $this->event();
        $a = ['event_cookie' => $this->cookie($this->scan($token))];
        $b = ['event_cookie' => $this->cookie($this->scan($token))];
        $this->device($a)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 5, 'comment' => 'Superbe'])->assertOk();
        $this->device($b)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 2])->assertOk()->assertJsonPath('event.glasses.0.rating', 2);
        $this->device($b)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 9])->assertUnprocessable();
        $this->scan($token, $a)->assertCreated()->assertJsonPath('event.participants', 2)->assertJsonPath('event.glasses.0.rating', 5);
        $this->assertSame(2, TastingEventParticipant::query()->count());

        $this->device($a)->putJson(self::EVENT."/{$id}/prenom", ['name' => 'https://pub.test'])->assertUnprocessable();
        $this->device($a)->putJson(self::EVENT."/{$id}/prenom", ['name' => 'Camille'])->assertOk();
        $desk = $this->desk()->getJson(self::DESK."/{$id}")->assertOk()->assertJsonPath('event.items.0.results.average', 3.5);
        $this->assertSame(['Camille', 'Invité 2'], array_column($desk->json('event.people'), 'name'));
        // Pendant la dégustation, aucun résultat du groupe pour les participants.
        $this->device($b)->getJson(self::EVENT."/{$id}")->assertJsonMissingPath('event.glasses.0.results');
    }

    public function test_the_host_cuts_one_person_or_everyone_and_it_applies_at_once(): void
    {
        [$id, $token] = $this->event();
        $a = ['event_cookie' => $this->cookie($this->scan($token))];
        $b = ['event_cookie' => $this->cookie($this->scan($token))];
        $first = TastingEventParticipant::query()->orderBy('id')->value('id');

        $this->desk()->putJson(self::DESK."/{$id}/participants/{$first}", ['open' => false])->assertOk()->assertJsonPath('event.people.0.open', false);
        $this->device($a)->getJson(self::EVENT."/{$id}")->assertForbidden()->assertJsonPath('message', 'Ton hôte a fermé ton accès à cette dégustation.');
        $this->device($a)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 5])->assertForbidden();
        $this->device($a)->getJson(self::EVENT)->assertOk()->assertJsonCount(0, 'events');
        $this->scan($token, $a)->assertForbidden();
        // Son accès coupé ne permet plus de s'inscrire non plus.
        $this->device($a)->getJson('/api/card/moi')->assertUnauthorized();
        $this->device($b)->getJson(self::EVENT."/{$id}")->assertOk();
        $this->desk()->putJson(self::DESK."/{$id}/participants/{$first}", ['open' => true])->assertOk();
        $this->device($a)->getJson(self::EVENT."/{$id}")->assertOk();

        $this->desk()->putJson(self::DESK."/{$id}/acces", ['open' => false])->assertOk()->assertJsonPath('event.access_open', false)->assertJsonPath('event.link_active', false);
        $this->device($a)->getJson(self::EVENT."/{$id}")->assertForbidden();
        $this->device($b)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 5])->assertForbidden();
        $this->scan($token)->assertUnprocessable();
        $this->desk()->postJson(self::DESK."/{$id}/lien")->assertUnprocessable();
        $this->desk()->putJson(self::DESK."/{$id}/acces", ['open' => true])->assertOk();
        // Rouvert : les participants reviennent, l'ancien QR reste sans effet.
        $this->device($b)->getJson(self::EVENT."/{$id}")->assertOk();
        $this->scan($token)->assertUnprocessable();
        $this->scan($this->qr($id))->assertCreated();

        // Le participant d'un autre événement n'est jamais touché.
        [$other] = $this->event();
        $this->desk()->putJson(self::DESK."/{$other}/participants/{$first}", ['open' => false])->assertNotFound();
        $this->device()->putJson(self::DESK."/{$id}/acces", ['open' => false])->assertUnauthorized();
    }

    public function test_finished_renewed_full_and_expired_accesses(): void
    {
        [$id, $token] = $this->event();
        $a = ['event_cookie' => $this->cookie($this->scan($token))];
        $new = $this->qr($id);
        $this->scan($token)->assertUnprocessable();
        $this->scan($token, $a)->assertCreated();

        $event = TastingEvent::query()->where('uuid', $id)->firstOrFail();
        for ($i = 1; $i < Participation::MAX_DEVICES; $i++) {
            $event->participants()->create(['joined_at' => now()]);
        }
        $this->scan($new)->assertUnprocessable()->assertJsonValidationErrors(['token' => 'complète']);

        $this->move($id, 'terminee');
        $this->scan($new)->assertUnprocessable();
        $this->device($a)->getJson(self::EVENT."/{$id}")->assertOk()->assertJsonPath('event.glasses.0.name', 'Glen d’Or 18 ans')
            // Sans accès à la carte, aucun identifiant de fiche.
            ->assertJsonPath('event.glasses.0.bottle', null)->assertJsonPath('event.glasses.0.results.count', 0);
        $this->device($a)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 5])->assertUnprocessable();
        $this->travel(Participation::SESSION_DAYS + 1)->days();
        $this->device($a)->getJson(self::EVENT."/{$id}")->assertUnauthorized();
    }

    public function test_registering_from_the_event_keeps_the_tastings_private_without_duplicates(): void
    {
        [$id, $token] = $this->event();
        $a = ['event_cookie' => $this->cookie($this->scan($token))];
        $this->device($a)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 5, 'comment' => 'Superbe'])->assertOk();
        $this->move($id, 'terminee');

        $r = $this->device($a)->postJson('/api/card/moi/inscription', ['first_name' => 'Camille', 'email' => 'camille@exemple.test', 'password' => 'souvenirs-de-cave', 'password_confirmation' => 'souvenirs-de-cave'])->assertCreated();
        // Inscrit depuis une dégustation : l'e-mail ne transmet aucun accès à la carte.
        Mail::assertSent(GuestWelcomeMail::class, fn (GuestWelcomeMail $m) => ! str_contains($m->url, 'acces='));
        $guest = Guest::query()->sole();
        $me = $a + ['guest.cookie' => $this->cookie($r, 'guest.cookie')];
        $base = '/api/card/moi/degustations-organisees';

        $this->device($me, $guest)->getJson($base)->assertOk()->assertJsonCount(0, 'events');
        $this->device($me, $guest)->postJson("{$base}/rattacher")->assertOk()->assertJsonCount(1, 'events');
        $this->assertSame(0, GuestTasting::query()->count(), 'rien n’entre dans le carnet sans geste');
        foreach ([1, 2] as $_) {
            $this->device($me, $guest)->postJson("{$base}/rattacher")->assertOk();
            $this->device($me, $guest)->postJson("{$base}/{$id}/carnet")->assertOk()->assertJsonPath('event.glasses.0.in_notebook', true)->assertJsonPath('event.glasses.1.in_notebook', false);
        }
        $tasting = GuestTasting::query()->sole();
        $this->assertTrue($tasting->is_private);
        $this->assertSame('Superbe', $tasting->comment);
        $this->assertSame(1, TastingEventRating::query()->count());
        // Le contenu du carnet demande toujours l'accès à la carte.
        $this->device($me, $guest)->getJson('/api/card/moi/carnet')->assertUnauthorized();
        $this->desk()->getJson('/gestion/api/avis')->assertOk()->assertJsonCount(0, 'tastings');
    }

    public function test_a_device_participation_joins_an_existing_one_without_overwriting_it(): void
    {
        $guest = $this->account('ana@exemple.test');
        [$id, $token] = $this->event('aveugle', [$guest->uuid]);
        $session = app(GuestIdentity::class)->openSession($guest)[0];
        [, $card] = $this->newLink();
        $phone = ['card_cookie' => $this->openCardSession($card), 'guest.cookie' => $session];
        $base = '/api/card/moi/degustations-organisees';

        // Invitée par l'hôte : visible dans son carnet, sans QR ; l'ouvrir vaut participation.
        $this->device($phone, $guest)->getJson($base)->assertOk()->assertJsonPath('events.0.invited', true);
        $this->desk()->getJson(self::DESK."/{$id}")->assertJsonPath('event.participants', 0)->assertJsonPath('event.people.0.joined', false);
        $this->device($phone, $guest)->putJson("{$base}/{$id}/verres/1", ['rating' => 4])->assertOk();
        $this->device($phone, $guest)->getJson("{$base}/{$id}")->assertOk()->assertJsonPath('event.participants', 1);

        // Autre appareil sans compte, puis connexion : une seule participation, ses avis complètent les siens.
        $tablet = ['event_cookie' => $this->cookie($this->scan($token))];
        $this->device($tablet)->putJson(self::EVENT."/{$id}/verres/1", ['rating' => 1])->assertOk();
        $this->device($tablet)->putJson(self::EVENT."/{$id}/verres/2", ['rating' => 3])->assertOk();
        $this->device($tablet + ['guest.cookie' => $session], $guest)->postJson("{$base}/rattacher")->assertOk()->assertJsonCount(1, 'events');
        // Carnet quitté sur cet appareil : la participation du compte n'y est plus lisible.
        $this->device($tablet)->getJson(self::EVENT)->assertOk()->assertJsonCount(0, 'events');
        $this->device($tablet)->getJson(self::EVENT."/{$id}")->assertNotFound();
        $this->device($tablet + ['guest.cookie' => $session])->getJson(self::EVENT."/{$id}")->assertOk()->assertJsonPath('event.glasses.0.rating', 4)->assertJsonPath('event.glasses.1.rating', 3)->assertJsonPath('event.participants', 1);
        $this->assertSame(1, TastingEventParticipant::query()->count());
        $this->assertSame(2, TastingEventRating::query()->count());

        // Coupée par l'hôte, elle ne revient ni par son compte ni en scannant de nouveau connectée.
        $this->desk()->putJson(self::DESK."/{$id}/participants/".TastingEventParticipant::query()->value('id'), ['open' => false])->assertOk();
        $this->device($phone, $guest)->getJson("{$base}/{$id}")->assertForbidden();
        $this->device($phone, $guest)->postJson("{$base}/rejoindre", ['token' => $token])->assertForbidden();
        $this->scan($token, ['guest.cookie' => $session])->assertForbidden();
    }

    public function test_guests_are_optional_and_chosen_among_existing_notebooks(): void
    {
        $ana = $this->account('ana@exemple.test', ['enabled' => true, 'shared' => true]);
        $ben = $this->account('ben@exemple.test', ['enabled' => true, 'shared' => false]);
        $list = $this->desk()->getJson(self::DESK)->assertOk();
        $this->assertSame([true, false], array_column($list->json('guests'), 'profile'));
        $this->assertStringNotContainsString('ana@exemple.test', $list->getContent());

        $id = $this->desk()->postJson(self::DESK, ['title' => 'Sans invité', 'mode' => 'classique'])->assertCreated()->assertJsonCount(0, 'event.people')->json('event.id');
        $this->desk()->postJson(self::DESK, ['title' => 'Inconnu', 'mode' => 'classique', 'guests' => [(string) Str::uuid()]])->assertUnprocessable();
        $this->assertSame(1, TastingEvent::query()->count());
        $this->desk()->postJson(self::DESK."/{$id}/participants", ['guests' => [$ana->uuid, $ben->uuid]])->assertCreated()->assertJsonCount(2, 'event.people');
        $this->desk()->postJson(self::DESK."/{$id}/participants", ['guests' => [$ana->uuid]])->assertCreated()->assertJsonCount(2, 'event.people');
        // Invitation jamais ouverte : retirée.
        $pending = TastingEventParticipant::query()->where('guest_id', $ben->id)->value('id');
        $this->desk()->putJson(self::DESK."/{$id}/participants/{$pending}", ['open' => false])->assertOk()->assertJsonCount(1, 'event.people');
        Mail::assertNothingSent();
    }

    public function test_the_route_uses_only_shared_profiles_and_only_when_asked(): void
    {
        $ana = $this->account('ana@exemple.test', ['enabled' => true, 'shared' => true, 'corrections' => null]);
        $ben = $this->account('ben@exemple.test', ['enabled' => true, 'shared' => false]);
        $fruit = Axis::query()->where('key', 'fruite')->value('id');
        $intensity = Axis::query()->where('key', 'intensite')->value('id');
        BottleAxisValue::query()->whereIn('axis_id', [$fruit, $intensity])->delete();
        foreach (Bottle::query()->orderBy('id')->get() as $i => $b) {
            foreach ([$fruit => $i % 2 === 0 ? 5 : 0, $intensity => 1 + $i % 5] as $axis => $value) {
                BottleAxisValue::query()->insert(['bottle_id' => $b->id, 'axis_id' => $axis, 'value' => $value, 'certainty' => 'sourced']);
            }
        }
        BottleAxisValue::query()->whereNotIn('axis_id', [$fruit, $intensity])->delete();
        $loved = Bottle::query()->orderBy('id')->firstOrFail();
        foreach ([$ana, $ben] as $g) {
            $g->tastings()->create(['uuid' => (string) Str::uuid7(), 'bottle_id' => $loved->id, 'bottle_name' => $loved->name, 'client_key' => (string) Str::uuid7(), 'tasted_on' => '2026-12-01', 'rating' => 5]);
        }
        $id = $this->desk()->postJson(self::DESK, ['title' => 'Soirée', 'mode' => 'classique', 'guests' => [$ana->uuid, $ben->uuid]])->assertCreated()->json('event.id');
        $url = self::DESK."/{$id}/parcours?nombre=3";
        $plain = $this->desk()->getJson($url)->assertOk();
        $this->assertStringNotContainsString('goûts de vos invités', $plain->getContent());
        $with = $this->desk()->getJson($url.'&profils=1')->assertOk();
        $this->assertContains('Profils pris en compte : 1 sur 2 invités ajoutés.', $with->json('notes'));
        $this->assertStringContainsString('proche des goûts de vos invités', json_encode($with->json('steps'), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('aucune IA', $with->json('source'));

        $ana->profile()->update(['shared' => false]);
        $none = $this->desk()->getJson($url.'&profils=1')->assertOk();
        $this->assertSame($plain->json('steps'), $none->json('steps'));
        $this->assertContains('Aucun profil partagé et renseigné parmi vos invités : parcours proposé sans profil.', $none->json('notes'));
    }

    public function test_joining_is_limited_per_minute(): void
    {
        config(['entretemps.event_joins_per_minute' => 30]);
        for ($i = 0; $i < 30; $i++) {
            $this->scan(CardAccess::newRandomToken())->assertUnprocessable();
        }
        $this->scan(CardAccess::newRandomToken())->assertTooManyRequests();
    }
}
